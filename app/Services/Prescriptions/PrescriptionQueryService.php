<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\Prescriptions;

use App\Services\Sedes\SedeContext;
use App\Models\Usuario;
use App\Support\People\PersonName;
use App\Support\People\Rut;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;

class PrescriptionQueryService
{
    public function __construct(private readonly SedeContext $sedeContext) {}

    public function patientOptions(
        bool $activeProfessionals,
        ?string $selectedPatientRut = null,
        ?string $selectedProfessionalRut = null
    ): array {
        $activeSedeId = $this->sedeContext->currentSedeId();

        return [
            // Patient records are institution-wide; unlike professionals, they are not filtered by the operating site.
            'hasActivePatients' => DB::table('pacientes')->where('activo', true)->exists(),
            'activeSedeName' => $activeSedeId === null
                ? null
                : DB::table('sedes')->where('sede_id', $activeSedeId)->where('activa', true)->value('nombre'),
            'selectedPatient' => DB::table('pacientes')
                ->where('rut', $selectedPatientRut ?? old('paciente_rut'))
                ->where('activo', true)
                ->first(['rut', 'public_id', PersonName::expression('pacientes', 'nombre_completo')]),
            'selectedProfessionalRut' => $selectedProfessionalRut,
            // Clinical forms must not fall back to the institution-wide staff list when no site is active.
            'professionals' => DB::table('personal_salud')
                ->when(
                    $activeSedeId !== null,
                    fn ($query) => $query->where('sede_id', $activeSedeId),
                    fn ($query) => $query->whereRaw('1 = 0')
                )
                ->when($activeProfessionals, fn ($query) => $query->where('activo', true))
                ->tap(fn ($query) => PersonName::orderBy($query, 'personal_salud'))
                ->get(['rut', PersonName::expression('personal_salud', 'nombre_completo'), 'tipo_profesional']),
        ];
    }

