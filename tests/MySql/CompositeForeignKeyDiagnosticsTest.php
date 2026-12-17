<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

namespace Tests\MySql;

use Illuminate\Support\Facades\DB;
use Tests\Support\MySqlTestSafety;
use Tests\TestCase;

class CompositeForeignKeyDiagnosticsTest extends TestCase
{
    private const OPTIONAL_PARTIAL_RULES = [
        'entregas_authorized_patient_fk' => 'persona_autorizada_id may be NULL while paciente_rut remains required',
        'entregas_ficha_patient_fk' => 'ficha_id may be NULL while paciente_rut remains required',
        'entregas_receta_patient_site_fk' => 'receta_id is optional; when present it requires a site',
        'adjustment_detail_group_site_fk' => 'grupo_ajuste_id is optional; an ungrouped detail may retain its own site',
        'personal_salud_account_persona_fk' => 'usuario_rut may be NULL while persona_id remains required',
        'recetas_ficha_patient_fk' => 'ficha_id may be NULL while paciente_rut remains required',
        'recetas_consulta_ingreso_fk' => 'ingreso_id may be present without consulta_id; consulta_id requires ingreso_id',
        'recetas_ingreso_patient_site_fk' => 'ingreso_id is optional; when present it requires a site',
        'recetas_treatment_patient_fk' => 'tratamiento_id may be NULL while paciente_rut remains required',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        MySqlTestSafety::assertCurrentConnection();
    }

    public function test_composite_foreign_key_nullability_and_orphan_counts_are_reported(): void
    {
        $columns = DB::table('information_schema.KEY_COLUMN_USAGE')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->whereNotNull('REFERENCED_TABLE_NAME')
            ->orderBy('TABLE_NAME')
            ->orderBy('CONSTRAINT_NAME')
            ->orderBy('ORDINAL_POSITION')
            ->get([
                'CONSTRAINT_NAME as constraint_name',
                'TABLE_NAME as child_table',
                'COLUMN_NAME as child_column',
                'REFERENCED_TABLE_NAME as parent_table',
                'REFERENCED_COLUMN_NAME as parent_column',
            ]);

        $diagnostics = [];
        foreach ($columns->groupBy(static fn (object $key): string => $key->child_table.'|'.$key->constraint_name) as $keys) {
            if ($keys->count() < 2) {
                continue;
            }

            $first = $keys->first();
            $childColumns = $keys->pluck('child_column')->all();
            $parentColumns = $keys->pluck('parent_column')->all();
            $anyNull = implode(' OR ', array_map(
                fn (string $column): string => 'c.'.$this->quoteIdentifier($column).' IS NULL',
                $childColumns
            ));
            $allNull = implode(' AND ', array_map(
                fn (string $column): string => 'c.'.$this->quoteIdentifier($column).' IS NULL',
                $childColumns
            ));
            $complete = implode(' AND ', array_map(
                fn (string $column): string => 'c.'.$this->quoteIdentifier($column).' IS NOT NULL',
                $childColumns
            ));
            $join = implode(' AND ', array_map(
                fn (string $childColumn, string $parentColumn): string =>
                    'c.'.$this->quoteIdentifier($childColumn).' = p.'.$this->quoteIdentifier($parentColumn),
                $childColumns,
                $parentColumns
            ));
            $invalidPartial = $this->invalidPartialPredicate(
                $first->constraint_name,
                $childColumns
            );
            $sql = 'SELECT COUNT(*) AS total_rows, '
                .'COALESCE(SUM(CASE WHEN ('.$anyNull.') THEN 1 ELSE 0 END), 0) AS any_null_rows, '
                .'COALESCE(SUM(CASE WHEN ('.$allNull.') THEN 1 ELSE 0 END), 0) AS all_null_rows, '
                .'COALESCE(SUM(CASE WHEN ('.$complete.') AND p.'.$this->quoteIdentifier($parentColumns[0])
                .' IS NULL THEN 1 ELSE 0 END), 0) AS orphan_rows, '
                .'COALESCE(SUM(CASE WHEN '.$invalidPartial.' THEN 1 ELSE 0 END), 0) AS invalid_partial_rows '
                .'FROM '.$this->quoteIdentifier($first->child_table).' c LEFT JOIN '
                .$this->quoteIdentifier($first->parent_table).' p ON '.$join;
            $counts = DB::selectOne($sql);
            $partialNullRows = (int) $counts->any_null_rows - (int) $counts->all_null_rows;

            $diagnostics[] = [
                'constraint' => $first->constraint_name,
                'child_table' => $first->child_table,
                'parent_table' => $first->parent_table,
                'total' => (int) $counts->total_rows,
                'all_null' => (int) $counts->all_null_rows,
                'partial_null' => $partialNullRows,
                'orphan_complete_key' => (int) $counts->orphan_rows,
                'invalid_partial' => (int) $counts->invalid_partial_rows,
                'partial_null_rule' => self::OPTIONAL_PARTIAL_RULES[$first->constraint_name]
                    ?? 'Partial NULLs are not presumed valid; strict compound links must be complete.',
            ];

            $this->assertSame(0, (int) $counts->orphan_rows, "Orphan rows in {$first->constraint_name}.");
            $this->assertSame(0, (int) $counts->invalid_partial_rows, "Inconsistent partial NULL rows in {$first->constraint_name}.");
            if (! isset(self::OPTIONAL_PARTIAL_RULES[$first->constraint_name])) {
                $this->assertSame(0, $partialNullRows, "Unexpected partial NULL rows in {$first->constraint_name}.");
            }
        }

        fwrite(STDERR, "Composite foreign-key diagnostics:\n".json_encode(
            $diagnostics,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
        ).PHP_EOL);
        $this->assertCount(14, $diagnostics, 'The reference DDL currently declares 14 composite foreign keys.');
    }

