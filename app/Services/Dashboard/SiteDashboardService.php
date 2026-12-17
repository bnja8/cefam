<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\Dashboard;

use App\Support\Authorization\PermissionCatalog;
use Illuminate\Support\Facades\DB;

class SiteDashboardService
{
    public function overview(int $sedeId, array $permissions): array
    {
        $canOpen = static fn (string $route): bool => array_diff_key(
            array_fill_keys(PermissionCatalog::permissionsForRoute($route), true), $permissions
        ) === [];

        $priorities = [];
        if ($canOpen('patients.queue.index')) {
            $priorities[] = [
                'title' => 'Evaluación inicial',
                'description' => 'Ingresos en espera de ser tomados',
                'icon' => 'fa-clipboard-list',
                'url' => route('patients.queue.index'),
                'count' => DB::table('ingresos_pacientes')->where('sede_id', $sedeId)
                    ->whereIn('estado', ['REGISTRADO', 'EN_EVALUACION'])->whereNull('atendido_por_rut')->count(),
            ];
        }
        if ($canOpen('patients.consultations.queue')) {
            $priorities[] = [
                'title' => 'Atención médica',
                'description' => 'Ingresos listos o asignados por iniciar',
                'icon' => 'fa-stethoscope',
                'url' => route('patients.consultations.queue'),
                'count' => DB::table('ingresos_pacientes')->where('sede_id', $sedeId)
                    ->whereIn('estado', ['LISTO_MEDICO', 'ASIGNADO_MEDICO'])->count(),
            ];
        }
        if ($canOpen('supplies.requests.index')) {
            $priorities[] = [
                'title' => 'Reposición',
                'description' => 'Solicitudes en espera de autorización',
                'icon' => 'fa-truck-ramp-box',
                'url' => route('supplies.requests.index', ['estado_solicitud_lista' => 'SOLICITADA']),
                'count' => DB::table('solicitudes_reposicion')->where('sede_id', $sedeId)
                    ->where('estado', 'SOLICITADA')->count(),
            ];
        }

        $links = [];
        foreach ([
            ['users.index', 'Usuarios', 'Gestionar accesos de la sede', 'fa-users'],
            ['facilities.mine', 'Infraestructura', 'Revisar edificios y boxes', 'fa-building'],
            ['inventory.index', 'Inventario', 'Consultar existencias locales', 'fa-boxes-stacked'],
            ['reports.deliveries', 'Reportes', 'Revisar entregas de la sede', 'fa-file-lines'],
        ] as [$route, $title, $description, $icon]) {
            if ($canOpen($route) && ($route !== 'reports.deliveries' || isset($permissions['dispensations.view']))) {
                $links[] = ['title' => $title, 'description' => $description, 'icon' => $icon, 'url' => route($route)];
            }
        }

        return ['priorities' => $priorities, 'links' => $links];
    }
}
