{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@extends('layouts.app')
@section('content')
    <x-page-header :title="'Boxes · '.$building->nombre" :description="'Boxes registrados para este edificio de la sede '.$sede->nombre.'.'">
        <x-slot:actions><a class="btn btn-outline" href="{{ $backUrl }}"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Volver a edificios</a></x-slot:actions>
    </x-page-header>

    <div class="facility-boxes-layout {{ $canManageFacilities ? '' : 'facility-boxes-readonly' }}">
        <section class="card facility-directory-card">
            <div class="card-header facility-directory-header">
                <div>
                    <h2 class="card-title"><i class="fa-solid fa-door-open text-primary" aria-hidden="true"></i> Espacios de atención</h2>
                    <p>Boxes registrados en {{ $building->nombre }}.</p>
                </div>
                <span class="facility-total-badge">{{ number_format($boxes->count(), 0, ',', '.') }} {{ $boxes->count() === 1 ? 'box' : 'boxes' }}</span>
            </div>
            @if ($boxes->isNotEmpty())
                <div class="facility-toolbar" data-box-search>
                    <div class="form-group">
                        <label for="facility-box-search-input">Buscar box</label>
                        <input class="form-control" id="facility-box-search-input" type="search" placeholder="Nombre o descripción" autocomplete="off" data-facility-search-input aria-describedby="facility-box-search-status">
                    </div>
                    <button class="btn btn-outline btn-small" type="button" data-facility-search-clear><i class="fa-solid fa-rotate-left" aria-hidden="true"></i> Limpiar</button>
                    <span class="facility-search-status" id="facility-box-search-status" role="status" aria-live="polite" data-facility-search-status>{{ $boxes->count() }} {{ $boxes->count() === 1 ? 'box' : 'boxes' }}</span>
                </div>
            @endif
            <div class="facility-box-grid">
                @forelse ($boxes as $box)
                    <article class="facility-box-card" data-facility-box-row data-box-search="{{ $box->nombre }} {{ $box->descripcion }}">
                        <span class="facility-box-icon" aria-hidden="true"><i class="fa-solid fa-door-open"></i></span>
                        <div class="facility-box-copy">
                            <span class="facility-box-kicker">Box de atención</span>
                            <h3>{{ $box->nombre }}</h3>
                            <p>{{ $box->descripcion ?: 'Sin descripción registrada.' }}</p>
                        </div>
                    </article>
                @empty
                    <div class="empty-panel facility-grid-empty"><span class="empty-icon"><i class="fa-solid fa-door-open" aria-hidden="true"></i></span><h2>Este edificio aún no tiene boxes</h2><p>Agrega un box para que quede asociado a {{ $building->nombre }}.</p></div>
                @endforelse
                @if ($boxes->isNotEmpty())
                    <div class="empty-panel facility-grid-empty" data-facility-search-empty hidden><span class="empty-icon"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i></span><h2>No se encontraron boxes</h2><p>Prueba con otro nombre o descripción.</p></div>
                @endif
            </div>
        </section>

    @if ($canManageFacilities)
        <aside class="card facility-create-card">
            <div class="card-header facility-create-header">
                <span class="facility-create-icon" aria-hidden="true"><i class="fa-solid fa-plus"></i></span>
                <div><h2 class="card-title">Agregar box</h2><p>Registra un nuevo espacio en este edificio.</p></div>
            </div>
            <div class="card-body">
                <form action="{{ $storeUrl }}" method="post" class="form-grid facility-create-form">
                    @csrf
                    <div class="form-group"><label>Edificio</label><input class="form-control" value="{{ $building->nombre }}" disabled></div>
                    <div class="form-group"><label for="box-nombre">Nombre del box *</label><input class="form-control" id="box-nombre" name="nombre" value="{{ old('nombre') }}" maxlength="100" placeholder="Ej.: Box 1" required>@error('nombre')<small class="field-error">{{ $message }}</small>@enderror</div>
                    <div class="form-group"><label for="box-descripcion">Descripción</label><input class="form-control" id="box-descripcion" name="descripcion" value="{{ old('descripcion') }}" maxlength="255" placeholder="Ej.: Atención de medicina general">@error('descripcion')<small class="field-error">{{ $message }}</small>@enderror</div>
                    <div class="form-actions"><button class="btn btn-primary" type="submit"><i class="fa-solid fa-plus" aria-hidden="true"></i> Agregar box</button></div>
                </form>
            </div>
        </aside>
    @endif
    </div>
@endsection
