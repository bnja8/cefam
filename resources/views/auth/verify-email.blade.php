{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Confirmar correo | Farmacia Asistencial</title>
    @include('partials.resource-preloads')
    @unless (app()->environment('testing'))
        @vite(['resources/css/app.css'])
    @endunless
</head>
<body class="login-page">
    <main class="login-card">
        <h1>Confirmar correo electrónico</h1>
        <p class="muted">Al confirmar, habilitarás el uso de esta dirección para las comunicaciones autorizadas del sistema.</p>
        <form method="post" action="{{ route('email-verification.confirm', ['token' => $token]) }}" class="stack-form">
            @csrf
            <button class="btn btn-primary btn-block" type="submit">Confirmar correo</button>
        </form>
    </main>
</body>
</html>
