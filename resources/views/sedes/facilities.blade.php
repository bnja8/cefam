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

    <section class="card">
        <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-building text-primary"></i> Edificios de {{ $sede->nombre }}</h2><span class="muted">{{ $buildings->count() }} edificios</span></div>
        @if ($buildings->isNotEmpty())
            <div class="facility-building-search" data-facility-search>
                <div class="form-group">
                    <label for="facility-building-search-input">Buscar edificio</label>
                    <input class="form-control" id="facility-building-search-input" type="search" placeholder="Escribe el nombre o la descripción" autocomplete="off" data-facility-search-input aria-describedby="facility-building-search-status">
                </div>
                <button class="btn btn-outline btn-small" type="button" data-facility-search-clear>Limpiar</button>
                <span class="facility-building-search-status" id="facility-building-search-status" role="status" aria-live="polite" data-facility-search-status>{{ $buildings->count() }} edificios</span>
            </div>
        @endif
        <div class="table-responsive"><table class="data-table">
            <thead><tr><th>Edificio</th><th>Descripción</th><th>Acciones</th></tr></thead>
            <tbody data-facility-building-rows>
                @forelse ($buildings as $building)
                    <tr data-facility-building-row data-building-search="{{ $building->nombre }} {{ $building->descripcion }}">
                        <td><strong>{{ $building->nombre }}</strong></td>
                        <td>{{ $building->descripcion ?: '—' }}</td>
                        <td><a class="btn btn-outline btn-small" href="{{ $building->boxes_url }}"><i class="fa-solid fa-door-open" aria-hidden="true"></i> Boxes</a></td>
                    </tr>
                @empty
                    <tr><td colspan="3"><div class="empty-panel"><span class="empty-icon"><i class="fa-regular fa-building"></i></span><h2>Aún no hay edificios</h2><p>Agrega el primer edificio de esta sede para comenzar a registrar sus boxes.</p></div></td></tr>
                @endforelse
                @if ($buildings->isNotEmpty())
                    <tr data-facility-search-empty hidden><td colspan="3"><div class="empty-panel"><span class="empty-icon"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i></span><h2>No se encontraron edificios</h2><p>Prueba con otro nombre o descripción.</p></div></td></tr>
                @endif
            </tbody>
        </table></div>
    </section>
@endsection
