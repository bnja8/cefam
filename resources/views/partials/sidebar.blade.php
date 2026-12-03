@php
    $navigationItems = collect($moduleNavigation['principal_items'] ?? [])->concat(
        collect($moduleNavigation['groups'] ?? [])->flatMap(static function (array $group) {
            return collect($group['items'] ?? [])->concat(
                collect($group['subsections'] ?? [])->flatMap(
                    static fn (array $subsection) => $subsection['items'] ?? []
                )
            );
        })
    );
    $currentRouteName = request()->route()?->getName();
    $currentRouteParts = is_string($currentRouteName) ? explode('.', $currentRouteName) : [];
    $parentRoutes = [
        'professionals.create' => 'professionals.index',
        'users.create' => 'users.index',
        'supplies.requests.create' => 'supplies.requests.index',
        'supplies.receive.form' => 'supplies.index',
        'recipes.create' => 'recipes.index',
        'categories.create' => 'categories.index',
        'inventory.transfer.form' => 'inventory.transfers.index',
    ];
    $exactRoute = $navigationItems->firstWhere('route', $parentRoutes[$currentRouteName] ?? $currentRouteName);
    $currentAction = $currentRouteParts === [] ? null : end($currentRouteParts);
    $preferredAction = match ($currentAction) {
        'store' => 'create',
        'edit', 'update', 'toggle', 'show', 'print' => 'index',
        default => $currentAction,
    };
    $activeNavigationRoute = $exactRoute['route'] ?? (is_string($currentRouteName)
        ? $navigationItems
            ->map(static function (array $item) use ($currentRouteParts, $preferredAction): array {
                $itemRouteParts = explode('.', $item['route']);
                $sharedPrefix = 0;
                foreach ($itemRouteParts as $index => $part) {
                    if (($currentRouteParts[$index] ?? null) !== $part) {
                        break;
                    }
                    $sharedPrefix++;
                }

                return [
                    'route' => $item['route'],
                    'score' => ($sharedPrefix * 100) + (end($itemRouteParts) === $preferredAction ? 1 : 0),
                ];
            })
            ->filter(static fn (array $item): bool => $item['score'] > 0)
            ->sortByDesc('score')
            ->value('route')
        : null);
