{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@extends('layouts.app')

@section('content')
    <x-page-header title="Seguridad de cuentas" description="Consulta bloqueos de seguridad y administra su reactivación." />

    <section class="card">
        <div class="card-header">
            <h2 class="card-title"><i class="fa-solid fa-user-lock text-primary" aria-hidden="true"></i> Cuentas bloqueadas</h2>
            <span class="muted">{{ number_format($accounts->total(), 0, ',', '.') }} cuentas</span>
        </div>
        @if (session('status'))
            <div class="alert alert-success" role="status">{{ session('status') }}</div>
        @endif
        @if ($accounts->isEmpty())
            <div class="empty-panel">
                <span class="empty-icon"><i class="fa-solid fa-shield-check" aria-hidden="true"></i></span>
                <h2>No hay cuentas bloqueadas</h2>
                <p>La limitación progresiva de intentos se aplica temporalmente y no genera bloqueos permanentes automáticos.</p>
            </div>
        @else
            <div class="person-card-grid">
                @foreach ($accounts as $account)
                    <article class="person-card">
                        <div class="person-card-header">
                            <div>
                                <h3>{{ trim($account->nombres.' '.$account->apellido_paterno.' '.$account->apellido_materno) }}</h3>
                                <p>RUT {{ $account->rut }}</p>
                            </div>
                            <span class="badge badge-warning">Bloqueo de seguridad</span>
                        </div>
                        <div class="person-card-meta-row">
                            <i class="fa-solid fa-building" aria-hidden="true"></i>
                            <span>{{ $account->sede_nombre ?? 'Cuenta institucional' }}</span>
                        </div>
                        <div class="person-card-meta-row">
                            <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
                            <span>
                                {{ $account->intentos_fallidos }} intentos · bloqueada el
                                {{ \Illuminate\Support\Carbon::parse($account->bloqueada_at)->format('d/m/Y H:i:s') }}
                                · {{ $account->activo ? 'activa' : 'desactivada administrativamente' }}
                            </span>
                        </div>
                        <div class="person-card-actions">
                            <form action="{{ route('institutional-account-security.activate', $account->public_id) }}" method="post">
                                @csrf
                                @method('patch')
                                <button class="btn btn-primary btn-small" type="submit">Reactivar cuenta bloqueada</button>
                            </form>
                        </div>
                        <details class="site-role-permissions">
                            <summary>Restablecer contraseña</summary>
                            <form action="{{ route('institutional-account-security.password', $account->public_id) }}" method="post" class="form-grid">
                                @csrf
                                @method('put')
                                <div class="form-group">
                                    <label for="password-{{ $account->public_id }}">Nueva contraseña</label>
                                    <input class="form-control" id="password-{{ $account->public_id }}" type="password" name="password" minlength="12" maxlength="256" required autocomplete="new-password">
                                </div>
                                <div class="form-group">
                                    <label for="password-confirmation-{{ $account->public_id }}">Confirmar contraseña</label>
                                    <input class="form-control" id="password-confirmation-{{ $account->public_id }}" type="password" name="password_confirmation" minlength="12" maxlength="256" required autocomplete="new-password">
                                </div>
                                <div class="form-actions">
                                    <button class="btn btn-outline btn-small" type="submit">Guardar contraseña</button>
                                </div>
                            </form>
                        </details>
                    </article>
                @endforeach
            </div>
            @if ($accounts->hasPages())
                <div class="card-body"><x-record-pagination :paginator="$accounts" /></div>
            @endif
        @endif
    </section>
@endsection
