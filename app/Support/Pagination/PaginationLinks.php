<?php
// Propósito: Contiene utilidades compartidas que resuelven una responsabilidad técnica específica.

namespace App\Support\Pagination;

use App\Services\Records\RecordAccessService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\URL;

class PaginationLinks
{
    public function url(LengthAwarePaginator $paginator, int $page): string
    {
        $request = request();
        $routeName = $request->route()?->getName();
        $friendlyRoute = $this->friendlyRoute($routeName);

        if ($routeName === 'products.stock'
            && $paginator->getPageName() === 'page'
            && is_string($request->route('productPublicId'))) {
            $parameters = $request->route()?->parameters() ?? [];
            unset($parameters['page']);
            unset($parameters[PaginationPageSize::parameter('page')]);
            foreach (array_keys($request->route()?->defaults ?? []) as $defaultName) {
                unset($parameters[$defaultName]);
            }
            $mutableParameters = [];
            if ($page > 1) {
                $mutableParameters['page'] = $page;
            }
            $signedUrl = app(RecordAccessService::class)->signedRoute(
                'products.stock',
                'productos',
                $request->route('productPublicId'),
                $parameters,
                $request
            );
            if ($mutableParameters !== []) {
                $signedUrl = URL::query($signedUrl, $mutableParameters);
            }

            return $signedUrl.'#lotes-producto';
        }

        if ($friendlyRoute === null) {
            return $paginator->url($page);
        }

        [$baseRouteName, $config] = $friendlyRoute;
        if ($paginator->getPageName() !== $config['page_name']) {
            return $paginator->url($page);
        }

        $targetRoute = $page === 1 ? $baseRouteName : $config['page_route'];
        $parameters = $request->route()?->parameters() ?? [];
        unset($parameters['page']);
        foreach (array_keys($request->route()?->defaults ?? []) as $defaultName) {
            unset($parameters[$defaultName]);
        }

        if ($page > 1) {
            $parameters['page'] = $page;
        }

        foreach ($config['query'] as $name) {
            $value = $request->query($name);
            if (is_scalar($value)) {
                $parameters[$name] = $value;
            }
        }

        $searchContext = $request->query('search_context');
        if (is_string($searchContext)) {
            $parameters['search_context'] = $searchContext;
        }

        return route($targetRoute, $parameters);
    }

    public function listingId(LengthAwarePaginator $paginator): string
    {
        $route = $this->friendlyRoute(request()->route()?->getName());
        $routeName = $route[0] ?? request()->route()?->getName() ?? 'listing';
        $listingId = $routeName.'.'.$paginator->getPageName();

        return preg_replace('/[^a-zA-Z0-9._-]/', '-', $listingId) ?? 'listing';
    }

    /**
     * @return array{0: string, 1: array<string, mixed>}|null
     */
    private function friendlyRoute(?string $routeName): ?array
    {
        if ($routeName === null) {
            return null;
        }

        if ($routeName === 'inventory.api.index') {
            $routeName = 'inventory.index';
        }

        foreach (config('pagination.friendly_routes', []) as $baseRouteName => $config) {
            if ($routeName === $baseRouteName
                || $routeName === $config['page_route']
                || $routeName === ($config['search_route'] ?? null)) {
                return [$baseRouteName, $config];
            }

            foreach ($config['additional_lists'] ?? [] as $pageName => $pageRoute) {
                if ($routeName === $pageRoute) {
                    return [$baseRouteName, [
                        ...$config,
                        'page_name' => $pageName,
                        'page_route' => $pageRoute,
                    ]];
                }
            }
        }

        return null;
    }
}
