<?php
// Propósito: Representa una entidad persistida y expone sus relaciones y conversiones de datos.

namespace App\Models\Concerns;

use App\Models\Persona;

trait ReadsCanonicalPersonIdentity
{
    public function getNombreAttribute(): ?string
    {
        $value = $this->canonicalIdentityValue('nombres');

        return $value === null ? null : (string) $value;
    }

    public function getApellidoPaternoAttribute(): ?string
    {
        $value = $this->canonicalIdentityValue('apellido_paterno');

        return $value === null ? null : (string) $value;
    }

    public function getApellidoMaternoAttribute(): ?string
    {
        $value = $this->canonicalIdentityValue('apellido_materno');

        return $value === null ? null : (string) $value;
    }

    public function getFechaNacimientoAttribute(): ?string
    {
        $date = $this->canonicalIdentityValue('fecha_nacimiento');

        if ($date instanceof \DateTimeInterface) {
            return $date->format('Y-m-d');
        }

        return $date === null ? null : substr((string) $date, 0, 10);
    }

    public function getTelefonoAttribute(): ?string
    {
        $value = $this->canonicalIdentityValue('telefono');

        return $value === null ? null : (string) $value;
    }

    private function canonicalIdentityValue(string $column): mixed
    {
        $persona = $this->relationLoaded('persona')
            ? $this->getRelation('persona')
            : $this->persona;

        if (! $persona instanceof Persona) {
            return null;
        }

        $value = $persona->{$column};

        return $value;
    }
}
