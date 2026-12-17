<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CHECKS = [
        'recetas_consulta_requires_ingreso_check' => '`consulta_id` IS NULL OR `ingreso_id` IS NOT NULL',
        'recetas_ingreso_requires_site_check' => '`ingreso_id` IS NULL OR `sede_id` IS NOT NULL',
    ];

    private const SQLITE_TRIGGERS = [
        'recetas_context_check_insert',
        'recetas_context_check_update',
    ];

    public function up(): void
    {
        $this->assertSchemaReady();
        $this->assertExistingRowsAreValid();

        if (DB::getDriverName() === 'mysql') {
            foreach (self::CHECKS as $name => $expression) {
                if (! $this->mysqlCheckExists($name)) {
                    DB::statement('ALTER TABLE `recetas` ADD CONSTRAINT `'.$name.'` CHECK ('.$expression.')');
                }
            }

            return;
        }

        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared(
                'CREATE TRIGGER IF NOT EXISTS "recetas_context_check_insert" BEFORE INSERT ON "recetas" '
                .'WHEN (NEW."consulta_id" IS NOT NULL AND NEW."ingreso_id" IS NULL) '
                .'OR (NEW."ingreso_id" IS NOT NULL AND NEW."sede_id" IS NULL) '
                .'BEGIN SELECT RAISE(ABORT, \'La receta requiere un contexto clínico completo.\'); END'
            );
            DB::unprepared(
                'CREATE TRIGGER IF NOT EXISTS "recetas_context_check_update" '
                .'BEFORE UPDATE OF "consulta_id", "ingreso_id", "sede_id" ON "recetas" '
                .'WHEN (NEW."consulta_id" IS NOT NULL AND NEW."ingreso_id" IS NULL) '
                .'OR (NEW."ingreso_id" IS NOT NULL AND NEW."sede_id" IS NULL) '
                .'BEGIN SELECT RAISE(ABORT, \'La receta requiere un contexto clínico completo.\'); END'
            );

            return;
        }

        throw new RuntimeException('La integridad de episodios de recetas solo está implementada para MySQL y SQLite.');
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            foreach (array_keys(self::CHECKS) as $name) {
                if ($this->mysqlCheckExists($name)) {
                    DB::statement('ALTER TABLE `recetas` DROP CHECK `'.$name.'`');
                }
            }

            return;
        }

        if (DB::getDriverName() === 'sqlite') {
            foreach (self::SQLITE_TRIGGERS as $name) {
                DB::unprepared('DROP TRIGGER IF EXISTS "'.$name.'"');
            }
        }
    }

    private function assertSchemaReady(): void
    {
        foreach (['consulta_id', 'ingreso_id', 'sede_id'] as $column) {
            if (! Schema::hasTable('recetas') || ! Schema::hasColumn('recetas', $column)) {
                throw new RuntimeException("No se pueden reforzar episodios de recetas: falta recetas.{$column}.");
            }
        }
    }

    private function assertExistingRowsAreValid(): void
    {
        $invalid = DB::table('recetas')
            ->where(function ($query): void {
                $query->whereNotNull('consulta_id')->whereNull('ingreso_id');
            })
            ->orWhere(function ($query): void {
                $query->whereNotNull('ingreso_id')->whereNull('sede_id');
            })
            ->exists();

        if ($invalid) {
            throw new RuntimeException(
                'No se pueden reforzar episodios de recetas: existen combinaciones parciales que requieren revisión.'
            );
        }
    }

    private function mysqlCheckExists(string $name): bool
    {
        return DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'recetas')
            ->where('CONSTRAINT_NAME', $name)
            ->where('CONSTRAINT_TYPE', 'CHECK')
            ->exists();
    }
};
