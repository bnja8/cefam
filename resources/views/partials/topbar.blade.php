{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
<header class="topbar">
    <div class="topbar-left">
        <button class="sidebar-toggle-btn" id="sidebar-toggle" type="button" aria-label="Mostrar navegación" aria-controls="sidebar" aria-expanded="false">
            <i class="fa-solid fa-bars" aria-hidden="true"></i>
        </button>
    </div>
    <div class="topbar-right">
        @if ($isSiteAuditor)
            <span class="topbar-site-label"><i class="fa-solid fa-location-dot" aria-hidden="true"></i> Auditoría: {{ $currentSedeName }}</span>
            <form action="{{ route('sedes.audit.role') }}" method="post" class="topbar-site-selector">
                @csrf
                <label class="sr-only" for="auditor-active-role">Perfil operativo</label>
                <select
                    class="form-control"
                    id="auditor-active-role"
                    name="rol_id"
                    onchange="this.form.submit()"
                    aria-label="Perfil operativo en la sede auditada"
                >
                    @foreach ($auditorRoleOptions as $role)
                        <option value="{{ $role->rol_id }}" @selected((int) $activeAuditorRole?->rol_id === (int) $role->rol_id)>
                            {{ $role->nombre }}
                        </option>
                    @endforeach
                </select>
            </form>
            <form action="{{ route('sedes.audit.exit') }}" method="post">
                @csrf
                <button class="btn btn-outline btn-small" type="submit">Salir de Auditoría</button>
            </form>
        @elseif ($systemAdmin)
            <form action="{{ route('sedes.active') }}" method="post" class="topbar-site-selector">
                @csrf
                <label class="sr-only" for="active-site">Sede de trabajo</label>
                <select class="form-control" id="active-site" name="sede_id" onchange="this.form.submit()" aria-label="Sede de trabajo">
                    <option value="">Selecciona una sede</option>
                    @foreach ($sedeOptions as $site)<option value="{{ $site->sede_id }}" @selected((int) $activeSedeId === (int) $site->sede_id)>{{ $site->nombre }}</option>@endforeach
                </select>
            </form>
        @elseif ($currentSedeName)
            <span class="topbar-site-label"><i class="fa-solid fa-location-dot" aria-hidden="true"></i> {{ $currentSedeName }}</span>
        @endif
        <div class="notification-menu" data-notification-menu>
            <button
                class="icon-btn notification-toggle"
                type="button"
                aria-label="Abrir alertas y notificaciones"
                aria-controls="notification-panel"
                aria-expanded="false"
                title="Notificaciones"
                data-notification-toggle
            >
                <i class="fa-regular fa-bell" aria-hidden="true"></i>
                @if ($unreadNotificationCount > 0)
                    <span class="notification-badge" aria-hidden="true">{{ $unreadNotificationCount > 9 ? '9+' : $unreadNotificationCount }}</span>
                @endif
            </button>
            <section class="notification-panel" id="notification-panel" aria-label="Notificaciones" hidden data-notification-panel>
                <header class="notification-panel-header">
                    <div>
                        <h2>Notificaciones</h2>
                        <p>Avisos de seguridad y operación</p>
                    </div>
                    @if ($unreadNotificationCount > 0)
                        <form action="{{ route('notifications.read-all') }}" method="post">
                            @csrf
                            <button class="notification-read-all" type="submit">Marcar todas como leídas</button>
                        </form>
                    @endif
                </header>
                <nav class="notification-tabs" aria-label="Filtrar notificaciones">
                    <button class="notification-tab is-active" type="button" aria-pressed="true" data-notification-tab="all">
                        Todas <span>{{ $notificationCount }}</span>
                    </button>
                    <button class="notification-tab" type="button" aria-pressed="false" data-notification-tab="unread">
                        No leídas <span>{{ $unreadNotificationCount }}</span>
                    </button>
                </nav>
                @if ($userNotifications->isNotEmpty())
                    <ul class="notification-list" data-notification-list>
                        @foreach ($userNotifications as $notification)
                            <li
                                class="notification-item {{ $notification->leida_at === null ? 'is-unread' : '' }}"
                                data-notification-item
                                data-notification-unread="{{ $notification->leida_at === null ? 'true' : 'false' }}"
                            >
                                @if (is_string($notification->open_url))<a class="notification-item-link" href="{{ $notification->open_url }}">@else<div class="notification-item-link">@endif
                                    <span class="notification-item-icon" aria-hidden="true"><i class="fa-solid {{ $notification->icon }}"></i></span>
                                    <span class="notification-item-copy">
                                        <span class="notification-item-heading">
                                            <strong>{{ $notification->titulo }}</strong>
                                            <time datetime="{{ $notification->created_at_iso }}" title="{{ $notification->created_at_title }}">
                                                {{ $notification->created_at_relative }}
                                            </time>
                                        </span>
                                        <span class="notification-item-message">{{ $notification->mensaje }}</span>
                                        @if ($notification->accion_texto)
                                            <span class="notification-item-action">{{ $notification->accion_texto }} <i class="fa-solid fa-chevron-right" aria-hidden="true"></i></span>
                                        @endif
                                    </span>
                                    @if ($notification->leida_at === null)
                                        <span class="notification-unread-dot" aria-label="No leída"></span>
                                    @endif
                                @if (is_string($notification->open_url))</a>@else</div>@endif
                            </li>
                        @endforeach
                    </ul>
                @endif
                <p class="notification-empty" data-notification-empty @if ($userNotifications->isNotEmpty()) hidden @endif>No tienes notificaciones por ahora.</p>
                <p class="notification-empty" data-notification-filter-empty hidden>No tienes notificaciones sin leer.</p>
            </section>
        </div>
        <div class="user-profile">
            <div class="user-info">
                <span class="user-name">{{ $userName }}</span>
                <span class="user-role">{{ $isSiteAuditor ? ($activeAuditorRole?->nombre ?? 'Administrador de sede') : ($userRoles->first() ?? 'Personal CESFAM') }}</span>
            </div>
            <a class="user-avatar user-avatar-link" href="{{ route('profile.show') }}" aria-label="Ver perfil de {{ $userName }}" title="Ver mi perfil">{{ $userAvatar }}</a>
        </div>
        <form action="{{ route('logout') }}" method="post">
            @csrf
            <button class="icon-btn" type="submit" aria-label="Cerrar sesión" title="Cerrar sesión">
                <i class="fa-solid fa-arrow-right-from-bracket" aria-hidden="true"></i>
            </button>
        </form>
    </div>
</header>
