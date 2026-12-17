<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CHECK_NAME = 'solicitudes_reposicion_chk_1';

    public function up(): void
    {
        $this->replaceStateConstraint(['PENDIENTE', 'SOLICITADA', 'RECIBIDA_PARCIAL', 'RECIBIDA', 'CANCELADA']);
    }

    public function down(): void
    {
        if (Schema::hasTable('solicitudes_reposicion')
            && DB::table('solicitudes_reposicion')->where('estado', 'RECIBIDA_PARCIAL')->exists()) {
            throw new RuntimeException('No se puede revertir mientras existan solicitudes con recepción parcial.');
        }

        $this->replaceStateConstraint(['PENDIENTE', 'SOLICITADA', 'RECIBIDA', 'CANCELADA']);
    }

    private function replaceStateConstraint(array $states): void
    {
        if (! Schema::hasTable('solicitudes_reposicion')
            || ! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $constraintExists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'solicitudes_reposicion')
            ->where('CONSTRAINT_NAME', self::CHECK_NAME)
            ->where('CONSTRAINT_TYPE', 'CHECK')
            ->exists();
        if ($constraintExists) {
            DB::statement('ALTER TABLE `solicitudes_reposicion` DROP CHECK `'.self::CHECK_NAME.'`');
        }

        $allowedStates = implode(',', array_map(
            fn (string $state): string => "'".str_replace("'", "''", $state)."'",
            $states
        ));
        DB::statement(
            'ALTER TABLE `solicitudes_reposicion` ADD CONSTRAINT `'.self::CHECK_NAME.'` CHECK (`estado` IN ('.$allowedStates.'))'
        );
    }
};
