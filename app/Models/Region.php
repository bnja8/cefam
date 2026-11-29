<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Region extends Model
{
    protected $table = 'regiones';

    protected $primaryKey = 'region_id';

    public $timestamps = false;

    public function ciudades(): HasMany
    {
        return $this->hasMany(Ciudad::class, 'region_id', 'region_id');
    }
}
