<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Rules\FourDigitDate;
use App\Services\Audit\AuditLogger;
use App\Services\Records\RecordAccessService;
use App\Services\Reports\InstitutionalSpreadsheetExporter;
use App\Services\Reports\ReportQueryService;
use App\Services\Sedes\SedeContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    public function index(
        Request $request,
        AuditLogger $audit,
        ReportQueryService $queries,
        RecordAccessService $recordAccess
    ): View|JsonResponse
    {
        $this->authorizeReportAccess($audit, 'reports.view');
        $screen = $request->route('screen', 'deliveries');
        $requestedListing = $request->header('X-Pagination-Listing');
        $isFullPage = ! is_string($requestedListing) || $requestedListing === '';
        if ($screen === 'deliveries' && ! (Auth::user() instanceof Usuario && Auth::user()->isGerencia())) {
            $this->authorizeReportAccess($audit, 'dispensations.view');
        }
        if ($screen === 'controlled') {
            $this->authorizeReportAccess($audit, 'controlled-ledger.view');
        }

        $filters = in_array($screen, ['deliveries', 'movements', 'controlled', 'kardex'], true) ? $request->validate([
            'desde' => ['nullable', 'bail', new FourDigitDate],
            'hasta' => ['nullable', 'bail', new FourDigitDate, 'after_or_equal:desde'],
        ]) : [];
        $deliverySites = $screen === 'deliveries'
            ? app(SedeContext::class)->scope(DB::table('sedes'), 'sedes.sede_id')
                ->where('sedes.activa', true)
                ->orderBy('sedes.nombre')
                ->get(['sedes.sede_id', 'sedes.nombre'])
            : collect();
        $sedeContext = app(SedeContext::class);
        $kardexSites = $screen === 'kardex'
            ? $sedeContext->scope(DB::table('sedes'), 'sedes.sede_id')
                ->where('sedes.activa', true)
                ->orderBy('sedes.nombre')
                ->get(['sedes.sede_id', 'sedes.nombre'])
            : collect();
        $requestedKardexSiteId = $request->input('sede_id');
        $kardexLocationsQuery = $sedeContext->scope(DB::table('ubicaciones'), 'ubicaciones.sede_id');
        if ($screen === 'kardex' && is_numeric($requestedKardexSiteId)
            && $kardexSites->contains('sede_id', (int) $requestedKardexSiteId)) {
            $kardexLocationsQuery->where('ubicaciones.sede_id', (int) $requestedKardexSiteId);
        }
        $kardexLocations = $screen === 'kardex'
            ? $kardexLocationsQuery->orderBy('ubicaciones.nombre')
                ->get(['ubicaciones.ubicacion_id', 'ubicaciones.sede_id', 'ubicaciones.nombre'])
            : collect();
        $stockFilters = $screen === 'stock' ? $request->validate([
            'buscar_categoria' => ['nullable', 'string', 'max:100'],
            'estado_producto' => ['nullable', Rule::in(['activo', 'inactivo', 'todos'])],
            'disponibilidad' => ['nullable', Rule::in(['con_existencias', 'sin_existencias'])],
        ]) : [];
        $movementFilters = $screen === 'movements' ? $request->validate([
            'buscar_movimiento' => ['nullable', 'string', 'max:100'],
            'tipo_movimiento' => ['nullable', Rule::in([
                'RECEPCION',
                'SALIDA',
                'TRASPASO_ENTRADA',
                'TRASPASO_SALIDA',
                'AJUSTE_ENTRADA',
                'AJUSTE_SALIDA',
            ])],
        ]) : [];
        $deliveryFilters = $screen === 'deliveries' ? $request->validate([
            'buscar_entrega' => ['nullable', 'string', 'max:100'],
            'sede_id' => ['nullable', 'integer', Rule::in($deliverySites->pluck('sede_id')->all())],
        ]) : [];
        $controlledFilters = $screen === 'controlled' ? $request->validate([
            'buscar_producto' => ['nullable', 'string', 'max:100'],
            'buscar_lote' => ['nullable', 'string', 'max:100'],
        ]) : [];
        $kardexFilters = $screen === 'kardex' ? $request->validate([
            'buscar_kardex' => ['nullable', 'string', 'max:100'],
            'buscar_producto' => ['nullable', 'string', 'max:100'],
            'buscar_lote' => ['nullable', 'string', 'max:100'],
            'tipo_movimiento' => ['nullable', Rule::in([
                'RECEPCION',
                'SALIDA',
                'TRASPASO_ENTRADA',
                'TRASPASO_SALIDA',
                'AJUSTE_ENTRADA',
                'AJUSTE_SALIDA',
            ])],
            'sede_id' => ['nullable', 'integer', Rule::in($kardexSites->pluck('sede_id')->all())],
            'ubicacion_id' => ['nullable', 'integer', Rule::in($kardexLocations->pluck('ubicacion_id')->all())],
        ]) : [];
        $movements = $screen === 'movements'
            ? $queries->movements($filters + $movementFilters)
                ->paginate(app(\App\Support\Pagination\PaginationPageSize::class)->resolve('page'))
                ->withQueryString()
            : null;
        $deliveries = $screen === 'deliveries'
            ? $queries->deliveries($filters + $deliveryFilters)
                ->paginate(app(\App\Support\Pagination\PaginationPageSize::class)->resolve('page'))
                ->withQueryString()
            : null;
        $controlledMovements = $screen === 'controlled'
            ? $queries->controlledMovements($filters + $controlledFilters)
                ->paginate(app(\App\Support\Pagination\PaginationPageSize::class)->resolve('page'))
                ->withQueryString()
            : null;
        $kardexEntries = $screen === 'kardex'
            && ($isFullPage || $requestedListing === 'reports.kardex.page')
            ? $queries->kardex($filters + $kardexFilters)
                ->paginate(app(\App\Support\Pagination\PaginationPageSize::class)->resolve('page'))
                ->withQueryString()
            : null;
        if ($kardexEntries) {
            $canViewInventoryContext = Auth::user()?->hasPermission('inventory.view') ?? false;
            $kardexEntries->getCollection()->each(function (object $entry) use (
                $canViewInventoryContext,
                $recordAccess,
                $request
            ): void {
                $entry->producto_stock_url = null;
                if (! $canViewInventoryContext || ! is_string($entry->producto_public_id) || $entry->producto_public_id === '') {
                    return;
                }

                $entry->producto_stock_url = $recordAccess->signedRoute('products.stock', 'productos', $entry->producto_public_id, [
                    'productPublicId' => $entry->producto_public_id,
                ], $request);
            });
        }
        $archivedInventory = $screen === 'kardex'
            && ($isFullPage || $requestedListing === 'reports.kardex.archived_page')
            ? $queries->archivedInventory($filters + $kardexFilters)
                ->paginate(app(\App\Support\Pagination\PaginationPageSize::class)->resolve('archived_page'), ['*'], 'archived_page')
                ->withQueryString()
            : null;
        $reconciliationRows = $screen === 'kardex'
            && ($isFullPage || $requestedListing === 'reports.kardex.reconciliation_page')
            ? $queries->inventoryReconciliation($kardexFilters)
                ->paginate(app(\App\Support\Pagination\PaginationPageSize::class)->resolve('reconciliation_page'), ['*'], 'reconciliation_page')
                ->withQueryString()
            : null;
        $stockByCategory = $screen === 'stock' ? DB::table('categorias_producto')
            ->leftJoin('productos', function ($join) use ($stockFilters) {
                $join->on('productos.categoria_id', '=', 'categorias_producto.categoria_id')
                    ->when(($stockFilters['estado_producto'] ?? 'activo') !== 'todos', fn ($query) => $query
                        ->where('productos.activo', ($stockFilters['estado_producto'] ?? 'activo') === 'activo'));
            })
            ->leftJoin('lotes', function ($join) {
                $join->on('lotes.producto_id', '=', 'productos.producto_id')
                    ->where('lotes.estado', 'ACTIVO')
                    ->whereDate('lotes.fecha_vencimiento', '>=', now()->toDateString());
            })
            ->leftJoin('inventario', function ($join) use ($sedeContext) {
                $join->on('inventario.lote_id', '=', 'lotes.lote_id')
                    ->where('inventario.cantidad', '>', 0)
                    ->whereExists(function ($query) use ($sedeContext): void {
                        $query->selectRaw('1')
                            ->from('ubicaciones as report_locations')
                            ->whereColumn('report_locations.ubicacion_id', 'inventario.ubicacion_id');
                        $sedeContext->scope($query, 'report_locations.sede_id');
                    });
            })
            ->when($stockFilters['buscar_categoria'] ?? null, fn ($query, string $search) => $query->where('categorias_producto.nombre', 'like', '%'.$search.'%'))
            ->select([
                'categorias_producto.categoria_id',
                'categorias_producto.nombre',
                DB::raw('COUNT(DISTINCT CASE WHEN inventario.inventario_id IS NOT NULL THEN productos.producto_id END) as total'),
            ])
            ->groupBy('categorias_producto.categoria_id', 'categorias_producto.nombre')
            ->when(($stockFilters['disponibilidad'] ?? null) === 'con_existencias', fn ($query) => $query->havingRaw('COUNT(DISTINCT CASE WHEN inventario.inventario_id IS NOT NULL THEN productos.producto_id END) > 0'))
            ->when(($stockFilters['disponibilidad'] ?? null) === 'sin_existencias', fn ($query) => $query->havingRaw('COUNT(DISTINCT CASE WHEN inventario.inventario_id IS NOT NULL THEN productos.producto_id END) = 0'))
            ->orderBy('categorias_producto.nombre')
            ->paginate(app(\App\Support\Pagination\PaginationPageSize::class)->resolve('page'))
            ->withQueryString() : null;
        $titles = [
            'deliveries' => 'Entregas y dispensaciones confirmadas',
            'stock' => 'Resumen de existencias por categoría',
            'movements' => 'Historial de movimientos de inventario',
            'controlled' => 'Libro de movimientos de medicamentos controlados',
            'kardex' => 'Kardex de movimientos de inventario',
        ];
        $descriptions = [
            'deliveries' => 'Detalle de entregas confirmadas con paciente, producto, lote, cantidad, fecha y responsable.',
            'stock' => 'Cantidad de productos con y sin existencias agrupados por categoría, con filtros por estado y disponibilidad.',
            'movements' => 'Recepciones, salidas, traspasos y ajustes registrados por producto, lote, ubicación y responsable.',
            'controlled' => 'Registro cronológico de medicamentos controlados con cantidades, responsables, autorizaciones y firmas.',
            'kardex' => 'Diario cronológico de movimientos con referencias de operación; el saldo esperado requiere un saldo inicial verificable.',
        ];

        $data = [
            'screen' => $screen,
            'title' => $titles[$screen] ?? 'Reportes',
            'description' => $descriptions[$screen] ?? 'Consulta reportes de farmacia e inventario.',
            'canExport' => Auth::user()?->hasPermission('reports.export') ?? false,
            'partialListingId' => $isFullPage ? null : $requestedListing,
            'movements' => $movements,
            'filters' => $filters,
            'stockByCategory' => $stockByCategory,
            'stockFilters' => $stockFilters,
            'movementFilters' => $movementFilters,
            'deliveries' => $deliveries,
            'controlledMovements' => $controlledMovements,
            'kardexEntries' => $kardexEntries,
            'archivedInventory' => $archivedInventory,
            'reconciliationRows' => $reconciliationRows,
            'kardexSites' => $kardexSites,
            'kardexLocations' => $kardexLocations,
            'deliveryFilters' => $deliveryFilters,
            'deliverySites' => $deliverySites,
            'controlledFilters' => $controlledFilters,
        ];

        return $request->expectsJson()
            ? response()->json(['data' => $data])
            : view('reports.index', $data);
    }

    public function export(
        Request $request,
        AuditLogger $audit,
        ReportQueryService $queries,
        InstitutionalSpreadsheetExporter $spreadsheets
    ): StreamedResponse {
        $this->authorizeReportAccess($audit, 'reports.export');
        $availableSiteIds = app(SedeContext::class)->scope(DB::table('sedes'), 'sedes.sede_id')
            ->where('sedes.activa', true)
            ->pluck('sedes.sede_id')
            ->all();
        $availableLocationIds = app(SedeContext::class)->scope(DB::table('ubicaciones'), 'ubicaciones.sede_id')
            ->pluck('ubicaciones.ubicacion_id')
            ->all();
        $data = $request->validate([
            'tipo' => ['nullable', 'in:movimientos,entregas,existencias,vencimientos,controlados,kardex'],
            'desde' => ['nullable', 'bail', new FourDigitDate],
            'hasta' => ['nullable', 'bail', new FourDigitDate, 'after_or_equal:desde'],
            'buscar_entrega' => ['nullable', 'string', 'max:100'],
            'buscar_kardex' => ['nullable', 'string', 'max:100'],
            'buscar_movimiento' => ['nullable', 'string', 'max:100'],
            'buscar_producto' => ['nullable', 'string', 'max:100'],
            'buscar_lote' => ['nullable', 'string', 'max:100'],
            'ubicacion_id' => ['nullable', 'integer', Rule::in($availableLocationIds)],
            'tipo_movimiento' => ['nullable', Rule::in([
                'RECEPCION',
                'SALIDA',
                'TRASPASO_ENTRADA',
                'TRASPASO_SALIDA',
                'AJUSTE_ENTRADA',
                'AJUSTE_SALIDA',
            ])],
            'sede_id' => ['nullable', 'integer', Rule::in($availableSiteIds)],
        ]);
        $type = $data['tipo'] ?? 'movimientos';
        if ($type === 'entregas' && ! (Auth::user() instanceof Usuario && Auth::user()->isGerencia())) {
            $this->authorizeReportAccess($audit, 'dispensations.view');
        }
        if ($type === 'controlados') {
            $this->authorizeReportAccess($audit, 'controlled-ledger.view');
        }
        unset($data['tipo']);
        $filters = $data;

        $movementLabels = [
            'RECEPCION' => 'Recepción',
            'SALIDA' => 'Salida',
            'TRASPASO_ENTRADA' => 'Traspaso de entrada',
            'TRASPASO_SALIDA' => 'Traspaso de salida',
            'AJUSTE_ENTRADA' => 'Ajuste de entrada',
            'AJUSTE_SALIDA' => 'Ajuste de salida',
        ];
        $specifications = [
            'movimientos' => [
                'filename' => 'reporte-movimientos-inventario.xlsx',
                'sheet' => 'Movimientos',
                'entity' => 'movimientos_inventario',
                'headers' => ['Fecha y hora', 'Tipo de movimiento', 'Producto', 'Código de producto', 'Lote', 'Cantidad', 'Unidad', 'Ubicación', 'Responsable', 'Observación'],
                'query' => fn () => $queries->movements($filters),
                'row' => fn ($row) => [
                    $this->formatDateTime($row->fecha_hora),
                    $movementLabels[$row->tipo_movimiento] ?? $this->humanize($row->tipo_movimiento),
                    $row->producto,
                    $row->codigo_producto,
                    $row->numero_lote,
                    $this->spreadsheetNumber($row->cantidad),
                    $row->unidad_base_nombre ?? $row->unidad_base_codigo,
                    $row->ubicacion,
                    $row->responsable,
                    $row->observacion,
                ],
            ],
            'entregas' => [
                'filename' => 'reporte-entregas-dispensaciones.xlsx',
                'sheet' => 'Entregas',
                'entity' => 'entregas',
                'headers' => ['Fecha y hora', 'Folio de entrega', 'Paciente', 'Producto', 'Código de producto', 'Lote', 'Cantidad', 'Unidad', 'Responsable'],
                'query' => fn () => $queries->deliveries($filters),
                'row' => fn ($row) => [
                    $this->formatDateTime($row->fecha_hora),
                    (int) $row->entrega_id,
                    $row->paciente,
                    $row->producto,
                    $row->codigo_producto,
                    $row->numero_lote,
                    $this->spreadsheetNumber($row->cantidad),
                    $row->unidad_base_nombre ?? $row->unidad_base_codigo,
                    $row->responsable,
                ],
            ],
            'existencias' => [
                'filename' => 'reporte-existencias-por-lote.xlsx',
                'sheet' => 'Existencias',
                'entity' => 'inventario',
                'headers' => ['Producto', 'Código de producto', 'Categoría', 'Lote', 'Fecha de vencimiento', 'Estado del lote', 'Ubicación', 'Cantidad disponible', 'Unidad', 'Stock mínimo'],
                'query' => fn () => $queries->inventory($filters)
                    ->reorder('categorias_producto.nombre')
                    ->orderBy('productos.nombre')
                    ->orderBy('lotes.fecha_vencimiento')
                    ->orderBy('ubicaciones.nombre'),
                'row' => fn ($row) => [
                    $row->producto,
                    $row->codigo_producto,
                    $row->categoria,
                    $row->numero_lote,
                    $this->formatDate($row->fecha_vencimiento),
                    $row->estado !== 'ACTIVO' ? $row->estado : ($row->fecha_vencimiento < now()->toDateString() ? 'VENCIDO' : 'ACTIVO'),
                    $row->ubicacion,
                    $this->spreadsheetNumber($row->cantidad),
                    $row->unidad_base_nombre ?? $row->unidad_base_codigo,
                    $this->spreadsheetNumber($row->stock_minimo),
                ],
            ],
            'vencimientos' => [
                'filename' => 'reporte-lotes-vencidos-y-proximos.xlsx',
                'sheet' => 'Vencimientos',
                'entity' => 'lotes',
                'headers' => ['Estado del lote', 'Producto', 'Código de producto', 'Lote', 'Fecha de vencimiento', 'Ubicación', 'Cantidad disponible', 'Unidad'],
                'query' => fn () => $queries->expiring($filters),
                'row' => fn ($row) => [
                    $row->fecha_vencimiento < now()->toDateString() ? 'VENCIDO' : 'POR VENCER',
                    $row->producto,
                    $row->codigo_producto,
                    $row->numero_lote,
                    $this->formatDate($row->fecha_vencimiento),
                    $row->ubicacion,
                    $this->spreadsheetNumber($row->cantidad),
                    $row->unidad_base_nombre ?? $row->unidad_base_codigo,
                ],
            ],
            'controlados' => [
                'filename' => 'reporte-medicamentos-controlados.xlsx',
                'sheet' => 'Controlados',
                'entity' => 'movimientos_controlados',
                'headers' => ['Fecha y hora', 'Producto', 'Código de producto', 'Lote', 'Tipo de movimiento', 'Cantidad', 'Unidad', 'Responsable', 'Autoriza', 'Acta firmada', 'Observación'],
                'query' => fn () => $queries->controlledMovements($filters),
                'row' => fn ($row) => [
                    $this->formatDateTime($row->fecha_hora),
                    $row->producto,
                    $row->codigo_producto,
                    $row->numero_lote,
                    match ($row->tipo_movimiento) {
                        'INGRESO' => 'Ingreso',
                        'SALIDA' => 'Salida',
                        'AJUSTE' => 'Ajuste',
                        default => $this->humanize($row->tipo_movimiento),
                    },
                    $this->spreadsheetNumber($row->cantidad),
                    $row->unidad_base_nombre ?? $row->unidad_base_codigo,
                    $row->responsable,
                    $row->autorizador,
                    $row->firmado ? 'Sí' : 'No',
                    $row->observacion,
                ],
            ],
            'kardex' => [
                'filename' => 'reporte-kardex-movimientos.xlsx',
                'sheet' => 'Kardex',
                'entity' => 'movimientos_inventario',
                'headers' => ['Fecha y hora', 'Movimiento', 'Establecimiento', 'Ubicación', 'Producto', 'Código de producto', 'Lote', 'Tipo', 'Dirección', 'Cantidad', 'Unidad', 'Referencia', 'Responsable', 'Observación', 'Registro'],
                'query' => fn () => $queries->kardexExport($filters),
                'row' => fn ($row) => [
                    $this->formatDateTime($row->fecha_hora),
                    $row->movimiento_id === null ? '' : (int) $row->movimiento_id,
                    $row->sede,
                    $row->ubicacion,
                    $row->producto,
                    $row->codigo_producto,
                    $row->numero_lote,
                    $this->humanize($row->tipo_movimiento),
                    $row->direccion,
                    $this->spreadsheetNumber($row->cantidad_firmada),
                    $row->unidad_base_nombre ?? $row->unidad_base_codigo,
                    $row->tipo_registro === 'ARCHIVO'
                        ? trim(($row->documento_recepcion ?: 'Sin documento de recepción').' - '.$this->humanize($row->motivo_archivado))
                        : ($row->referencia_tipo
                            ? $row->referencia_tipo.($row->referencia_id ? ' #'.$row->referencia_id : '')
                            : 'Sin referencia registrada'),
                    $row->responsable ?? 'No registrado',
                    $row->observacion,
                    $row->tipo_registro === 'ARCHIVO' ? 'Saldo histórico archivado' : 'Movimiento',
                ],
            ],
        ];
        $specification = $specifications[$type];
        $query = ($specification['query'])();
        $response = $spreadsheets->download(
            $specification['filename'],
            $specification['sheet'],
            $specification['headers'],
            function (callable $addRow) use ($query, $specification): void {
                $query->chunk(500, function ($rows) use ($addRow, $specification): void {
                    foreach ($rows as $row) {
                        $addRow(($specification['row'])($row));
                    }
                });
            }
        );
        $audit->record('EXPORTACION', $specification['entity'], null, 'EXITOSO', $filters + ['tipo' => $type, 'formato' => 'XLSX']);

        return $response;
    }

    private function formatDateTime(mixed $value): string
    {
        return $value === null ? '' : Carbon::parse($value)->format('d/m/Y H:i');
    }

    private function formatDate(mixed $value): string
    {
        return $value === null ? '' : Carbon::parse($value)->format('d/m/Y');
    }

    private function spreadsheetNumber(mixed $value): int|float|null
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_numeric($value)) {
            throw new \UnexpectedValueException('El reporte contiene una cantidad no numérica.');
        }

        $number = (float) $value;

        return floor($number) === $number ? (int) $number : $number;
    }

    private function humanize(string $value): string
    {
        return mb_convert_case(str_replace('_', ' ', $value), MB_CASE_TITLE, 'UTF-8');
    }

    private function authorizeReportAccess(AuditLogger $audit, string $permission): void
    {
        $user = Auth::user();
        if (! $user instanceof Usuario || ! $user->hasPermission($permission)) {
            $audit->record('ACCESO_DENEGADO', 'reportes', null, 'RECHAZADO');
            abort(403);
        }
    }
}
