<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\Dashboard;

use App\Models\Usuario;
use App\Services\Sedes\SedeContext;
use App\Support\Authorization\PermissionCatalog;
use Illuminate\Support\Facades\DB;

class RoleDashboardService
{
    public function __construct(private readonly SedeContext $sedeContext) {}

    public function tasks(Usuario $user, array $permissions, int $lowStockCount): array
    {
        $siteId = $this->sedeContext->currentSedeId($user);
        if ($siteId === null) {
            return [];
        }

        $tasks = [];

        if (! $user->isSiteAdmin() && $this->canOpen('patients.queue.index', $permissions)) {
            $tasks[] = [
                'title' => 'Evaluación inicial',
                'description' => 'Ingresos en espera de evaluación o priorización clínica.',
                'icon' => 'fa-clipboard-list',
                'tone' => 'violet',
                'count' => $this->sedeContext->scope(DB::table('ingresos_pacientes'), 'ingresos_pacientes.sede_id', $user)
                    ->whereIn('estado', ['REGISTRADO', 'EN_EVALUACION'])
                    ->whereNull('atendido_por_rut')
                    ->count(),
                'url' => route('patients.queue.index'),
                'action' => 'Abrir bandeja',
            ];
        }

        if (! $user->isSiteAdmin() && $this->canOpen('patients.consultations.queue', $permissions)) {
            $tasks[] = [
                'title' => 'Atención médica',
                'description' => 'Consultas disponibles y atenciones asignadas a tu usuario.',
                'icon' => 'fa-stethoscope',
                'tone' => 'blue',
                'count' => $this->sedeContext->scope(DB::table('ingresos_pacientes'), 'ingresos_pacientes.sede_id', $user)
                    ->where(function ($query) use ($user): void {
                        $query->where('estado', 'LISTO_MEDICO')
                            ->orWhere(function ($assigned) use ($user): void {
                                $assigned->whereIn('estado', ['ASIGNADO_MEDICO', 'EN_CONSULTA'])
                                    ->where('atendido_por_rut', $user->getAuthIdentifier());
                            });
                    })
                    ->count(),
                'url' => route('patients.consultations.queue'),
                'action' => 'Abrir bandeja',
            ];
        }

        if (! $user->isSiteAdmin() && $this->canOpen('supplies.requests.resolve', $permissions)) {
            $tasks[] = [
                'title' => 'Reposiciones por autorizar',
                'description' => 'Solicitudes de abastecimiento pendientes de revisión.',
                'icon' => 'fa-truck-ramp-box',
                'tone' => 'amber',
                'count' => $this->sedeContext->scope(DB::table('solicitudes_reposicion'), 'solicitudes_reposicion.sede_id', $user)
                    ->where('estado', 'SOLICITADA')
                    ->count(),
                'url' => route('supplies.requests.index', ['estado_solicitud_lista' => 'SOLICITADA']),
                'action' => 'Revisar solicitudes',
            ];
        }

        if ($this->canOpen('inventory.adjustments.resolve', $permissions)) {
            $tasks[] = [
                'title' => 'Ajustes por autorizar',
                'description' => 'Solicitudes de ajuste de inventario que requieren resolución.',
                'icon' => 'fa-scale-balanced',
                'tone' => 'amber',
                'count' => $this->sedeContext->scope(DB::table('solicitudes_ajuste_grupos'), 'solicitudes_ajuste_grupos.sede_id', $user)
                    ->where('estado', 'PENDIENTE')
                    ->count(),
                'url' => route('inventory.adjustments.index'),
                'action' => 'Revisar ajustes',
            ];
        }

        if ($this->canOpen('alerts.map', $permissions)) {
            $tasks[] = [
                'title' => 'Stock crítico',
                'description' => 'Productos con alertas abiertas que pueden afectar la atención.',
                'icon' => 'fa-triangle-exclamation',
                'tone' => 'red',
                'count' => $lowStockCount,
                'url' => route('alerts.map'),
                'action' => 'Revisar alertas',
            ];
        }

        foreach ([
            ['patients.intakes.start', 'Registrar atención', 'Inicia un ingreso de paciente desde su ficha.', 'fa-clipboard-check', 'green'],
            ['patients.create', 'Registrar paciente', 'Incorpora una persona antes de iniciar su atención.', 'fa-user-plus', 'blue'],
            ['recipes.create', 'Crear receta', 'Registra una prescripción o tratamiento para un paciente.', 'fa-file-prescription', 'violet'],
            ['dispensations.index', 'Registrar dispensación', 'Valida la receta y registra la entrega en ventanilla.', 'fa-prescription-bottle-medical', 'green'],
            ['supplies.receive.form', 'Registrar recepción de remesa', 'Ingresa los productos y lotes recibidos en la sede.', 'fa-truck-ramp-box', 'amber'],
            ['supplies.requests.create', 'Solicitar reposición', 'Solicita productos para recuperar existencias locales.', 'fa-boxes-stacked', 'blue'],
            ['inventory.transfer.form', 'Registrar traspaso', 'Mueve existencias entre ubicaciones de la sede.', 'fa-right-left', 'violet'],
            ['controlled-ledger.create', 'Registrar movimiento controlado', 'Registra una operación trazable de medicamentos controlados.', 'fa-book-bookmark', 'red'],
        ] as [$route, $title, $description, $icon, $tone]) {
            if (! $this->canOpen($route, $permissions)) {
                continue;
            }

            $tasks[] = [
                'title' => $title,
                'description' => $description,
                'icon' => $icon,
                'tone' => $tone,
                'count' => null,
                'url' => route($route),
                'action' => 'Iniciar tarea',
            ];
        }

        return array_slice($tasks, 0, 6);
    }

    private function canOpen(string $route, array $permissions): bool
    {
        $required = PermissionCatalog::permissionsForRoute($route);

        return $required !== [] && array_diff_key(array_fill_keys($required, true), $permissions) === [];
    }
}