    public function prescriptions(array $filters): mixed
    {
        $activeSiteId = $this->sedeContext->currentSedeId();
        $user = Auth::user();
        $activeSite = $activeSiteId !== null
            && DB::table('sedes')->where('sede_id', $activeSiteId)->where('activa', true)->exists();
        $prescriptionQuery = DB::table('recetas')
            ->when(
                $activeSite,
                fn ($query) => $query->where('recetas.sede_id', $activeSiteId),
                fn ($query) => $activeSiteId === null && $user instanceof Usuario && $user->isSystemAdmin()
                    ? $query
                    : $query->whereRaw('1 = 0')
            );
        $prescriptions = $prescriptionQuery
            ->join('pacientes', 'pacientes.rut', '=', 'recetas.paciente_rut')
            ->join('personal_salud', 'personal_salud.rut', '=', 'recetas.profesional_rut')
            ->leftJoin('tratamientos', 'tratamientos.tratamiento_id', '=', 'recetas.tratamiento_id')
            ->where('recetas.estado_ficha', 'RECIENTE')
            ->where('recetas.fecha_registro', '>', now()->subDays(30))
            ->select(
                'recetas.*',
                'pacientes.rut',
                'tratamientos.nombre as tratamiento_nombre',
                PersonName::expression('pacientes', 'paciente'),
                PersonName::expression('personal_salud', 'profesional')
            )
            ->when($filters['estado'] ?? null, fn ($query, string $status) => $query->where('recetas.estado', $status))
            ->when($filters['tipo_receta'] ?? null, fn ($query, string $type) => $query->where('recetas.tipo_receta', $type))
            ->when($filters['buscar'] ?? null, function ($query, string $search) {
                $term = '%'.$search.'%';
                $query->where(function ($query) use ($term, $search) {
                    $query->where('recetas.numero_receta', 'like', $term)
                        ->orWhere('recetas.estado', 'like', $term)
                        ->orWhere(fn ($rutQuery) => Rut::whereMatches($rutQuery, 'pacientes.rut', $search))
                        ->orWhere(fn ($nameQuery) => PersonName::whereMatches($nameQuery, 'pacientes', $search))
                        ->orWhere(fn ($nameQuery) => PersonName::whereMatches($nameQuery, 'personal_salud', $search));
                });
            })
            ->orderByDesc('recetas.fecha_registro')
            ->orderByDesc('recetas.receta_id')
            ->paginate(app(\App\Support\Pagination\PaginationPageSize::class)->resolve('page'))
            ->withQueryString();
        $prescriptionIds = $prescriptions->getCollection()->pluck('receta_id')->filter()->values()->all();
        $dispensedByProduct = DB::table('entrega_detalle')
            ->join('entregas', 'entregas.entrega_id', '=', 'entrega_detalle.entrega_id')
            ->join('lotes', 'lotes.lote_id', '=', 'entrega_detalle.lote_id')
            ->where('entregas.estado', 'CONFIRMADA')
            ->select('entregas.receta_id', 'lotes.producto_id')
            ->selectRaw('SUM(entrega_detalle.cantidad) as cantidad_dispensada')
            ->groupBy('entregas.receta_id', 'lotes.producto_id');
        $details = DB::table('receta_detalle')
            ->join('productos', 'productos.producto_id', '=', 'receta_detalle.producto_id')
            ->leftJoin('unidades_medida', 'unidades_medida.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
            ->leftJoinSub($dispensedByProduct, 'dispensado', fn ($join) => $join
                ->on('dispensado.receta_id', '=', 'receta_detalle.receta_id')
                ->on('dispensado.producto_id', '=', 'receta_detalle.producto_id'))
            ->when($prescriptionIds !== [], fn ($query) => $query->whereIn('receta_detalle.receta_id', $prescriptionIds))
            ->get([
                'receta_detalle.receta_id',
                'productos.producto_id',
                DB::raw('COALESCE(receta_detalle.producto_nombre_snapshot, productos.nombre) as producto'),
                'receta_detalle.producto_concentracion_snapshot',
                'receta_detalle.producto_forma_snapshot',
                'unidades_medida.codigo as unidad_base_codigo',
                'receta_detalle.via_administracion',
                'receta_detalle.cantidad_indicada',
                'receta_detalle.unidades_por_toma',
                'receta_detalle.duracion_dias',
                'receta_detalle.horario',
                'receta_detalle.es_sos',
                'receta_detalle.dosis',
                'receta_detalle.frecuencia',
                'receta_detalle.indicaciones',
                DB::raw('COALESCE(dispensado.cantidad_dispensada, 0) as cantidad_dispensada'),
            ])->groupBy('receta_id');
        $prescriptions->getCollection()->each(function ($prescription) use ($details) {
            $prescription->medicamentos = $details->get($prescription->receta_id, collect())
                ->each(function ($medicine) {
                    $medicine->cantidad_pendiente = max(0, (float) $medicine->cantidad_indicada - (float) $medicine->cantidad_dispensada);
                    $medicine->estado_dispensacion = $medicine->cantidad_pendiente <= 0.00001
                        ? 'COMPLETA'
                        : ((float) $medicine->cantidad_dispensada > 0 ? 'PARCIAL' : 'PENDIENTE');
                });
        });

        return $prescriptions;
    }

    public function searchProducts(string $term): Collection
    {
        return DB::table('productos')
            ->join('unidades_medida', 'unidades_medida.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
            ->where('productos.activo', true)
            ->where('productos.tipo_producto', 'MEDICAMENTO')
            ->where('productos.nombre', 'like', '%'.$term.'%')
            ->orderBy('productos.nombre')
            ->limit(20)
            ->get([
                'productos.producto_id',
                'productos.nombre',
                'productos.es_controlado',
                'productos.via_administracion',
                'unidades_medida.codigo as unidad_base_codigo',
            ])
            ->map(fn ($product) => [
                'producto_id' => (int) $product->producto_id,
                'nombre' => $product->nombre,
                'es_controlado' => (bool) $product->es_controlado,
                'via_administracion' => $product->via_administracion,
                'unidad_base_codigo' => $product->unidad_base_codigo,
                'detalle' => 'Vía: '.($product->via_administracion ?: 'sin especificar').' · Unidad: '.$product->unidad_base_codigo,
            ])
            ->values();
    }

    public function printable(int $prescriptionId): array
    {
        $prescription = DB::table('recetas')
            ->join('pacientes', 'pacientes.rut', '=', 'recetas.paciente_rut')
            ->join('personal_salud', 'personal_salud.rut', '=', 'recetas.profesional_rut')
            ->leftJoin('sedes', 'sedes.sede_id', '=', 'recetas.sede_id')
            ->leftJoin('tratamientos', 'tratamientos.tratamiento_id', '=', 'recetas.tratamiento_id')
            ->where('recetas.receta_id', $prescriptionId)
            ->first([
                'recetas.*',
                'sedes.nombre as sede_nombre',
                'tratamientos.nombre as tratamiento_nombre',
                'pacientes.rut as paciente_rut',
                PersonName::expression('pacientes', 'paciente'),
                PersonName::expression('personal_salud', 'profesional'),
            ]);
        abort_unless($prescription, 404);

        $details = DB::table('receta_detalle')
            ->join('productos', 'productos.producto_id', '=', 'receta_detalle.producto_id')
            ->leftJoin('unidades_medida', 'unidades_medida.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
            ->where('receta_detalle.receta_id', $prescriptionId)
            ->orderBy('productos.nombre')
            ->get([
                DB::raw('COALESCE(receta_detalle.producto_nombre_snapshot, productos.nombre) as producto'),
                'receta_detalle.producto_concentracion_snapshot',
                'receta_detalle.producto_forma_snapshot',
                'unidades_medida.codigo as unidad_base_codigo',
                'receta_detalle.via_administracion',
                'receta_detalle.cantidad_indicada',
                'receta_detalle.unidades_por_toma',
                'receta_detalle.duracion_dias',
                'receta_detalle.horario',
                'receta_detalle.es_sos',
                'receta_detalle.dosis',
                'receta_detalle.frecuencia',
                'receta_detalle.indicaciones',
            ]);

        return compact('prescription', 'details');
    }
}
