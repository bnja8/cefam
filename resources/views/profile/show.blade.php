{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@extends('layouts.app')
@section('content')
    <x-page-header title="Mi perfil" description="Consulta los datos de tu cuenta y administra su seguridad.">
        <x-slot:actions>
            <a class="btn btn-outline" href="{{ route('dashboard') }}"><i class="fa-solid fa-arrow-left"></i> Volver al inicio</a>
        </x-slot:actions>
    </x-page-header>

    @if (session('status'))
        <div class="notice notice-success" role="status">{{ session('status') }}</div>
    @endif

    <div class="profile-page-grid">
        <section class="card" aria-labelledby="profile-account-heading">
            <div class="card-header">
                <h2 class="card-title" id="profile-account-heading"><i class="fa-solid fa-user text-primary"></i> Información de la cuenta</h2>
            </div>
            <div class="card-body">
                <div class="profile-identity">
                    <span class="profile-identity-icon" aria-hidden="true"><i class="fa-solid fa-user"></i></span>
                    <div>
                        <strong>{{ $user->nombre_completo }}</strong>
                        <span>{{ $roles->join(' · ') ?: 'Personal CESFAM' }}</span>
                    </div>
                </div>

                <dl class="profile-details">
                    <div><dt>RUT</dt><dd>{{ $user->rut }}</dd></div>
                    <div><dt>Teléfono</dt><dd>{{ $user->telefono ?: 'No registrado' }}</dd></div>
                    <div><dt>Estado de la cuenta</dt><dd><span class="badge {{ $user->activo ? 'badge-success' : 'badge-danger' }}">{{ $user->activo ? 'Activa' : 'Inactiva' }}</span></dd></div>
                    <div><dt>Cuenta creada</dt><dd>{{ $user->creado_at?->format('d/m/Y') ?? 'No disponible' }}</dd></div>
                </dl>
            </div>
        </section>

        <section class="card" aria-labelledby="profile-security-heading">
            <div class="card-header">
                <h2 class="card-title" id="profile-security-heading"><i class="fa-solid fa-shield-halved text-primary"></i> Seguridad</h2>
            </div>
            <div class="card-body">
                <div class="notice notice-info profile-password-note">
                    <i class="fa-solid fa-lock" aria-hidden="true"></i>
                    <span>La contraseña vigente no se puede consultar. Para cambiarla, confirma la actual y crea una nueva de al menos 12 caracteres.</span>
                </div>

                <form action="{{ route('profile.password.update') }}" method="post" class="stack-form">
                    @csrf
                    @method('patch')
                    <div class="form-group">
                        <label for="current_password">Contraseña actual *</label>
                        <input class="form-control" id="current_password" name="current_password" type="password" autocomplete="current-password" maxlength="256" required aria-describedby="current-password-help @if ($errors->has('current_password')) current-password-error @endif" @error('current_password') aria-invalid="true" @enderror>
                        <small id="current-password-help">Confirma la contraseña con la que inicias sesión.</small>
                        @error('current_password')<small class="field-error" id="current-password-error">{{ $message }}</small>@enderror
                    </div>
                    <div class="form-group">
                        <label for="password">Contraseña nueva *</label>
                        <input class="form-control" id="password" name="password" type="password" autocomplete="new-password" minlength="12" maxlength="256" required aria-describedby="new-password-help" @error('password') aria-invalid="true" @enderror>
                        <small id="new-password-help">Usa 12 caracteres o más.</small>
                        @error('password')<small class="field-error" id="new-password-error">{{ $message }}</small>@enderror
                    </div>
                    <div class="form-group">
                        <label for="password_confirmation">Confirmar contraseña nueva *</label>
                        <input class="form-control" id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" minlength="12" maxlength="256" required aria-describedby="password-confirmation-help @if ($errors->has('password_confirmation')) password-confirmation-error @endif" @error('password_confirmation') aria-invalid="true" @enderror>
                        <small id="password-confirmation-help">Vuelve a escribir la contraseña nueva.</small>
                        @error('password_confirmation')<small class="field-error" id="password-confirmation-error">{{ $message }}</small>@enderror
                    </div>
                    <div class="form-actions">
                        <button class="btn btn-primary" type="submit"><i class="fa-solid fa-key" aria-hidden="true"></i> Actualizar contraseña</button>
                    </div>
                </form>
            </div>
        </section>
    </div>
@endsection
