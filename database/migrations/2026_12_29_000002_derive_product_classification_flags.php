<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['es_medicamento', 'es_controlado', 'tipo_producto', 'tipo_control_legal'] as $column) {
            if (! Schema::hasColumn('productos', $column)) {
                throw new RuntimeException("No se pueden derivar las clasificaciones: falta productos.{$column}.");
            }
        }

        $inconsistentMedicineFlag = DB::table('productos')
            ->whereNotNull('es_medicamento')
            ->whereRaw("es_medicamento <> (tipo_producto = 'MEDICAMENTO')")
            ->exists();
        $inconsistentControlFlag = DB::table('productos')
            ->whereRaw('es_controlado <> (tipo_control_legal IS NOT NULL)')
            ->exists();
        $controlTypeOnNonMedicine = DB::table('productos')
            ->whereNotNull('tipo_control_legal')
            ->where('tipo_producto', '<>', 'MEDICAMENTO')
            ->exists();

        if ($inconsistentMedicineFlag || $inconsistentControlFlag || $controlTypeOnNonMedicine) {
            throw new RuntimeException(
                'No se pueden derivar las clasificaciones de productos: resuelve primero las contradicciones entre tipo_producto, es_medicamento, es_controlado y tipo_control_legal.'
            );
        }

        $this->replaceFlagsWithGeneratedColumns();
    }

    public function down(): void
    {
        if (! Schema::hasTable('productos')
            || ! Schema::hasColumn('productos', 'es_medicamento')
            || ! Schema::hasColumn('productos', 'es_controlado')) {
            return;
        }

        DB::statement('ALTER TABLE productos DROP COLUMN es_medicamento');
        DB::statement('ALTER TABLE productos DROP COLUMN es_controlado');

        if (DB::getDriverName() === 'sqlite') {
            DB::statement('ALTER TABLE productos ADD COLUMN es_medicamento BOOLEAN NULL');
            DB::statement('ALTER TABLE productos ADD COLUMN es_controlado BOOLEAN NOT NULL DEFAULT 0');
        } else {
            DB::statement('ALTER TABLE `productos` ADD COLUMN `es_medicamento` TINYINT(1) NULL');
            DB::statement('ALTER TABLE `productos` ADD COLUMN `es_controlado` TINYINT(1) NOT NULL DEFAULT 0');
        }

        DB::table('productos')->update([
            'es_medicamento' => DB::raw("tipo_producto = 'MEDICAMENTO'"),
            'es_controlado' => DB::raw('tipo_control_legal IS NOT NULL'),
        ]);
    }

    private function replaceFlagsWithGeneratedColumns(): void
    {
        DB::statement('ALTER TABLE productos DROP COLUMN es_medicamento');
        DB::statement('ALTER TABLE productos DROP COLUMN es_controlado');

        if (DB::getDriverName() === 'sqlite') {
            DB::statement("ALTER TABLE productos ADD COLUMN es_medicamento BOOLEAN GENERATED ALWAYS AS (tipo_producto = 'MEDICAMENTO') VIRTUAL");
            DB::statement('ALTER TABLE productos ADD COLUMN es_controlado BOOLEAN GENERATED ALWAYS AS (tipo_control_legal IS NOT NULL) VIRTUAL');

            return;
        }

        DB::statement("ALTER TABLE `productos` ADD COLUMN `es_medicamento` TINYINT(1) GENERATED ALWAYS AS (`tipo_producto` = 'MEDICAMENTO') VIRTUAL");
        DB::statement('ALTER TABLE `productos` ADD COLUMN `es_controlado` TINYINT(1) GENERATED ALWAYS AS (`tipo_control_legal` IS NOT NULL) VIRTUAL');
    }
};
