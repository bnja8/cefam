<?php
// Propósito: Contiene utilidades compartidas que resuelven una responsabilidad técnica específica.

namespace App\Support\Records;

use Illuminate\Support\Str;

trait HasPublicId
{
    protected static function bootHasPublicId(): void
    {
        static::creating(function ($model): void {
            if (empty($model->public_id)) {
                $model->public_id = (string) Str::uuid();
            }
        });
    }

    public function getPublicIdAttribute(): ?string
    {
        return $this->attributes['public_id'] ?? null;
    }
}
