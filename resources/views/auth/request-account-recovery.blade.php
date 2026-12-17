{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Solicitar contraseña temporal | Farmacia Asistencial</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}?v={{ filemtime(public_path('favicon.svg')) }}">
    @include('partials.resource-preloads')
    @unless (app()->environment('testing'))
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    @endunless
</head>
<body class="login-page">
    @include('partials.flash')
    <main class="login-card">
        <div class="login-brand"><span class="sidebar-logo-icon"><img src="{{ asset('icono.jpg') }}" alt=""></span><div><strong>Farmacia Asistencial</strong></div></div>
        <h1>Solicitar contraseña temporal</h1>
        <p class="muted">Ingresa tu RUT. Si tu cuenta está activa y tiene un correo confirmado, enviaremos una contraseña temporal.</p>
        <form method="post" action="{{ route('account-recovery.send') }}" class="stack-form">
            @csrf
            <div class="form-group">
                <label for="rut">RUT</label>
                <input class="form-control" id="rut" name="rut" value="{{ old('rut') }}" required maxlength="32" autocomplete="username">
                @error('rut')<small class="field-error">{{ $message }}</small>@enderror
            </div>
            <button class="btn btn-primary btn-block" type="submit">Solicitar contraseña temporal</button>
        </form>
        <p><a href="{{ route('login') }}">Volver al inicio de sesión</a></p>
    </main>
</body>
</html>
{{-- Solicitud de recuperación: no revela si el RUT o correo corresponden a una cuenta. --}}
