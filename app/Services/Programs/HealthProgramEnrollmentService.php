<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\Programs;

use App\Services\Audit\AuditLogger;
use App\Services\Sedes\SedeContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class HealthProgramEnrollmentService
{
    public function __construct(private readonly SedeContext $sedeContext) {}

    public function enroll(array $data, AuditLogger $audit, ?int $sedeId = null): int
    {
        $sedeId ??= $this->sedeContext->writeSedeId();

        return DB::transaction(function () use ($data, $audit, $sedeId) {
            $patientIsActive = DB::table('pacientes')->where('rut', $data['paciente_rut'])
                ->where('activo', true)->lockForUpdate()->first(['rut']);
            $program = DB::table('programas_salud')->where('programa_id', $data['programa_id'])
                ->where('activo', true)->where('sede_id', $sedeId)->lockForUpdate()
                ->first(['programa_id', 'fecha_inicio', 'fecha_termino']);
            if (! $patientIsActive || ! $program) {
                throw ValidationException::withMessages([
                    'paciente_rut' => 'El paciente o programa ya no está activo.',
                ]);
            }

            if (! $program->fecha_inicio || ! $program->fecha_termino) {
                throw ValidationException::withMessages([
                    'programa_public_id' => 'El programa debe tener su vigencia configurada antes de afiliar pacientes.',
                ]);
            }

            if ($data['fecha_inicio'] < $program->fecha_inicio
                || $data['fecha_termino'] > $program->fecha_termino) {
                throw ValidationException::withMessages([
                    'fecha_inicio' => 'La afiliación debe quedar dentro de la vigencia del programa.',
                ]);
            }

            $overlappingEnrollment = DB::table('paciente_programa')
                ->where('paciente_rut', $data['paciente_rut'])
                ->where('programa_id', $data['programa_id'])
                ->where('activo', true)
                ->where(function ($query) use ($data) {
                    $query->whereNull('fecha_termino')
                        ->orWhereDate('fecha_termino', '>=', $data['fecha_inicio']);
                })
                ->when(! empty($data['fecha_termino']), fn ($query) => $query
                    ->whereDate('fecha_inicio', '<=', $data['fecha_termino']))
                ->lockForUpdate()
                ->first(['paciente_programa_id']);
            if ($overlappingEnrollment) {
                throw ValidationException::withMessages([
                    'programa_id' => 'El paciente ya tiene una afiliación vigente o programada para ese período.',
                ]);
            }

            $quotas = $data['detalles'] ?? [];
            if ($quotas === []) {
                throw ValidationException::withMessages([
                    'detalles' => 'Selecciona al menos un producto autorizado por el programa.',
                ]);
            }

            $catalog = DB::table('programa_productos')
                ->join('productos', 'productos.producto_id', '=', 'programa_productos.producto_id')
                ->where('programa_productos.programa_id', $program->programa_id)
                ->where('productos.sede_id', $sedeId)
                ->where('productos.activo', true)
                ->whereIn('programa_productos.producto_id', collect($quotas)->pluck('producto_id'))
                ->lockForUpdate()
                ->get([
                    'programa_productos.producto_id',
                    'programa_productos.cantidad_maxima',
                ])
                ->keyBy(fn ($product) => (string) $product->producto_id);

            foreach ($quotas as $index => $quota) {
                $catalogProduct = $catalog->get((string) $quota['producto_id']);
                if ($catalogProduct === null) {
                    throw ValidationException::withMessages([
                        "detalles.$index.producto_id" => 'El producto no pertenece al catálogo vigente de este programa.',
                    ]);
                }

                if ((float) $quota['cantidad_autorizada'] > (float) $catalogProduct->cantidad_maxima) {
                    throw ValidationException::withMessages([
                        "detalles.$index.cantidad_autorizada" => 'La cantidad supera el máximo autorizado por el programa.',
                    ]);
                }

                if ($quota['periodo_inicio'] < $data['fecha_inicio']
                    || $quota['periodo_inicio'] < $program->fecha_inicio) {
                    throw ValidationException::withMessages([
                        "detalles.$index.periodo_inicio" => 'El período del producto debe quedar dentro de la afiliación y de la vigencia del programa.',
                    ]);
                }
                if ($quota['periodo_termino'] > $data['fecha_termino']
                    || $quota['periodo_termino'] > $program->fecha_termino) {
                    throw ValidationException::withMessages([
                        "detalles.$index.periodo_termino" => 'El período del producto debe quedar dentro de la afiliación y de la vigencia del programa.',
                    ]);
                }
            }

            $enrollmentId = DB::table('paciente_programa')->insertGetId([
                'paciente_rut' => $data['paciente_rut'],
                'programa_id' => $data['programa_id'],
                'fecha_inicio' => $data['fecha_inicio'],
                'fecha_termino' => $data['fecha_termino'] ?? null,
                'cobertura' => $data['cobertura'] ?? null,
                'activo' => true,
            ]);

            foreach ($quotas as $quota) {
                DB::table('cuotas_paciente')->insert([
                    'paciente_programa_id' => $enrollmentId,
                    'producto_id' => $quota['producto_id'],
                    'periodo_inicio' => $quota['periodo_inicio'],
                    'periodo_termino' => $quota['periodo_termino'],
                    'cantidad_autorizada' => $quota['cantidad_autorizada'],
                    'cantidad_utilizada' => 0,
                ]);
            }

            $audit->record('AFILIACION', 'paciente_programa', $enrollmentId, 'EXITOSO', [
                'paciente_rut' => $data['paciente_rut'],
                'programa_id' => $data['programa_id'],
                'cuotas_producto_ids' => collect($quotas)->pluck('producto_id')->all(),
            ]);

            return $enrollmentId;
        });
    }
}
