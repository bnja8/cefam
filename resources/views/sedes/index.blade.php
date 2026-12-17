{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@extends('layouts.app')
@section('content')
    <x-page-header title="{{ $isGerencia ? 'Red de establecimientos' : 'Administración de sedes' }}" description="{{ $isGerencia ? 'Consulta el estado de los establecimientos y su infraestructura.' : '1. Crea la sede. 2. Asigna su Administrador al crear su cuenta. 3. Registra los edificios y sus boxes' }}">
        <x-slot:actions>
            @if ($canManageSites)
                <a class="btn btn-primary" href="{{ route('sedes.create') }}"><i class="fa-solid fa-plus" aria-hidden="true"></i> Registrar sede</a>
            @elseif ($activeSedeId)
                <a class="btn btn-outline" href="{{ route('facilities.mine') }}">Edificios de la sede consultada</a>
            @endif
        </x-slot:actions>
    </x-page-header>

    <section class="card site-directory-card">
        <div class="card-header site-directory-header">
            <div>
                <h2 class="card-title"><i class="fa-solid fa-building text-primary" aria-hidden="true"></i> Sedes registradas</h2>
                <p>Explora cada establecimiento para consultar sus servicios e infraestructura.</p>
            </div>
            <span class="site-total-badge" data-live-search-count>{{ number_format($sedes->count(), 0, ',', '.') }} {{ $sedes->count() === 1 ? 'sede' : 'sedes' }}</span>
        </div>
        <div class="site-filter-panel">
            <form action="{{ route('sedes.index') }}" method="get" class="form-grid site-filter-grid" data-live-search>
                <div class="form-group"><label for="buscar-sede">Buscar sede</label><input class="form-control" id="buscar-sede" name="buscar" value="{{ $filters['buscar'] ?? '' }}" maxlength="120" placeholder="Nombre de la sede"></div>
                <div class="form-group"><label for="filtrar-region">Región</label><select class="form-control" id="filtrar-region" name="region_id" data-region-select><option value="">Todas las regiones</option>@foreach ($regiones as $region)<option value="{{ $region->region_id }}" data-cities-url="{{ route('facilities.cities', $region->region_id) }}" @selected((string) $selectedRegionId === (string) $region->region_id)>{{ $region->nombre }}</option>@endforeach</select></div>
                <div class="form-group"><label for="filtrar-ciudad">Ciudad</label><select class="form-control" id="filtrar-ciudad" name="ciudad_id" data-city-select @disabled(empty($selectedRegionId))><option value="">Todas las ciudades</option>@foreach ($ciudades as $city)<option value="{{ $city->ciudad_id }}" @selected((string) request('ciudad_id') === (string) $city->ciudad_id)>{{ $city->nombre }}</option>@endforeach</select><small class="field-error" data-city-error role="alert"></small></div>
                <div class="form-actions"><button class="btn btn-primary" type="submit"><i class="fa-solid fa-filter" aria-hidden="true"></i> Filtrar</button><a class="btn btn-outline" href="{{ route('sedes.index') }}">Limpiar</a></div>
            </form>
        </div>
        <div class="site-network-grid searchable-cards">
            @forelse ($sedes as $sede)
                <article class="site-network-card">
                    <div class="site-network-card-heading">
                        <span class="site-network-icon" aria-hidden="true"><i class="fa-solid fa-hospital"></i></span>
                        <span class="badge {{ $sede->activa ? 'badge-success' : 'badge-warning' }}"><span class="site-status-dot" aria-hidden="true"></span>{{ $sede->activa ? 'Activa' : 'Inactiva' }}</span>
                    </div>
                    <h3>{{ $sede->nombre }}</h3>
                    <div class="site-network-details">
                        <span><i class="fa-solid fa-location-dot" aria-hidden="true"></i>{{ $sede->ciudad ?: 'Ciudad sin registrar' }} · {{ $sede->region ?: 'Región sin registrar' }}</span>
                        <span><i class="fa-solid fa-map" aria-hidden="true"></i>{{ $sede->calle ?: 'Dirección sin registrar' }}</span>
                    </div>
                    <div class="site-network-card-actions">
                        @if ($isGerencia)
                            <a class="btn btn-primary btn-small" href="{{ $sede->show_url }}">Ver sede <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
                        @else
                            <a class="btn btn-outline btn-small" href="{{ $sede->show_url }}">Ver sede <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
                            @if ($canManageSites)
                                <form action="{{ route('sedes.active') }}" method="post">@csrf<input type="hidden" name="sede_id" value="{{ $sede->sede_id }}"><button class="btn btn-outline btn-small" type="submit"><i class="fa-solid fa-right-to-bracket" aria-hidden="true"></i> Trabajar en esta sede</button></form>
                            @endif
                        @endif
                    </div>
                </article>
            @empty
                <div class="empty-panel site-network-empty"><span class="empty-icon"><i class="fa-solid fa-building" aria-hidden="true"></i></span><h2>No hay sedes registradas</h2><p>Cuando registres un establecimiento, aparecerá en esta lista.</p></div>
            @endforelse
        </div>
    </section>

@endsection
