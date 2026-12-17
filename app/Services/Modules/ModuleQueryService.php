<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\Modules;

use App\Services\Sedes\SedeContext;
use App\Support\People\PersonName;
use App\Support\People\Rut;
use Illuminate\Support\Facades\DB;

class ModuleQueryService
{
    public function __construct(private readonly SedeContext $sedeContext) {}

    public function rows(string $module, array $filters, ?int $managementSedeId = null): mixed
    {
        return match ($module) {
            'recetas' => $this->sedeContext->scope(DB::table('recetas'), 'recetas.sede_id')->join('pacientes', 'pacientes.rut', '=', 'recetas.paciente_rut')
                ->join('personal_salud', 'personal_salud.rut', '=', 'recetas.profesional_rut')
                ->orderByDesc('recetas.fecha_registro')->orderByDesc('recetas.receta_id')->limit(100)
                ->get(['recetas.numero_receta', PersonName::expression('pacientes', 'paciente'), PersonName::expression('personal_salud', 'profesional'), 'recetas.tipo_receta', 'recetas.fecha_vencimiento', 'recetas.estado']),
            'programas' => $this->sedeContext->scope(DB::table('programas_salud'))->orderByDesc('programa_id')
                ->get(['nombre', 'descripcion', 'activo']),
            'remesas' => $this->sedeContext->scope(DB::table('remesas'), 'remesas.sede_id')->join('usuarios', 'usuarios.rut', '=', 'remesas.usuario_rut')
                ->orderByDesc('remesas.fecha_recepcion')->orderByDesc('remesas.remesa_id')->limit(100)
                ->get(['remesas.codigo_remesa', 'remesas.origen', 'remesas.fecha_recepcion', PersonName::expression('usuarios', 'responsable')]),
            'personas-autorizadas' => DB::table('personas_autorizadas')->join('pacientes', 'pacientes.rut', '=', 'personas_autorizadas.paciente_rut')
                ->orderByDesc('personas_autorizadas.persona_autorizada_id')
                ->get(['personas_autorizadas.rut', PersonName::expression('personas_autorizadas', 'persona_autorizada'), 'personas_autorizadas.vinculo', PersonName::expression('pacientes', 'paciente'), 'personas_autorizadas.activo']),
            'reportes' => $this->sedeContext->scope(DB::table('movimientos_inventario'), 'movimientos_inventario.sede_id')->join('lotes', 'lotes.lote_id', '=', 'movimientos_inventario.lote_id')
                ->join('productos', 'productos.producto_id', '=', 'lotes.producto_id')
                ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'movimientos_inventario.ubicacion_id')
                ->join('usuarios', 'usuarios.rut', '=', 'movimientos_inventario.usuario_rut')
                ->orderByDesc('movimientos_inventario.fecha_hora')->limit(100)
                ->get([
                    'movimientos_inventario.fecha_hora',
                    'productos.nombre as producto',
                    'lotes.numero_lote',
                    'movimientos_inventario.tipo_movimiento',
                    'movimientos_inventario.cantidad',
                    'movimientos_inventario.cantidad_original',
                    'movimientos_inventario.unidad_ingresada',
                    'movimientos_inventario.factor_conversion',
                    'movimientos_inventario.presentacion_nombre',
                    'ubicaciones.nombre as ubicacion',
                    PersonName::expression('usuarios', 'responsable'),
                ]),
            'administracion' => $this->sedeContext->scope(DB::table('usuarios')
                ->join('personas', 'personas.persona_id', '=', 'usuarios.persona_id')
                ->leftJoin('usuario_rol', 'usuario_rol.usuario_rut', '=', 'usuarios.rut')
                ->leftJoin('roles', 'roles.rol_id', '=', 'usuario_rol.rol_id')
                ->leftJoin('personal_salud', 'personal_salud.usuario_rut', '=', 'usuarios.rut'), 'usuarios.sede_id')
                ->when($managementSedeId !== null, fn ($query) => $query->where('usuarios.sede_id', $managementSedeId))
                ->when($filters['estado'] === 'activo', fn ($query) => $query->where('usuarios.activo', true))
                ->when($filters['estado'] === 'inactivo', fn ($query) => $query->where('usuarios.activo', false))
                ->when($filters['rol_id'], fn ($query, $roleId) => $query->where('roles.rol_id', $roleId))
                ->when($filters['buscar'], function ($query, string $search) {
                    $term = '%'.$search.'%';
                    $query->where(function ($query) use ($search, $term) {
                        $query->where(fn ($rutQuery) => Rut::whereMatches($rutQuery, 'usuarios.rut', $search))
                            ->orWhere('personas.telefono', 'like', $term)
                            ->orWhere('roles.nombre', 'like', $term)
                            ->orWhere(function ($nameQuery) use ($search) {
                                PersonName::whereMatches($nameQuery, 'usuarios', $search);
                            });
                    });
                })
                ->orderByDesc('usuarios.creado_at')->orderByDesc('usuarios.rut')
                ->paginate(app(\App\Support\Pagination\PaginationPageSize::class)->resolve('page'), [
                    'usuarios.rut',
                    'usuarios.public_id',
                    PersonName::expression('usuarios', 'nombre_completo'),
                    'personas.telefono as telefono',
                    'usuarios.activo',
                    'roles.nombre as rol',
                    'roles.activo as rol_activo',
                    'personal_salud.rut as personal_rut',
                    PersonName::expression('personal_salud', 'personal_nombre'),
                ])
                ->withQueryString(),
            'libro-digital' => $this->sedeContext->scope(DB::table('movimientos_controlados'), 'movimientos_controlados.sede_id')
                ->join('lotes', 'lotes.lote_id', '=', 'movimientos_controlados.lote_id')
                ->join('productos', 'productos.producto_id', '=', 'lotes.producto_id')
                ->join('usuarios', 'usuarios.rut', '=', 'movimientos_controlados.usuario_responsable_rut')
                ->orderByDesc('movimientos_controlados.fecha_hora')->orderByDesc('movimientos_controlados.movimiento_controlado_id')->limit(100)
                ->get(['movimientos_controlados.fecha_hora', 'productos.nombre as producto', 'lotes.numero_lote', 'movimientos_controlados.tipo_movimiento', 'movimientos_controlados.cantidad', PersonName::expression('usuarios', 'responsable'), 'movimientos_controlados.firmado']),
            'alertas' => $this->sedeContext->scope(DB::table('alertas'), 'alertas.sede_id')->leftJoin('lotes', 'lotes.lote_id', '=', 'alertas.lote_id')
                ->leftJoin('productos', 'productos.producto_id', '=', 'lotes.producto_id')
                ->leftJoin('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'alertas.ubicacion_id')
                ->where('alertas.atendida', false)->orderByDesc('alertas.fecha_generacion')->orderByDesc('alertas.alerta_id')->limit(100)
                ->get(['alertas.tipo_alerta', 'alertas.mensaje', 'productos.nombre as producto', 'lotes.numero_lote', 'ubicaciones.nombre as ubicacion', 'alertas.fecha_generacion']),
        };
    }
}
