@extends('layouts.app')
@section('content')
    <x-page-header :title="'Boxes · '.$building->nombre" :description="'Boxes registrados para este edificio de la sede '.$sede->nombre.'.'">
        <x-slot:actions><a class="btn btn-outline" href="{{ $backUrl }}"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Volver a edificios</a></x-slot:actions>
    </x-page-header>

    @if ($canManageFacilities)
    <section class="card">
        <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-door-open text-primary" aria-hidden="true"></i> Agregar box</h2></div>
        <div class="card-body">
            <form action="{{ $storeUrl }}" method="post" class="form-grid">
                @csrf
                <div class="form-group"><label>Edificio</label><input class="form-control" value="{{ $building->nombre }}" disabled></div>
                <div class="form-group"><label for="box-nombre">Nombre del box *</label><input class="form-control" id="box-nombre" name="nombre" value="{{ old('nombre') }}" maxlength="100" placeholder="Ej.: Box 1" required>@error('nombre')<small class="field-error">{{ $message }}</small>@enderror</div>
                <div class="form-group"><label for="box-descripcion">Descripción</label><input class="form-control" id="box-descripcion" name="descripcion" value="{{ old('descripcion') }}" maxlength="255">@error('descripcion')<small class="field-error">{{ $message }}</small>@enderror</div>
                <div class="form-actions"><button class="btn btn-primary" type="submit"><i class="fa-solid fa-plus" aria-hidden="true"></i> Agregar box</button></div>
            </form>
        </div>
    </section>
    @endif

    <section class="card">
        <div class="card-header"><h2 class="card-title">Boxes de {{ $building->nombre }}</h2><span class="muted">{{ $boxes->count() }} boxes</span></div>
        <div class="table-responsive"><table class="data-table">
            <thead><tr><th>Nombre</th><th>Descripción</th></tr></thead>
            <tbody>
                @forelse ($boxes as $box)
                    <tr><td><strong>{{ $box->nombre }}</strong></td><td>{{ $box->descripcion ?: '—' }}</td></tr>
                @empty
                    <tr><td colspan="2"><div class="empty-panel"><span class="empty-icon"><i class="fa-solid fa-door-open"></i></span><h3>Este edificio aún no tiene boxes</h3><p>Agrega un box para que quede asociado a {{ $building->nombre }}.</p></div></td></tr>
                @endforelse
            </tbody>
        </table></div>
    </section>
@endsection
