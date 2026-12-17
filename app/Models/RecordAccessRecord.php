<?php
// Propósito: Representa una entidad persistida y expone sus relaciones y conversiones de datos.

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RecordAccessRecord extends Model
{
    public $timestamps = false;

    protected $guarded = [];
}
