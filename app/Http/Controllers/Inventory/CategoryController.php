<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\StoreCategoryRequest;
use App\Http\Requests\Inventory\UpdateCategoryRequest;
use App\Models\Usuario;
use App\Services\Audit\AuditLogger;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class CategoryController extends Controller
{
    public function index(Request $request, AuditLogger $audit, RecordAccessService $recordAccess): View|JsonResponse
    {
        $this->authorizePermission('inventory.catalog.view', $audit, 'categorias_producto');
        $categories = DB::table('categorias_producto')->orderByDesc('categoria_id')
            ->paginate(app(\App\Support\Pagination\PaginationPageSize::class)->resolve('categories_page'), ['categoria_id', 'public_id', 'nombre', 'descripcion'], 'categories_page')
            ->withQueryString();
        if (Auth::user()?->hasPermission('inventory.catalog.manage')) {
            $categories->getCollection()->each(function (object $category) use ($recordAccess, $request): void {
                if (! is_string($category->public_id) || $category->public_id === '') {
                    $category->edit_url = null;

                    return;
                }

                $routeName = $request->routeIs('api.*') || $request->expectsJson() ? 'api.v1.inventory.categories.show' : 'categories.edit';
                $category->edit_url = $recordAccess->signedRoute(
                    $routeName,
                    'catalogo',
                    (string) $category->public_id,
                    ['categoryPublicId' => $category->public_id],
                    $request
                );
            });
        }

        if ($request->expectsJson()) {
            return response()->json(['data' => $categories]);
        }

        return view('inventory.index', [
            'screen' => 'categories',
            'categories' => $categories,
            'canManageCatalog' => Auth::user()?->hasPermission('inventory.products.manage') ?? false,
            'canManageCategories' => Auth::user()?->hasPermission('inventory.catalog.manage') ?? false,
        ]);
    }

    public function create(Request $request, AuditLogger $audit): View|JsonResponse
    {
        $this->authorizePermission('inventory.catalog.manage', $audit, 'categorias_producto');
        if ($request->expectsJson()) {
            return response()->json(['data' => ['campos' => ['nombre_categoria', 'descripcion_categoria']]]);
        }

        return view('inventory.index', [
            'screen' => 'category-create',
            'canManageCatalog' => Auth::user()?->hasPermission('inventory.products.manage') ?? false,
            'canManageCategories' => true,
        ]);
    }

    // Registra una categoría y su evento de auditoría.
    public function store(StoreCategoryRequest $request, AuditLogger $audit, RecordAccessService $recordAccess): RedirectResponse|JsonResponse
    {
        $data = $request->validated();
        $sedeId = app(SedeContext::class)->writeSedeId();
        $categoryId = DB::transaction(function () use ($data, $audit, $sedeId): int {
            $categoryId = DB::table('categorias_producto')->insertGetId([
                // Keep the creating site as provenance; category definitions are visible to every site.
                'sede_id' => $sedeId,
                'public_id' => (string) Str::uuid(),
                'nombre' => $data['nombre_categoria'],
                'descripcion' => $data['descripcion_categoria'] ?? null,
            ]);
            $audit->record('CREACION', 'categorias_producto', $categoryId, 'EXITOSO', [
                'nombre' => $data['nombre_categoria'],
            ]);

            return (int) $categoryId;
        });
        $publicId = (string) DB::table('categorias_producto')->where('categoria_id', $categoryId)->value('public_id');

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Categoría agregada al catálogo.',
                'categoria_id' => $categoryId,
                'public_id' => $publicId,
                'edit_url' => $recordAccess->signedRoute(
                    $request->routeIs('api.*') ? 'api.v1.inventory.categories.show' : 'categories.edit',
                    'catalogo',
                    $publicId,
                    ['categoryPublicId' => $publicId],
                    $request
                ),
            ], 201);
        }

        return redirect()->route('categories.index')->with('status', 'Categoría agregada al catálogo.');
    }

    public function edit(Request $request, string $categoryPublicId, AuditLogger $audit, RecordAccessService $recordAccess): View|JsonResponse
    {
        $categoryId = $this->categoryId($categoryPublicId);
        $this->authorizePermission('inventory.catalog.manage', $audit, 'categorias_producto', $categoryId);
        $category = DB::table('categorias_producto')->where('categoria_id', $categoryId)->first();
        abort_unless($category, 404);
        $routeName = $request->routeIs('api.*') || $request->expectsJson() ? 'api.v1.inventory.categories.update' : 'categories.update';
        $category->update_url = $recordAccess->signedRoute($routeName, 'catalogo', $categoryPublicId, ['categoryPublicId' => $categoryPublicId], $request);

        if ($request->expectsJson()) {
            return response()->json(['data' => $category]);
        }

        return view('inventory.category-edit', compact('category'));
    }

    // Actualiza una categoría y registra el cambio.
    public function update(
        UpdateCategoryRequest $request,
        string $categoryPublicId,
        AuditLogger $audit
    ): RedirectResponse|JsonResponse {
        $categoryId = $this->categoryId($categoryPublicId);
        $data = $request->validated();

        DB::transaction(function () use ($data, $categoryId, $audit): void {
            DB::table('categorias_producto')->where('categoria_id', $categoryId)->update([
                'nombre' => $data['nombre_categoria'],
                'descripcion' => $data['descripcion_categoria'] ?? null,
            ]);
            $audit->record('ACTUALIZACION', 'categorias_producto', $categoryId, 'EXITOSO', [
                'nombre' => $data['nombre_categoria'],
            ]);
        });

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Categoría actualizada correctamente.', 'categoria_id' => $categoryId]);
        }

        return redirect()->route('categories.index')->with('status', 'Categoría actualizada correctamente.');
    }

    private function categoryId(string $publicId): int
    {
        $id = DB::table('categorias_producto')->where('public_id', $publicId)->value('categoria_id');
        abort_unless($id, 404);

        return (int) $id;
    }
}
