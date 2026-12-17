{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@extends('layouts.app')
@section('content')
    <x-page-header :title="$site->nombre" description="Información del establecimiento, su infraestructura y los roles asignados.">
        <x-slot:actions>
            <a class="btn btn-outline" href="{{ route('sedes.index') }}">Volver a sedes</a>
            @if ($canManageSite && $site->activa)
                <a class="btn btn-outline" href="{{ $site->facilities_url }}">Administrar esta sede</a>
            @endif
            @if ($canEnterAudit && $site->activa)
                <form action="{{ $site->audit_url }}" method="post">
                    @csrf
                    <button class="btn btn-primary" type="submit">Ingresar a sede</button>
                </form>
            @endif
        </x-slot:actions>
    </x-page-header>

    <section class="site-detail-metrics" aria-label="Resumen del establecimiento">
        <article class="site-detail-metric">
            <span class="site-detail-metric-icon" aria-hidden="true"><i class="fa-solid fa-building"></i></span>
            <div><span>Edificios</span><strong>{{ number_format($buildings->count(), 0, ',', '.') }}</strong></div>
        </article>
        <article class="site-detail-metric site-detail-metric-green">
            <span class="site-detail-metric-icon" aria-hidden="true"><i class="fa-solid fa-door-open"></i></span>
            <div><span>Boxes activos</span><strong>{{ number_format((int) $buildings->sum('total_boxes'), 0, ',', '.') }}</strong></div>
        </article>
        <article class="site-detail-metric site-detail-metric-violet">
            <span class="site-detail-metric-icon" aria-hidden="true"><i class="fa-solid fa-user-shield"></i></span>
            <div><span>Roles activos</span><strong>{{ number_format($roles->where('activo', true)->count(), 0, ',', '.') }}</strong></div>
        </article>
        <article class="site-detail-metric site-detail-metric-neutral">
            <span class="site-detail-metric-icon" aria-hidden="true"><i class="fa-solid fa-users"></i></span>
            <div><span>Roles registrados</span><strong>{{ number_format($roles->count(), 0, ',', '.') }}</strong></div>
        </article>
    </section>

    <section class="card site-information-card">
        <div class="card-header site-section-header">
            <div><h2 class="card-title"><i class="fa-solid fa-circle-info text-primary" aria-hidden="true"></i> Datos de la sede</h2><p>Ubicación y estado actual del establecimiento.</p></div>
            <span class="badge {{ $site->activa ? 'badge-success' : 'badge-warning' }}"><span class="site-status-dot" aria-hidden="true"></span>{{ $site->activa ? 'Activa' : 'Inactiva' }}</span>
        </div>
        <div class="site-information-grid">
            <div class="site-information-item">
                <span class="site-information-icon" aria-hidden="true"><i class="fa-solid fa-location-dot"></i></span>
                <div><span>Dirección</span><strong>{{ $site->calle ?: 'Sin dirección registrada' }}</strong></div>
            </div>
            <div class="site-information-item">
                <span class="site-information-icon" aria-hidden="true"><i class="fa-solid fa-city"></i></span>
                <div><span>Ciudad</span><strong>{{ $site->ciudad ?: 'Sin ciudad registrada' }}</strong></div>
            </div>
            <div class="site-information-item">
                <span class="site-information-icon" aria-hidden="true"><i class="fa-solid fa-map"></i></span>
                <div><span>Región</span><strong>{{ $site->region ?: 'Sin región registrada' }}</strong></div>
            </div>
        </div>
    </section>

    <section class="card site-section-card">
        <div class="card-header site-section-header">
            <div><h2 class="card-title"><i class="fa-solid fa-door-open text-primary" aria-hidden="true"></i> Edificios y boxes</h2><p>Infraestructura disponible para la atención en esta sede.</p></div>
            <span class="site-section-count">{{ number_format($buildings->count(), 0, ',', '.') }} {{ $buildings->count() === 1 ? 'edificio' : 'edificios' }}</span>
            @if ($canManageSite && $site->activa)
                <a class="btn btn-outline btn-small" href="{{ $site->facilities_url }}"><i class="fa-solid fa-sliders" aria-hidden="true"></i> Administrar infraestructura</a>
            @endif
        </div>
        <div class="site-building-grid">
            @forelse ($buildings as $building)
                <article class="site-building-card">
                    <div class="site-building-card-top">
                        <span class="site-building-icon" aria-hidden="true"><i class="fa-solid fa-building"></i></span>
                        <span class="site-section-count">{{ number_format((int) $building->total_boxes, 0, ',', '.') }} {{ (int) $building->total_boxes === 1 ? 'box' : 'boxes' }}</span>
                    </div>
                    <h3>{{ $building->nombre }}</h3>
                    <p class="site-building-description">{{ $building->descripcion ?: 'Sin descripción registrada.' }}</p>
                    <div class="site-building-boxes">
                        <span class="site-building-boxes-label">Boxes del edificio</span>
                        <div class="site-building-box-list">
                            @forelse ($boxesByBuilding->get($building->edificio_id, collect()) as $box)
                                <span class="site-building-box-chip">{{ $box->nombre }}</span>
                            @empty
                                <span class="site-building-no-boxes">Este edificio aún no tiene boxes activos.</span>
                            @endforelse
                        </div>
                    </div>
                    @if ($canManageSite)
                        <a class="btn btn-outline btn-small site-building-action" href="{{ $building->boxes_url }}">Ver boxes <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
                    @endif
                </article>
            @empty
                <div class="empty-panel site-grid-empty"><span class="empty-icon"><i class="fa-regular fa-building" aria-hidden="true"></i></span><h2>Sin edificios registrados</h2><p>Los edificios y boxes aparecerán aquí cuando se registren.</p></div>
            @endforelse
        </div>
    </section>

    <section class="card site-section-card">
        <div class="card-header site-section-header">
            <div><h2 class="card-title"><i class="fa-solid fa-user-shield text-primary" aria-hidden="true"></i> Roles y permisos</h2><p>Perfiles de acceso y cuentas asignadas en este establecimiento.</p></div>
            <span class="site-section-count">{{ number_format($roles->count(), 0, ',', '.') }} {{ $roles->count() === 1 ? 'rol' : 'roles' }}</span>
            @if ($canManageSite)
                <a class="btn btn-outline btn-small" href="{{ $site->roles_url }}"><i class="fa-solid fa-sliders" aria-hidden="true"></i> Administrar roles</a>
            @endif
        </div>
        <div class="site-role-grid">
            @forelse ($roles as $role)
                <article class="site-role-card">
                    <div class="site-role-card-heading">
                        <span class="site-role-icon" aria-hidden="true"><i class="fa-solid fa-user-shield"></i></span>
                        <div class="site-role-title"><h3>{{ $role->nombre }}</h3><p>{{ $role->descripcion ?: 'Sin descripción' }}</p></div>
                        <span class="badge {{ $role->activo ? 'badge-success' : 'badge-warning' }}"><span class="site-status-dot" aria-hidden="true"></span>{{ $role->activo ? 'Activo' : 'Desactivado' }}</span>
                    </div>
                    <div class="site-role-account-count"><span><i class="fa-solid fa-users" aria-hidden="true"></i> Cuentas asignadas</span><strong>{{ number_format($role->assigned_users, 0, ',', '.') }}</strong></div>
                    <details class="site-role-permissions">
                        <summary><span>Ver permisos</span><span class="site-permission-count">{{ number_format($role->permission_names->count(), 0, ',', '.') }}</span><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></summary>
                        @if ($role->permission_names->isNotEmpty())
                            <ul>@foreach ($role->permission_names as $permission)<li>{{ $permission }}</li>@endforeach</ul>
                        @else
                            <p class="muted">Este rol no tiene permisos asignados.</p>
                        @endif
                    </details>
                </article>
            @empty
                <div class="empty-panel site-grid-empty"><span class="empty-icon"><i class="fa-solid fa-user-shield" aria-hidden="true"></i></span><h2>Sin roles registrados</h2><p>Los roles de esta sede aparecerán aquí.</p></div>
            @endforelse
        </div>
        @if ($canManageSite && $site->activa)
            <div class="card-body form-actions site-bottom-actions"><a class="btn btn-primary" href="{{ $site->create_user_url }}">Crear cuenta para esta sede</a><a class="btn btn-outline" href="{{ $site->users_url }}">Ver usuarios y asignaciones</a></div>
        @endif
    </section>
@endsection
