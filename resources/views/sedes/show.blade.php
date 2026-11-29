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

    <section class="card">
        <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-building text-primary" aria-hidden="true"></i> Datos de la sede</h2><span class="badge {{ $site->activa ? 'badge-success' : 'badge-warning' }}">{{ $site->activa ? 'Activa' : 'Inactiva' }}</span></div>
        <div class="card-body form-grid">
            <div><span class="muted">Dirección</span><p><strong>{{ $site->calle ?: 'Sin dirección registrada' }}</strong></p></div>
            <div><span class="muted">Ciudad</span><p><strong>{{ $site->ciudad ?: 'Sin ciudad registrada' }}</strong></p></div>
            <div><span class="muted">Región</span><p><strong>{{ $site->region ?: 'Sin región registrada' }}</strong></p></div>
        </div>
    </section>

    <section class="card">
        <div class="card-header">
            <h2 class="card-title"><i class="fa-solid fa-door-open text-primary" aria-hidden="true"></i> Edificios y boxes</h2>
            @if ($canManageSite && $site->activa)
                <a class="btn btn-outline btn-small" href="{{ $site->facilities_url }}">Administrar infraestructura</a>
            @endif
        </div>
        <div class="person-card-grid">
            @forelse ($buildings as $building)
                <article class="person-card">
                    <div class="person-card-header"><div><h3>{{ $building->nombre }}</h3><p>{{ $building->descripcion ?: 'Sin descripción' }}</p></div><span class="badge">{{ $building->total_boxes }} boxes</span></div>
                    <div class="person-card-details">
                        @forelse ($boxesByBuilding->get($building->edificio_id, collect()) as $box)
                            <span class="badge badge-neutral">{{ $box->nombre }}</span>
                        @empty
                            <span class="muted">Este edificio aún no tiene boxes activos.</span>
                        @endforelse
                    </div>
                    @if ($canManageSite)
                        <div class="person-card-actions"><a class="btn btn-outline btn-small" href="{{ $building->boxes_url }}">Ver boxes</a></div>
                    @endif
                </article>
            @empty
                <div class="empty-panel"><span class="empty-icon"><i class="fa-regular fa-building" aria-hidden="true"></i></span><h2>Sin edificios registrados</h2><p>Los edificios y boxes aparecerán aquí cuando se registren.</p></div>
            @endforelse
        </div>
    </section>

    <section class="card">
        <div class="card-header">
            <h2 class="card-title"><i class="fa-solid fa-user-shield text-primary" aria-hidden="true"></i> Roles y permisos</h2>
            @if ($canManageSite)
                <a class="btn btn-outline btn-small" href="{{ $site->roles_url }}">Administrar roles y permisos</a>
            @endif
        </div>
        <div class="person-card-grid">
            @forelse ($roles as $role)
                <article class="person-card">
                    <div class="person-card-header">
                        <div><h3>{{ $role->nombre }}</h3><p>{{ $role->descripcion ?: 'Sin descripción' }}</p></div>
                        <span class="badge {{ $role->activo ? 'badge-success' : 'badge-warning' }}">{{ $role->activo ? 'Activo' : 'Desactivado' }}</span>
                    </div>
                    <div class="person-card-meta-row"><i class="fa-solid fa-users" aria-hidden="true"></i><span>Cuentas asignadas en esta sede <strong>{{ number_format($role->assigned_users, 0, ',', '.') }}</strong></span></div>
                    <details class="site-role-permissions">
                        <summary>Ver permisos ({{ $role->permission_names->count() }})</summary>
                        @if ($role->permission_names->isNotEmpty())
                            <ul>@foreach ($role->permission_names as $permission)<li>{{ $permission }}</li>@endforeach</ul>
                        @else
                            <p class="muted">Este rol no tiene permisos asignados.</p>
                        @endif
                    </details>
                </article>
            @empty
                <div class="empty-panel"><span class="empty-icon"><i class="fa-solid fa-user-shield" aria-hidden="true"></i></span><h2>Sin roles registrados</h2><p>Los roles de esta sede aparecerán aquí.</p></div>
            @endforelse
        </div>
        @if ($canManageSite && $site->activa)
            <div class="card-body form-actions"><a class="btn btn-primary" href="{{ $site->create_user_url }}">Crear cuenta para esta sede</a><a class="btn btn-outline" href="{{ $site->users_url }}">Ver usuarios y asignaciones</a></div>
        @endif
    </section>
@endsection
