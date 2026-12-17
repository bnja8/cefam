<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const TENANT_TABLES = [
        'categorias_producto',
        'personal_salud',
        'programas_salud',
        'ubicaciones',
        'carros',
        'usuarios',
        'productos',
        'productos_codigo_barra',
        'solicitudes_reposicion',
        'traspasos_inventario',
        'recetas',
        'remesas',
        'entregas',
        'alertas',
        'movimientos_controlados',
        'movimientos_inventario',
        'solicitudes_ajuste_inventario',
        'solicitudes_ajuste_grupos',
        'kardex_inventario',
        'tratamientos',
        'preparaciones_unidosis',
    ];

    public function up(): void
    {
        $this->createGeographyTables();
        $this->seedGeography();
        $this->createSiteTables();
        $this->ensureSiteTablesUseInnoDb();
        $legacySiteId = $this->ensureLegacySite();
        $refreshStockView = Schema::hasView('vw_stock_producto_ubicacion');
        if ($refreshStockView && DB::getDriverName() === 'sqlite') {
            DB::statement('DROP VIEW `vw_stock_producto_ubicacion`');
        }
        $this->addSiteColumns($legacySiteId);
        $this->configureCatalogUniqueness();
        $this->refreshStockView($refreshStockView);
        $this->seedAdministratorRoles();
    }

    public function down(): void
    {
        foreach (self::TENANT_TABLES as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'sede_id')) {
                Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                    if (Schema::hasForeignKey($tableName, $tableName.'_sede_fk')) {
                        $table->dropForeign($tableName.'_sede_fk');
                    }
                    $table->dropColumn('sede_id');
                });
            }
        }

        Schema::dropIfExists('boxes');
        Schema::dropIfExists('edificios');
        Schema::dropIfExists('sedes');
        Schema::dropIfExists('ciudades');
        Schema::dropIfExists('regiones');
    }

    private function createGeographyTables(): void
    {
        if (! Schema::hasTable('regiones')) {
            Schema::create('regiones', function (Blueprint $table): void {
                $table->engine = 'InnoDB';
                $table->bigInteger('region_id')->autoIncrement();
                $table->string('nombre', 120)->unique('regiones_nombre_unique');
            });
        }

        if (! Schema::hasTable('ciudades')) {
            Schema::create('ciudades', function (Blueprint $table): void {
                $table->engine = 'InnoDB';
                $table->bigInteger('ciudad_id')->autoIncrement();
                $table->bigInteger('region_id');
                $table->string('nombre', 120);
                $table->unique(['region_id', 'nombre'], 'ciudades_region_nombre_unique');
                $table->unique(['ciudad_id', 'region_id'], 'ciudades_id_region_unique');
                $table->foreign('region_id', 'ciudades_region_fk')->references('region_id')->on('regiones');
            });
        }
    }

    private function seedGeography(): void
    {
        $regionsAndCapitals = [
            'Arica y Parinacota' => 'Arica',
            'Tarapacá' => 'Iquique',
            'Antofagasta' => 'Antofagasta',
            'Atacama' => 'Copiapó',
            'Coquimbo' => 'La Serena',
            'Valparaíso' => 'Valparaíso',
            'Metropolitana de Santiago' => 'Santiago',
            'Libertador General Bernardo O’Higgins' => 'Rancagua',
            'Maule' => 'Talca',
            'Ñuble' => 'Chillán',
            'Biobío' => 'Concepción',
            'La Araucanía' => 'Temuco',
            'Los Ríos' => 'Valdivia',
            'Los Lagos' => 'Puerto Montt',
            'Aysén del General Carlos Ibáñez del Campo' => 'Coyhaique',
            'Magallanes y de la Antártica Chilena' => 'Punta Arenas',
        ];

        foreach ($regionsAndCapitals as $regionName => $cityName) {
            DB::table('regiones')->insertOrIgnore(['nombre' => $regionName]);
            $regionId = DB::table('regiones')->where('nombre', $regionName)->value('region_id');
            DB::table('ciudades')->insertOrIgnore([
                'region_id' => $regionId,
                'nombre' => $cityName,
            ]);
        }
    }

    private function createSiteTables(): void
    {
        if (! Schema::hasTable('sedes')) {
            Schema::create('sedes', function (Blueprint $table): void {
                $table->engine = 'InnoDB';
                $table->bigInteger('sede_id')->autoIncrement();
                $table->char('public_id', 36)->nullable()->unique('sedes_public_id_unique');
                $table->string('nombre', 120)->unique('sedes_nombre_unique');
                $table->bigInteger('region_id')->nullable();
                $table->bigInteger('ciudad_id')->nullable();
                $table->string('calle', 180)->nullable();
                $table->boolean('activa')->default(true);
                $table->timestamp('created_at')->nullable();
                $table->timestamp('updated_at')->nullable();
                $table->foreign('region_id', 'sedes_region_fk')->references('region_id')->on('regiones');
                $table->foreign(['ciudad_id', 'region_id'], 'sedes_ciudad_region_fk')
                    ->references(['ciudad_id', 'region_id'])->on('ciudades');
            });
        }

        if (! Schema::hasTable('edificios')) {
            Schema::create('edificios', function (Blueprint $table): void {
                $table->engine = 'InnoDB';
                $table->bigInteger('edificio_id')->autoIncrement();
                $table->bigInteger('sede_id');
                $table->string('nombre', 100);
                $table->string('descripcion', 255)->nullable();
                $table->boolean('activo')->default(true);
                $table->timestamps();
                $table->unique(['sede_id', 'nombre'], 'edificios_sede_nombre_unique');
                $table->foreign('sede_id', 'edificios_sede_fk')->references('sede_id')->on('sedes');
            });
        }

        if (! Schema::hasTable('boxes')) {
            Schema::create('boxes', function (Blueprint $table): void {
                $table->engine = 'InnoDB';
                $table->bigInteger('box_id')->autoIncrement();
                $table->bigInteger('edificio_id');
                $table->string('nombre', 100);
                $table->string('descripcion', 255)->nullable();
                $table->boolean('activo')->default(true);
                $table->timestamps();
                $table->unique(['edificio_id', 'nombre'], 'boxes_edificio_nombre_unique');
                $table->foreign('edificio_id', 'boxes_edificio_fk')->references('edificio_id')->on('edificios');
            });
        }
    }

    private function ensureSiteTablesUseInnoDb(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        foreach (['regiones', 'ciudades', 'sedes', 'edificios', 'boxes'] as $tableName) {
            DB::statement("ALTER TABLE `{$tableName}` ENGINE=InnoDB");
        }

        $foreignKeys = [
            ['ciudades', 'ciudades_region_fk', 'region_id', 'regiones', 'region_id'],
            ['sedes', 'sedes_region_fk', 'region_id', 'regiones', 'region_id'],
            ['edificios', 'edificios_sede_fk', 'sede_id', 'sedes', 'sede_id'],
            ['boxes', 'boxes_edificio_fk', 'edificio_id', 'edificios', 'edificio_id'],
        ];
        foreach ($foreignKeys as [$tableName, $foreignKey, $column, $referencedTable, $referencedColumn]) {
            if (! Schema::hasForeignKey($tableName, $foreignKey)) {
                Schema::table($tableName, function (Blueprint $table) use ($foreignKey, $column, $referencedTable, $referencedColumn): void {
                    $table->foreign($column, $foreignKey)->references($referencedColumn)->on($referencedTable);
                });
            }
        }

        if (! Schema::hasForeignKey('sedes', 'sedes_ciudad_region_fk')) {
            Schema::table('sedes', function (Blueprint $table): void {
                $table->foreign(['ciudad_id', 'region_id'], 'sedes_ciudad_region_fk')
                    ->references(['ciudad_id', 'region_id'])->on('ciudades');
            });
        }
    }

    private function ensureLegacySite(): int
    {
        DB::table('sedes')->insertOrIgnore([
            'public_id' => (string) Str::uuid(),
            'nombre' => 'Sede Principal',
            'activa' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
    }

    private function addSiteColumns(int $legacySiteId): void
    {
        foreach (self::TENANT_TABLES as $tableName) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            if (! Schema::hasColumn($tableName, 'sede_id')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->bigInteger('sede_id')->nullable()->index();
                });
            }

            DB::table($tableName)->whereNull('sede_id')->update(['sede_id' => $legacySiteId]);

            if (! Schema::hasForeignKey($tableName, ['sede_id'])) {
                Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                    $table->foreign('sede_id', $tableName.'_sede_fk')->references('sede_id')->on('sedes');
                });
            }
        }
    }

    private function configureCatalogUniqueness(): void
    {
        foreach ([
            'categorias_producto' => ['nombre'],
            'ubicaciones' => ['nombre'],
            'programas_salud' => ['nombre'],
            'productos' => ['numero_serie'],
            'carros' => ['nombre'],
            'productos_codigo_barra' => ['codigo_barra'],
            'recetas' => ['numero_receta'],
        ] as $tableName => $columns) {
            if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, 'sede_id')) {
                continue;
            }

            foreach (Schema::getIndexes($tableName) as $index) {
                if (($index['unique'] ?? false) && ($index['columns'] ?? []) === $columns) {
                    Schema::table($tableName, fn (Blueprint $table) => $table->dropUnique($index['name']));
                }
            }

            $indexName = $tableName.'_sede_'.implode('_', $columns).'_unique';
            if (! Schema::hasIndex($tableName, $indexName)) {
                Schema::table($tableName, fn (Blueprint $table) => $table->unique(array_merge(['sede_id'], $columns), $indexName));
            }
        }
    }

    private function refreshStockView(bool $viewExists): void
    {
        if (! $viewExists) {
            return;
        }

        if (Schema::hasView('vw_stock_producto_ubicacion')) {
            DB::statement('DROP VIEW `vw_stock_producto_ubicacion`');
        }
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
            INNER JOIN ubicaciones u ON u.ubicacion_id = sm.ubicacion_id AND u.sede_id = p.sede_id
            LEFT JOIN lotes l ON l.producto_id = sm.producto_id
            LEFT JOIN inventario i
                ON i.lote_id = l.lote_id
                AND i.ubicacion_id = sm.ubicacion_id
            WHERE p.activo = 1
            GROUP BY p.producto_id, p.nombre, u.sede_id, u.ubicacion_id, u.nombre, sm.stock_minimo'
        );
    }

    private function seedAdministratorRoles(): void
    {
        if (! Schema::hasTable('roles') || ! Schema::hasTable('usuario_rol')) {
            return;
        }

        $systemRoleId = DB::table('roles')->where(function ($query): void {
            $query->where('nombre', 'admin_sistema')->orWhere('slug', 'admin_sistema');
        })->value('rol_id');
        $legacyRoleId = DB::table('roles')->where('nombre', 'Administrador')->value('rol_id');

        if ($systemRoleId === null && $legacyRoleId !== null) {
            DB::table('roles')->where('rol_id', $legacyRoleId)->update([
                'nombre' => 'admin_sistema',
                'slug' => 'admin_sistema',
                'descripcion' => 'Administra todas las sedes y permisos del sistema',
                'activo' => true,
            ]);
            $systemRoleId = $legacyRoleId;
        }

        if ($systemRoleId !== null && (int) $legacyRoleId === (int) $systemRoleId) {
            DB::table('roles')->where('rol_id', $systemRoleId)->update([
                'nombre' => 'admin_sistema',
                'slug' => 'admin_sistema',
                'descripcion' => 'Administra todas las sedes y permisos del sistema',
                'activo' => true,
            ]);
        }

        if ($systemRoleId === null) {
            $systemRoleId = DB::table('roles')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'nombre' => 'admin_sistema',
                'slug' => 'admin_sistema',
                'descripcion' => 'Administra todas las sedes y permisos del sistema',
                'permissions_initialized' => false,
                'activo' => true,
            ]);
        }
        DB::table('roles')->where('rol_id', $systemRoleId)->update([
            'nombre' => 'admin_sistema',
            'slug' => 'admin_sistema',
            'descripcion' => 'Administra todas las sedes y permisos del sistema',
            'activo' => true,
        ]);

        $siteRoleId = DB::table('roles')->where(function ($query): void {
            $query->where('nombre', 'admin_sede')->orWhere('slug', 'admin_sede');
        })->value('rol_id');
        if ($siteRoleId === null) {
            DB::table('roles')->insertOrIgnore([
                'public_id' => (string) Str::uuid(),
                'nombre' => 'admin_sede',
                'slug' => 'admin_sede',
                'descripcion' => 'Administra usuarios y operaciones de su sede',
                'permissions_initialized' => false,
                'activo' => true,
            ]);
        }
        $siteRoleId = DB::table('roles')->where(function ($query): void {
            $query->where('nombre', 'admin_sede')->orWhere('slug', 'admin_sede');
        })->value('rol_id');
        if ($siteRoleId !== null) {
            DB::table('roles')->where('rol_id', $siteRoleId)->update([
                'nombre' => 'admin_sede',
                'slug' => 'admin_sede',
                'descripcion' => 'Administra usuarios y operaciones de su sede',
                'activo' => true,
            ]);
        }

        if ($legacyRoleId !== null && $systemRoleId !== null && $legacyRoleId !== $systemRoleId) {
            $legacyUsers = DB::table('usuario_rol')->where('rol_id', $legacyRoleId)->pluck('usuario_rut');
            foreach ($legacyUsers as $userRut) {
                DB::table('usuario_rol')->insertOrIgnore(['usuario_rut' => $userRut, 'rol_id' => $systemRoleId]);
            }
            DB::table('usuario_rol')->where('rol_id', $legacyRoleId)->delete();
            if (Schema::hasTable('permission_role')) {
                DB::table('permission_role')->where('rol_id', $legacyRoleId)->delete();
            }
            DB::table('roles')->where('rol_id', $legacyRoleId)->delete();
        }

        if (Schema::hasColumn('usuarios', 'sede_id')) {
            DB::table('usuarios')->whereIn('rut', DB::table('usuario_rol')
                ->where('rol_id', $systemRoleId)->select('usuario_rut'))->update(['sede_id' => null]);
        }
    }
};
