<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const UNIQUE_KEYS = [
        ['personas_autorizadas', ['persona_autorizada_id', 'paciente_rut'], 'pa_identity_owner_unique'],
        ['fichas_pacientes', ['ficha_id', 'paciente_rut'], 'ficha_identity_patient_unique'],
        ['ingresos_pacientes', ['ingreso_id', 'paciente_rut', 'sede_id'], 'intake_patient_site_unique'],
        ['ingresos_pacientes', ['ingreso_id', 'sede_id'], 'intake_site_unique'],
        ['consultas_medicas', ['consulta_id', 'ingreso_id', 'sede_id'], 'consultation_intake_site_unique'],
        ['tratamientos', ['tratamiento_id', 'paciente_rut'], 'treatment_patient_unique'],
        ['recetas', ['receta_id', 'paciente_rut', 'sede_id'], 'prescription_patient_site_unique'],
        ['remesa_detalle', ['remesa_detalle_id', 'remesa_id'], 'remesa_detail_parent_unique'],
    ];

    private const FOREIGN_KEYS = [
        ['productos', ['unidad_base_inventario_id'], 'unidades_medida', ['unidad_medida_id'], 'productos_unidad_base_fk'],
        ['alertas', ['responsable_rut'], 'usuarios', ['rut'], 'alertas_responsable_fk'],
        ['alertas', ['reconocida_por_rut'], 'usuarios', ['rut'], 'alertas_reconocida_por_fk'],
        ['historial_alertas', ['movimiento_id'], 'movimientos_inventario', ['movimiento_id'], 'historial_alertas_movimiento_fk'],
        ['solicitudes_reposicion', ['usuario_autoriza_rut'], 'usuarios', ['rut'], 'solicitudes_reposicion_autorizador_fk'],
        ['solicitud_reposicion_detalle', ['ubicacion_destino_id'], 'ubicaciones', ['ubicacion_id'], 'solicitud_reposicion_ubicacion_destino_fk'],
        ['remesas', ['usuario_verifica_rut'], 'usuarios', ['rut'], 'remesas_verificador_fk'],
        ['remesas', ['usuario_autoriza_sin_solicitud_rut'], 'usuarios', ['rut'], 'remesas_autorizador_sin_solicitud_fk'],
        ['remesa_detalle', ['lote_id'], 'lotes', ['lote_id'], 'remesa_detalle_lote_fk'],
        ['remesa_detalle', ['ubicacion_destino_id'], 'ubicaciones', ['ubicacion_id'], 'remesa_detalle_ubicacion_destino_fk'],
        ['documentos_remesa', ['remesa_id'], 'remesas', ['remesa_id'], 'documentos_remesa_remesa_fk'],
        ['documentos_remesa', ['usuario_rut'], 'usuarios', ['rut'], 'documentos_remesa_usuario_fk'],
        ['resoluciones_recepcion', ['remesa_id'], 'remesas', ['remesa_id'], 'resoluciones_recepcion_remesa_fk'],
        ['resoluciones_recepcion', ['usuario_rut'], 'usuarios', ['rut'], 'resoluciones_recepcion_usuario_fk'],
        ['resoluciones_recepcion', ['movimiento_id'], 'movimientos_inventario', ['movimiento_id'], 'resoluciones_recepcion_movimiento_fk'],
        ['consultas_medicas', ['ingreso_id', 'sede_id'], 'ingresos_pacientes', ['ingreso_id', 'sede_id'], 'consultas_ingreso_site_fk'],
        ['antecedentes_pacientes', ['ingreso_id', 'paciente_rut', 'sede_id'], 'ingresos_pacientes', ['ingreso_id', 'paciente_rut', 'sede_id'], 'antecedentes_ingreso_patient_site_fk'],
        ['recetas', ['ficha_id', 'paciente_rut'], 'fichas_pacientes', ['ficha_id', 'paciente_rut'], 'recetas_ficha_patient_fk'],
        ['recetas', ['ingreso_id', 'paciente_rut', 'sede_id'], 'ingresos_pacientes', ['ingreso_id', 'paciente_rut', 'sede_id'], 'recetas_ingreso_patient_site_fk'],
        ['recetas', ['consulta_id', 'ingreso_id', 'sede_id'], 'consultas_medicas', ['consulta_id', 'ingreso_id', 'sede_id'], 'recetas_consulta_ingreso_site_fk'],
        ['recetas', ['tratamiento_id', 'paciente_rut'], 'tratamientos', ['tratamiento_id', 'paciente_rut'], 'recetas_treatment_patient_fk'],
        ['entregas', ['ficha_id', 'paciente_rut'], 'fichas_pacientes', ['ficha_id', 'paciente_rut'], 'entregas_ficha_patient_fk'],
        ['entregas', ['receta_id', 'paciente_rut', 'sede_id'], 'recetas', ['receta_id', 'paciente_rut', 'sede_id'], 'entregas_receta_patient_site_fk'],
        ['entregas', ['persona_autorizada_id', 'paciente_rut'], 'personas_autorizadas', ['persona_autorizada_id', 'paciente_rut'], 'entregas_authorized_patient_fk'],
        ['resoluciones_recepcion', ['remesa_detalle_id', 'remesa_id'], 'remesa_detalle', ['remesa_detalle_id', 'remesa_id'], 'resoluciones_recepcion_detail_parent_fk'],
    ];

    public function up(): void
    {
        $this->assertSchemaIsReady();
        $this->assertNoOrphans();
        $this->makeAlertMovementColumnSigned();

        foreach (self::UNIQUE_KEYS as [$table, $columns, $name]) {
            if (! Schema::hasIndex($table, $name)) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->unique($columns, $name));
            }
        }

        foreach (self::FOREIGN_KEYS as [$table, $columns, $referencedTable, $referencedColumns, $name]) {
            if (! Schema::hasForeignKey($table, $columns)) {
                $this->addForeignKey($table, $columns, $referencedTable, $referencedColumns, $name);
            }
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::FOREIGN_KEYS) as [$table, $columns]) {
            if (Schema::hasTable($table) && Schema::hasForeignKey($table, $columns)) {
                $this->dropForeignKey($table, $columns);
            }
        }

        foreach (array_reverse(self::UNIQUE_KEYS) as [$table, $_columns, $name]) {
            if (Schema::hasTable($table) && Schema::hasIndex($table, $name)) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropUnique($name));
            }
        }

        if (Schema::hasColumn('historial_alertas', 'movimiento_id')
            && in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            Schema::table('historial_alertas', fn (Blueprint $blueprint) => $blueprint
                ->unsignedBigInteger('movimiento_id')->nullable()->change());
        }
    }

    private function assertSchemaIsReady(): void
    {
        foreach (self::UNIQUE_KEYS as [$table, $columns]) {
            $this->assertColumnsExist($table, $columns);
        }

        foreach (self::FOREIGN_KEYS as [$table, $columns, $referencedTable, $referencedColumns]) {
            $this->assertColumnsExist($table, $columns);
            $this->assertColumnsExist($referencedTable, $referencedColumns);
        }
    }

    private function assertColumnsExist(string $table, array $columns): void
    {
        if (! Schema::hasTable($table)) {
            throw new RuntimeException("No se puede reforzar la integridad: falta la tabla {$table}.");
        }

        foreach ($columns as $column) {
            if (! Schema::hasColumn($table, $column)) {
                throw new RuntimeException("No se puede reforzar la integridad: falta {$table}.{$column}.");
            }
        }
    }

    private function assertNoOrphans(): void
    {
        foreach (self::FOREIGN_KEYS as [$table, $columns, $referencedTable, $referencedColumns, $name]) {
            $query = DB::table($table.' as source')->leftJoin($referencedTable.' as target', function ($join) use ($columns, $referencedColumns): void {
                foreach ($columns as $index => $column) {
                    $join->on('source.'.$column, '=', 'target.'.$referencedColumns[$index]);
                }
            });

            foreach ($columns as $column) {
                $query->whereNotNull('source.'.$column);
            }

            foreach ($referencedColumns as $column) {
                $query->whereNull('target.'.$column);
            }

            if ($query->exists()) {
                throw new RuntimeException("No se puede crear {$name}: existen registros huérfanos en {$table}.");
            }
        }
    }

    private function makeAlertMovementColumnSigned(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            Schema::table('historial_alertas', fn (Blueprint $blueprint) => $blueprint
                ->bigInteger('movimiento_id')->nullable()->change());
        }
    }

    private function addForeignKey(
        string $table,
        array $columns,
        string $referencedTable,
        array $referencedColumns,
        string $name
    ): void {
        $refreshStockView = $table === 'productos'
            && DB::getDriverName() === 'sqlite'
            && Schema::hasView('vw_stock_producto_ubicacion');

        if ($refreshStockView) {
            DB::statement('DROP VIEW `vw_stock_producto_ubicacion`');
        }

        try {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint
                ->foreign($columns, $name)
                ->references($referencedColumns)
                ->on($referencedTable));
        } finally {
            if ($refreshStockView) {
                $this->refreshStockView();
            }
        }

    }

    private function dropForeignKey(string $table, array $columns): void
    {
        $refreshStockView = $table === 'productos'
            && DB::getDriverName() === 'sqlite'
            && Schema::hasView('vw_stock_producto_ubicacion');

        if ($refreshStockView) {
            DB::statement('DROP VIEW `vw_stock_producto_ubicacion`');
        }

        try {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropForeign($columns));
        } finally {
            if ($refreshStockView) {
                $this->refreshStockView();
            }
        }
    }

    private function refreshStockView(): void
    {
        DB::statement(
            'CREATE VIEW vw_stock_producto_ubicacion AS
            SELECT
                p.producto_id AS producto_id,
                p.nombre AS producto,
                u.sede_id AS sede_id,
                u.ubicacion_id AS ubicacion_id,
                u.nombre AS ubicacion,
                COALESCE(SUM(
                    CASE
                        WHEN l.estado = \'ACTIVO\' AND l.fecha_vencimiento >= CURRENT_DATE
                            THEN COALESCE(i.cantidad, 0)
                        ELSE 0
                    END
                ), 0) AS stock_disponible,
                sm.stock_minimo AS stock_minimo,
                CASE
                    WHEN COALESCE(SUM(
                        CASE
                            WHEN l.estado = \'ACTIVO\' AND l.fecha_vencimiento >= CURRENT_DATE
                                THEN COALESCE(i.cantidad, 0)
                            ELSE 0
                        END
                    ), 0) <= sm.stock_minimo
                        THEN 1
                    ELSE 0
                END AS es_stock_critico
            FROM stock_minimos_ubicacion sm
            INNER JOIN productos p ON p.producto_id = sm.producto_id
            INNER JOIN ubicaciones u ON u.ubicacion_id = sm.ubicacion_id
            LEFT JOIN lotes l ON l.producto_id = sm.producto_id
            LEFT JOIN inventario i
                ON i.lote_id = l.lote_id
                AND i.ubicacion_id = sm.ubicacion_id
            WHERE p.activo = 1
            GROUP BY
                p.producto_id,
                p.nombre,
                u.sede_id,
                u.ubicacion_id,
                u.nombre,
                sm.stock_minimo'
        );
    }
};
