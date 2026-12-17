{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@if ($siteOverview['priorities'] || $siteOverview['links'])
<div class="management-site-grid">
    @if ($siteOverview['priorities'])
        <section class="management-panel management-site-priorities" aria-labelledby="site-priorities-title">
            <div class="management-section-header management-panel-header">
                <div>
                    <h2 id="site-priorities-title">Pendientes de la sede</h2>
                    <p>Bandejas de atención y abastecimiento</p>
                </div>
            </div>
            <ul class="management-list management-site-queue">
                @foreach ($siteOverview['priorities'] as $priority)
                    <li @class(['management-queue-pending' => $priority['count'] > 0])>
                        <a href="{{ $priority['url'] }}">
                            <i class="management-list-icon fa-solid {{ $priority['icon'] }}" aria-hidden="true"></i>
                            <span><strong>{{ $priority['title'] }}</strong><small>{{ $priority['description'] }}</small></span>
                            <span class="management-queue-total"><strong>{{ number_format($priority['count'], 0, ',', '.') }}</strong><small>pendientes</small></span>
                            <i class="fa-solid fa-chevron-right management-list-arrow" aria-hidden="true"></i>
                        </a>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
    @if ($siteOverview['links'])
        <section class="management-panel management-site-actions" aria-labelledby="site-management-title">
            <div class="management-section-header management-panel-header">
                <h2 id="site-management-title">Gestionar la sede</h2>
            </div>
            <ul class="management-list management-site-links">
                @foreach ($siteOverview['links'] as $link)
                    <li>
                        <a href="{{ $link['url'] }}">
                            <i class="management-list-icon fa-solid {{ $link['icon'] }}" aria-hidden="true"></i>
                            <span><strong>{{ $link['title'] }}</strong><small>{{ $link['description'] }}</small></span>
                            <i class="fa-solid fa-arrow-up-right-from-square management-list-arrow" aria-hidden="true"></i>
                        </a>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
@endif
