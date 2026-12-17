{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@extends('layouts.app')
@section('content')
    <x-page-header :title="'Edificios y boxes · '.$sede->nombre" :description="$canManageFacilities ? 'Agrega los edificios de la sede y asigna cada box al edificio que le corresponde.' : 'Consulta los edificios y boxes registrados en este establecimiento.'">
        <x-slot:actions>
            @if ($canManageRoles)<a class="btn btn-outline" href="{{ $sede->roles_url }}">Roles y permisos</a>@endif
            @if ($canManageUsers)<a class="btn btn-outline" href="{{ $sede->users_url }}">Usuarios de la sede</a><a class="btn btn-primary" href="{{ $sede->create_user_url }}">Crear cuenta</a>@endif
            @if ($canManageFacilities)<a class="btn btn-primary" href="{{ $sede->create_building_url }}"><i class="fa-solid fa-plus" aria-hidden="true"></i> Agregar edificio</a>@endif
            @if ($showAllSitesLink)<a class="btn btn-outline" href="{{ $sede->show_url }}">Volver a la sede</a>@endif
        </x-slot:actions>
    </x-page-header>

    <section class="facility-overview" aria-label="Resumen de infraestructura">
        <article class="facility-overview-card">
            <span class="facility-overview-icon" aria-hidden="true"><i class="fa-solid fa-building"></i></span>
            <div><span class="facility-overview-label">Edificios</span><strong>{{ number_format($buildings->count(), 0, ',', '.') }}</strong><small>En esta sede</small></div>
        </article>
        <article class="facility-overview-card facility-overview-card-boxes">
            <span class="facility-overview-icon" aria-hidden="true"><i class="fa-solid fa-door-open"></i></span>
            <div><span class="facility-overview-label">Boxes activos</span><strong>{{ number_format((int) $buildings->sum('total_boxes'), 0, ',', '.') }}</strong><small>Distribuidos por edificio</small></div>
        </article>
    </section>

    <section class="card facility-directory-card">
        <div class="card-header facility-directory-header">
            <div>
                <h2 class="card-title"><i class="fa-solid fa-building text-primary" aria-hidden="true"></i> Edificios de {{ $sede->nombre }}</h2>
                <p>Selecciona un edificio para consultar y administrar sus boxes.</p>
            </div>
            <span class="facility-total-badge">{{ number_format($buildings->count(), 0, ',', '.') }} {{ $buildings->count() === 1 ? 'edificio' : 'edificios' }}</span>
        </div>
        @if ($buildings->isNotEmpty())
            <div class="facility-toolbar" data-facility-search>
                <div class="form-group">
                    <label for="facility-building-search-input">Buscar edificio</label>
                    <input class="form-control" id="facility-building-search-input" type="search" placeholder="Nombre o descripción" autocomplete="off" data-facility-search-input aria-describedby="facility-building-search-status">
                </div>
                <button class="btn btn-outline btn-small" type="button" data-facility-search-clear><i class="fa-solid fa-rotate-left" aria-hidden="true"></i> Limpiar</button>
                <span class="facility-search-status" id="facility-building-search-status" role="status" aria-live="polite" data-facility-search-status>{{ $buildings->count() }} {{ $buildings->count() === 1 ? 'edificio' : 'edificios' }}</span>
            </div>
        @endif
        <div class="facility-building-grid">
            @forelse ($buildings as $building)
                <article class="facility-building-card" data-facility-building-row data-building-search="{{ $building->nombre }} {{ $building->descripcion }}">
                    <div class="facility-building-card-top">
                        <span class="facility-card-icon" aria-hidden="true"><i class="fa-solid fa-building"></i></span>
                        <span class="facility-count-badge">{{ number_format((int) $building->total_boxes, 0, ',', '.') }} {{ (int) $building->total_boxes === 1 ? 'box' : 'boxes' }}</span>
                    </div>
                    <h3>{{ $building->nombre }}</h3>
                    <p class="facility-building-description">{{ $building->descripcion ?: 'Sin descripción registrada.' }}</p>
                    <div class="facility-building-card-footer">
                        <span><i class="fa-solid fa-door-open" aria-hidden="true"></i> Espacios de atención</span>
                        <a class="btn btn-outline btn-small" href="{{ $building->boxes_url }}">Ver boxes <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
                    </div>
                </article>
            @empty
                <div class="empty-panel facility-grid-empty"><span class="empty-icon"><i class="fa-regular fa-building" aria-hidden="true"></i></span><h2>Aún no hay edificios</h2><p>Agrega el primer edificio de esta sede para comenzar a registrar sus boxes.</p></div>
            @endforelse
            @if ($buildings->isNotEmpty())
                <div class="empty-panel facility-grid-empty" data-facility-search-empty hidden><span class="empty-icon"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i></span><h2>No se encontraron edificios</h2><p>Prueba con otro nombre o descripción.</p></div>
            @endif
        </div>
    </section>
@endsection
