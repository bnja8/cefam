<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\Patients;

use App\Models\Usuario;
use App\Services\Sedes\SedeContext;
use Illuminate\Support\Facades\DB;

class MedicalProfessionalService
{
    public function __construct(private readonly SedeContext $sedeContext) {}

    private const PROFESSIONAL_TYPES = [
        'Médico General',
        'Médico Cirujano',
        'Médico Especialista',
    ];

    public function requireForSite(Usuario $user, int $sedeId, bool $lockForUpdate = false): object
    {
        $professional = $this->findForSite($user, $sedeId, $lockForUpdate);
        abort_unless($professional, 403, 'Se requiere una asignación profesional médica activa en la sede seleccionada.');

        return $professional;
    }

    public function findForSite(Usuario $user, int $sedeId, bool $lockForUpdate = false): ?object
    {
        $query = DB::table('personal_salud')
            ->where('usuario_rut', (string) $user->getAuthIdentifier())
            ->where('sede_id', $sedeId)
            ->where('activo', true)
            ->whereIn('tipo_profesional', self::PROFESSIONAL_TYPES);
        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->first(['rut', 'tipo_profesional']);
    }

    public function findPrescriptionIssuerForUser(Usuario $user, bool $lockForUpdate = false): ?object
    {
        $userRut = (string) $user->getAuthIdentifier();
        $sedeId = $this->sedeContext->writeSedeId();
        $query = DB::table('personal_salud')
            ->where('usuario_rut', $userRut)
            ->where('sede_id', $sedeId)
            ->where('activo', true);
        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $professional = $query->first(['rut']);
        if ($professional !== null) {
            return $professional;
        }

        $query = DB::table('personal_salud')
            ->where('rut', $userRut)
            ->whereNull('usuario_rut')
            ->where('sede_id', $sedeId)
            ->where('activo', true);
        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->first(['rut']);
    }

    private function managesConsultationsAtSite(Usuario $user, int $sedeId): bool
    {
        // Gerencia may use the site's administrative consultation workflow only while its audit session targets that same site.
        return $user->isSiteAdmin()
            || $user->isSystemAdmin()
            || ($user->isGerencia() && $this->sedeContext->currentSedeId($user) === $sedeId);
    }

    public function canViewQueue(Usuario $user): bool
    {
        if (! $user->hasRoutePermissions('patients.consultations.queue')) {
            return false;
        }

        $sedeId = $this->sedeContext->currentSedeId($user);

        return $sedeId !== null
            && ($this->managesConsultationsAtSite($user, $sedeId) || $this->findForSite($user, $sedeId) !== null);
    }

    public function forAttendingUser(Usuario $user, int $sedeId, bool $lockForUpdate = false): ?object
    {
        if ($this->managesConsultationsAtSite($user, $sedeId)) {
            return $this->findForSite($user, $sedeId, $lockForUpdate);
        }

        return $this->requireForSite($user, $sedeId, $lockForUpdate);
    }
}
