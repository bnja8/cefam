<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\People;

use App\Support\People\PersonContactValue;
use App\Support\People\Rut;
use Illuminate\Support\Facades\DB;

final class PersonaService
{
    public function createIfMissing(array $identity): int
    {
        $rut = Rut::limpiarRut((string) $identity['rut']);
        if ($rut === '') {
            throw new \InvalidArgumentException('No se puede crear una identidad sin RUT.');
        }

        DB::table('personas')->insertOrIgnore([
                'rut' => $rut,
                'nombres' => trim((string) ($identity['nombre'] ?? $identity['nombres'] ?? '')),
                'apellido_paterno' => trim((string) ($identity['apellidoPaterno'] ?? $identity['apellido_paterno'] ?? '')),
                'apellido_materno' => trim((string) ($identity['apellidoMaterno'] ?? $identity['apellido_materno'] ?? '')),
                'fecha_nacimiento' => $identity['fecha_nacimiento'] ?? null,
                'telefono' => $identity['telefono'] ?? null,
            ]);

        $personaId = DB::table('personas')->where('rut', $rut)->value('persona_id');
        if ($personaId === null) {
            throw new \RuntimeException('No fue posible resolver el identificador interno de la persona.');
        }

        return (int) $personaId;
    }

    public function update(string $rut, array $identity): void
    {
        $rut = Rut::limpiarRut($rut);
        if ($rut === '') {
            throw new \InvalidArgumentException('No se puede actualizar una identidad sin RUT.');
        }

        $attributes = [
            'nombres' => trim((string) ($identity['nombre'] ?? $identity['nombres'] ?? '')),
            'apellido_paterno' => trim((string) ($identity['apellidoPaterno'] ?? $identity['apellido_paterno'] ?? '')),
            'apellido_materno' => trim((string) ($identity['apellidoMaterno'] ?? $identity['apellido_materno'] ?? '')),
            'telefono' => $identity['telefono'] ?? null,
        ];
        if (array_key_exists('fecha_nacimiento', $identity)) {
            $attributes['fecha_nacimiento'] = $identity['fecha_nacimiento'];
        }

        DB::table('personas')->where('rut', $rut)->update($attributes);
    }

    public function syncContactClaims(string $rut): void
    {
        $rut = Rut::limpiarRut($rut);
        if ($rut === '') {
            throw new \InvalidArgumentException('No se pueden sincronizar contactos sin RUT.');
        }

        DB::transaction(function () use ($rut): void {
            $personaId = DB::table('personas')->where('rut', $rut)->value('persona_id');
            if ($personaId === null) {
                throw new \RuntimeException('No se pueden sincronizar contactos sin una identidad canónica.');
            }

            $claims = [];
            $phone = DB::table('personas')->where('rut', $rut)->value('telefono');
            $normalizedPhone = PersonContactValue::normalize('telefono', $phone);
            if ($normalizedPhone !== null) {
                $claims['telefono:'.$normalizedPhone] = [
                    'contact_type' => 'telefono',
                    'normalized_value' => $normalizedPhone,
                    'persona_id' => $personaId,
                ];
            }

            foreach (['usuarios', 'pacientes'] as $table) {
                $email = DB::table($table)->where('rut', $rut)->value('email');
                $normalizedEmail = PersonContactValue::normalize('email', $email);
                if ($normalizedEmail !== null) {
                    $claims['email:'.$normalizedEmail] = [
                        'contact_type' => 'email',
                        'normalized_value' => $normalizedEmail,
                        'persona_id' => $personaId,
                    ];
                }
            }

            DB::table('person_contact_claims')->where('persona_id', $personaId)->delete();
            foreach ($claims as $claim) {
                DB::table('person_contact_claims')->insert($claim);
            }
        });
    }
}
