<?php
// Propósito: Centraliza las capacidades de autorización sobre una entidad.

namespace App\Policies;

use App\Models\RecordAccessRecord;
use App\Models\Usuario;
use App\Support\Authorization\PermissionCatalog;
use Illuminate\Support\Facades\DB;

class RecordAccessPolicy
{
    public function view(Usuario $user, object $record): bool
    {
        return $this->allows($user, $record, 'view');
    }

    public function update(Usuario $user, object $record): bool
    {
        return $this->allows($user, $record, 'update');
    }

    public function create(Usuario $user, object $record): bool
    {
        return $this->allows($user, $record, 'create');
    }

    private function allows(Usuario $user, object $record, string $operation): bool
    {
        $section = $record instanceof RecordAccessRecord
            ? (string) $record->section
            : match (strtolower(class_basename($record))) {
                'paciente' => 'pacientes',
                'producto' => 'productos',
                'usuario' => 'usuarios',
                default => '',
            };

        $sectionPermission = match ($section) {
            'pacientes', 'fichas' => $operation === 'update' ? 'patients.edit' : 'patients.view',
            'ingresos_pacientes' => $operation === 'update'
                ? (request()->routeIs('patients.intakes.state') ? 'patients.intakes.register' : 'patients.clinical.view')
                : 'patients.clinical.view',
            'personal' => $operation === 'view' ? 'personal.view' : 'personal.edit',
            'recetas' => $operation === 'view'
                ? 'recipes.view'
                : 'recipes.create',
            'tratamientos' => $operation === 'view' ? 'recipes.view' : 'recipes.create',
            'entregas' => $operation === 'view' ? 'dispensations.view' : 'dispensations.create',
            'remesas' => $operation === 'view' ? 'supplies.view' : 'supplies.receive',
            'reposiciones' => $operation === 'view'
                ? 'supplies.requests.view'
                : ($operation === 'update' ? 'supplies.requests.resolve' : 'supplies.request'),
            'unidosis' => $operation === 'view' ? 'carts.view' : 'carts.manage',
            // Inventory detail is part of inventory.view; catalog mutation routes
            // apply their more specific permission in PermissionCatalog.
            'productos' => 'inventory.view',
            'usuarios' => $operation === 'view' ? 'users.view' : 'users.manage',
            'programas' => $operation === 'view' ? 'programs.view' : 'programs.manage',
            'personas_autorizadas' => $operation === 'view' ? 'authorized-people.view' : 'authorized-people.manage',
            // Route permissions determine which alert actions a user may perform.
            // Keep the record policy at the base view permission so users with
            // alerts.replenish can use replenishment actions without alerts.manage.
            'alertas' => 'alerts.view',
            'notificaciones' => null,
            'catalogo' => $operation === 'view' ? 'inventory.catalog.view' : 'inventory.catalog.manage',
            'ajustes' => 'inventory.view',
            'roles' => $operation === 'view' ? 'roles.view' : 'roles.manage',
            // Site and facility permissions are checked again by their controllers against the parent site.
            'sedes' => $operation === 'view' ? 'sites.view' : 'sites.manage',
            'edificios', 'boxes' => $operation === 'view' ? 'facilities.view' : 'facilities.manage',
            default => null,
        };

        if ($section === 'notificaciones') {
            if (! DB::table('notificaciones')
                ->where('public_id', $record->public_id ?? null)
                ->where('usuario_rut', $user->getAuthIdentifier())
                ->exists()) {
                return false;
            }
        } elseif ($section === 'sedes' && $operation === 'view') {
            // The signed parent-site context also protects facility pages for local administrators without sites.view.
            if (! $user->hasAnyPermission(['sites.view', 'facilities.view', 'sites.manage'])) {
                return false;
            }
        } elseif ($section === 'sedes' && $operation === 'create') {
            // Gerencia temporarily receives site-admin permissions while auditing a site, including facility creation.
            if (! $user->hasAnyPermission(['sites.manage', 'facilities.manage'])) {
                return false;
            }
        } elseif ($sectionPermission === null || ! $user->hasPermission($sectionPermission)) {
            return false;
        }

        if ($section === 'alertas' && $user->hasAnyRole(['Técnico Farmacéutico'])) {
            if (! DB::table('alertas')
                ->where('public_id', $record->public_id ?? null)
                ->where('responsable_rut', $user->getAuthIdentifier())
                ->exists()) {
                return false;
            }
        }

        foreach (PermissionCatalog::permissionsForRoute(request()->route()?->getName()) as $permission) {
            if (! $user->hasPermission($permission)) {
                return false;
            }
        }

        return true;
    }
}
