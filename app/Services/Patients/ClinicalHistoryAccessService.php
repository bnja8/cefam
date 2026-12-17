<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\Patients;

use App\Models\Usuario;
use App\Services\Audit\AuditLogger;
use App\Services\Sedes\SedeContext;
use Illuminate\Support\Facades\DB;

class ClinicalHistoryAccessService
{
    public function __construct(private readonly SedeContext $sedeContext) {}

    public function scopeForPatient(Usuario $user, string $patientRut): array
    {
        $siteId = $this->sedeContext->currentSedeId($user);
        $activeSite = $user->activo
            && $siteId !== null
            && DB::table('sedes')->where('sede_id', $siteId)->where('activa', true)->exists();
        $hasClinicalPermission = $activeSite && $user->hasPermission('patients.clinical.view');
        $contextIntakeId = $hasClinicalPermission
            ? DB::table('ingresos_pacientes')
                ->where('paciente_rut', $patientRut)
                ->where('sede_id', $siteId)
                ->where('atendido_por_rut', $user->getAuthIdentifier())
                ->whereIn('estado', ['EN_EVALUACION', 'ASIGNADO_MEDICO', 'EN_CONSULTA'])
                ->orderByDesc('ingreso_id')
                ->value('ingreso_id')
            : null;
        $hasSiteInterSitePermission = $hasClinicalPermission
            && $user->roles()
                ->where('roles.sede_id', $siteId)
                ->whereHas('permissions', fn ($query) => $query->where('permissions.slug', 'patients.clinical.inter_site.view'))
                ->exists();
        $canViewInterSite = $hasSiteInterSitePermission && $contextIntakeId !== null;
        $clinicalSiteIds = $hasClinicalPermission
            ? ($canViewInterSite
                ? DB::table('sedes')->pluck('sede_id')->map(static fn ($id): int => (int) $id)->all()
                : [(int) $siteId])
            : [];
        $operationalSiteIds = $activeSite ? [(int) $siteId] : [];

        return [
            'active_sede_id' => $activeSite ? (int) $siteId : null,
            'can_view_clinical' => $hasClinicalPermission,
            'can_view_inter_site' => $canViewInterSite,
            'context_intake_id' => $contextIntakeId === null ? null : (int) $contextIntakeId,
            'clinical_site_ids' => $clinicalSiteIds,
            'operational_site_ids' => $operationalSiteIds,
        ];
    }

    public function allowsRecordRead(Usuario $user, string $patientRut, int $recordSiteId): bool
    {
        $scope = $this->scopeForPatient($user, $patientRut);

        return $scope['active_sede_id'] === $recordSiteId
            || ($scope['can_view_inter_site'] && in_array($recordSiteId, $scope['clinical_site_ids'], true));
    }

    public function recordDenied(
        Usuario $user,
        string $entity,
        int $recordId,
        int $activeSiteId,
        int $recordSiteId,
        AuditLogger $audit
    ): never {
        $audit->record('ACCESO_CLINICO_INTERSEDE_DENEGADO', $entity, $recordId, 'RECHAZADO', [
            'sede_contexto_id' => $activeSiteId,
            'sede_origen_id' => $recordSiteId,
            'ruta' => request()->route()?->getName(),
        ], (string) $user->getAuthIdentifier());

        abort(404);
    }
}
