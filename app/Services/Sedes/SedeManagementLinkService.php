<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\Sedes;

use App\Services\Records\RecordAccessService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SedeManagementLinkService
{
    public function __construct(private readonly RecordAccessService $recordAccess) {}

    public function publicIdFor(?int $sedeId): ?string
    {
        if ($sedeId === null) {
            return null;
        }

        $publicId = DB::table('sedes')->where('sede_id', $sedeId)->value('public_id');

        return is_string($publicId) && Str::isUuid($publicId) ? $publicId : null;
    }

    public function signedRoute(
        string $routeName,
        string $section,
        ?int $sedeId,
        Request $request,
        array $parameters = []
    ): string {
        if ($sedeId === null) {
            return route($routeName, $parameters);
        }

        $sedePublicId = $this->publicIdFor($sedeId);
        abort_unless($sedePublicId !== null, 404);

        return $this->recordAccess->signedRoute(
            $routeName,
            $section,
            $sedePublicId,
            ['sede' => $sedePublicId, ...$parameters],
            $request
        );
    }

    public function resolveSiteId(Request $request, bool $allowPostedNumericId = false): ?int
    {
        if ($request->query->has('sede_id')) {
            abort(404);
        }

        $publicId = $request->query('sede');
        if ($publicId !== null) {
            abort_unless(is_string($publicId) && Str::isUuid($publicId), 404);

            $siteId = DB::table('sedes')
                ->where('public_id', $publicId)
                ->where('activa', true)
                ->value('sede_id');

            abort_unless($siteId !== null, 404);

            return (int) $siteId;
        }

        if ($allowPostedNumericId && $request->request->has('sede_id')) {
            return $this->activeSiteIdFromNumericId($request->request->get('sede_id'));
        }

        return null;
    }

    private function activeSiteIdFromNumericId(mixed $rawId): int
    {
        abort_unless(filter_var($rawId, FILTER_VALIDATE_INT) !== false, 404);

        $siteId = DB::table('sedes')
            ->where('sede_id', (int) $rawId)
            ->where('activa', true)
            ->value('sede_id');

        abort_unless($siteId !== null, 404);

        return (int) $siteId;
    }
}
