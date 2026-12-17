{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@extends('layouts.app')
@section('content')
    <x-page-header :title="in_array($screen, ['create', 'edit'], true) ? ($screen === 'edit' ? 'Editar programa' : 'Crear programa') : ($screen === 'affiliations' ? 'Afiliaciones de pacientes' : 'Programas de Salud')" description="Programas, vigencias y productos autorizados por paciente">
        <x-slot:actions>
            @if ($screen === 'programs' && $canViewAffiliations)
                <a class="btn btn-outline" href="{{ route('programs.affiliations.index') }}"><i class="fa-solid fa-users"></i> Consultar afiliaciones</a>
            @endif
            @if ($screen === 'programs' && $canCreateProgram)
                <a class="btn btn-primary" href="{{ route('programs.create') }}"><i class="fa-solid fa-folder-plus"></i> Crear programa</a>
            @endif
            @if ($screen === 'affiliations')
                <a class="btn btn-outline" href="{{ route('programs.index') }}">Volver a Programas de Salud</a>
            @endif
        </x-slot:actions>
    </x-page-header>

    @if ($screen === 'programs')
    <section class="card" id="programas-disponibles">
        <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-heart-pulse text-primary"></i> Programas de Salud</h2><span class="muted">{{ number_format($programs->total(), 0, ',', '.') }} resultados</span></div>
        <div class="card-body">
            <form action="{{ route('programs.index') }}" method="get" class="form-grid" data-live-search>
                <div class="form-group"><label for="buscar-programa">Buscar programa</label><input class="form-control" id="buscar-programa" name="buscar_programa" value="{{ $programFilters['buscar_programa'] ?? '' }}" placeholder="Nombre o descripción"></div>
                <div class="form-group"><label for="estado-programa">Estado</label><select class="form-control" id="estado-programa" name="estado_programa"><option value="" @selected(($programFilters['estado_programa'] ?? null) === null)>Todos</option><option value="activo" @selected(($programFilters['estado_programa'] ?? null) === 'activo')>Activo</option><option value="inactivo" @selected(($programFilters['estado_programa'] ?? null) === 'inactivo')>Inactivo</option></select></div>
                <div class="form-actions"><button class="btn btn-primary" type="submit"><i class="fa-solid fa-magnifying-glass"></i> Buscar</button><a class="btn btn-outline" href="{{ route('programs.index') }}">Limpiar</a></div>
            </form>
        </div>
        <div class="person-card-grid">
            @forelse ($programs as $program)
                <x-person-card
                    :name="$program->nombre"
                    :subtitle="'Sede: '.($program->sede ?: 'Sin sede')"
                    :status="!$program->activo ? 'Inactivo' : (!$program->fecha_inicio || !$program->fecha_termino ? 'Pendiente de configurar' : ($program->fecha_inicio > now()->toDateString() ? 'Próximo' : ($program->fecha_termino < now()->toDateString() ? 'Finalizado' : 'Vigente')))"
                    :active="$program->activo && $program->fecha_inicio && $program->fecha_termino && $program->fecha_inicio <= now()->toDateString() && $program->fecha_termino >= now()->toDateString()"
                >
                    <x-slot:details>
                        <div class="person-card-meta-row">
                            <i class="fa-solid fa-align-left" aria-hidden="true"></i>
                            <span>{{ $program->descripcion ?: 'Sin descripción disponible' }}</span>
                        </div>
                        <div class="person-card-meta-row">
                            <i class="fa-solid fa-users" aria-hidden="true"></i>
                            <span>Pacientes activos <strong>{{ $program->pacientes_activos }}</strong></span>
                        </div>
                        <div class="person-card-meta-row">
                            <i class="fa-solid fa-calendar-days" aria-hidden="true"></i>
                            <span>Vigencia
                                <strong>
                                    @if ($program->fecha_inicio && $program->fecha_termino)
                                        {{ \Illuminate\Support\Carbon::parse($program->fecha_inicio)->format('d/m/Y') }} al {{ \Illuminate\Support\Carbon::parse($program->fecha_termino)->format('d/m/Y') }}
                                    @else
                                        Debe configurarse
                                    @endif
                                </strong>
                            </span>
                        </div>
                    </x-slot:details>
                    @if ($canCreateProgram)
                        <x-slot:actions>
                            @if (isset($program->edit_url, $program->toggle_url))
                                <a class="btn btn-outline btn-small" href="{{ $program->edit_url }}">Editar</a>
                                <form action="{{ $program->toggle_url }}" method="post">
                                    @csrf @method('patch')
                                    <button class="btn btn-small {{ $program->activo ? 'btn-outline' : 'btn-primary' }}" type="submit">{{ $program->activo ? 'Desactivar' : 'Activar' }}</button>
                                </form>
                            @else
                                <span class="person-card-unavailable">Acciones no disponibles</span>
                            @endif
                        </x-slot:actions>
                    @endif
                </x-person-card>
            @empty
                <div class="empty-panel" role="status">
                    <span class="empty-icon"><i class="fa-regular fa-folder-open"></i></span>
                    <h2>No se encontraron programas</h2>
                    <p>Prueba con otros términos de búsqueda o filtros.</p>
                </div>
            @endforelse
        </div>
        <x-record-pagination :paginator="$programs" />
    </section>
    @endif

    @if ($screen === 'affiliations')
    <section class="card" id="afiliaciones-recientes">
        <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-users text-primary"></i> Consultar afiliaciones</h2><span class="muted">{{ number_format($enrollments->total(), 0, ',', '.') }} resultados</span></div>
        <div class="card-body">
            <form action="{{ route('programs.affiliations.pagination.search') }}" method="post" class="form-grid" data-live-search>
                @csrf
                <div class="form-group"><label for="buscar-afiliacion">Buscar afiliación</label><input class="form-control" id="buscar-afiliacion" name="buscar_afiliacion" value="{{ $enrollmentFilters['buscar_afiliacion'] ?? '' }}" placeholder="Paciente, RUT, programa o cobertura"></div>
                <div class="form-group"><label for="filtro-programa-afiliacion">Programa</label><select class="form-control" id="filtro-programa-afiliacion" name="programa_id_afiliacion"><option value="">Todos los programas</option>@foreach ($allPrograms as $program)<option value="{{ $program->programa_id }}" @selected((string) ($enrollmentFilters['programa_id_afiliacion'] ?? '') === (string) $program->programa_id)>{{ $program->nombre }}</option>@endforeach</select></div>
                <div class="form-group"><label for="estado-afiliacion">Estado</label><select class="form-control" id="estado-afiliacion" name="estado_afiliacion"><option value="">Todos</option>@foreach (['VIGENTE' => 'Vigente', 'PROGRAMADA' => 'Programada', 'FINALIZADA' => 'Finalizada', 'INACTIVA' => 'Inactiva'] as $value => $label)<option value="{{ $value }}" @selected(($enrollmentFilters['estado_afiliacion'] ?? null) === $value)>{{ $label }}</option>@endforeach</select></div>
                <div class="form-group"><label for="desde-afiliacion">Inicio desde</label><input class="form-control" id="desde-afiliacion" name="desde_afiliacion" type="date" value="{{ $enrollmentFilters['desde_afiliacion'] ?? '' }}"></div>
                <div class="form-group"><label for="hasta-afiliacion">Inicio hasta</label><input class="form-control" id="hasta-afiliacion" name="hasta_afiliacion" type="date" value="{{ $enrollmentFilters['hasta_afiliacion'] ?? '' }}"></div>
                <div class="form-actions"><button class="btn btn-primary" type="submit"><i class="fa-solid fa-magnifying-glass"></i> Buscar</button><a class="btn btn-outline" href="{{ route('programs.affiliations.index') }}">Limpiar</a></div>
            </form>
        </div>
        <div class="person-card-grid">
            @forelse ($enrollments as $enrollment)
                <x-person-card
                    :name="$enrollment->paciente"
                    :subtitle="'RUT '.$enrollment->rut"
                    :status="$enrollment->estado"
                    :active="$enrollment->estado === 'VIGENTE'"
                    :status-class="$enrollment->estado === 'VIGENTE' ? 'badge-success' : ($enrollment->estado === 'INACTIVA' ? 'badge-danger' : 'badge-warning')"
                >
                    <x-slot:details>
                        <div class="person-card-programs">
                            <span class="badge badge-info">{{ $enrollment->programa }}</span>
                        </div>
                        <div class="person-card-meta-row">
                            <i class="fa-solid fa-calendar-days" aria-hidden="true"></i>
                            <span>Inicio <strong>{{ \Illuminate\Support\Carbon::parse($enrollment->fecha_inicio)->format('d/m/Y') }}</strong></span>
                        </div>
                        <div class="person-card-meta-row">
                            <i class="fa-solid fa-calendar-check" aria-hidden="true"></i>
                            <span>Término <strong>{{ $enrollment->fecha_termino ? \Illuminate\Support\Carbon::parse($enrollment->fecha_termino)->format('d/m/Y') : 'Sin término' }}</strong></span>
                        </div>
                        <div class="person-card-meta-row">
                            <i class="fa-solid fa-note-sticky" aria-hidden="true"></i>
                            <span>Cobertura <strong>{{ $enrollment->cobertura ?: '—' }}</strong></span>
                        </div>
                    </x-slot:details>
                </x-person-card>
            @empty
                <div class="empty-panel" role="status">
                    <span class="empty-icon"><i class="fa-regular fa-folder-open"></i></span>
                    <h2>No se encontraron afiliaciones</h2>
                    <p>Prueba con otros términos de búsqueda o filtros.</p>
                </div>
            @endforelse
        </div>
        <x-record-pagination :paginator="$enrollments" />
    </section>
    @endif

        @if (in_array($screen, ['create', 'edit'], true))
        @if ($canCreateProgram)
            <section class="card" id="crear-programa">
                <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-folder-plus text-primary"></i> {{ $screen === 'edit' ? 'Editar programa' : 'Crear programa' }}</h2></div>
                <div class="card-body">
                    <form action="{{ $screen === 'edit' ? $program->update_url : route('programs.store') }}" method="post" class="stack-form" data-program-catalog-form data-products-url="{{ route('api.v1.programs.products') }}">
                        @csrf
                        @if ($screen === 'edit') @method('put') @endif
                        @if ($screen === 'edit')
                            <input type="hidden" name="sede_id" value="{{ $program->sede_id }}">
                            <div class="form-group"><label>Sede</label><p class="form-control-static">{{ $sites->firstWhere('sede_id', $program->sede_id)->nombre ?? 'Sede asociada al programa' }}</p></div>
                        @else
                            <div class="form-group">
                                <label for="programa-sede">Sede *</label>
                                <select class="form-control" id="programa-sede" name="sede_id" required data-program-site>
                                    <option value="">Selecciona una sede</option>
                                    @foreach ($sites as $site)
                                        <option value="{{ $site->sede_id }}" @selected((string) $selectedSiteId === (string) $site->sede_id)>{{ $site->nombre }}</option>
                                    @endforeach
                                </select>
                                @error('sede_id')<small class="field-error">{{ $message }}</small>@enderror
                            </div>
                        @endif
                        <div class="form-group"><label for="programa-nombre">Nombre del programa *</label><input class="form-control" id="programa-nombre" name="nombre" value="{{ old('nombre', $program->nombre ?? '') }}" required maxlength="100" placeholder="Programa cardiovascular"></div>
                        <div class="form-group"><label for="programa-descripcion">Descripción</label><textarea class="form-control" id="programa-descripcion" name="descripcion" rows="3" maxlength="255">{{ old('descripcion', $program->descripcion ?? '') }}</textarea></div>
                        <div class="form-grid">
                            <div class="form-group"><label for="programa-inicio">Vigencia desde *</label><input class="form-control" id="programa-inicio" name="fecha_inicio" type="date" value="{{ old('fecha_inicio', $program->fecha_inicio ?? '') }}" required>@error('fecha_inicio')<small class="field-error">{{ $message }}</small>@enderror</div>
                            <div class="form-group"><label for="programa-termino">Vigencia hasta *</label><input class="form-control" id="programa-termino" name="fecha_termino" type="date" value="{{ old('fecha_termino', $program->fecha_termino ?? '') }}" required>@error('fecha_termino')<small class="field-error">{{ $message }}</small>@enderror</div>
                        </div>
                        <div class="detail-heading">
                            <h3>Productos del programa</h3>
                            <button class="btn btn-outline btn-small" type="button" data-add-program-product><i class="fa-solid fa-plus"></i> Agregar producto</button>
                        </div>
                        <p class="muted">Define el máximo que podrá autorizarse a cada paciente. Las cantidades efectivas se determinan durante la afiliación.</p>
                        @error('productos')<div class="notice notice-warning" role="alert">{{ $message }}</div>@enderror
                        <div class="detail-rows" data-program-product-list>
                            @foreach ($productRows as $index => $row)
                                <div class="detail-row" data-program-product-row>
                                    <div class="form-group">
                                        <label for="program-product-{{ $index }}">Producto *</label>
                                        <select class="form-control" id="program-product-{{ $index }}" name="productos[{{ $index }}][producto_id]" required data-program-product-select @disabled($products->isEmpty())>
                                            <option value="">Selecciona un producto</option>
                                            @foreach ($products as $product)
                                                <option value="{{ $product->producto_id }}" @selected((string) ($row['producto_id'] ?? '') === (string) $product->producto_id)>{{ $product->nombre }}</option>
                                            @endforeach
                                        </select>
                                        @error("productos.$index.producto_id")<small class="field-error">{{ $message }}</small>@enderror
                                    </div>
                                    <div class="form-group">
                                        <label for="program-product-quantity-{{ $index }}">Máximo por paciente *</label>
                                        <input class="form-control" id="program-product-quantity-{{ $index }}" name="productos[{{ $index }}][cantidad_maxima]" type="number" min="0.01" step="0.01" value="{{ $row['cantidad_maxima'] ?? '' }}" required>
                                        @error("productos.$index.cantidad_maxima")<small class="field-error">{{ $message }}</small>@enderror
                                    </div>
                                    <button class="icon-btn" type="button" data-remove-program-product aria-label="Quitar producto"><i class="fa-solid fa-trash"></i></button>
                                </div>
                            @endforeach
                        </div>
                        <template data-program-product-template>
                            <div class="detail-row" data-program-product-row>
                                <div class="form-group">
                                    <label for="program-product-__INDEX__">Producto *</label>
                                    <select class="form-control" id="program-product-__INDEX__" name="productos[__INDEX__][producto_id]" required data-program-product-select disabled>
                                        <option value="">Selecciona un producto</option>
                                    </select>
                                </div>
                                <div class="form-group">
                                    <label for="program-product-quantity-__INDEX__">Máximo por paciente *</label>
                                    <input class="form-control" id="program-product-quantity-__INDEX__" name="productos[__INDEX__][cantidad_maxima]" type="number" min="0.01" step="0.01" required>
                                </div>
                                <button class="icon-btn" type="button" data-remove-program-product aria-label="Quitar producto"><i class="fa-solid fa-trash"></i></button>
                            </div>
                        </template>
                        @if ($products->isEmpty())<small class="muted" data-program-product-hint>Selecciona una sede con productos activos para configurar el catálogo.</small>@endif
                        <button class="btn btn-primary" type="submit"><i class="fa-solid fa-{{ $screen === 'edit' ? 'floppy-disk' : 'plus' }}"></i> {{ $screen === 'edit' ? 'Guardar cambios' : 'Crear programa' }}</button>
                    </form>
                </div>
            </section>
        @endif
        @endif
@endsection
