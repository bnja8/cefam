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

    <section class="card">
        <div class="card-header">
            <h2 class="card-title"><i class="fa-solid fa-building text-primary" aria-hidden="true"></i> Sedes registradas</h2>
            <span class="muted">{{ $sedes->count() }} sedes</span>
        </div>
        <div class="card-body">
            <form action="{{ route('sedes.index') }}" method="get" class="form-grid site-filter-grid">
                <div class="form-group"><label for="buscar-sede">Buscar sede</label><input class="form-control" id="buscar-sede" name="buscar" value="{{ $filters['buscar'] ?? '' }}" maxlength="120" placeholder="Nombre de la sede"></div>
                <div class="form-group"><label for="filtrar-region">Región</label><select class="form-control" id="filtrar-region" name="region_id" data-site-filter-region-select><option value="">Todas las regiones</option>@foreach ($regiones as $region)<option value="{{ $region->region_id }}" @selected((string) $selectedRegionId === (string) $region->region_id)>{{ $region->nombre }}</option>@endforeach</select></div>
                <div class="form-group"><label for="filtrar-ciudad">Ciudad</label><select class="form-control" id="filtrar-ciudad" name="ciudad_id" data-site-filter-city-select @disabled(empty($selectedRegionId))><option value="">Todas las ciudades</option>@foreach ($ciudades as $city)<option value="{{ $city->ciudad_id }}" @selected((string) request('ciudad_id') === (string) $city->ciudad_id)>{{ $city->nombre }}</option>@endforeach</select></div>
                <div class="form-actions"><button class="btn btn-primary" type="submit"><i class="fa-solid fa-filter"></i> Filtrar</button><a class="btn btn-outline" href="{{ route('sedes.index') }}">Limpiar</a></div>
            </form>
        </div>
        <div class="table-responsive"><table class="data-table">
            <thead><tr><th>SEDE</th><th>REGIÓN</th><th>CIUDAD</th><th>DIRECCIÓN</th><th>ESTADO</th><th>ACCIÓN</th></tr></thead>
            <tbody>@forelse ($sedes as $sede)
                <tr><td><strong>{{ $sede->nombre }}</strong></td><td>{{ $sede->region ?: '—' }}</td><td>{{ $sede->ciudad ?: '—' }}</td><td>{{ $sede->calle ?: '—' }}</td><td>{{ $sede->activa ? 'Activa' : 'Inactiva' }}</td>
                    <td><div class="table-actions">
                        @if ($isGerencia)
                            <a class="btn btn-primary btn-small" href="{{ $sede->show_url }}">Ver sede</a>
                        @else
                            <a class="btn btn-outline btn-small" href="{{ $sede->show_url }}">Ver sede</a>
                            @if ($canManageSites)<form action="{{ route('sedes.active') }}" method="post">@csrf<input type="hidden" name="sede_id" value="{{ $sede->sede_id }}"><button class="btn btn-outline btn-small" type="submit">Trabajar en esta sede</button></form>@endif
                        @endif
                    </div></td></tr>
            @empty<tr><td colspan="6" class="empty-state">No hay sedes registradas.</td></tr>@endforelse</tbody>
        </table></div>
    </section>

    <script>
        (() => {
            const region = document.querySelector('[data-site-filter-region-select]');
            const city = document.querySelector('[data-site-filter-city-select]');
            if (!region || !city) return;
            region.addEventListener('change', async () => {
                city.replaceChildren(new Option('Todas las ciudades', ''));
                city.disabled = !region.value;
                if (!region.value) return;
                const response = await fetch(`/api/regiones/${encodeURIComponent(region.value)}/ciudades`, {
                    headers: { Accept: 'application/json' },
                });
                if (!response.ok) return;
                for (const item of await response.json()) city.add(new Option(item.nombre, item.ciudad_id));
            });
        })();
    </script>
@endsection
