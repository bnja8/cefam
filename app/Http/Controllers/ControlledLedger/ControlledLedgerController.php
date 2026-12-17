<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.


namespace App\Http\Controllers\ControlledLedger;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreControlledCountRequest;
use App\Models\Usuario;
use App\Services\Audit\AuditLogger;
use App\Services\ControlledLedger\ControlledInventoryReconciliationService;
use App\Services\ControlledLedger\ControlledLedgerMovementService;
use App\Services\Sedes\SedeContext;
use App\Support\People\PersonName;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ControlledLedgerController extends Controller
{
    public function index(AuditLogger $audit, Request $request): View|JsonResponse
    {
        $this->authorizeControlledLedgerRole($audit);
        $sedeContext = app(SedeContext::class);
        $screen = $request->route('screen', 'movements');
        if (in_array($screen, ['create', 'reconcile'], true)) {
            $products = DB::table('productos')
                ->where('activo', true)
                ->where('es_controlado', true)
                ->orderBy('nombre')
                ->get(['producto_id', 'nombre']);
            $activeSedeId = $sedeContext->currentSedeId();
            $lotsQuery = DB::table('lotes')
                ->join('productos', 'productos.producto_id', '=', 'lotes.producto_id')
                ->where('productos.es_controlado', true)
                ->where('productos.activo', true)
                ->whereExists(fn ($query) => $query->selectRaw('1')
                    ->from('inventario')
                    ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'inventario.ubicacion_id')
                    ->whereColumn('inventario.lote_id', 'lotes.lote_id')
                    ->where('ubicaciones.sede_id', $activeSedeId))
                ->where('lotes.estado', 'ACTIVO')
                ->orderBy('lotes.fecha_vencimiento')
                ->select(['lotes.lote_id', 'lotes.producto_id', 'lotes.numero_lote', 'lotes.fecha_vencimiento']);

            $data = [
                'screen' => $screen,
                'products' => $products,
                'lots' => $screen === 'create'
                    ? (clone $lotsQuery)->whereDate('lotes.fecha_vencimiento', '>=', now()->toDateString())->get()
                    : collect(),
                'countLots' => $screen === 'reconcile' ? $lotsQuery->get() : collect(),
                'locations' => $sedeContext->scope(DB::table('ubicaciones'))->orderBy('nombre')->get(['ubicacion_id', 'nombre']),
            ];

            return ($request->routeIs('api.v1.*') || $request->expectsJson())
                ? response()->json(['data' => $data])
                : view('controlled-ledger.index', $data);
        }

        $movements = $sedeContext->scope(DB::table('movimientos_controlados'), 'movimientos_controlados.sede_id')
            ->join('lotes', 'lotes.lote_id', '=', 'movimientos_controlados.lote_id')
            ->join('productos', 'productos.producto_id', '=', 'lotes.producto_id')
            ->join('usuarios as responsable', 'responsable.rut', '=', 'movimientos_controlados.usuario_responsable_rut')
            ->leftJoin('usuarios as autorizador', 'autorizador.rut', '=', 'movimientos_controlados.usuario_autoriza_rut')
            ->orderByDesc('movimientos_controlados.fecha_hora')
            ->orderByDesc('movimientos_controlados.movimiento_controlado_id')
            ->paginate(app(\App\Support\Pagination\PaginationPageSize::class)->resolve('page'), [
                'movimientos_controlados.fecha_hora',
                'productos.nombre as producto',
                'lotes.numero_lote',
                'lotes.fecha_vencimiento',
                'movimientos_controlados.tipo_movimiento',
                'movimientos_controlados.cantidad',
                'movimientos_controlados.observacion',
                'movimientos_controlados.firmado',
                PersonName::expression('responsable', 'responsable'),
                PersonName::expression('autorizador', 'autorizador'),
            ])
            ->withQueryString();

        $data = [
            'screen' => 'movements',
            'movements' => $movements,
        ];

        return ($request->routeIs('api.v1.*') || $request->expectsJson())
            ? response()->json(['data' => $data])
            : view('controlled-ledger.index', $data);
    }

    public function reconcile(
        StoreControlledCountRequest $request,
        AuditLogger $audit,
        ControlledInventoryReconciliationService $reconciliation
    ): RedirectResponse|JsonResponse {
        $this->authorizeControlledLedgerRole($audit);
        $sedeId = app(SedeContext::class)->writeSedeId();
        $user = $request->user();
        abort_unless($user instanceof Usuario, 401);
        $mismatch = $reconciliation->reconcile($request->validated(), $user);

        $message = $mismatch
            ? 'Se detectó una diferencia. La alerta quedó registrada; el stock no fue modificado automáticamente.'
            : 'El conteo físico coincide con el inventario del sistema.';

        return ($request->routeIs('api.v1.*') || $request->expectsJson())
            ? response()->json(['data' => ['diferencia' => $mismatch, 'message' => $message]])
            : redirect()->route('controlled-ledger.reconcile.form')->with($mismatch ? 'error' : 'status', $message);
    }

    // Valida y guarda un nuevo registro.
    public function store(
        Request $request,
        AuditLogger $audit,
        ControlledLedgerMovementService $movements
    ): RedirectResponse|JsonResponse
    {
        $this->authorizeControlledLedgerRole($audit);

        $data = $request->validate([
            'producto_id' => ['required', 'integer', 'exists:productos,producto_id,activo,1'],
            'lote_id' => ['required', 'integer', 'exists:lotes,lote_id'],
            'ubicacion_id' => ['required', 'integer', 'exists:ubicaciones,ubicacion_id'],
            'tipo_movimiento' => ['required', 'in:INGRESO,SALIDA'],
            'cantidad' => ['required', 'numeric', 'decimal:0,2', 'gt:0'],
            'observacion' => ['required', 'string', 'max:1000'],
            'password' => ['required', 'string'],
        ]);

        $user = $request->user();
        abort_unless($user instanceof Usuario, 401);
        if (! Hash::check($data['password'], $user->getAuthPassword())) {
            $audit->record('FIRMA_CONTROLADO_RECHAZADA', 'movimientos_controlados', null, 'RECHAZADO');
            throw ValidationException::withMessages(['password' => 'La clave de firma no es correcta.']);
        }

        $movements->store($data, $user);

        return ($request->routeIs('api.v1.*') || $request->expectsJson())
            ? response()->json(['data' => ['message' => 'Movimiento controlado registrado con confirmación de identidad del usuario autorizado.']], 201)
            : redirect()->route('controlled-ledger.index')->with('status', 'Movimiento controlado registrado con confirmación de identidad del usuario autorizado.');
    }

    private function authorizeControlledLedgerRole(AuditLogger $audit): void
    {
        $user = Auth::user();
        $siteId = $user instanceof Usuario ? app(SedeContext::class)->currentSedeId($user) : null;
        if (! $user instanceof Usuario
            || $siteId === null
            || (! $user->isSiteAdmin()
                && ! $user->hasAnyRoleInSite(['Químico Farmacéutico'], $siteId))) {
            $audit->record('ACCESO_DENEGADO', 'libro_digital', null, 'RECHAZADO');
            abort(403);
        }
    }
}
