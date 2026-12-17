{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@php
    $partialNavigation = request()->header('X-Partial-Navigation') === 'true';
    $pageTitle = $__env->yieldContent('title', $title ?? 'Farmacia Asistencial');
    $bodyClasses = request()->routeIs('delivery-orders.label', 'delivery-orders.labels', 'carts.unidosis.print')
        ? 'print-delivery-label'
        : (request()->routeIs('delivery-orders.receipt')
            ? 'print-delivery-order'
            : (request()->routeIs('recipes.print') ? 'print-prescription' : ''));
    $bodyClasses .= request()->routeIs('carts.unidosis.print') ? ' print-unidosis' : '';
    $bodyClasses .= request()->routeIs('reports.*') ? ' print-report' : '';
@endphp

@if ($partialNavigation)
    <div
        class="content-body"
        data-partial-content
        data-page-title="{{ $pageTitle }}"
        data-page-route="{{ request()->route()?->getName() ?? '' }}"
        data-page-body-class="{{ trim($bodyClasses) }}"
    >
        @include('partials.flash')
        @yield('content')
    </div>
@else
    <!DOCTYPE html>
    <html lang="es">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <title>{{ $pageTitle }} | CESFAM</title>
        @include('partials.resource-preloads')
        @unless (app()->environment('testing'))
            @vite(['resources/css/app.css', 'resources/js/app.js'])
        @endunless
        <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}?v={{ filemtime(public_path('favicon.svg')) }}">
    </head>

    <body class="{{ trim($bodyClasses) }}">
        <a class="skip-link" href="#main-content">Saltar al contenido principal</a>
        <div class="app-shell">
            <div class="government-bar" aria-label="Información institucional">
                <div class="government-bar-inner" aria-hidden="true"></div>
            </div>
            <div class="app-container">
                <button class="sidebar-backdrop" type="button" aria-label="Cerrar menú de navegación" hidden></button>
                @include('partials.sidebar')
                <main class="main-content" id="main-content" tabindex="-1">
                    @include('partials.topbar')
                    <div
                        class="content-body"
                        data-partial-content
                        data-page-title="{{ $pageTitle }}"
                        data-page-route="{{ request()->route()?->getName() ?? '' }}"
                        data-page-body-class="{{ trim($bodyClasses) }}"
                    >
                        @include('partials.flash')
                        @yield('content')
                    </div>
                </main>
            </div>
        </div>
    </body>
    </html>
@endif
