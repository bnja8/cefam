{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@if (auth()->check())
    <section class="card" aria-labelledby="error-status-title">
        <div class="empty-panel">
            <i class="empty-icon fa-solid {{ $icon }}" aria-hidden="true"></i>
            @if ($showStatusCode ?? true)
                <p><span class="badge badge-warning">{{ $statusCode }}</span></p>
            @endif
            <h2 id="error-status-title">{{ $heading }}</h2>
            <p>{{ $message }}</p>
        </div>
    </section>
@else
    <main class="login-card">
        <div class="login-brand">
            <span class="sidebar-logo-icon"><img src="{{ asset('icono.jpg') }}" alt=""></span>
            <div><strong>Farmacia Asistencial</strong></div>
        </div>
        @if ($showStatusCode ?? true)
            <p><span class="badge badge-warning">{{ $statusCode }}</span></p>
        @endif
        <h1>{{ $heading }}</h1>
        <p class="muted">{{ $message }}</p>
        <a class="btn btn-primary btn-block" href="{{ route('login') }}">Iniciar sesión</a>
    </main>
@endif
