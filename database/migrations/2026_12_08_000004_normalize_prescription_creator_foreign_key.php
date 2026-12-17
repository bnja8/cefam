<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const ORIGINAL_NAME = 'recetas_creado_por_fk';

    private const EXPECTED_NAME = 'recetas_creado_por_rut_foreign';

    public function up(): void
    {
        $this->renameForeignKey(self::ORIGINAL_NAME, self::EXPECTED_NAME);
    }

    public function down(): void
    {
        $this->renameForeignKey(self::EXPECTED_NAME, self::ORIGINAL_NAME);
    }

    private function renameForeignKey(string $from, string $to): void
    {
        if (Schema::getConnection()->getDriverName() !== 'mysql'
            || ! Schema::hasTable('recetas')
            || ! Schema::hasColumn('recetas', 'creado_por_rut')
            || ! Schema::hasForeignKey('recetas', $from)
            || Schema::hasForeignKey('recetas', $to)) {
            return;
        }

        Schema::table('recetas', fn (Blueprint $table) => $table->dropForeign($from));
        Schema::table('recetas', fn (Blueprint $table) => $table
            ->foreign('creado_por_rut', $to)
            ->references('rut')
            ->on('usuarios'));
    }
};
