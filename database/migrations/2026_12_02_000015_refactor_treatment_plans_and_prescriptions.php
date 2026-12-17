<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('tratamientos', 'nombre')
            && Schema::hasColumn('tratamientos', 'estado')
            && Schema::hasColumn('recetas', 'tratamiento_id')
            && Schema::hasTable('tratamiento_medicamentos')
            && Schema::hasTable('tratamiento_indicaciones')
            && Schema::hasTable('tratamiento_seguimientos')
            && Schema::hasColumn('receta_detalle', 'producto_nombre_snapshot')
            && Schema::hasColumn('preparaciones_unidosis', 'receta_id')
            && Schema::hasColumn('preparacion_unidosis_detalle', 'receta_detalle_id')) {
            return;
        }

        Schema::table('tratamientos', function (Blueprint $table): void {
            $table->text('nombre')->nullable();
            $table->string('tipo_tratamiento', 24)->default('SEGUIMIENTO');
            $table->text('objetivo')->nullable();
            $table->bigInteger('ingreso_id')->nullable();
            $table->string('responsable_rut', 12)->nullable();
            $table->string('profesional_rut', 12)->nullable();
            $table->string('frecuencia_seguimiento', 120)->nullable();
            $table->date('proximo_control')->nullable();
            $table->text('observaciones')->nullable();
            $table->string('estado', 20)->default('ACTIVO');
        });

        if (! Schema::hasColumn('tratamientos', 'public_id')) {
            Schema::table('tratamientos', function (Blueprint $table): void {
                $table->char('public_id', 36)->nullable()->unique('tratamientos_public_id_unique');
            });
        }

        foreach (DB::table('tratamientos')->get(['tratamiento_id', 'descripcion', 'activo', 'receta_id']) as $treatment) {
            $recipe = $treatment->receta_id === null
                ? null
                : DB::table('recetas')->where('receta_id', $treatment->receta_id)->first([
                    'ingreso_id',
                    'profesional_rut',
                    'creado_por_rut',
                ]);
            DB::table('tratamientos')->where('tratamiento_id', $treatment->tratamiento_id)->update([
                'public_id' => (string) Str::uuid(),
                'nombre' => mb_substr((string) $treatment->descripcion, 0, 240),
                'objetivo' => $treatment->descripcion,
                'estado' => (bool) $treatment->activo ? 'ACTIVO' : 'FINALIZADO',
                'ingreso_id' => $recipe?->ingreso_id,
                'responsable_rut' => $recipe?->creado_por_rut ?? $recipe?->profesional_rut,
                'profesional_rut' => $recipe?->profesional_rut,
            ]);
        }

        Schema::table('tratamientos', function (Blueprint $table): void {
            $table->index('ingreso_id', 'tratamientos_ingreso_idx');
            $table->foreign('ingreso_id', 'tratamientos_ingreso_fk')->references('ingreso_id')->on('ingresos_pacientes')->nullOnDelete();
            $table->foreign('responsable_rut', 'tratamientos_responsable_fk')->references('rut')->on('usuarios')->nullOnDelete();
            $table->foreign('profesional_rut', 'tratamientos_profesional_fk')->references('rut')->on('personal_salud')->nullOnDelete();
        });

        if (! Schema::hasColumn('recetas', 'tratamiento_id')) {
            Schema::table('recetas', function (Blueprint $table): void {
                $table->bigInteger('tratamiento_id')->nullable()->index('recetas_tratamiento_idx');
            });
        }

        if (Schema::hasColumn('tratamientos', 'receta_id')) {
            foreach (DB::table('tratamientos')->whereNotNull('receta_id')->get(['tratamiento_id', 'receta_id']) as $treatment) {
                DB::table('recetas')->where('receta_id', $treatment->receta_id)->update([
                    'tratamiento_id' => $treatment->tratamiento_id,
                ]);
            }

            Schema::table('recetas', function (Blueprint $table): void {
                $table->foreign('tratamiento_id', 'recetas_tratamiento_fk')
                    ->references('tratamiento_id')
                    ->on('tratamientos')
                    ->nullOnDelete();
            });
            Schema::table('tratamientos', function (Blueprint $table): void {
                if (DB::getDriverName() === 'sqlite') {
                    $table->dropForeign(['receta_id']);
                } else {
                    $table->dropForeign('fk_tratamientos_receta_id');
                }
                $table->dropUnique('tratamientos_receta_id_unique');
                $table->dropColumn('receta_id');
            });
        } else {
            Schema::table('recetas', function (Blueprint $table): void {
                $table->foreign('tratamiento_id', 'recetas_tratamiento_fk')
                    ->references('tratamiento_id')
                    ->on('tratamientos')
                    ->nullOnDelete();
            });
        }

        Schema::create('tratamiento_medicamentos', function (Blueprint $table): void {
            $table->bigInteger('tratamiento_medicamento_id')->autoIncrement();
            $table->bigInteger('tratamiento_id');
            $table->bigInteger('producto_id');
            $table->decimal('unidades_por_toma', 12, 2);
            $table->string('via_administracion', 80)->nullable();
            $table->string('frecuencia', 100);
            $table->string('horario', 50)->nullable();
            $table->date('fecha_inicio')->nullable();
            $table->date('fecha_termino')->nullable();
            $table->text('indicaciones')->nullable();
            $table->timestamps();
            $table->index('tratamiento_id', 'tratamiento_medicamentos_plan_idx');
            $table->foreign('tratamiento_id', 'tratamiento_medicamentos_plan_fk')->references('tratamiento_id')->on('tratamientos')->cascadeOnDelete();
            $table->foreign('producto_id', 'tratamiento_medicamentos_producto_fk')->references('producto_id')->on('productos');
        });

        Schema::create('tratamiento_indicaciones', function (Blueprint $table): void {
            $table->bigInteger('tratamiento_indicacion_id')->autoIncrement();
            $table->bigInteger('tratamiento_id');
            $table->text('indicacion');
            $table->unsignedSmallInteger('orden')->default(0);
            $table->timestamps();
            $table->index('tratamiento_id', 'tratamiento_indicaciones_plan_idx');
            $table->foreign('tratamiento_id', 'tratamiento_indicaciones_plan_fk')->references('tratamiento_id')->on('tratamientos')->cascadeOnDelete();
        });

        Schema::create('tratamiento_seguimientos', function (Blueprint $table): void {
            $table->bigInteger('tratamiento_seguimiento_id')->autoIncrement();
            $table->bigInteger('tratamiento_id');
            $table->string('frecuencia', 120)->nullable();
            $table->date('proximo_control')->nullable();
            $table->text('observaciones')->nullable();
            $table->string('registrado_por_rut', 12);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['tratamiento_id', 'created_at'], 'tratamiento_seguimientos_plan_idx');
            $table->foreign('tratamiento_id', 'tratamiento_seguimientos_plan_fk')->references('tratamiento_id')->on('tratamientos')->cascadeOnDelete();
            $table->foreign('registrado_por_rut', 'tratamiento_seguimientos_usuario_fk')->references('rut')->on('usuarios');
        });

        Schema::table('receta_detalle', function (Blueprint $table): void {
            $table->string('horario', 50)->nullable();
            $table->string('producto_nombre_snapshot', 180)->nullable();
            $table->string('producto_concentracion_snapshot', 100)->nullable();
            $table->string('producto_forma_snapshot', 100)->nullable();
        });

        Schema::table('preparaciones_unidosis', function (Blueprint $table): void {
            $table->bigInteger('receta_id')->nullable()->index('preparaciones_unidosis_receta_idx');
            $table->foreign('receta_id', 'preparaciones_unidosis_receta_fk')->references('receta_id')->on('recetas')->nullOnDelete();
        });

        Schema::table('preparacion_unidosis_detalle', function (Blueprint $table): void {
            $table->bigInteger('receta_detalle_id')->nullable()->index('preparacion_unidosis_receta_detalle_idx');
            $table->foreign('receta_detalle_id', 'preparacion_unidosis_receta_detalle_fk')->references('receta_detalle_id')->on('receta_detalle')->nullOnDelete();
        });
    }

    public function down(): void
    {
        $multipleRecipes = DB::table('recetas')
            ->whereNotNull('tratamiento_id')
            ->select('tratamiento_id')
            ->groupBy('tratamiento_id')
            ->havingRaw('COUNT(*) > 1')
            ->exists();
        if ($multipleRecipes) {
            throw new RuntimeException('No se puede revertir la relación de tratamientos: hay planes vinculados a varias recetas.');
        }

        if (! Schema::hasColumn('tratamientos', 'receta_id')) {
            Schema::table('tratamientos', function (Blueprint $table): void {
                $table->bigInteger('receta_id')->nullable()->unique('tratamientos_receta_id_unique');
                $table->foreign('receta_id', 'fk_tratamientos_receta_id')
                    ->references('receta_id')
                    ->on('recetas')
                    ->nullOnDelete();
            });
            DB::table('recetas')->whereNotNull('tratamiento_id')->orderBy('receta_id')->get(['receta_id', 'tratamiento_id'])
                ->each(fn ($recipe) => DB::table('tratamientos')->where('tratamiento_id', $recipe->tratamiento_id)
                    ->update(['receta_id' => $recipe->receta_id]));
        }

        Schema::table('recetas', function (Blueprint $table): void {
            $table->dropForeign('recetas_tratamiento_fk');
            $table->dropIndex('recetas_tratamiento_idx');
            $table->dropColumn('tratamiento_id');
        });

        Schema::table('preparacion_unidosis_detalle', function (Blueprint $table): void {
            $table->dropForeign('preparacion_unidosis_receta_detalle_fk');
            $table->dropIndex('preparacion_unidosis_receta_detalle_idx');
            $table->dropColumn('receta_detalle_id');
        });
        Schema::table('preparaciones_unidosis', function (Blueprint $table): void {
            $table->dropForeign('preparaciones_unidosis_receta_fk');
            $table->dropIndex('preparaciones_unidosis_receta_idx');
            $table->dropColumn('receta_id');
        });
        Schema::table('receta_detalle', function (Blueprint $table): void {
            $table->dropColumn([
                'horario',
                'producto_nombre_snapshot',
                'producto_concentracion_snapshot',
                'producto_forma_snapshot',
            ]);
        });

        Schema::dropIfExists('tratamiento_seguimientos');
        Schema::dropIfExists('tratamiento_indicaciones');
        Schema::dropIfExists('tratamiento_medicamentos');

        Schema::table('tratamientos', function (Blueprint $table): void {
            $table->dropForeign('tratamientos_ingreso_fk');
            $table->dropForeign('tratamientos_responsable_fk');
            $table->dropForeign('tratamientos_profesional_fk');
            $table->dropIndex('tratamientos_ingreso_idx');
            $table->dropUnique('tratamientos_public_id_unique');
            $table->dropColumn([
                'public_id',
                'nombre',
                'tipo_tratamiento',
                'objetivo',
                'ingreso_id',
                'responsable_rut',
                'profesional_rut',
                'frecuencia_seguimiento',
                'proximo_control',
                'observaciones',
                'estado',
            ]);
        });
    }
};
