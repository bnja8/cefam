<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Recuperar acceso | Farmacia Asistencial</title>
    @unless (app()->environment('testing'))
        @vite(['resources/css/app.css'])
    @endunless
</head>
<body class="login-page">
    @include('partials.flash')
    <main class="login-card">
        <h1>Recuperar acceso</h1>
        <p class="muted">Ingresa tu RUT. Si la cuenta está bloqueada y tiene un correo confirmado, enviaremos un enlace de recuperación.</p>
        <form method="post" action="{{ route('account-recovery.send') }}" class="stack-form">
            @csrf
            <div class="form-group">
                <label for="rut">RUT</label>
                <input class="form-control" id="rut" name="rut" value="{{ old('rut') }}" required maxlength="32" autocomplete="username">
                @error('rut')<small class="field-error">{{ $message }}</small>@enderror
            </div>
            <button class="btn btn-primary btn-block" type="submit">Enviar instrucciones</button>
        </form>
        <p><a href="{{ route('login') }}">Volver al inicio de sesión</a></p>
    </main>
</body>
</html>
