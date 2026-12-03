<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Iniciar sesión | Farmacia Asistencial</title>
    <link rel="icon" type="image/jpeg" href="{{ asset('logo.jpg') }}?v={{ filemtime(public_path('logo.jpg')) }}">
    @unless (app()->environment('testing'))
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    @endunless
</head>
<body class="login-page">
    @php
        $loginCooldownRemaining = session()->has('login_cooldown_until')
            ? max(0, (int) session('login_cooldown_until') - now()->timestamp)
            : 0;
        $loginCooldownClock = sprintf('%02d:%02d', intdiv($loginCooldownRemaining, 60), $loginCooldownRemaining % 60);
    @endphp
    @include('partials.flash')
    <main class="login-card">
        <div class="login-brand"><span class="sidebar-logo-icon"><img src="{{ asset('logo.jpg') }}" alt=""></span><div><strong>Farmacia Asistencial</strong></div></div>
        <h1>Bienvenido</h1>
        <p class="muted">Ingresa con tu cuenta institucional para continuar.</p>
        <form method="post" action="{{ route('login.store') }}" class="stack-form" data-login-form>
            @csrf
            <div class="form-group"><label for="rut">RUT</label><input class="form-control" id="rut" name="rut" value="{{ old('rut') }}" placeholder="12.345.678-9" required autofocus autocomplete="username" data-rut-input aria-describedby="rut-error"><small id="rut-error" class="field-error" data-rut-error aria-live="polite"></small></div>
            <div class="form-group"><label for="password">Contraseña</label><input class="form-control" id="password" type="password" name="password" required autocomplete="current-password"></div>
            <button class="btn btn-primary btn-block" type="submit" data-login-submit data-default-label="Iniciar sesión" @disabled($loginCooldownRemaining > 0)>
                <span data-login-button-label>{{ $loginCooldownRemaining > 0 ? 'Reintentar en '.$loginCooldownClock : 'Iniciar sesión' }}</span>
                <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
            </button>
            @if ($loginCooldownRemaining > 0)
                <p class="login-cooldown" role="status" aria-live="polite" data-login-cooldown data-remaining="{{ $loginCooldownRemaining }}">
                    Podrás volver a intentarlo en {{ $loginCooldownClock }}.
                </p>
            @endif
        </form>
        <p><a href="{{ route('account-recovery.request') }}">¿Cuenta bloqueada? Recupera el acceso por correo</a></p>
        <p class="login-footnote">Acceso exclusivo para personal autorizado.</p>
    </main>
</body>
</html>
