<?php

namespace App\Services\Sedes;

use App\Models\Usuario;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class StaffSiteTransfer
{
    public function __construct(private SedeContext $context, private AuditLogger $audit) {}

    public function allowed(Usuario $actor, ?string $accountRut): bool
    {
        return $actor->isGerencia() && ! $this->context->isAuditingSite($actor)
            && $actor->hasPermission('sites.manage')
            && $actor->hasPermission('personal.edit')
            && ($accountRut === null || ($actor->rut !== $accountRut && $actor->hasPermission('users.manage')));
    }

    public function destinations(bool $withAccount): Collection
    {
        $sites = DB::table('sedes')->where('activa', true)->orderBy('nombre')
            ->get(['sede_id', 'public_id', 'nombre']);
        if ($withAccount) {
            $roles = DB::table('roles')->whereIn('sede_id', $sites->pluck('sede_id'))
                ->where('activo', true)->orderBy('nombre')->get(['rol_id', 'sede_id', 'nombre'])->groupBy('sede_id');
            foreach ($sites as $site) {
                $site->roles = $roles->get($site->sede_id, collect());
            }
        }

        return $sites;
    }

    // Se ejecuta dentro de la transacción de edición de la cuenta o de su ficha.
    public function moveAccount(Usuario $actor, string $rut, int $from, int $to, ?int $roleId): void
    {
        abort_unless($this->allowed($actor, $rut), 403);
        $account = DB::table('usuarios')->where('rut', $rut)->lockForUpdate()->first(['sede_id']);
        if (! $account || (int) $account->sede_id !== $from || ! $from) {
            throw ValidationException::withMessages(['sede_public_id' => 'La sede de la cuenta cambió. Vuelve a abrir el registro.']);
        }

        $role = DB::table('roles')->join('sedes', 'sedes.sede_id', '=', 'roles.sede_id')
            ->where('roles.rol_id', $roleId)->where('roles.sede_id', $to)
            ->where('roles.activo', true)->where('sedes.activa', true)
            ->lockForUpdate()->first(['roles.rol_id']);
        if (! $role) {
            throw ValidationException::withMessages(['rol_destino_id' => 'Selecciona un rol activo de la sede de destino.']);
        }

        DB::table('usuarios')->where('rut', $rut)->update([
            'sede_id' => $to,
            'auth_session_version' => DB::raw('auth_session_version + 1'),
        ]);
        DB::table('usuario_rol')->where('usuario_rut', $rut)->delete();
        DB::table('usuario_rol')->insert(['usuario_rut' => $rut, 'rol_id' => $roleId]);
        DB::table('personal_salud')->where('usuario_rut', $rut)->update(['sede_id' => $to]);
        $this->audit->record('CAMBIO_SEDE', 'usuarios', null, 'EXITOSO', [
            'rut' => $rut, 'sede_anterior_id' => $from, 'sede_nueva_id' => $to, 'rol_id' => $roleId,
        ]);
    }
}
