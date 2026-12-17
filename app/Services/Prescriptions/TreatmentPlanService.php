<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\Prescriptions;

use App\Models\Usuario;
use App\Rules\FourDigitDate;
use App\Services\Audit\AuditLogger;
use App\Services\Patients\MedicalProfessionalService;
use App\Services\Sedes\SedeContext;
use App\Support\People\PersonName;
use App\Support\People\Rut;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TreatmentPlanService
{
    public function save(
        Request $request,
        ?string $treatmentPublicId,
        AuditLogger $audit,
        MedicalProfessionalService $professionals
    ): int {
        $sedeContext = app(SedeContext::class);
        $sedeId = $sedeContext->writeSedeId();
        $data = $request->validate([
            'paciente_rut' => ['required', 'string', 'max:12'],
            'ingreso_id' => ['nullable', 'integer'],
            'tratamiento_origen_id' => ['nullable', 'integer'],
            'nombre' => ['required', 'string', 'max:500'],
            'tipo_tratamiento' => ['required', Rule::in(['FARMACOLOGICO', 'NO_FARMACOLOGICO', 'MIXTO', 'SEGUIMIENTO'])],
            'objetivo' => ['required', 'string', 'max:4000'],
            'fecha_inicio' => ['required', 'bail', new FourDigitDate],
            'fecha_termino' => ['nullable', 'bail', new FourDigitDate, 'after_or_equal:fecha_inicio'],
            'estado' => [$treatmentPublicId ? 'required' : 'nullable', Rule::in(['ACTIVO', 'SUSPENDIDO', 'FINALIZADO', 'CANCELADO'])],
            'medicamentos' => ['nullable', 'array', 'max:30'],
            'medicamentos.*.producto_id' => ['required_if:tipo_tratamiento,FARMACOLOGICO,MIXTO', 'integer', 'distinct'],
            'medicamentos.*.unidades_por_toma' => ['required_if:tipo_tratamiento,FARMACOLOGICO,MIXTO', 'numeric', 'decimal:0,2', 'gt:0'],
            'medicamentos.*.via_administracion' => ['required_if:tipo_tratamiento,FARMACOLOGICO,MIXTO', 'string', Rule::in(array_keys(config('pharmacy.administration_routes')))],
            'medicamentos.*.frecuencia' => ['required_if:tipo_tratamiento,FARMACOLOGICO,MIXTO', 'string', 'max:100'],
            'medicamentos.*.fecha_inicio' => ['nullable', 'bail', new FourDigitDate],
            'medicamentos.*.fecha_termino' => ['nullable', 'bail', new FourDigitDate],
            'medicamentos.*.indicaciones' => ['nullable', 'string', 'max:1000'],
            'indicaciones' => ['nullable', 'array', 'max:30'],
            'indicaciones.*.indicacion' => ['required_if:tipo_tratamiento,NO_FARMACOLOGICO,MIXTO', 'string', 'max:2000'],
            'frecuencia_seguimiento' => ['nullable', 'string', 'max:120'],
            'proximo_control' => ['nullable', 'bail', new FourDigitDate],
            'observaciones' => ['nullable', 'string', 'max:4000'],
        ]);
        $patientRut = $this->resolvePatientRut($data['paciente_rut']);
        if ($patientRut === null) {
            throw ValidationException::withMessages([
                'paciente_rut' => 'El paciente seleccionado no está activo o dejó de estar disponible. Búscalo nuevamente y selecciónalo.',
            ]);
        }
        $data['paciente_rut'] = $patientRut;
        $hasMedicationPlan = in_array($data['tipo_tratamiento'], ['FARMACOLOGICO', 'MIXTO'], true);
        $hasNonPharmacologicalPlan = in_array($data['tipo_tratamiento'], ['NO_FARMACOLOGICO', 'MIXTO'], true);
        $medications = array_values(array_filter($data['medicamentos'] ?? [], fn ($row) => ! empty($row['producto_id'])));
        $indications = array_values(array_filter(
            $data['indicaciones'] ?? [],
            fn ($row) => trim((string) ($row['indicacion'] ?? '')) !== ''
        ));
        if ($hasMedicationPlan && $medications === []) {
            throw ValidationException::withMessages(['medicamentos' => 'Agrega al menos un medicamento para este tipo de tratamiento.']);
        }
        if ($hasNonPharmacologicalPlan && $indications === []) {
            throw ValidationException::withMessages(['indicaciones' => 'Agrega al menos una indicación para este tipo de tratamiento.']);
        }
        if (! $hasMedicationPlan && $medications !== []) {
            throw ValidationException::withMessages(['medicamentos' => 'Este tipo de tratamiento no admite componentes farmacológicos.']);
        }
        foreach ($medications as $index => $medication) {
            if (($medication['fecha_inicio'] ?? null) && ($medication['fecha_termino'] ?? null)
                && $medication['fecha_termino'] < $medication['fecha_inicio']) {
                throw ValidationException::withMessages(["medicamentos.{$index}.fecha_termino" => 'La fecha de término debe ser posterior al inicio.']);
            }
        }

        $user = $request->user();
        abort_unless($user instanceof Usuario, 403);
        $userRut = (string) $user->getAuthIdentifier();
        $professional = $professionals->findForSite($user, $sedeId);

        return DB::transaction(function () use (
            $data,
            $medications,
            $indications,
            $sedeId,
            $userRut,
            $professional,
            $treatmentPublicId,
            $audit,
            $sedeContext
        ): int {
            $patient = DB::table('pacientes')
                ->where('rut', $data['paciente_rut'])
                ->where('activo', true)
                ->lockForUpdate()
                ->first(['rut']);
            if (! $patient) {
                throw ValidationException::withMessages([
                    'paciente_rut' => 'El paciente seleccionado ya no está activo. Actualiza su ficha y vuelve a seleccionarlo.',
                ]);
            }
            if (! empty($data['ingreso_id'])) {
                $episode = $sedeContext->scope(DB::table('ingresos_pacientes'), 'ingresos_pacientes.sede_id')
                    ->where('ingreso_id', $data['ingreso_id'])
                    ->where('paciente_rut', $data['paciente_rut'])
                    ->lockForUpdate()
                    ->first(['ingreso_id']);
                if (! $episode) {
                    throw ValidationException::withMessages(['ingreso_id' => 'El episodio no corresponde al paciente o a la sede activa.']);
                }
            }
            $productIds = array_values(array_unique(array_map('intval', array_column($medications, 'producto_id'))));
            $products = $productIds === [] ? collect() : DB::table('productos')
                ->whereIn('productos.producto_id', $productIds)
                ->where('productos.activo', true)
                ->where('productos.tipo_producto', 'MEDICAMENTO')
                ->lockForUpdate()
                ->get(['productos.producto_id'])
                ->keyBy('producto_id');
            if ($products->count() !== count($productIds)) {
                throw ValidationException::withMessages(['medicamentos' => 'Selecciona medicamentos activos del catálogo de la sede.']);
            }

            $existing = null;
            if ($treatmentPublicId !== null) {
                $existing = $sedeContext->scope(DB::table('tratamientos'), 'tratamientos.sede_id')
                    ->where('tratamientos.public_id', $treatmentPublicId)
                    ->lockForUpdate()
                    ->first();
                abort_unless($existing, 404);
                if ((string) $existing->paciente_rut !== (string) $data['paciente_rut']) {
                    throw ValidationException::withMessages(['paciente_rut' => 'No se puede cambiar el paciente de un plan de tratamiento existente.']);
                }
            }
            if (! empty($data['tratamiento_origen_id'])) {
                $origin = $sedeContext->scope(DB::table('tratamientos'), 'tratamientos.sede_id')
                    ->where('tratamientos.tratamiento_id', $data['tratamiento_origen_id'])
                    ->where('tratamientos.paciente_rut', $data['paciente_rut'])
                    ->where('tratamientos.estado', 'ACTIVO')
                    ->whereDate('tratamientos.fecha_inicio', '<=', now()->toDateString())
                    ->where(fn ($query) => $query->whereNull('tratamientos.fecha_termino')
                        ->orWhereDate('tratamientos.fecha_termino', '>=', now()->toDateString()))
                    ->lockForUpdate()
                    ->first(['tratamientos.tratamiento_id', 'tratamientos.tratamiento_origen_id']);
                if (! $origin) {
                    throw ValidationException::withMessages([
                        'tratamiento_origen_id' => 'Selecciona un tratamiento vigente del mismo paciente y de la sede activa.',
                    ]);
                }

                $currentTreatmentId = $existing ? (int) $existing->tratamiento_id : null;
                $ancestorId = (int) $origin->tratamiento_id;
                $visitedIds = [];
                while ($currentTreatmentId !== null) {
                    if ($ancestorId === $currentTreatmentId) {
                        throw ValidationException::withMessages([
                            'tratamiento_origen_id' => 'No se puede asociar un plan consigo mismo ni con uno de sus seguimientos.',
                        ]);
                    }
                    if (in_array($ancestorId, $visitedIds, true)) {
                        break;
                    }
                    $visitedIds[] = $ancestorId;
                    $ancestorId = (int) DB::table('tratamientos')
                        ->where('tratamiento_id', $ancestorId)
                        ->value('tratamiento_origen_id');
                    if ($ancestorId === 0) {
                        break;
                    }
                }
            }
            $state = $data['estado'] ?? 'ACTIVO';
            $values = [
                'paciente_rut' => $data['paciente_rut'],
                'descripcion' => $data['nombre'].' — '.$data['objetivo'],
                'nombre' => $data['nombre'],
                'tipo_tratamiento' => $data['tipo_tratamiento'],
                'objetivo' => $data['objetivo'],
                'ingreso_id' => $data['ingreso_id'] ?? null,
                'tratamiento_origen_id' => array_key_exists('tratamiento_origen_id', $data)
                    ? $data['tratamiento_origen_id']
                    : ($existing->tratamiento_origen_id ?? null),
                'responsable_rut' => $userRut,
                'profesional_rut' => $professional->rut ?? null,
                'fecha_inicio' => $data['fecha_inicio'],
                'fecha_termino' => $data['fecha_termino'] ?? null,
                'frecuencia_seguimiento' => $data['frecuencia_seguimiento'] ?? null,
                'proximo_control' => $data['proximo_control'] ?? null,
                'observaciones' => $data['observaciones'] ?? null,
                'estado' => $state,
                'activo' => $state === 'ACTIVO',
                'sede_id' => $sedeId,
            ];
            if ($existing) {
                DB::table('tratamientos')->where('tratamiento_id', $existing->tratamiento_id)->update($values);
                $treatmentId = (int) $existing->tratamiento_id;
                DB::table('tratamiento_medicamentos')->where('tratamiento_id', $treatmentId)->delete();
                DB::table('tratamiento_indicaciones')->where('tratamiento_id', $treatmentId)->delete();
                $action = 'ACTUALIZACION';
            } else {
                $treatmentId = DB::table('tratamientos')->insertGetId([
                    ...$values,
                    'public_id' => (string) Str::uuid(),
                ]);
                $action = 'CREACION';
            }

            foreach ($medications as $medication) {
                DB::table('tratamiento_medicamentos')->insert([
                    'tratamiento_id' => $treatmentId,
                    'producto_id' => $medication['producto_id'],
                    'unidades_por_toma' => $medication['unidades_por_toma'],
                    'via_administracion' => $medication['via_administracion'],
                    'frecuencia' => $medication['frecuencia'],
                    // Keep legacy rows consistent after removing clock-time entry from the treatment form.
                    'horario' => null,
                    'fecha_inicio' => $medication['fecha_inicio'] ?? null,
                    'fecha_termino' => $medication['fecha_termino'] ?? null,
                    'indicaciones' => $medication['indicaciones'] ?? null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            foreach ($indications as $index => $indication) {
                DB::table('tratamiento_indicaciones')->insert([
                    'tratamiento_id' => $treatmentId,
                    'indicacion' => trim($indication['indicacion']),
                    'orden' => $index,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            if (($data['frecuencia_seguimiento'] ?? null) || ($data['proximo_control'] ?? null) || ($data['observaciones'] ?? null)) {
                DB::table('tratamiento_seguimientos')->insert([
                    'tratamiento_id' => $treatmentId,
                    'frecuencia' => $data['frecuencia_seguimiento'] ?? null,
                    'proximo_control' => $data['proximo_control'] ?? null,
                    'observaciones' => $data['observaciones'] ?? null,
                    'registrado_por_rut' => $userRut,
                    'created_at' => now(),
                ]);
            }
            $audit->record($action, 'tratamientos', $treatmentId, 'EXITOSO', [
                'paciente_rut' => $data['paciente_rut'],
                'tipo_tratamiento' => $data['tipo_tratamiento'],
                'estado' => $state,
                'recetas_vinculadas' => DB::table('recetas')->where('tratamiento_id', $treatmentId)->count(),
            ]);

            return $treatmentId;
        });
    }

    public function selectedPatient(?string $patientRut): ?object
    {
        if (! $patientRut) {
            return null;
        }

        return DB::table('pacientes')
            ->where('rut', $patientRut)
            ->where('activo', true)
            ->first(['rut', 'public_id', PersonName::expression('pacientes', 'nombre_completo')]);
    }

    public function resolvePatientRut(string $rut, bool $requireActive = false): ?string
    {
        $query = DB::table('pacientes');
        Rut::whereEquals($query, 'pacientes.rut', $rut);
        $patients = $query->get(['rut', 'activo']);

        if ($patients->count() > 1) {
            throw ValidationException::withMessages([
                'paciente_rut' => 'Hay más de un registro para este RUT. Contacta a un administrador para revisar la ficha.',
            ]);
        }

        $patient = $patients->first();
        if (! $patient || ($requireActive && ! $patient->activo)) {
            return null;
        }

        return (string) $patient->rut;
    }
}
