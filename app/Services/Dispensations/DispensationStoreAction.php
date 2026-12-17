<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\Dispensations;

use App\Services\Audit\AuditLogger;
use App\Services\People\PersonaService;
use App\Services\Patients\PatientFileService;
use App\Services\Sedes\SedeContext;
use App\Support\People\PersonName;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DispensationStoreAction
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PatientFileService $patientFiles,
        private readonly PersonaService $personas,
        private readonly DispensationPrescriptionValidator $prescriptionValidator,
        private readonly DispensationProductWriter $productWriter,
        private readonly DispensationAuthorizationService $authorization
    ) {}

    // Confirma una dispensación completa dentro de una transacción:
    // valida receta y sede, descuenta stock FEFO y genera trazabilidad y auditoría.
    public function store(array $data): array
    {
        $audit = $this->audit;
        $patientFiles = $this->patientFiles;
        $personas = $this->personas;
        $sedeId = app(SedeContext::class)->writeSedeId();
        $idempotencyKey = $data['idempotency_key'] ?? null;
        $requestHash = is_string($idempotencyKey)
            ? $this->requestHash($data, $sedeId)
            : null;
        $replay = $this->findExistingDelivery($idempotencyKey, $requestHash);
        if ($replay !== null) {
            return $replay;
        }

        $hasControlledProduct = DB::table('productos')
            ->whereIn('producto_id', collect($data['detalles'])->pluck('producto_id'))
            ->where('es_controlado', true)
            ->exists();
        $authorizerRut = $hasControlledProduct
            ? $this->authorization->authorizeControlledDispensation($data, $sedeId)
            : null;

        try {
            $delivery = DB::transaction(function () use (
                $data,
                $audit,
                $authorizerRut,
                $patientFiles,
                $personas,
                $hasControlledProduct,
                $sedeId,
                $idempotencyKey,
                $requestHash
            ) {
                $isSos = filter_var($data['tratamiento_sos'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $patient = DB::table('pacientes')
                    ->join('personas', 'personas.persona_id', '=', 'pacientes.persona_id')
                    ->where('pacientes.rut', $data['paciente_rut'])
                    ->where('pacientes.activo', true)
                    ->select([
                        'pacientes.*',
                        'personas.nombres as nombre',
                        'personas.apellido_paterno as apellidoPaterno',
                        'personas.apellido_materno as apellidoMaterno',
                    ])
                    ->lockForUpdate()
                    ->first();
                if (! $patient) {
                    throw ValidationException::withMessages(['paciente_rut' => 'El paciente no está activo.']);
                }
                $replay = $this->findExistingDelivery($idempotencyKey, $requestHash);
                if ($replay !== null) {
                    return $replay;
                }

                $fichaId = $patientFiles->ensureForPatient($patient->rut);
                $today = now()->toDateString();
                $recipe = $isSos ? null : DB::table('recetas')->where('receta_id', $data['receta_id'])
                    ->where('paciente_rut', $data['paciente_rut'])
                    ->where('estado', 'VIGENTE')
                    ->where('fecha_vencimiento', '>=', $today)
                    ->lockForUpdate()
                    ->first();
                if (! $isSos && ! $recipe) {
                    throw ValidationException::withMessages(['receta_id' => 'La receta está vencida, no corresponde al paciente o no está vigente.']);
                }
                if ($recipe && (int) $recipe->sede_id !== $sedeId) {
                    $recipeSiteName = DB::table('sedes')->where('sede_id', $recipe->sede_id)->value('nombre') ?: 'otra sede';
                    throw ValidationException::withMessages([
                        'receta_id' => 'Paciente consta con receta vigente pero en la sede '.$recipeSiteName.'.',
                    ]);
                }
                if (! empty($data['nueva_persona_autorizada'])) {
                    $newAuthorizedPerson = $data['nueva_persona_autorizada'];
                    $duplicate = DB::table('personas_autorizadas')
                        ->where('paciente_rut', $patient->rut)
                        ->where('rut', $newAuthorizedPerson['rut'])
                        ->lockForUpdate()
                        ->exists();
                    if ($duplicate) {
                        throw ValidationException::withMessages([
                            'nueva_persona_autorizada.rut' => 'Esta persona ya tiene una autorización registrada para el paciente.',
                        ]);
                    }

                    $personaId = $personas->createIfMissing($newAuthorizedPerson);
                    $authorizedData = $newAuthorizedPerson;
                    unset(
                        $authorizedData['nombre'],
                        $authorizedData['apellidoPaterno'],
                        $authorizedData['apellidoMaterno'],
                        $authorizedData['fecha_nacimiento'],
                        $authorizedData['telefono']
                    );
                    $authorizedPersonId = DB::table('personas_autorizadas')->insertGetId([
                        'public_id' => (string) Str::uuid(),
                        ...$authorizedData,
                        'persona_id' => $personaId,
                        'paciente_rut' => $patient->rut,
                        'activo' => true,
                    ]);
                    $personas->syncContactClaims((string) $authorizedData['rut']);
                    $data['persona_autorizada_id'] = $authorizedPersonId;
                    $audit->record('CREACION', 'personas_autorizadas', $authorizedPersonId, 'EXITOSO', [
                        'rut' => $newAuthorizedPerson['rut'],
                        'paciente_rut' => $patient->rut,
                        'origen' => 'DISPENSACION',
                    ]);
                }

                $authorizedPerson = null;
                if (! empty($data['persona_autorizada_id'])) {
                    $authorizedPerson = DB::table('personas_autorizadas')
                        ->join('personas', 'personas.persona_id', '=', 'personas_autorizadas.persona_id')
                        ->where('personas_autorizadas.persona_autorizada_id', $data['persona_autorizada_id'])
                        ->where('paciente_rut', $data['paciente_rut'])->where('activo', true)
                        ->lockForUpdate()->first([
                            'personas_autorizadas.persona_autorizada_id',
                            'personas_autorizadas.rut',
                            'personas.nombres as nombre',
                            'personas.apellido_paterno as apellidoPaterno',
                            'personas.apellido_materno as apellidoMaterno',
                        ]);
                    if (! $authorizedPerson) {
                        throw ValidationException::withMessages(['persona_autorizada_id' => 'La persona autorizada no corresponde a este paciente.']);
                    }
                }

                $prescribedDetails = $recipe ? DB::table('receta_detalle')
                    ->join('productos', 'productos.producto_id', '=', 'receta_detalle.producto_id')
                    ->where('receta_id', $recipe->receta_id)
                    ->lockForUpdate()
                    ->get([
                        'receta_detalle.producto_id',
                        'cantidad_indicada',
                        'dosis',
                        'unidades_por_toma',
                        'duracion_dias',
                        'es_sos',
                        'frecuencia',
                        'horario',
                        'indicaciones',
                        'producto_nombre_snapshot',
                        'producto_concentracion_snapshot',
                        'producto_forma_snapshot',
                        'productos.es_controlado',
                    ])
                    ->keyBy('producto_id') : collect();
                $alreadyDispensed = $recipe ? DB::table('entrega_detalle')
                    ->join('entregas', 'entregas.entrega_id', '=', 'entrega_detalle.entrega_id')
                    ->join('lotes', 'lotes.lote_id', '=', 'entrega_detalle.lote_id')
                    ->where('entregas.receta_id', $recipe->receta_id)
                    ->where('entregas.estado', 'CONFIRMADA')
                    ->select('lotes.producto_id')
                    ->selectRaw('SUM(entrega_detalle.cantidad) as cantidad')
                    ->groupBy('lotes.producto_id')
                    ->pluck('cantidad', 'producto_id') : collect();
                if ($recipe) {
                    $alreadyPrepared = DB::table('preparacion_unidosis_detalle')
                        ->join('preparaciones_unidosis', 'preparaciones_unidosis.preparacion_id', '=', 'preparacion_unidosis_detalle.preparacion_id')
                        ->join('receta_detalle', 'receta_detalle.receta_detalle_id', '=', 'preparacion_unidosis_detalle.receta_detalle_id')
                        ->where('preparaciones_unidosis.receta_id', $recipe->receta_id)
                        ->where('preparaciones_unidosis.estado', '<>', 'ANULADA')
                        ->select('receta_detalle.producto_id')
                        ->selectRaw('SUM(preparacion_unidosis_detalle.cantidad) as cantidad')
                        ->groupBy('receta_detalle.producto_id')
                        ->pluck('cantidad', 'producto_id');
                    foreach ($alreadyPrepared as $productId => $quantity) {
                        $alreadyDispensed->put(
                            $productId,
                            (float) ($alreadyDispensed->get($productId) ?? 0) + (float) $quantity
                        );
                    }
                }
                if (! $isSos) {
                    $this->prescriptionValidator->validate(
                        $data,
                        $prescribedDetails,
                        $alreadyDispensed
                    );
                }
                $requiresControlledAuthorization = $hasControlledProduct;
                if ($requiresControlledAuthorization && $authorizerRut === null) {
                    throw ValidationException::withMessages([
                        'autorizacion_qf' => 'Se requiere la validación de un Químico Farmacéutico para dispensar medicamentos controlados.',
                    ]);
                }

                $locationIds = DB::table('ubicaciones')->where('sede_id', $sedeId)->where('tipo', 'VITRINA')->pluck('ubicacion_id')->all();

                $deliveryId = DB::table('entregas')->insertGetId([
                    'public_id' => (string) Str::uuid(),
                    'paciente_rut' => $patient->rut,
                    'ficha_id' => $fichaId,
                    'persona_autorizada_id' => $data['persona_autorizada_id'] ?? null,
                    'paciente_nombre_snapshot' => PersonName::format($patient),
                    'persona_autorizada_nombre_snapshot' => $authorizedPerson ? PersonName::format($authorizedPerson) : null,
                    'persona_autorizada_rut_snapshot' => $authorizedPerson->rut ?? null,
                    'receta_id' => $recipe?->receta_id,
                    'sede_id' => $sedeId,
                    'es_sos' => $isSos,
                    'usuario_rut' => Auth::id(),
                    'estado' => 'CONFIRMADA',
                    'estado_ficha' => 'RECIENTE',
                    'observacion' => $data['observacion'] ?? null,
                    'idempotency_key' => $idempotencyKey,
                    'request_hash' => $requestHash,
                    'fecha_hora' => now(),
                ]);

                $dispensedItems = [];
                foreach ($data['detalles'] as $index => $detail) {
                    $dispensedItems[] = $this->productWriter->write(
                        $detail,
                        $index,
                        (int) $deliveryId,
                        $patient,
                        $recipe,
                        $prescribedDetails,
                        $alreadyDispensed,
                        $locationIds,
                        $authorizerRut,
                        (string) Auth::id(),
                        $today,
                        $isSos
                    );
                }
                if ($requiresControlledAuthorization) {
                    $audit->record('FIRMA_CONTROLADO_VALIDADA', 'entregas', $deliveryId, 'EXITOSO', [
                        'usuario_autoriza_rut' => $authorizerRut,
                    ]);
                }
                $orderId = DB::table('ordenes_entrega')->insertGetId([
                    'public_id' => (string) Str::uuid(),
                    'entrega_id' => $deliveryId,
                    'numero_orden' => 'ORD-'.now()->format('Ymd').'-'.str_pad((string) $deliveryId, 8, '0', STR_PAD_LEFT),
                    'plantilla' => 'COMPROBANTE_FARMACIA_V1',
                ]);
                $audit->record('DISPENSACION', 'entregas', $deliveryId, 'EXITOSO', [
                    'paciente_rut' => $patient->rut,
                    'receta_id' => $recipe?->receta_id,
                    'tratamiento_sos' => $isSos,
                    'receta_verificada' => (bool) ($data['confirmacion_receta'] ?? false),
                    'detalles' => $dispensedItems,
                ]);

                if ($recipe) {
                    $dispensedByProduct = DB::table('entrega_detalle')
                        ->join('entregas', 'entregas.entrega_id', '=', 'entrega_detalle.entrega_id')
                        ->join('lotes', 'lotes.lote_id', '=', 'entrega_detalle.lote_id')
                        ->where('entregas.receta_id', $recipe->receta_id)
                        ->where('entregas.estado', 'CONFIRMADA')
                        ->select('lotes.producto_id')
                        ->selectRaw('SUM(entrega_detalle.cantidad) as cantidad_dispensada')
                        ->groupBy('lotes.producto_id');
                    $hasUndispensedPrescriptionItems = DB::table('receta_detalle')
                        ->leftJoinSub($dispensedByProduct, 'dispensado', fn ($join) => $join
                            ->on('dispensado.producto_id', '=', 'receta_detalle.producto_id'))
                        ->where('receta_detalle.receta_id', $recipe->receta_id)
                        ->whereRaw('receta_detalle.cantidad_indicada > COALESCE(dispensado.cantidad_dispensada, 0) + 0.00001')
                        ->exists();
                    if (! $hasUndispensedPrescriptionItems) {
                        DB::table('recetas')->where('receta_id', $recipe->receta_id)->update(['estado' => 'UTILIZADA']);
                    }
                }

                return ['delivery_id' => $deliveryId, 'order_id' => $orderId];
            });
        } catch (QueryException $exception) {
            $replay = $this->findExistingDelivery($idempotencyKey, $requestHash);
            if ($replay === null) {
                throw $exception;
            }
            $delivery = $replay;
        }

        return $delivery;
    }

    private function findExistingDelivery(?string $idempotencyKey, ?string $requestHash): ?array
    {
        if ($idempotencyKey === null) {
            return null;
        }

        $existing = DB::table('entregas')
            ->where('usuario_rut', Auth::id())
            ->where('idempotency_key', $idempotencyKey)
            ->first(['entrega_id', 'request_hash']);
        if (! $existing) {
            return null;
        }
        if (! is_string($requestHash)
            || ! is_string($existing->request_hash)
            || ! hash_equals($existing->request_hash, $requestHash)) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'Esta clave ya fue usada para una operación distinta.',
            ]);
        }

        $orderId = DB::table('ordenes_entrega')
            ->where('entrega_id', $existing->entrega_id)
            ->value('orden_entrega_id');
        if ($orderId === null) {
            throw new ModelNotFoundException('No se encontró el comprobante de la dispensación existente.');
        }

        return [
            'delivery_id' => (int) $existing->entrega_id,
            'order_id' => (int) $orderId,
            'idempotent_replay' => true,
        ];
    }

    private function requestHash(array $data, int $sedeId): string
    {
        unset(
            $data['idempotency_key'],
            $data['autorizador_password'],
            $data['confirmacion_receta'],
            $data['transcripcion_manual']
        );
        ksort($data);

        return hash_hmac(
            'sha256',
            json_encode(
                ['sede_id' => $sedeId, 'data' => $data],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            ),
            (string) config('app.key')
        );
    }
}
