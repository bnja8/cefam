{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Cambiar contraseña | Farmacia Asistencial</title>
    @include('partials.resource-preloads')
    @unless (app()->environment('testing'))
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    @endunless
</head>
<body class="login-page">
    @include('partials.flash')
    <main class="login-card">
        <h1>Cambiar contraseña</h1>
        <p class="muted">Para continuar, crea una contraseña nueva de al menos 12 caracteres.</p>
        <form method="post" action="{{ route('temporary-password.update') }}" class="stack-form">
            @csrf
            @method('put')
            <div class="form-group">
                <label for="password">Nueva contraseña</label>
                <input class="form-control" id="password" type="password" name="password" required minlength="12" maxlength="256" autocomplete="new-password">
                @error('password')<small class="field-error">{{ $message }}</small>@enderror
            </div>
            <div class="form-group">
                <label for="password_confirmation">Confirmar contraseña</label>
                <input class="form-control" id="password_confirmation" type="password" name="password_confirmation" required minlength="12" maxlength="256" autocomplete="new-password">
            </div>
            <button class="btn btn-primary btn-block" type="submit">Guardar contraseña</button>
        </form>
    </main>
</body>
</html>
{{-- Cambio obligatorio después de iniciar sesión con una contraseña temporal. --}}
