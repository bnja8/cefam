<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $role = DB::table('roles')
            ->where('slug', 'admin_sede')
            ->orWhere('nombre', 'admin_sede')
            ->first(['rol_id']);

        if (! $role) {
            return;
        }

        DB::table('roles')->where('rol_id', $role->rol_id)->update([
            'nombre' => 'Administrador de sede',
            'slug' => 'admin_sede',
            'descripcion' => 'Administra usuarios, edificios, boxes y operaciones de su sede',
        ]);
    }

    public function down(): void
    {
        DB::table('roles')->where('slug', 'admin_sede')->update([
            'nombre' => 'admin_sede',
            'descripcion' => 'Administra usuarios y operaciones de su sede',
        ]);
    }
};
