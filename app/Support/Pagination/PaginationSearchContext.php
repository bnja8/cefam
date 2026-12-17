<?php
// Propósito: Contiene utilidades compartidas que resuelven una responsabilidad técnica específica.

namespace App\Support\Pagination;

use App\Models\Usuario;
use App\Services\Sedes\SedeContext;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class PaginationSearchContext
{
    private const SESSION_KEY = 'pagination_search_contexts';

    /**
     * @param array<string, mixed> $filters
     */
    public function store(Request $request, string $routeName, array $filters): string
    {
        $token = (string) Str::uuid();
        $user = $request->user();
        abort_unless($user instanceof Usuario, 401);
        $contexts = $request->session()->get(self::SESSION_KEY, []);
        $contexts = is_array($contexts) ? $contexts : [];
        $now = now()->timestamp;
        $contexts = array_filter($contexts, static fn (mixed $context): bool => is_array($context)
            && is_int($context['expires_at'] ?? null)
            && $context['expires_at'] >= $now);
        $contexts[$token] = [
            'route' => $routeName,
            'user' => (string) $user->getAuthIdentifier(),
            'site' => app(SedeContext::class)->currentSedeId($user),
            'filters' => $filters,
            'expires_at' => now()->addMinutes(30)->timestamp,
        ];
        uasort($contexts, static fn (array $left, array $right): int => $left['expires_at'] <=> $right['expires_at']);
        $contexts = array_slice($contexts, -20, null, true);
        $request->session()->put(self::SESSION_KEY, $contexts);

        return $token;
    }

    /**
     * @return array<string, scalar>
     */
    public function resolve(Request $request, string $routeName, mixed $token): array
    {
        abort_unless(is_string($token) && Str::isUuid($token), 404);
        $contexts = $request->session()->get(self::SESSION_KEY, []);
        $context = $contexts[$token] ?? null;
        $user = $request->user();
        abort_unless($user instanceof Usuario && is_array($context), 404);
        abort_unless(($context['route'] ?? null) === $routeName, 404);
        abort_unless(($context['user'] ?? null) === (string) $user->getAuthIdentifier(), 404);
        abort_unless(($context['site'] ?? null) === app(SedeContext::class)->currentSedeId($user), 404);
        abort_unless(is_int($context['expires_at'] ?? null) && $context['expires_at'] >= now()->timestamp, 404);

        $filters = $context['filters'] ?? null;
        abort_unless(is_array($filters), 404);

        return array_filter($filters, 'is_scalar');
    }
}
