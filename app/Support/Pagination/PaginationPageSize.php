<?php
// Propósito: Contiene utilidades compartidas que resuelven una responsabilidad técnica específica.

namespace App\Support\Pagination;

use Illuminate\Http\Request;

class PaginationPageSize
{
    public static function parameter(string $pageName): string
    {
        return $pageName === 'page'
            ? 'per_page'
            : (str_ends_with($pageName, '_page')
                ? substr($pageName, 0, -5).'_per_page'
                : $pageName.'_per_page');
    }

    public function resolve(string $pageName, ?Request $request = null): int
    {
        return (int) config('pagination.default_per_page', 20);
    }
}
