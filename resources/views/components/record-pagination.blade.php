{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@props(['paginator', 'previousUrl' => null, 'nextUrl' => null, 'driver' => null])

@php
    $currentPage = $paginator->currentPage();
    $lastPage = $paginator->lastPage();
    $visiblePages = array_values(array_unique(array_filter([
        1,
        $currentPage - 1,
        $currentPage,
        $currentPage + 1,
        $lastPage,
    ], fn (int $page): bool => $page >= 1 && $page <= $lastPage)));
    $firstItem = $paginator->firstItem() ?? 0;
    $lastItem = $paginator->lastItem() ?? 0;
    $paginationLinks = app(\App\Support\Pagination\PaginationLinks::class);
    $firstPageUrl = $paginationLinks->url($paginator, 1);
    $listingId = $paginationLinks->listingId($paginator);
@endphp

<nav class="pagination-wrap record-pagination" aria-label="Paginación de registros"
    data-pagination-listing="{{ $listingId }}"
    data-current-page="{{ $currentPage }}"
    data-last-page="{{ $lastPage }}"
    data-pagination-first-url="{{ $firstPageUrl }}"
    @if ($driver) data-pagination-driver="{{ $driver }}" @endif>
    <span class="record-pagination-summary" role="status" aria-live="polite">
        Mostrando {{ number_format($firstItem, 0, ',', '.') }} a {{ number_format($lastItem, 0, ',', '.') }}
        de {{ number_format($paginator->total(), 0, ',', '.') }} registros
    </span>

    <span class="record-pagination-status" data-pagination-status aria-live="polite"></span>
    @if ($paginator->hasPages())
        <div class="record-pagination-controls">
            @if ($paginator->onFirstPage())
                <span class="btn btn-outline btn-small pagination-disabled record-pagination-edge" aria-disabled="true">Primera</span>
                <span class="btn btn-outline btn-small pagination-disabled" aria-disabled="true">Anterior</span>
            @else
                <a class="btn btn-outline btn-small record-pagination-edge" data-pagination-link data-pagination-page="1" href="{{ $paginationLinks->url($paginator, 1) }}" aria-label="Ir a la primera página">Primera</a>
                <a class="btn btn-outline btn-small" data-pagination-link data-pagination-page="{{ $currentPage - 1 }}" href="{{ $previousUrl ?? $paginationLinks->url($paginator, $currentPage - 1) }}">Anterior</a>
            @endif

            @php($previousPage = 0)
            @foreach ($visiblePages as $page)
                @if ($previousPage > 0 && $page - $previousPage > 1)
                    <span class="record-pagination-ellipsis" aria-hidden="true">…</span>
                @endif

                @if ($page === $currentPage)
                    <span class="btn btn-primary btn-small record-pagination-page" aria-current="page">{{ $page }}</span>
                @else
                    <a class="btn btn-outline btn-small record-pagination-page" data-pagination-link data-pagination-page="{{ $page }}" href="{{ $paginationLinks->url($paginator, $page) }}" aria-label="Ir a la página {{ $page }}">{{ $page }}</a>
                @endif
                @php($previousPage = $page)
            @endforeach

            @if ($paginator->hasMorePages())
                <a class="btn btn-outline btn-small" data-pagination-link data-pagination-page="{{ $currentPage + 1 }}" href="{{ $nextUrl ?? $paginationLinks->url($paginator, $currentPage + 1) }}">Siguiente</a>
                <a class="btn btn-outline btn-small record-pagination-edge" data-pagination-link data-pagination-page="{{ $lastPage }}" href="{{ $paginationLinks->url($paginator, $lastPage) }}" aria-label="Ir a la última página">Última</a>
            @else
                <span class="btn btn-outline btn-small pagination-disabled" aria-disabled="true">Siguiente</span>
                <span class="btn btn-outline btn-small pagination-disabled record-pagination-edge" aria-disabled="true">Última</span>
            @endif
        </div>
    @endif

    @if ($paginator->hasPages())
        <span class="record-pagination-mobile-label" aria-hidden="true">Página {{ $currentPage }} de {{ $lastPage }}</span>
    @endif
</nav>
