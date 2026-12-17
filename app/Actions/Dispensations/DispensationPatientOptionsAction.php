<?php
// Propósito: Implementa un caso de uso concreto y reutilizable sobre el dominio de la aplicación.

namespace App\Actions\Dispensations;

use App\Services\Sedes\SedeContext;
use App\Support\People\PersonName;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class DispensationPatientOptionsAction
{
    public function patientOptions(
        string $patientPublicId,
        Request $request
    ): JsonResponse
    {
        $patient = DB::table('pacientes')->where('public_id', $patientPublicId)->where('activo', true)->first(['rut']);
        abort_unless($patient, 404);
        $patientRut = (string) $patient->rut;
        $siteId = app(SedeContext::class)->writeSedeId();

        $today = now()->toDateString();
        $recipes = DB::table('recetas')
            ->join('personal_salud', 'personal_salud.rut', '=', 'recetas.profesional_rut')
            ->leftJoin('sedes', 'sedes.sede_id', '=', 'recetas.sede_id')
            ->leftJoin('tratamientos', 'tratamientos.tratamiento_id', '=', 'recetas.tratamiento_id')
            ->where('recetas.paciente_rut', $patientRut)
            ->where('recetas.sede_id', $siteId)
            ->where('recetas.estado', 'VIGENTE')
            ->where('recetas.fecha_vencimiento', '>=', $today)
            ->orderByDesc('recetas.fecha_emision')
            ->get([
                'recetas.receta_id',
                'recetas.numero_receta',
                'recetas.profesional_rut',
                'recetas.fecha_emision',
                'recetas.fecha_vencimiento',
                'recetas.observacion',
                'sedes.nombre as sede_nombre',
                'tratamientos.tratamiento_id',
                'tratamientos.nombre as tratamiento_nombre',
                'tratamientos.fecha_inicio as tratamiento_fecha_inicio',
                'tratamientos.fecha_termino as tratamiento_fecha_termino',
                'tratamientos.estado as tratamiento_estado',
                PersonName::expression('personal_salud', 'profesional'),
            ]);

        $dispensedByProduct = DB::table('entrega_detalle')
            ->join('entregas', 'entregas.entrega_id', '=', 'entrega_detalle.entrega_id')
            ->join('lotes', 'lotes.lote_id', '=', 'entrega_detalle.lote_id')
            ->where('entregas.estado', 'CONFIRMADA')
            ->select('entregas.receta_id', 'lotes.producto_id')
            ->selectRaw('SUM(entrega_detalle.cantidad) as cantidad_dispensada')
            ->groupBy('entregas.receta_id', 'lotes.producto_id');
        $preparedByProduct = DB::table('preparacion_unidosis_detalle')
            ->join('preparaciones_unidosis', 'preparaciones_unidosis.preparacion_id', '=', 'preparacion_unidosis_detalle.preparacion_id')
            ->join('receta_detalle', 'receta_detalle.receta_detalle_id', '=', 'preparacion_unidosis_detalle.receta_detalle_id')
            ->whereIn('preparaciones_unidosis.receta_id', $recipes->pluck('receta_id'))
            ->where('preparaciones_unidosis.estado', '<>', 'ANULADA')
            ->select('preparaciones_unidosis.receta_id', 'receta_detalle.producto_id')
            ->selectRaw('SUM(preparacion_unidosis_detalle.cantidad) as cantidad_preparada')
            ->groupBy('preparaciones_unidosis.receta_id', 'receta_detalle.producto_id');
        $remainingRecipeIds = DB::table('receta_detalle')
            ->join('recetas', 'recetas.receta_id', '=', 'receta_detalle.receta_id')
            ->whereIn('receta_detalle.receta_id', $recipes->pluck('receta_id'))
            ->leftJoinSub(
                $dispensedByProduct,
                'dispensado',
                fn ($join) => $join->on('dispensado.receta_id', '=', 'receta_detalle.receta_id')
                    ->on('dispensado.producto_id', '=', 'receta_detalle.producto_id')
            )
            ->leftJoinSub($preparedByProduct, 'preparado', fn ($join) => $join
                ->on('preparado.receta_id', '=', 'receta_detalle.receta_id')
                ->on('preparado.producto_id', '=', 'receta_detalle.producto_id'))
            ->whereRaw('receta_detalle.cantidad_indicada > COALESCE(dispensado.cantidad_dispensada, 0) + COALESCE(preparado.cantidad_preparada, 0)')
            ->distinct()
            ->pluck('receta_detalle.receta_id')
            ->map(fn ($id) => (string) $id)
            ->all();

        $stockByProduct = DB::table('inventario')
            ->join('lotes', 'lotes.lote_id', '=', 'inventario.lote_id')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'inventario.ubicacion_id')
            ->where('lotes.estado', 'ACTIVO')
            ->where('ubicaciones.tipo', 'VITRINA')
            ->where('inventario.cantidad', '>', 0)
            ->whereDate('lotes.fecha_vencimiento', '>=', $today)
            ->select('lotes.producto_id')
            ->selectRaw('SUM(inventario.cantidad) as stock_disponible')
            ->groupBy('lotes.producto_id');
        app(SedeContext::class)->scope($stockByProduct, 'ubicaciones.sede_id');
        $prescriptionDetails = DB::table('receta_detalle')
            ->join('productos', 'productos.producto_id', '=', 'receta_detalle.producto_id')
            ->leftJoin('unidades_medida', 'unidades_medida.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
            ->leftJoinSub($dispensedByProduct, 'dispensado', fn ($join) => $join
                ->on('dispensado.receta_id', '=', 'receta_detalle.receta_id')
                ->on('dispensado.producto_id', '=', 'receta_detalle.producto_id'))
            ->leftJoinSub($preparedByProduct, 'preparado', fn ($join) => $join
                ->on('preparado.receta_id', '=', 'receta_detalle.receta_id')
                ->on('preparado.producto_id', '=', 'receta_detalle.producto_id'))
            ->leftJoinSub($stockByProduct, 'stock_vitrina', fn ($join) => $join
                ->on('stock_vitrina.producto_id', '=', 'productos.producto_id'))
            ->whereIn('receta_detalle.receta_id', $recipes->pluck('receta_id'))
            ->orderBy('productos.nombre')
            ->get([
                'receta_detalle.receta_id',
                'productos.producto_id',
                'productos.public_id',
                'productos.nombre as producto',
                'productos.imagen_producto',
                'productos.es_controlado',
                'unidades_medida.codigo as unidad_base_codigo',
                'receta_detalle.receta_detalle_id',
                'receta_detalle.cantidad_indicada',
                'receta_detalle.via_administracion',
                'receta_detalle.dosis',
                'receta_detalle.unidades_por_toma',
                'receta_detalle.frecuencia',
                'receta_detalle.horario',
                'receta_detalle.duracion_dias',
                'receta_detalle.es_sos',
                'receta_detalle.indicaciones',
                'receta_detalle.producto_nombre_snapshot',
                'receta_detalle.producto_concentracion_snapshot',
                'receta_detalle.producto_forma_snapshot',
                DB::raw('COALESCE(dispensado.cantidad_dispensada, 0) as cantidad_dispensada'),
                DB::raw('COALESCE(preparado.cantidad_preparada, 0) as cantidad_preparada'),
                DB::raw('COALESCE(stock_vitrina.stock_disponible, 0) as stock_disponible'),
            ])
            ->groupBy('receta_id');

        $activeProgram = DB::table('paciente_programa')
            ->join('programas_salud', 'programas_salud.programa_id', '=', 'paciente_programa.programa_id')
            ->where('paciente_programa.paciente_rut', $patientRut)
            ->where('programas_salud.sede_id', $siteId)
            ->where('paciente_programa.activo', true)
            ->where('programas_salud.activo', true)
            ->whereDate('paciente_programa.fecha_inicio', '<=', now()->toDateString())
            ->where(function ($query) {
                $query->whereNull('paciente_programa.fecha_termino')
                    ->orWhereDate('paciente_programa.fecha_termino', '>=', now()->toDateString());
            })
            ->orderByDesc('paciente_programa.fecha_inicio')
            ->value('programas_salud.nombre');

        $response = [
            'programa_activo' => $activeProgram,
            'recetas' => $recipes->filter(fn ($recipe) => in_array((string) $recipe->receta_id, $remainingRecipeIds, true))
                ->map(function ($recipe) use ($prescriptionDetails) {
                    $details = $prescriptionDetails->get($recipe->receta_id, collect())
                        ->map(function ($detail) {
                            $detail->cantidad_pendiente = max(
                                0,
                                (float) $detail->cantidad_indicada
                                    - (float) $detail->cantidad_dispensada
                                    - (float) $detail->cantidad_preparada
                            );
                            $publicId = (string) $detail->public_id;
                            $detail->fefo_url = $publicId !== ''
                                ? route('dispensations.products.fefo', ['productPublicId' => $publicId])
                                : null;
                            $detail->imagen_url = $detail->imagen_producto
                                ? Storage::disk('public')->url($detail->imagen_producto)
                                : null;
                            unset($detail->imagen_producto);

                            return $detail;
                        })
                        ->values();

                    return [
                        'receta_id' => $recipe->receta_id,
                        'numero_receta' => $recipe->numero_receta,
                        'sede_nombre' => $recipe->sede_nombre,
                        'profesional_rut' => $recipe->profesional_rut,
                        'fecha_emision' => $recipe->fecha_emision,
                        'fecha_vencimiento' => $recipe->fecha_vencimiento,
                        'profesional' => $recipe->profesional,
                        'observacion' => $recipe->observacion,
                        'tratamiento' => $recipe->tratamiento_id ? [
                            'tratamiento_id' => $recipe->tratamiento_id,
                            'nombre' => $recipe->tratamiento_nombre,
                            'fecha_inicio' => $recipe->tratamiento_fecha_inicio,
                            'fecha_termino' => $recipe->tratamiento_fecha_termino,
                            'estado' => $recipe->tratamiento_estado,
                        ] : null,
                        'detalles' => $details,
                    ];
                })
                ->values(),
            'personas_autorizadas' => DB::table('personas_autorizadas')->where('paciente_rut', $patientRut)->where('activo', true)
                ->tap(fn ($query) => PersonName::orderBy($query, 'personas_autorizadas'))
                ->get(['persona_autorizada_id', 'rut', PersonName::expression('personas_autorizadas', 'nombre_completo')]),
        ];
        if ($request->user()?->hasPermission('patients.clinical.view')) {
            $background = DB::table('antecedentes_pacientes')
                ->join('ingresos_pacientes', 'ingresos_pacientes.ingreso_id', '=', 'antecedentes_pacientes.ingreso_id')
                ->where('ingresos_pacientes.paciente_rut', $patientRut)
                ->where('ingresos_pacientes.sede_id', $siteId)
                ->orderByDesc('antecedentes_pacientes.antecedente_id')
                ->first([
                    'antecedentes_pacientes.alergias',
                    'antecedentes_pacientes.medicamentos_habituales',
                    'antecedentes_pacientes.enfermedades_cronicas',
                    'antecedentes_pacientes.medicamentos_ges',
                ]);
            $response['antecedentes_clinicos'] = $background ? [
                'alergias' => $background->alergias,
                'medicamentos_habituales' => $background->medicamentos_habituales,
                'enfermedades_cronicas' => $background->enfermedades_cronicas,
                'medicamentos_ges' => $background->medicamentos_ges,
            ] : null;
        }

        return response()->json($response)->header('Cache-Control', 'no-store, private');
    }
}
