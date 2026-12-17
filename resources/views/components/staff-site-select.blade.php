@props(['sites', 'currentSiteId', 'withAccount'])
@php($current = $sites->firstWhere('sede_id', $currentSiteId)?->public_id)
<div class="form-group">
    <label for="sede-personal-edit">Sede de asignación *</label>
    <select class="form-control" id="sede-personal-edit" name="sede_public_id" required data-current-site="{{ $current }}">
        <option value="">Selecciona una sede activa</option>
        @foreach ($sites as $site)
            <option value="{{ $site->public_id }}" @selected(old('sede_public_id', $current) === $site->public_id)>{{ $site->nombre }}</option>
        @endforeach
    </select>
    @error('sede_public_id')<small class="field-error">{{ $message }}</small>@enderror
</div>
@if ($withAccount)
    <div class="form-group" data-transfer-role hidden>
        <label for="rol-destino">Rol en la sede de destino *</label>
        <select class="form-control" id="rol-destino" name="rol_destino_id" disabled>
            <option value="">Selecciona un rol</option>
            @foreach ($sites as $site)
                @foreach ($site->roles as $role)
                    <option data-site="{{ $site->public_id }}" value="{{ $role->rol_id }}" @selected(old('rol_destino_id') == $role->rol_id)>{{ $role->nombre }}</option>
                @endforeach
            @endforeach
        </select>
        <small>Se trasladarán la cuenta y su ficha vinculada. El usuario deberá volver a iniciar sesión.</small>
        @error('rol_destino_id')<small class="field-error">{{ $message }}</small>@enderror
    </div>
@endif
