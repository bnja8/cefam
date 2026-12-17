<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

namespace App\Http\Controllers\Sedes;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Services\Audit\AuditLogger;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeContext;
use App\Services\Sedes\SedeManagementLinkService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SedeFacilityController extends Controller
{
    public function facilitiesForUser(
        SedeContext $context,
        RecordAccessService $recordAccess,
        SedeManagementLinkService $siteLinks
    ): View|RedirectResponse {
        $user = Auth::user();
        abort_unless($user instanceof Usuario && (
            $user->isSystemAdmin() || $user->isGerencia() || $user->isSiteAdmin()
        ), 403);

        $sedeId = $context->currentSedeId($user);
        if ($sedeId === null && ($user->isSystemAdmin() || $user->isGerencia())) {
            return redirect()->route('sedes.index')->with(
                'status',
                'Elige una sede en la lista para administrar sus edificios y boxes.'
            );
        }
        abort_unless($sedeId !== null, 422, 'Tu cuenta no tiene una sede asignada para administrar edificios y boxes.');

        return $this->facilitiesView($sedeId, $context, $recordAccess, $siteLinks);
    }

    public function facilities(
        string $sitePublicId,
        Request $request,
        SedeContext $context,
        RecordAccessService $recordAccess,
        SedeManagementLinkService $siteLinks
    ): View {
        $user = Auth::user();
        $sedeId = (int) DB::table('sedes')->where('public_id', $sitePublicId)->value('sede_id');
        abort_unless($sedeId > 0, 404);
        $context->assertCanManageSite($sedeId, $user instanceof Usuario ? $user : null, 'facilities.view');

        return $this->facilitiesView($sedeId, $context, $recordAccess, $siteLinks, $request);
    }

    public function createBuilding(
        string $sitePublicId,
        Request $request,
        SedeContext $context,
        RecordAccessService $recordAccess
    ): View {
        $user = Auth::user();
        $sedeId = (int) DB::table('sedes')->where('public_id', $sitePublicId)->value('sede_id');
        abort_unless($sedeId > 0, 404);
        $context->assertCanManageSite($sedeId, $user instanceof Usuario ? $user : null);

        $sede = DB::table('sedes')->where('sede_id', $sedeId)->where('activa', true)->first(['sede_id', 'public_id', 'nombre']);
        abort_unless($sede, 404);

        return view('sedes.building-create', [
            'sede' => $sede,
            'storeUrl' => $recordAccess->signedRoute('facilities.buildings.store', 'sedes', $sitePublicId, [
                'sitePublicId' => $sitePublicId,
            ], $request),
            'backUrl' => $recordAccess->signedRoute('facilities.show', 'sedes', $sitePublicId, [
                'sitePublicId' => $sitePublicId,
            ], $request),
        ]);
    }

    public function buildingBoxes(
        string $sitePublicId,
        string $buildingPublicId,
        Request $request,
        SedeContext $context,
        RecordAccessService $recordAccess
    ): View {
        $user = Auth::user();
        $sede = DB::table('sedes')->where('public_id', $sitePublicId)->where('activa', true)->first();
        abort_unless($sede, 404);
        $sedeId = (int) $sede->sede_id;
        $context->assertCanManageSite($sedeId, $user instanceof Usuario ? $user : null, 'facilities.view');

        $building = DB::table('edificios')
            ->where('sede_id', $sedeId)
            ->where('public_id', $buildingPublicId)
            ->where('activo', true)
            ->first(['edificio_id', 'public_id', 'nombre', 'descripcion']);
        abort_unless($building, 404);
        $buildingId = (int) $building->edificio_id;

        $boxes = DB::table('boxes')
            ->where('edificio_id', $buildingId)
            ->where('activo', true)
            ->orderBy('nombre')
            ->get(['box_id', 'public_id', 'nombre', 'descripcion']);

        return view('sedes.boxes', [
            'sede' => $sede,
            'building' => $building,
            'boxes' => $boxes,
            'backUrl' => $recordAccess->signedRoute('facilities.show', 'sedes', $sitePublicId, [
                'sitePublicId' => $sitePublicId,
            ], $request),
            'storeUrl' => $recordAccess->signedRoute('facilities.boxes.store', 'edificios', $buildingPublicId, [
                'sitePublicId' => $sitePublicId,
                'buildingPublicId' => $buildingPublicId,
            ], $request),
            'canManageFacilities' => $user->isSystemAdmin()
                || ($user->isGerencia() && $user->hasPermission('sites.manage'))
                || $user->hasPermission('facilities.manage'),
        ]);
    }

    public function storeBuilding(
        string $sitePublicId,
        Request $request,
        SedeContext $context,
        AuditLogger $audit,
        RecordAccessService $recordAccess
    ): RedirectResponse {
        $user = Auth::user();
        $sedeId = (int) DB::table('sedes')->where('public_id', $sitePublicId)->value('sede_id');
        abort_unless($sedeId > 0, 404);
        $context->assertCanManageSite($sedeId, $user instanceof Usuario ? $user : null);
        abort_unless(DB::table('sedes')->where('sede_id', $sedeId)->where('activa', true)->exists(), 404);

        $request->merge(['nombre' => trim((string) $request->input('nombre', ''))]);
        $data = $request->validate([
            'nombre' => ['required', 'string', 'max:100', Rule::unique('edificios', 'nombre')->where('sede_id', $sedeId)],
            'descripcion' => ['nullable', 'string', 'max:255'],
        ]);

        $buildingId = DB::table('edificios')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $sedeId,
            'nombre' => trim($data['nombre']),
            'descripcion' => $data['descripcion'] ?? null,
            'activo' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $audit->record('CREACION', 'edificios', $buildingId, 'EXITOSO', ['sede_id' => $sedeId, 'nombre' => $data['nombre']]);

        return redirect($recordAccess->signedRoute('facilities.show', 'sedes', $sitePublicId, [
            'sitePublicId' => $sitePublicId,
        ], $request))->with('status', 'Edificio creado correctamente.');
    }

    public function storeBox(
        string $sitePublicId,
        string $buildingPublicId,
        Request $request,
        SedeContext $context,
        AuditLogger $audit,
        RecordAccessService $recordAccess
    ): RedirectResponse {
        $user = Auth::user();
        $sedeId = (int) DB::table('sedes')->where('public_id', $sitePublicId)->value('sede_id');
        abort_unless($sedeId > 0, 404);
        $context->assertCanManageSite($sedeId, $user instanceof Usuario ? $user : null);
        abort_unless(DB::table('sedes')->where('sede_id', $sedeId)->where('activa', true)->exists(), 404);
        $buildingId = DB::table('edificios')
            ->where('public_id', $buildingPublicId)
            ->where('sede_id', $sedeId)
            ->where('activo', true)
            ->value('edificio_id');
        abort_unless($buildingId, 404);

        $request->merge(['nombre' => trim((string) $request->input('nombre', ''))]);
        $data = $request->validate([
            'nombre' => ['required', 'string', 'max:100', Rule::unique('boxes', 'nombre')->where('edificio_id', $buildingId)],
            'descripcion' => ['nullable', 'string', 'max:255'],
        ]);

        $boxId = DB::table('boxes')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'edificio_id' => $buildingId,
            'nombre' => trim($data['nombre']),
            'descripcion' => $data['descripcion'] ?? null,
            'activo' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $audit->record('CREACION', 'boxes', $boxId, 'EXITOSO', ['sede_id' => $sedeId, 'edificio_id' => $buildingId, 'nombre' => $data['nombre']]);

        return redirect($recordAccess->signedRoute('facilities.buildings.boxes', 'edificios', $buildingPublicId, [
            'sitePublicId' => $sitePublicId,
            'buildingPublicId' => $buildingPublicId,
        ], $request))->with('status', 'Box creado correctamente.');
    }

    private function facilitiesView(
        int $sedeId,
        SedeContext $context,
        RecordAccessService $recordAccess,
        SedeManagementLinkService $siteLinks,
        ?Request $request = null
    ): View {
        $request ??= request();
        $sede = DB::table('sedes')->where('sede_id', $sedeId)->first();
        abort_unless($sede, 404);

        $buildings = DB::table('edificios')
            ->leftJoin('boxes', function ($join): void {
                $join->on('boxes.edificio_id', '=', 'edificios.edificio_id')
                    ->where('boxes.activo', true);
            })
            ->where('edificios.sede_id', $sedeId)
            ->where('edificios.activo', true)
            ->groupBy('edificios.edificio_id', 'edificios.public_id', 'edificios.nombre', 'edificios.descripcion')
            ->orderBy('edificios.nombre')
            ->get([
                'edificios.edificio_id',
                'edificios.public_id',
                'edificios.nombre',
                'edificios.descripcion',
                DB::raw('COUNT(boxes.box_id) as total_boxes'),
            ]);
        $sitePublicId = (string) $sede->public_id;
        $sede->show_url = $recordAccess->signedRoute('sedes.show', 'sedes', $sitePublicId, [
            'sitePublicId' => $sitePublicId,
        ], $request);
        $sede->create_building_url = $recordAccess->signedRoute('facilities.buildings.create', 'sedes', $sitePublicId, [
            'sitePublicId' => $sitePublicId,
        ], $request);
        $sede->roles_url = $siteLinks->signedRoute('permissions.index', 'roles', $sedeId, $request);
        $sede->users_url = $siteLinks->signedRoute('users.index', 'usuarios', $sedeId, $request);
        $sede->create_user_url = $siteLinks->signedRoute('users.create', 'usuarios', $sedeId, $request);
        foreach ($buildings as $building) {
            $building->boxes_url = $recordAccess->signedRoute('facilities.buildings.boxes', 'edificios', (string) $building->public_id, [
                'sitePublicId' => $sitePublicId,
                'buildingPublicId' => (string) $building->public_id,
            ], $request);
        }

        return view('sedes.facilities', [
            'sede' => $sede,
            'buildings' => $buildings,
            'sedeId' => $sedeId,
            'sitePublicId' => $sitePublicId,
            'showAllSitesLink' => $context->isSystemAdmin()
                || (Auth::user() instanceof Usuario && Auth::user()->isGerencia() && ! $context->isAuditingSite()),
            'canManageFacilities' => Auth::user() instanceof Usuario
                && (Auth::user()->isSystemAdmin()
                    || (Auth::user()->isGerencia() && Auth::user()->hasPermission('sites.manage'))
                    || Auth::user()->hasPermission('facilities.manage')),
            'canManageUsers' => Auth::user() instanceof Usuario
                && (Auth::user()->isSystemAdmin()
                    || (Auth::user()->isGerencia() && Auth::user()->hasPermission('sites.manage'))
                    || Auth::user()->hasPermission('users.manage')),
            'canManageRoles' => Auth::user() instanceof Usuario
                && (Auth::user()->isSystemAdmin()
                    || (Auth::user()->isGerencia() && Auth::user()->hasPermission('sites.manage'))
                    || Auth::user()->hasPermission('roles.manage')),
        ]);
    }
}
