<?php
// Propósito: Protege una etapa del flujo HTTP y valida permisos, sesión, identidad o contexto antes de continuar.

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Support\Pagination\PaginationPageSize;
use App\Support\Pagination\PaginationSearchContext;
use Symfony\Component\HttpFoundation\Response;

class NormalizePaginationUrl
{
    public function handle(Request $request, Closure $next): Response
    {
        $routeName = $request->route()?->getName();
        $friendlyRoute = $this->friendlyRoute($routeName);

        if ($friendlyRoute === null) {
            return $next($request);
        }

        [$baseRouteName, $config] = $friendlyRoute;
        $pageSizeParameter = PaginationPageSize::parameter($config['page_name']);

        if ($routeName === 'inventory.api.index') {
            if ($request->query->has($pageSizeParameter)) {
                $parameters = [];
                foreach ([...$config['query'], 'page'] as $name) {
                    $value = $request->query($name);
                    if (is_scalar($value)) {
                        $parameters[$name] = $value;
                    }
                }

                return redirect()->route('inventory.api.index', $parameters);
            }

            return $next($request);
        }

        if ($routeName === ($config['search_route'] ?? null) && $request->isMethod('POST')) {
            $filters = [];
            foreach ($config['sensitive_filters'] ?? [] as $name) {
                $value = $request->input($name);
                if (is_scalar($value) && (string) $value !== '') {
                    $filters[$name] = (string) $value;
                }
            }
            $parameters = [];
            if ($filters !== []) {
                $parameters['search_context'] = app(PaginationSearchContext::class)
                    ->store($request, $baseRouteName, $filters);
            }
            foreach ($config['query'] as $name) {
                $value = $request->input($name);
                if (is_scalar($value) && (string) $value !== '') {
                    $parameters[$name] = $value;
                }
            }
            return redirect()->route($baseRouteName, $parameters);
        }

        $token = $request->query('search_context');
        if ($token !== null) {
            $filters = app(PaginationSearchContext::class)->resolve($request, $baseRouteName, $token);
            foreach ($filters as $name => $value) {
                $request->query->set($name, $value);
            }
        } elseif ($request->isMethod('GET') && ($config['sensitive_filters'] ?? []) !== []) {
            $sensitiveFilters = [];
            foreach ($config['sensitive_filters'] as $name) {
                $value = $request->query($name);
                if (is_scalar($value) && (string) $value !== '') {
                    $sensitiveFilters[$name] = (string) $value;
                }
            }
            if ($sensitiveFilters !== []) {
                $token = app(PaginationSearchContext::class)->store($request, $baseRouteName, $sensitiveFilters);
                if ($request->expectsJson()) {
                    return $next($request);
                }

                return $this->redirectTo($request, $routeName, $config, $routeName === $config['page_route']
                    ? $this->pageNumber($request->route('page'))
                    : null, $token);
            }
        }

        $isPageRoute = $routeName === $config['page_route'];

        if ($isPageRoute) {
            $page = $this->pageNumber($request->route('page'));
            if ($page === 1) {
                return $this->redirectTo($request, $baseRouteName, $config);
            }

            if ($this->hasNonCanonicalQuery($request, $config)) {
                return $this->redirectTo($request, $config['page_route'], $config, $page, $token);
            }

            foreach ($config['legacy_page_names'] as $name) {
                $request->query->remove($name);
            }
            $request->query->set($config['page_name'], (string) $page);
            return $next($request);
        }

        $pageParameters = [];
        foreach ($config['legacy_page_names'] as $name) {
            if ($request->query->has($name)) {
                $pageParameters[$name] = $request->query($name);
            }
        }

        if ($pageParameters === []) {
            if ($request->isMethod('GET') && $request->query->has($pageSizeParameter)) {
                return $this->redirectTo($request, $baseRouteName, $config);
            }

            return $next($request);
        }

        abort_if(count($pageParameters) !== 1, 400);
        $page = $this->pageNumber(reset($pageParameters));
        $targetRoute = $page === 1 ? $baseRouteName : $config['page_route'];

        return $this->redirectTo($request, $targetRoute, $config, $page === 1 ? null : $page, $token);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function redirectTo(
        Request $request,
        string $targetRoute,
        array $config,
        ?int $page = null,
        ?string $searchContext = null
    ): RedirectResponse {
        $parameters = $request->route()?->parameters() ?? [];
        unset($parameters['page']);
        foreach (array_keys($request->route()?->defaults ?? []) as $defaultName) {
            unset($parameters[$defaultName]);
        }

        if ($page !== null) {
            $parameters['page'] = $page;
        }

        foreach ($config['query'] as $name) {
            $value = $request->query($name);
            if (is_scalar($value)) {
                $parameters[$name] = $value;
            }
        }
        if ($searchContext !== null) {
            $parameters['search_context'] = $searchContext;
        }

        return redirect()->route($targetRoute, $parameters);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function hasNonCanonicalQuery(Request $request, array $config): bool
    {
        foreach ($request->query->all() as $name => $value) {
            if (! in_array($name, [
                ...$config['query'],
                ...($config['sensitive_filters'] ?? []),
                'search_context',
            ], true)) {
                return true;
            }

            if (! is_scalar($value)) {
                return true;
            }
        }

        return false;
    }

    private function pageNumber(mixed $value): int
    {
        abort_unless(is_string($value), 404);
        $page = filter_var($value, FILTER_VALIDATE_INT, [
            'options' => [
                'min_range' => 1,
                'max_range' => (int) config('pagination.maximum_page'),
            ],
        ]);
        abort_unless(is_int($page), 404);

        return $page;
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
