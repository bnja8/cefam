<?php

namespace App\Rules;

use App\Support\People\Rut;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\DB;

final class AvailableStaffRut implements ValidationRule
{
    public function __construct(
        private readonly string $type,
        private readonly ?int $siteId
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $message = $this->conflict($value);
        if ($message !== null) {
            $fail($message);
        }
    }

    public function conflict(string $rut): ?string
    {
        // La unicidad es institucional, incluso para RUT antiguos con puntos y guion.
        $staffQuery = DB::table('personal_salud')
            ->leftJoin('sedes', 'sedes.sede_id', '=', 'personal_salud.sede_id');
        Rut::whereEquals($staffQuery, 'personal_salud.rut', $rut);
        $staff = $staffQuery->first(['personal_salud.activo', 'personal_salud.sede_id', 'sedes.activa']);

        $accountQuery = DB::table('usuarios')->leftJoin('sedes', 'sedes.sede_id', '=', 'usuarios.sede_id');
        Rut::whereEquals($accountQuery, 'usuarios.rut', $rut);
        $account = $accountQuery->first(['usuarios.activo', 'usuarios.sede_id', 'sedes.activa']);

        $activeStaff = $staff?->activo && $staff->activa;
        $activeAccount = $account?->activo && $account->activa;
        $creatingStaff = $this->type === 'personal_salud';
        // Se permite completar el vínculo en la misma sede, en cualquier orden.
        if (($activeStaff && $activeAccount)
            || ($creatingStaff && $activeAccount && $this->siteId !== null && (int) $account->sede_id !== $this->siteId)
            || (! $creatingStaff && $activeStaff && $this->siteId !== null && (int) $staff->sede_id !== $this->siteId)) {
            return 'Este personal ya se encuentra en una sede activa. Solo Gerencia puede cambiarlo de sede.';
        }

        if ($creatingStaff && $staff) {
            return 'Ya existe un registro de personal de salud con este RUT.';
        }
        if (! $creatingStaff && $account) {
            return 'Ya existe una cuenta de usuario con este RUT.';
        }

        return null;
    }
}
