{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Farmacia Asistencial') | CESFAM</title>
    <link rel="icon" type="image/jpeg" href="{{ asset('icono.jpg') }}?v={{ filemtime(public_path('icono.jpg')) }}">
    @include('partials.resource-preloads')
    @unless (app()->environment('testing'))
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    @endunless
</head>
<body class="login-page">
    @yield('content')
</body>
</html>
