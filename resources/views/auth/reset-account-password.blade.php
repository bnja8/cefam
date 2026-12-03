<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Crear contraseña | Farmacia Asistencial</title>
    @unless (app()->environment('testing'))
        @vite(['resources/css/app.css'])
    @endunless
</head>
<body class="login-page">
    @include('partials.flash')
    <main class="login-card">
        <h1>Crear contraseña nueva</h1>
        <p class="muted">Usa al menos 12 caracteres. Este enlace se puede utilizar una sola vez y vence en una hora.</p>
        <form method="post" action="{{ route('account-recovery.reset', ['token' => $token]) }}" class="stack-form">
            @csrf
            <div class="form-group">
                <label for="password">Contraseña nueva</label>
                <input class="form-control" id="password" type="password" name="password" required minlength="12" maxlength="256" autocomplete="new-password">
                @error('password')<small class="field-error">{{ $message }}</small>@enderror
            </div>
            <div class="form-group">
                <label for="password_confirmation">Confirmar contraseña</label>
                <input class="form-control" id="password_confirmation" type="password" name="password_confirmation" required minlength="12" maxlength="256" autocomplete="new-password">
            </div>
            <button class="btn btn-primary btn-block" type="submit">Actualizar contraseña</button>
        </form>
    </main>
</body>
</html>