    public function test_nullable_site_unique_indexes_do_not_collide_with_a_valid_site_zero(): void
    {
        $this->assertFalse(DB::table('sedes')->where('sede_id', 0)->exists());

        $indexes = [
            'roles' => 'roles_sede_name_null_unique',
            'programas_salud' => 'programas_sede_name_null_unique',
            'ubicaciones' => 'ubicaciones_sede_name_null_unique',
            'carros' => 'carros_sede_name_null_unique',
            'recetas' => 'recetas_sede_number_null_unique',
        ];
        $diagnostics = [];
        foreach ($indexes as $table => $index) {
            $metadata = DB::selectOne(
                'SELECT NON_UNIQUE, EXPRESSION FROM information_schema.STATISTICS '
                .'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? '
                .'AND EXPRESSION IS NOT NULL LIMIT 1',
                [$table, $index]
            );
            $this->assertNotNull($metadata, "Missing functional unique index {$index}.");
            $this->assertSame(0, (int) $metadata->NON_UNIQUE);
            $this->assertStringContainsString('coalesce', strtolower((string) $metadata->EXPRESSION));
            $zeroSiteRows = DB::table($table)->where('sede_id', 0)->count();
            $this->assertSame(0, $zeroSiteRows, "A valid site 0 would collide with the no-site sentinel in {$table}.");
            $diagnostics[$table] = ['index' => $index, 'rows_with_site_zero' => $zeroSiteRows];
        }

        fwrite(STDERR, "Nullable-site sentinel diagnostics:\n".json_encode(
            ['valid_site_zero_exists' => false, 'tables' => $diagnostics],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
        ).PHP_EOL);
    }

    private function invalidPartialPredicate(string $constraint, array $columns): string
    {
        $quoted = array_map(fn (string $column): string => 'c.'.$this->quoteIdentifier($column), $columns);

        return match ($constraint) {
            'recetas_consulta_ingreso_fk' => $quoted[1].' IS NOT NULL AND '.$quoted[0].' IS NULL',
            'recetas_ingreso_patient_site_fk' => $quoted[0].' IS NOT NULL AND '.$quoted[2].' IS NULL',
            'entregas_receta_patient_site_fk' => $quoted[0].' IS NOT NULL AND '.$quoted[2].' IS NULL',
            'adjustment_detail_group_site_fk' => $quoted[0].' IS NOT NULL AND '.$quoted[1].' IS NULL',
            default => '0 = 1',
        };
    }

    private function quoteIdentifier(string $identifier): string
    {
        return '`'.str_replace('`', '``', $identifier).'`';
    }
}
