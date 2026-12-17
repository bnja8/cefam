<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

namespace App\Http\Controllers\Alerts;

use App\Http\Controllers\Controller;
use App\Rules\FourDigitDate;
use App\Services\Alerts\AlertQueryService;
use App\Services\Audit\AuditLogger;
use App\Services\Notifications\UserNotificationService;
use App\Services\Records\RecordAccessService;
use App\Services\Reports\InstitutionalSpreadsheetExporter;
use App\Services\Sedes\SedeContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AlertController extends Controller
{
    private const REPLENISHMENT_ROLES = ['admin_sede', 'admin_sistema', 'Químico Farmacéutico', 'Técnico Farmacéutico'];

    private const ALERT_MANAGEMENT_ROLES = ['admin_sede', 'admin_sistema', 'Químico Farmacéutico'];

    public function home(): RedirectResponse
    {
        return redirect()->route('alerts.map');
    }

    public function index(Request $request, AlertQueryService $queries, RecordAccessService $recordAccess): View|JsonResponse
    {
        $isTechnician = $this->isTechnician();

        $filters = $request->validate([
            'buscar_alerta' => ['nullable', 'string', 'max:100'],
            'prioridad' => ['nullable', Rule::in(['CRITICA', 'ALTA', 'MEDIA', 'VENCIMIENTO', 'VENCIDO', 'CONCILIACION'])],
            'tipo_alerta' => ['nullable', Rule::in(['SIN_EXISTENCIAS', 'STOCK_CRITICO', 'STOCK_BAJO', 'VENCIMIENTO', 'VENCIDO', 'DESCUADRE_CONTROLADO'])],
            'estado' => ['nullable', Rule::in(['pendientes', 'atendidas'])],
            'ubicacion_id' => ['nullable', 'integer', Rule::exists('ubicaciones', 'ubicacion_id')],
            'fecha_desde' => ['nullable', 'bail', new FourDigitDate],
            'fecha_hasta' => ['nullable', 'bail', new FourDigitDate, 'after_or_equal:fecha_desde'],
            'responsable_rut' => ['nullable', 'string', 'exists:usuarios,rut'],
            'estado_operativo' => ['nullable', Rule::in(['ACTIVA', 'EN_SEGUIMIENTO'])],
        ]);
        $alerts = $queries->alerts($filters, $isTechnician, Auth::id());
        $alerts->getCollection()->each(function (object $alert) use ($recordAccess, $request): void {
            if (! is_string($alert->public_id) || $alert->public_id === '') {
                $alert->show_url = null;

                return;
            }

            $alert->show_url = $recordAccess->signedRoute(
                'alerts.show',
                'alertas',
                (string) $alert->public_id,
                ['alertPublicId' => $alert->public_id],
                $request
            );
        });
        $summary = ['pendientes' => $queries->pendingCount($isTechnician, Auth::id())];

        $data = [
            'section' => 'map',
            'alerts' => $alerts,
            'alertSummary' => $summary,
            'alertFilters' => $filters,
            'isTechnician' => $isTechnician,
            'locations' => app(SedeContext::class)->scope(DB::table('ubicaciones'))->orderBy('nombre')->get(['ubicacion_id', 'nombre']),
            'responsibles' => $isTechnician ? collect() : $queries->responsibles(self::REPLENISHMENT_ROLES),
            'canManageReplenishment' => Auth::user()?->hasPermission('alerts.replenish') ?? false,
        ];

        return $request->expectsJson()
            ? response()->json(['data' => $data])
            : view('alerts.index', $data);
    }

    public function history(Request $request, AlertQueryService $queries, RecordAccessService $recordAccess): View|RedirectResponse|JsonResponse
    {
        if ($this->isTechnician()) {
            abort_if($request->expectsJson(), 403);

            return redirect()->route('alerts.map');
        }
        abort_unless(Auth::user()?->hasPermission('alerts.manage'), 403);

        $alertTypes = [
            'SIN_EXISTENCIAS' => 'Sin existencias',
            'STOCK_CRITICO' => 'Stock crítico',
            'STOCK_BAJO' => 'Stock bajo',
            'VENCIMIENTO' => 'Vencimiento',
            'VENCIDO' => 'Lote vencido',
            'DESCUADRE_CONTROLADO' => 'Descuadre controlado',
        ];
        $historyEventTypes = [
            'ASIGNACION' => 'Asignación / reasignación',
            'RECONOCIMIENTO' => 'Reconocimiento',
            'SEGUIMIENTO' => 'Seguimiento',
            'GENERACION' => 'Alerta generada',
            'RESOLUCION' => 'Alerta resuelta',
        ];
        $filters = $this->validateHistoryFilters($request, $alertTypes, $historyEventTypes);

        $alertHistory = $queries->history($filters);
        $alertHistory->getCollection()->each(function (object $history) use ($recordAccess, $request): void {
            if (! is_string($history->alerta_public_id) || $history->alerta_public_id === '') {
                $history->show_url = null;

                return;
            }

            $history->show_url = $recordAccess->signedRoute(
                'alerts.show',
                'alertas',
                (string) $history->alerta_public_id,
                ['alertPublicId' => $history->alerta_public_id],
                $request
            );
        });

        $data = [
            'section' => 'history',
            'alertHistory' => $alertHistory,
            'historyFilters' => $filters,
            'historyAlertTypes' => $alertTypes,
            'historyEventTypes' => $historyEventTypes,
        ] + $queries->historyFilterOptions();

        return $request->expectsJson()
            ? response()->json(['data' => $data])
            : view('alerts.index', $data);
    }

    public function exportHistory(
        Request $request,
        AlertQueryService $queries,
        AuditLogger $audit,
        InstitutionalSpreadsheetExporter $spreadsheets
    ): StreamedResponse|RedirectResponse {
        if ($this->isTechnician()) {
            return redirect()->route('alerts.map');
        }
        abort_unless(Auth::user()?->hasPermission('alerts.manage'), 403);

        $alertTypes = [
            'SIN_EXISTENCIAS', 'STOCK_CRITICO', 'STOCK_BAJO',
            'VENCIMIENTO', 'VENCIDO', 'DESCUADRE_CONTROLADO',
        ];
        $historyEventTypes = [
            'ASIGNACION', 'RECONOCIMIENTO', 'SEGUIMIENTO', 'GENERACION', 'RESOLUCION',
        ];
        $filters = $this->validateHistoryFilters($request, $alertTypes, $historyEventTypes);
        $eventLabels = [
            'ASIGNACION' => 'Asignación / reasignación',
            'RECONOCIMIENTO' => 'Reconocimiento',
            'SEGUIMIENTO' => 'Seguimiento',
            'GENERACION' => 'Alerta generada',
            'RESOLUCION' => 'Alerta resuelta',
        ];
        $alertLabels = [
            'SIN_EXISTENCIAS' => 'Sin existencias',
            'STOCK_CRITICO' => 'Stock crítico',
            'STOCK_BAJO' => 'Stock bajo',
            'VENCIMIENTO' => 'Vencimiento',
            'VENCIDO' => 'Lote vencido',
            'DESCUADRE_CONTROLADO' => 'Descuadre controlado',
        ];
        $query = $queries->historyQuery($filters);

        $response = $spreadsheets->download(
            'historial-alertas.xlsx',
            'Historial de alertas',
            [
                'Fecha y hora',
                'Tipo de alerta',
                'Producto',
                'Lote',
                'Acción',
                'Realizada por',
                'Responsable anterior',
                'Responsable asignado',
                'Responsable actual',
                'Detalle del evento',
            ],
            function (callable $addRow) use ($query, $eventLabels, $alertLabels): void {
                $query->chunk(500, function ($rows) use ($addRow, $eventLabels, $alertLabels): void {
                    foreach ($rows as $row) {
                        $detail = $row->descripcion ?? 'Sin detalle adicional.';
                        if ($row->estado_anterior || $row->estado_nuevo) {
                            $detail .= ' | Estado: '.($row->estado_anterior ?? 'Sin estado anterior')
                                .' → '.($row->estado_nuevo ?? 'Sin estado actual');
                        }

                        $addRow([
                            Carbon::parse($row->created_at)->format('d/m/Y H:i'),
                            $alertLabels[$row->tipo_alerta] ?? str_replace('_', ' ', $row->tipo_alerta),
                            $row->producto ?? 'Sin producto',
                            $row->numero_lote ?? '',
                            $eventLabels[$row->tipo_evento] ?? str_replace('_', ' ', $row->tipo_evento),
                            $row->usuario ?: 'No registrado',
                            $row->responsable_anterior ?: 'Sin asignar',
                            $row->responsable_nuevo ?: 'Sin asignar',
                            $row->responsable_actual ?: 'Sin asignar',
                            $detail,
                        ]);
                    }
                });
            }
        );
        $audit->record('EXPORTACION', 'historial_alertas', null, 'EXITOSO', $filters + ['formato' => 'XLSX']);

        return $response;
    }

    private function validateHistoryFilters(Request $request, array $alertTypes, array $historyEventTypes): array
    {
        return $request->validate([
            'buscar_historial' => ['nullable', 'string', 'max:100'],
            'tipo_alerta' => ['nullable', Rule::in($alertTypes)],
            'tipo_evento' => ['nullable', Rule::in($historyEventTypes)],
            'fecha' => ['nullable', 'bail', new FourDigitDate],
            'producto_id' => ['nullable', 'integer', Rule::exists('productos', 'producto_id')],
            'lote_id' => ['nullable', 'integer', Rule::exists('lotes', 'lote_id')],
            'realizada_por' => ['nullable', 'string', Rule::exists('usuarios', 'rut')],
        ]);
    }

    public function show(string $alertPublicId, Request $request, AlertQueryService $queries, RecordAccessService $recordAccess): View|JsonResponse
    {
        $alertId = $this->alertId($alertPublicId);
        $alert = $queries->alert($alertId);
        abort_unless($alert, 404);
        if ($this->isTechnician()) {
            abort_unless((string) $alert->responsable_rut === (string) Auth::id(), 404);
        }

        $data = [
            'alert' => $alert,
            'responsibles' => $queries->responsibles(self::REPLENISHMENT_ROLES),
            'isTechnician' => $this->isTechnician(),
            'canManageAlertActions' => Auth::user()?->hasPermission('alerts.manage') ?? false,
            'canManageReplenishment' => Auth::user()?->hasPermission('alerts.replenish') ?? false,
            'canRequestExpiryWithdrawal' => $alert->tipo_alerta === 'VENCIDO'
                && is_null($alert->resuelta_at)
                && (string) $alert->responsable_rut === (string) Auth::id()
                && (Auth::user()?->hasPermission('alerts.replenish') ?? false),
            'assignUrl' => $recordAccess->signedRoute('alerts.assign', 'alertas', $alertPublicId, ['alertPublicId' => $alertPublicId], $request),
            'acknowledgeUrl' => $recordAccess->signedRoute('alerts.acknowledge', 'alertas', $alertPublicId, ['alertPublicId' => $alertPublicId], $request),
            'followUrl' => $recordAccess->signedRoute('alerts.follow', 'alertas', $alertPublicId, ['alertPublicId' => $alertPublicId], $request),
            'replenishUrl' => $recordAccess->signedRoute('alerts.replenish', 'alertas', $alertPublicId, ['alertPublicId' => $alertPublicId], $request),
            'expiryWithdrawalUrl' => $recordAccess->signedRoute('alerts.expiry-withdrawal', 'alertas', $alertPublicId, ['alertPublicId' => $alertPublicId], $request),
            'productStockUrl' => $alert->producto_public_id
                ? $recordAccess->signedRoute('products.stock', 'productos', (string) $alert->producto_public_id, ['productPublicId' => $alert->producto_public_id], $request)
                : null,
        ];

        return $request->expectsJson()
            ? response()->json(['data' => $data])
            : view('alerts.show', $data);
    }

    public function replenish(string $alertPublicId, AuditLogger $audit, Request $request): RedirectResponse|JsonResponse
    {
        $alertId = $this->alertId($alertPublicId);
        if (! (Auth::user()?->hasPermission('alerts.replenish') ?? false)) {
            $audit->record('ACCESO_DENEGADO', 'solicitudes_reposicion', $alertId, 'RECHAZADO');
            abort(403);
        }

        $alert = app(SedeContext::class)->scope(DB::table('alertas'))->where('alerta_id', $alertId)->first();
        abort_unless($alert, 404);
        abort_unless(in_array($alert->tipo_alerta, ['SIN_EXISTENCIAS', 'STOCK_CRITICO', 'STOCK_BAJO'], true), 422, 'La reposición solo aplica a alertas de stock.');
        abort_unless($alert->producto_id, 404, 'La alerta no tiene un producto asociado para gestionar la reposición.');

        $product = DB::table('productos')
            ->where('producto_id', $alert->producto_id)
            ->where('activo', true)
            ->first(['producto_id', 'nombre']);
        abort_unless($product, 404, 'No se puede gestionar reposición para un producto inactivo.');

        $openRequest = app(SedeContext::class)->scope(DB::table('solicitudes_reposicion'), 'solicitudes_reposicion.sede_id')
            ->join('solicitud_reposicion_detalle', 'solicitud_reposicion_detalle.solicitud_id', '=', 'solicitudes_reposicion.solicitud_id')
            ->where('solicitud_reposicion_detalle.producto_id', $product->producto_id)
            ->whereIn('solicitudes_reposicion.estado', ['SOLICITADA', 'AUTORIZADA', 'PARCIALMENTE_ATENDIDA'])
            ->where(function ($query) use ($alert): void {
                $query->whereNull('solicitud_reposicion_detalle.ubicacion_destino_id')
                    ->orWhere('solicitud_reposicion_detalle.ubicacion_destino_id', $alert->ubicacion_id);
            })
            ->first(['solicitudes_reposicion.solicitud_id', 'solicitudes_reposicion.estado']);

        $audit->record('ALERTA_REPOSICION_NOTIFICADA', 'alertas', $alertId, 'EXITOSO', [
            'producto_id' => $product->producto_id,
            'producto' => $product->nombre,
            'ubicacion_id' => $alert->ubicacion_id,
            'solicitud_abierta' => $openRequest ? true : false,
        ]);

        $params = ['buscar_solicitud' => $product->nombre];
        if ($openRequest) {
            $params['estado_solicitud_lista'] = $openRequest->estado;
        }
        $message = $openRequest
            ? 'Ya existe una solicitud interna pendiente para '.e($product->nombre).'. Puedes revisarla y gestionarla desde Abastecimiento.'
            : 'Se notificó la necesidad de reposición de '.e($product->nombre).'. Debe gestionarla desde Abastecimiento para crear la solicitud correspondiente.';

        return $request->expectsJson()
            ? response()->json(['data' => ['message' => $message, 'action_url' => route('supplies.requests.index', $params)]])
            : redirect()->route('supplies.requests.index', $params)->with('status', $message);
    }

    public function requestExpiryWithdrawal(string $alertPublicId, Request $request): RedirectResponse|JsonResponse
    {
        $alertId = $this->alertId($alertPublicId);
        $alert = app(SedeContext::class)->scope(DB::table('alertas'))
            ->where('alerta_id', $alertId)
            ->first([
                'alerta_id',
                'tipo_alerta',
                'resuelta_at',
                'responsable_rut',
                'lote_id',
                'ubicacion_id',
            ]);

        abort_unless($alert, 404);
        abort_unless($alert->tipo_alerta === 'VENCIDO', 422, 'Solo se puede solicitar el retiro de un lote vencido.');
        abort_unless($alert->resuelta_at === null, 422, 'La alerta ya fue resuelta.');
        abort_unless((string) $alert->responsable_rut === (string) Auth::id(), 403, 'Solo el responsable asignado puede solicitar este retiro.');
        abort_unless(
            Auth::user()?->hasPermission('alerts.replenish'),
            403
        );
        abort_unless($alert->lote_id && $alert->ubicacion_id, 422, 'La alerta no tiene un lote y ubicación para gestionar.');

        $inventory = app(SedeContext::class)->scope(DB::table('ubicaciones'), 'ubicaciones.sede_id')
            ->join('inventario', 'inventario.ubicacion_id', '=', 'ubicaciones.ubicacion_id')
            ->where('inventario.lote_id', $alert->lote_id)
            ->where('inventario.ubicacion_id', $alert->ubicacion_id)
            ->first(['inventario.cantidad']);
        abort_unless($inventory && (float) $inventory->cantidad > 0, 422, 'No hay existencias físicas en esa ubicación para solicitar su retiro.');

        $lot = DB::table('lotes')->where('lote_id', $alert->lote_id)->first(['numero_lote']);
        abort_unless($lot, 404);

        $params = [
            'lote_public_id' => DB::table('lotes')->where('lote_id', $alert->lote_id)->value('public_id'),
            'ubicacion_public_id' => app(SedeContext::class)->scope(DB::table('ubicaciones'))->where('ubicacion_id', $alert->ubicacion_id)->value('public_id'),
            'tipo_ajuste' => 'SALIDA',
            'cantidad' => $inventory->cantidad,
            'motivo' => "Retiro de medicamento vencido: lote {$lot->numero_lote} (alerta #{$alertId}).",
        ];

        return $request->expectsJson()
            ? response()->json(['data' => ['action_url' => route('inventory.adjust.form', $params)]])
            : redirect()->route('inventory.adjust.form', $params);
    }

    // Asigna o reasigna una alerta conservando el historial.
    public function assign(string $alertPublicId, Request $request, AuditLogger $audit, UserNotificationService $notifications, RecordAccessService $recordAccess): RedirectResponse|JsonResponse
    {
        $alertId = $this->alertId($alertPublicId);
        abort_unless(Auth::user()?->hasPermission('alerts.manage'), 403);
        $data = $request->validate(['responsable_rut' => ['required', 'string', 'exists:usuarios,rut']]);
        $alertSiteId = DB::table('alertas')->where('alerta_id', $alertId)->value('sede_id');
        $authorized = app(SedeContext::class)->scope(DB::table('usuarios'), 'usuarios.sede_id')
            ->join('usuario_rol', 'usuario_rol.usuario_rut', '=', 'usuarios.rut')
            ->join('roles', 'roles.rol_id', '=', 'usuario_rol.rol_id')
            ->where('usuarios.rut', $data['responsable_rut'])
            ->where('roles.activo', true)
            ->where(function ($query) use ($alertSiteId): void {
                $query->whereNull('roles.sede_id');
                if ($alertSiteId !== null) {
                    $query->orWhere('roles.sede_id', $alertSiteId);
                }
            })
            ->where(function ($query): void {
                $query->whereIn('roles.nombre', ['Administrador', 'Administrador de sede', 'admin_sede', 'admin_sistema', 'Gerencia', 'Químico Farmacéutico', 'Técnico Farmacéutico'])
                    ->orWhereIn('roles.slug', ['admin_sede', 'admin_sistema']);
            })
            ->exists();
        abort_unless($authorized, 422, 'El responsable debe ser Administrador, Químico Farmacéutico o Técnico Farmacéutico.');

        DB::transaction(function () use ($alertId, $data, $audit, $notifications) {
            $alert = DB::table('alertas')->where('alerta_id', $alertId)->lockForUpdate()->first();
            abort_unless($alert, 404);
            abort_unless(is_null($alert->resuelta_at), 422, 'Una alerta resuelta no puede reasignarse.');
            $previous = $alert->responsable_rut;
            DB::table('alertas')->where('alerta_id', $alertId)->update([
                'responsable_rut' => $data['responsable_rut'],
                'ultima_evaluacion_en' => now(),
            ]);
            $this->recordAlertHistory($alertId, 'ASIGNACION', $alert->estado ?? 'ACTIVA', $alert->estado ?? 'ACTIVA', $previous, $data['responsable_rut'], 'Asignación o reasignación de responsable.');
            $audit->record('ASIGNACION_ALERTA', 'alertas', $alertId, 'EXITOSO', ['responsable_anterior' => $previous, 'responsable_nuevo' => $data['responsable_rut']]);
            $notifications->alertAssigned($alertId, $data['responsable_rut'], $previous);
        });

        return $request->expectsJson()
            ? response()->json(['data' => ['message' => 'Responsable de la alerta actualizado.']])
            : redirect($recordAccess->signedRoute('alerts.show', 'alertas', $alertPublicId, ['alertPublicId' => $alertPublicId], $request))->with('status', 'Responsable de la alerta actualizado.');
    }

    // Reconoce una alerta sin resolverla ni modificar el inventario.
    public function acknowledge(string $alertPublicId, AuditLogger $audit, Request $request, RecordAccessService $recordAccess): RedirectResponse|JsonResponse
    {
        $alertId = $this->alertId($alertPublicId);
        abort_unless(Auth::user()?->hasPermission('alerts.manage'), 403);
        DB::transaction(function () use ($alertId, $audit) {
            $alert = DB::table('alertas')->where('alerta_id', $alertId)->lockForUpdate()->first();
            abort_unless($alert, 404);
            abort_unless(is_null($alert->resuelta_at), 422, 'Una alerta resuelta no puede reconocerse.');
            if (! is_null($alert->reconocida_en)) {
                return;
            }
            DB::table('alertas')->where('alerta_id', $alertId)->update([
                'reconocida_por_rut' => Auth::id(),
                'reconocida_en' => now(),
                'ultima_evaluacion_en' => now(),
            ]);
            $this->recordAlertHistory($alertId, 'RECONOCIMIENTO', $alert->estado ?? 'ACTIVA', $alert->estado ?? 'ACTIVA', $alert->responsable_rut, $alert->responsable_rut, 'El usuario tomó conocimiento de la alerta.');
            $audit->record('RECONOCIMIENTO_ALERTA', 'alertas', $alertId, 'EXITOSO');
        });

        return $request->expectsJson()
            ? response()->json(['data' => ['message' => 'Alerta reconocida.']])
            : redirect($recordAccess->signedRoute('alerts.show', 'alertas', $alertPublicId, ['alertPublicId' => $alertPublicId], $request))->with('status', 'Alerta reconocida.');
    }

    // Registra seguimiento operativo sin dar por resuelta la condición.
    public function follow(string $alertPublicId, Request $request, AuditLogger $audit, RecordAccessService $recordAccess): RedirectResponse|JsonResponse
    {
        $alertId = $this->alertId($alertPublicId);
        abort_unless(Auth::user()?->hasPermission('alerts.manage'), 403);
        $data = $request->validate(['observacion' => ['required', 'string', 'max:1000']]);
        DB::transaction(function () use ($alertId, $data, $audit) {
            $alert = DB::table('alertas')->where('alerta_id', $alertId)->lockForUpdate()->first();
            abort_unless($alert, 404);
            abort_unless(is_null($alert->resuelta_at), 422, 'Una alerta resuelta no admite seguimiento operativo.');
            $previous = $alert->estado ?: 'ACTIVA';
            DB::table('alertas')->where('alerta_id', $alertId)->update(['estado' => 'EN_SEGUIMIENTO', 'ultima_evaluacion_en' => now()]);
            $this->recordAlertHistory($alertId, 'SEGUIMIENTO', $previous, 'EN_SEGUIMIENTO', $alert->responsable_rut, $alert->responsable_rut, $data['observacion']);
            $audit->record('SEGUIMIENTO_ALERTA', 'alertas', $alertId, 'EXITOSO', ['observacion' => $data['observacion']]);
        });

        return $request->expectsJson()
            ? response()->json(['data' => ['message' => 'Seguimiento registrado.']])
            : redirect($recordAccess->signedRoute('alerts.show', 'alertas', $alertPublicId, ['alertPublicId' => $alertPublicId], $request))->with('status', 'Seguimiento registrado.');
    }

    private function recordAlertHistory(int $alertId, string $event, ?string $previousState, ?string $newState, ?string $previousResponsible, ?string $newResponsible, string $description): void
    {
        DB::table('historial_alertas')->insert([
            'alerta_id' => $alertId,
            'usuario_rut' => Auth::id(),
            'tipo_evento' => $event,
            'estado_anterior' => $previousState,
            'estado_nuevo' => $newState,
            'responsable_anterior_rut' => $previousResponsible,
            'responsable_nuevo_rut' => $newResponsible,
            'descripcion' => $description,
            'created_at' => now(),
        ]);
    }

    private function isTechnician(): bool
    {
        return Auth::user()?->hasAnyRole(['Técnico Farmacéutico']) ?? false;
    }

    private function alertId(string $publicId): int
    {
        $id = app(SedeContext::class)->scope(DB::table('alertas'))->where('public_id', $publicId)->value('alerta_id');
        abort_unless($id, 404);

        return (int) $id;
    }
}
