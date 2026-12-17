<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('productos_nombres_comerciales')) {
            Schema::create('productos_nombres_comerciales', function (Blueprint $table): void {
                $table->bigIncrements('nombre_comercial_id');
                $table->bigInteger('producto_id');
                $table->string('nombre', 150);
                $table->string('nombre_normalizado', 150);
                $table->unique(['producto_id', 'nombre_normalizado'], 'productos_nombre_comercial_unique');
                $table->foreign('producto_id', 'productos_nombre_comercial_producto_fk')
                    ->references('producto_id')->on('productos')->cascadeOnDelete();
            });
        }

        if (Schema::hasColumn('productos', 'presentaciones_comerciales')) {
            DB::table('productos')->orderBy('producto_id')->chunkById(250, function ($products): void {
                foreach ($products as $product) {
                    $names = $this->decodeNames($product->presentaciones_comerciales, (int) $product->producto_id);
                    foreach ($names as $name) {
                        $normalizedName = mb_strtolower($name, 'UTF-8');
                        DB::table('productos_nombres_comerciales')->insertOrIgnore([
                            'producto_id' => $product->producto_id,
                            'nombre' => $name,
                            'nombre_normalizado' => $normalizedName,
                        ]);
                    }
                }
            }, 'producto_id', 'producto_id');

            if (DB::getDriverName() === 'sqlite') {
                DB::statement('ALTER TABLE productos DROP COLUMN presentaciones_comerciales');
            } else {
                Schema::table('productos', fn (Blueprint $table) => $table->dropColumn('presentaciones_comerciales'));
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('productos_nombres_comerciales') || ! Schema::hasTable('productos')) {
            return;
        }

        if (! Schema::hasColumn('productos', 'presentaciones_comerciales')) {
            if (DB::getDriverName() === 'sqlite') {
                DB::statement('ALTER TABLE productos ADD COLUMN presentaciones_comerciales JSON NULL');
            } else {
                Schema::table('productos', fn (Blueprint $table) => $table->json('presentaciones_comerciales')->nullable());
            }
        }

        DB::table('productos')->orderBy('producto_id')->chunkById(250, function ($products): void {
            foreach ($products as $product) {
                $names = DB::table('productos_nombres_comerciales')
                    ->where('producto_id', $product->producto_id)
                    ->orderBy('nombre_comercial_id')
                    ->pluck('nombre')
                    ->all();
                DB::table('productos')->where('producto_id', $product->producto_id)->update([
                    'presentaciones_comerciales' => json_encode($names, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                ]);
            }
        }, 'producto_id', 'producto_id');

        Schema::dropIfExists('productos_nombres_comerciales');
    }

    private function decodeNames(?string $encodedNames, int $productId): array
    {
        if ($encodedNames === null || $encodedNames === '') {
            return [];
        }

        try {
            $names = json_decode($encodedNames, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException("No se pueden migrar los nombres comerciales del producto {$productId}: JSON inválido.", previous: $exception);
        }

        if (! is_array($names) || ! array_is_list($names)) {
            throw new RuntimeException("No se pueden migrar los nombres comerciales del producto {$productId}: se esperaba una lista JSON.");
        }

        $normalizedNames = [];
        foreach ($names as $name) {
            if (! is_string($name)) {
                throw new RuntimeException("No se pueden migrar los nombres comerciales del producto {$productId}: todos los valores deben ser texto.");
            }

            $name = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
            if ($name === '') {
                continue;
            }

            $normalized = mb_strtolower($name, 'UTF-8');
            if (isset($normalizedNames[$normalized])) {
                continue;
            }
            $normalizedNames[$normalized] = $name;
        }

        return array_values($normalizedNames);
    }
};
