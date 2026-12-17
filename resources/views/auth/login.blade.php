{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Iniciar sesión | Farmacia Asistencial</title>
    <link rel="icon" type="image/jpeg" href="{{ asset('icono.jpg') }}?v={{ filemtime(public_path('icono.jpg')) }}">
    @include('partials.resource-preloads')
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
    <main class="login-shell" aria-labelledby="login-title">
        <section class="login-institutional" aria-label="Información institucional">
            <div class="login-institutional-header">
                <span class="login-institutional-mark"><img src="{{ asset('icono.jpg') }}" alt="CESFAM"></span>
                <div>
                    <strong>Farmacia Asistencial</strong>
                    <small>CESFAM · Servicio de salud</small>
                </div>
            </div>
            <div class="login-institutional-copy">
                <span class="login-eyebrow">Plataforma institucional</span>
                <h2>Gestión segura de atención y farmacia</h2>
                <p>Accede a los módulos clínicos y administrativos con tu cuenta autorizada.</p>
                <ul>
                    <li><i class="fa-solid fa-shield-halved" aria-hidden="true"></i> Acceso protegido</li>
                    <li><i class="fa-solid fa-user-check" aria-hidden="true"></i> Personal autorizado</li>
                </ul>
            </div>
        </section>
        <section class="login-card">
            <div class="login-card-heading">
                <span class="login-card-icon" aria-hidden="true"><i class="fa-solid fa-user"></i></span>
                <div>
                    <span class="login-card-kicker">Acceso institucional</span>
                    <h1 id="login-title">Iniciar sesión</h1>
                </div>
            </div>
            <p class="muted">Ingresa tus datos para continuar.</p>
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
            <p class="login-recovery"><a class="login-recovery-link" href="{{ route('account-recovery.request') }}"><i class="fa-solid fa-key" aria-hidden="true"></i> ¿Olvidaste tu contraseña?</a></p>
            <p class="login-footnote"><i class="fa-solid fa-lock" aria-hidden="true"></i> Acceso exclusivo para personal autorizado.</p>
        </section>
    </main>
</body>
</html>
