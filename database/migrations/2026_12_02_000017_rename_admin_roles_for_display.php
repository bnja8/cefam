<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $legacyRole = DB::table('roles')->where('slug', 'admin_sistema')->first();
        $institutionalRole = DB::table('roles')->where('slug', 'gerencia')->first();
        if ($legacyRole !== null && $institutionalRole !== null && $legacyRole->rol_id !== $institutionalRole->rol_id) {
            foreach (DB::table('usuario_rol')->where('rol_id', $legacyRole->rol_id)->pluck('usuario_rut') as $userRut) {
                DB::table('usuario_rol')->insertOrIgnore([
                    'usuario_rut' => $userRut,
                    'rol_id' => $institutionalRole->rol_id,
                ]);
            }
            DB::table('usuario_rol')->where('rol_id', $legacyRole->rol_id)->delete();
            if (DB::getSchemaBuilder()->hasTable('permission_role')) {
                DB::table('permission_role')->where('rol_id', $legacyRole->rol_id)->delete();
            }
            DB::table('roles')->where('rol_id', $legacyRole->rol_id)->delete();
        } elseif ($legacyRole !== null) {
            DB::table('roles')->where('rol_id', $legacyRole->rol_id)->update([
                'nombre' => 'Gerencia',
                'descripcion' => 'Supervisa la red asistencial y consulta información institucional',
            ]);
        }
        DB::table('roles')->where('slug', 'admin_sede')->update([
            'nombre' => 'Administrador',
            'descripcion' => 'Administra usuarios, edificios, boxes y operaciones de su sede',
        ]);
    }

    public function down(): void
    {
        DB::table('roles')->where('slug', 'admin_sistema')->update(['nombre' => 'admin_sistema']);
        DB::table('roles')->where('slug', 'admin_sede')->update([
            'nombre' => 'Administrador de sede',
        ]);
    }
};
