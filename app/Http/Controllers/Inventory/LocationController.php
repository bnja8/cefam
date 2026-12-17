<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\StoreLocationRequest;
use App\Http\Requests\Inventory\UpdateLocationRequest;
use App\Models\Usuario;
use App\Services\Audit\AuditLogger;
use App\Services\Inventory\InventoryLocationService;
use App\Support\Inventory\InventoryLocationTypes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeContext;
use Illuminate\View\View;

class LocationController extends Controller
{
    public function index(Request $request, AuditLogger $audit, InventoryLocationService $locations, RecordAccessService $recordAccess): View|JsonResponse
    {
        $this->authorizeLocationManager($audit, 'inventory.catalog.view');
        $hasActiveSede = app(SedeContext::class)->currentSedeId(Auth::user()) !== null;
        $locationPage = $locations
            ->paginate(app(\App\Support\Pagination\PaginationPageSize::class)->resolve('page'))
            ->withQueryString();
        $canManageLocations = (Auth::user()?->hasPermission('inventory.catalog.manage') ?? false) && $hasActiveSede;
        if ($canManageLocations) {
            $locationPage->getCollection()->each(function (object $location) use ($recordAccess, $request): void {
                if (! is_string($location->public_id) || $location->public_id === '') {
                    $location->edit_url = null;

                    return;
                }

                $routeName = $request->routeIs('api.*') || $request->expectsJson() ? 'api.v1.inventory.locations.show' : 'locations.edit';
                $location->edit_url = $recordAccess->signedRoute(
                    $routeName,
                    'catalogo',
                    (string) $location->public_id,
                    ['locationPublicId' => $location->public_id],
                    $request
                );
            });
        }

        if ($request->expectsJson()) {
            return response()->json(['data' => $locationPage, 'types' => InventoryLocationTypes::OPTIONS]);
        }

        return view('inventory.locations.index', [
            'locations' => $locationPage,
            'types' => InventoryLocationTypes::OPTIONS,
            'canManageLocations' => $canManageLocations,
            'needsSedeSelection' => Auth::user() instanceof Usuario && Auth::user()->isSystemAdmin() && ! $hasActiveSede,
        ]);
    }

    public function create(Request $request, AuditLogger $audit): View|JsonResponse|RedirectResponse
    {
        $this->authorizeLocationManager($audit, 'inventory.catalog.manage');
        if (app(SedeContext::class)->currentSedeId(Auth::user()) === null) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Selecciona una sede de trabajo antes de agregar una ubicación.'], 422);
            }

            return redirect()->route('locations.index')->with(
                'info',
                'Selecciona una sede de trabajo antes de agregar o editar ubicaciones.'
            );
        }

        if ($request->expectsJson()) {
            return response()->json(['data' => [
                'location' => null,
                'types' => InventoryLocationTypes::OPTIONS,
                'typeLocked' => false,
            ]]);
        }

        return view('inventory.locations.form', [
            'location' => null,
            'types' => InventoryLocationTypes::OPTIONS,
            'typeLocked' => false,
        ]);
    }

    // Registra una ubicación y sincroniza su eventual carro asociado.
    public function store(
        StoreLocationRequest $request,
        InventoryLocationService $locations,
        RecordAccessService $recordAccess
    ): RedirectResponse|JsonResponse {
        $locationId = $locations->create($request->validated());
        $publicId = (string) DB::table('ubicaciones')->where('ubicacion_id', $locationId)->value('public_id');

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Ubicación agregada correctamente.',
                'ubicacion_id' => $locationId,
                'public_id' => $publicId,
                'edit_url' => $recordAccess->signedRoute(
                    $request->routeIs('api.*') ? 'api.v1.inventory.locations.show' : 'locations.edit',
                    'catalogo',
                    $publicId,
                    ['locationPublicId' => $publicId],
                    $request
                ),
            ], 201);
        }

        return redirect()->route('locations.index')->with('status', 'Ubicación agregada correctamente.');
    }

    public function edit(
        string $locationPublicId,
        Request $request,
        AuditLogger $audit,
        InventoryLocationService $locations,
        RecordAccessService $recordAccess
    ): View|JsonResponse|RedirectResponse {
        if (app(SedeContext::class)->currentSedeId(Auth::user()) === null) {
            $this->authorizeLocationManager($audit, 'inventory.catalog.manage');
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Selecciona una sede de trabajo antes de editar una ubicación.'], 422);
            }

            return redirect()->route('locations.index')->with(
                'info',
                'Selecciona una sede de trabajo antes de agregar o editar ubicaciones.'
            );
        }

        $locationId = $this->locationId($locationPublicId);
        $this->authorizeLocationManager($audit, 'inventory.catalog.manage', $locationId);
        $data = $locations->formData($locationId);
        $routeName = $request->routeIs('api.*') || $request->expectsJson() ? 'api.v1.inventory.locations.update' : 'locations.update';
        $data['updateUrl'] = $recordAccess->signedRoute($routeName, 'catalogo', $locationPublicId, ['locationPublicId' => $locationPublicId], $request);

        if ($request->expectsJson()) {
            return response()->json(['data' => [
                ...$data,
                'types' => InventoryLocationTypes::OPTIONS,
            ]]);
        }

        return view('inventory.locations.form', [
            ...$data,
            'types' => InventoryLocationTypes::OPTIONS,
        ]);
    }

    // Actualiza la ubicación y sincroniza el carro dentro de una transacción.
    public function update(
        UpdateLocationRequest $request,
        string $locationPublicId,
        InventoryLocationService $locations
    ): RedirectResponse|JsonResponse {
        $locationId = $this->locationId($locationPublicId);
        $locations->update($locationId, $request->validated());

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Ubicación actualizada correctamente.', 'ubicacion_id' => $locationId]);
        }

        return redirect()->route('locations.index')->with('status', 'Ubicación actualizada correctamente.');
    }

    // Autoriza la gestión de ubicaciones y audita denegaciones.
    private function authorizeLocationManager(AuditLogger $audit, string $permission, ?int $locationId = null): void
    {
        $user = Auth::user();
        if (! $user instanceof Usuario || ! $user->hasPermission($permission)) {
            $audit->record('ACCESO_DENEGADO', 'ubicaciones', $locationId, 'RECHAZADO');
            abort(403);
        }
    }

    private function locationId(string $publicId): int
    {
        $id = app(SedeContext::class)->scope(DB::table('ubicaciones'))->where('public_id', $publicId)->value('ubicacion_id');
        abort_unless($id, 404);

        return (int) $id;
    }
}
