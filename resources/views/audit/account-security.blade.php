@extends('layouts.app')
@section('content')
    <x-page-header title="Seguridad de cuentas" description="Gestiona cuentas bloqueadas y restablece contraseñas cuando sea necesario." />

    <section class="card">
        <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-user-lock text-primary" aria-hidden="true"></i> Cuentas bloqueadas</h2><span class="muted">{{ number_format($accounts->total(), 0, ',', '.') }} cuentas</span></div>
        @if ($accounts->isEmpty())
            <div class="empty-panel"><span class="empty-icon"><i class="fa-solid fa-shield-check" aria-hidden="true"></i></span><h2>No hay cuentas bloqueadas</h2><p>Las cuentas que superen tres contraseñas incorrectas aparecerán aquí.</p></div>
        @else
            <div class="person-card-grid">
                @foreach ($accounts as $account)
                    <article class="person-card">
                        <div class="person-card-header">
                            <div><h3>{{ trim($account->nombre.' '.$account->apellidoPaterno.' '.$account->apellidoMaterno) }}</h3><p>RUT {{ $account->rut }}</p></div>
                            <span class="badge badge-warning">Bloqueada</span>
                        </div>
                        <div class="person-card-meta-row"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i><span>{{ $account->intentos_fallidos }} intentos · bloqueada el {{ \Illuminate\Support\Carbon::parse($account->bloqueada_at)->format('d/m/Y H:i:s') }}</span></div>
                        <div class="person-card-actions">
                            <form action="{{ route('institutional-account-security.activate', $account->public_id) }}" method="post">
                                @csrf @method('patch')
                                <button class="btn btn-primary btn-small" type="submit">Activar cuenta</button>
                            </form>
                        </div>
                        <details class="site-role-permissions">
                            <summary>Cambiar contraseña</summary>
                            <form action="{{ route('institutional-account-security.password', $account->public_id) }}" method="post" class="form-grid">
                                @csrf @method('put')
                                <div class="form-group"><label for="password-{{ $account->public_id }}">Nueva contraseña</label><input class="form-control" id="password-{{ $account->public_id }}" type="password" name="password" minlength="12" required autocomplete="new-password"></div>
                                <div class="form-group"><label for="password-confirmation-{{ $account->public_id }}">Confirmar contraseña</label><input class="form-control" id="password-confirmation-{{ $account->public_id }}" type="password" name="password_confirmation" minlength="12" required autocomplete="new-password"></div>
                                <div class="form-actions"><button class="btn btn-outline btn-small" type="submit">Guardar contraseña</button></div>
                            </form>
                        </details>
                    </article>
                @endforeach
            </div>
            @if ($accounts->hasPages())<div class="card-body"><x-record-pagination :paginator="$accounts" /></div>@endif
        @endif
    </section>

@endsection