@endphp
<aside class="sidebar" id="sidebar">
    @php($canViewDashboard = auth()->user()?->hasPermission('dashboard.view'))
    <div class="sidebar-header">
        @if ($canViewDashboard)
        <a class="sidebar-brand-link" href="{{ route('dashboard') }}">
        @else
        <div class="sidebar-brand-link">
        @endif
            <span class="sidebar-logo-icon"><img src="{{ asset('logo.jpg') }}" alt=""></span>
            <span class="sidebar-brand">
                <strong>Farmacia Asistencial</strong>
                <small>CESFAM · Tu salud nos importa</small>
            </span>
        @if ($canViewDashboard)
        </a>
        @else
        </div>
        @endif
    </div>
    <div class="sidebar-module-search" role="search">
        <label class="sr-only" for="sidebar-module-search">Filtrar módulos del menú</label>
        <div class="sidebar-module-search-control">
            <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
            <input id="sidebar-module-search" type="search" placeholder="{{ $isGerencia ? 'Filtrar sección institucional...' : 'Filtrar módulo clínico...' }}" autocomplete="off" aria-controls="sidebar-nav" data-sidebar-module-search>
        </div>
        <p class="sidebar-module-search-empty" role="status" data-sidebar-search-empty hidden>No se encontraron módulos para esta búsqueda.</p>
    </div>
    <nav class="sidebar-nav-container" id="sidebar-nav" aria-label="Navegación principal">
        @if ($canViewDashboard || !empty($moduleNavigation['principal_items']))
            <div class="nav-group {{ request()->routeIs('dashboard', 'alerts.map') ? 'nav-group-active' : '' }}" role="group" aria-labelledby="nav-group-main-title">
                <span class="nav-section-title" id="nav-group-main-title"><span>{{ $isGerencia ? 'Administración institucional' : ($isSiteAdministrator ? 'Administración de sede' : 'Principal') }}</span></span>
                @if ($canViewDashboard)
                    <a class="nav-item {{ request()->routeIs('dashboard') ? 'active' : '' }}" href="{{ route('dashboard') }}" aria-current="{{ request()->routeIs('dashboard') ? 'page' : 'false' }}" data-search-text="inicio panel de control"><i class="fa-solid fa-chart-pie" aria-hidden="true"></i><span>{{ $isGerencia ? 'Panel de Gerencia' : ($isSiteAdministrator ? 'Panel de sede' : 'Inicio / Panel de Control') }}</span></a>
                @endif
                @foreach ($moduleNavigation['principal_items'] ?? [] as $item)
                    @php($itemIsCurrentPage = request()->routeIs($item['route']))
                    @php($itemIsActive = $item['route'] === $activeNavigationRoute)
                    <a class="nav-item {{ $itemIsActive ? 'active' : '' }}" href="{{ $item['url'] }}" aria-current="{{ $itemIsCurrentPage ? 'page' : ($itemIsActive ? 'location' : 'false') }}" data-search-text="Principal Alertas operativas {{ $item['title'] }} {{ $item['description'] }}">
                        <i class="fa-solid {{ $item['icon'] }}" aria-hidden="true"></i><span>{{ $item['title'] }}</span>
                    </a>
                @endforeach
            </div>
        @endif
        @foreach ($moduleNavigation['groups'] ?? [] as $module)
            @php($moduleIsActive = request()->routeIs(...$module['active_routes']))
            <div class="nav-group {{ $moduleIsActive ? 'nav-group-active' : '' }}" role="group" aria-labelledby="nav-group-{{ $module['key'] }}-title">
                <span class="nav-section-title" id="nav-group-{{ $module['key'] }}-title"><span>{{ $module['title'] }}</span></span>
                @foreach ($module['items'] as $item)
                    @php($itemIsCurrentPage = request()->routeIs($item['route']))
                    @php($itemIsActive = $item['route'] === $activeNavigationRoute)
                    <a class="nav-item {{ $itemIsActive ? 'active' : '' }}" href="{{ $item['url'] }}" aria-current="{{ $itemIsCurrentPage ? 'page' : ($itemIsActive ? 'location' : 'false') }}" data-search-text="{{ $module['title'] }} {{ $item['title'] }} {{ $item['description'] }}">
                        <i class="fa-solid {{ $item['icon'] }}" aria-hidden="true"></i><span>{{ $item['title'] }}</span>
                    </a>
                @endforeach
                @foreach ($module['subsections'] as $subsection)
                    @if ($subsection['items'] !== [])
                        <div class="nav-subsection" role="group" aria-labelledby="nav-subgroup-{{ $module['key'] }}-{{ $subsection['key'] }}-title">
                            <span class="nav-section-title" id="nav-subgroup-{{ $module['key'] }}-{{ $subsection['key'] }}-title"><span>{{ $subsection['title'] }}</span></span>
                            @foreach ($subsection['items'] as $item)
                                @php($itemIsCurrentPage = request()->routeIs($item['route']))
                                @php($itemIsActive = $item['route'] === $activeNavigationRoute)
                                @php($itemIconIsDanger = $item['route'] === 'carts.paro.create')
                                <a class="nav-item {{ $itemIsActive ? 'active' : '' }}" href="{{ $item['url'] }}" aria-current="{{ $itemIsCurrentPage ? 'page' : ($itemIsActive ? 'location' : 'false') }}" data-search-text="{{ $module['title'] }} {{ $subsection['title'] }} {{ $item['title'] }} {{ $item['description'] }}">
                                    <i class="fa-solid {{ $item['icon'] }}{{ $itemIconIsDanger ? ' nav-icon-danger' : '' }}" aria-hidden="true"></i><span>{{ $item['title'] }}</span>
                                </a>
                            @endforeach
                        </div>
                    @endif
                @endforeach
            </div>
        @endforeach
    </nav>
</aside>
