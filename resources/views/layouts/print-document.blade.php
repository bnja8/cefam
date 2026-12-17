{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Documento clínico') | CESFAM</title>
    @include('partials.resource-preloads')
    <style>
        /* El ingreso clínico mantiene el mismo margen A4 al imprimir desde cualquier ancho de pantalla. */
        @page { size: A4 portrait; margin: 12mm; }
    </style>
    @unless (app()->environment('testing'))
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    @endunless
</head>
<body class="print-intake-document">
    <div class="intake-print-toolbar">
        <span>Documento de ingreso · Puedes imprimirlo o guardarlo como PDF.</span>
        <button class="btn btn-primary" type="button" data-page-print><i class="fa-solid fa-print" aria-hidden="true"></i> Imprimir / Guardar PDF</button>
    </div>
    <main id="main-content">
        @yield('content')
    </main>
</body>
</html>
