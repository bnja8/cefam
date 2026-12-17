<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.


namespace App\Http\Controllers\Search;

use App\Http\Controllers\Controller;
use App\Http\Requests\GlobalSearchRequest;
use App\Models\Usuario;
use App\Services\Patients\PatientFileService;
use App\Services\Records\RecordAccessService;
use App\Services\Search\GlobalSearchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class GlobalSearchController extends Controller
{
    public function __invoke(
        GlobalSearchRequest $request,
        GlobalSearchService $search,
        PatientFileService $patientFiles,
        RecordAccessService $recordAccess
    ): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof Usuario, 401);

        $results = collect($search->search($request->validated('q')))
            ->filter(fn (array $result): bool => match ($result['type']) {
                'patient' => $user->hasPermission('patients.view')
                    || ($user->hasPermission('dispensations.view') && $user->hasPermission('dispensations.create')),
                'product', 'lot' => $user->hasPermission('inventory.view'),
                default => false,
            })
            ->map(function (array $result) use ($user, $request, $patientFiles, $recordAccess): array {
                if ($result['type'] === 'patient') {
                    if ($user->hasPermission('dispensations.view') && $user->hasPermission('dispensations.create')) {
                        $url = $user->hasPermission('patients.view')
                            && is_string($result['public_id'] ?? null)
                            && $result['public_id'] !== ''
                            ? $recordAccess->signedRoute(
                                'dispensations.select-patient',
                                'pacientes',
                                $result['public_id'],
                                ['patientPublicId' => $result['public_id']],
                                $request
                            )
                            : route('dispensations.index');
                    } else {
                        if (! DB::table('pacientes')->where('rut', $result['identifier'])->exists()) {
                            return [
                                'tipo' => 'Paciente',
                                'titulo' => $result['title'],
                                'detalle' => $result['detail'],
                                'url' => route('patients.index'),
                            ];
                        }

                        $patientFiles->ensureForPatient($result['identifier']);
                        $fichaPublicId = DB::table('fichas_pacientes')
                            ->where('paciente_rut', $result['identifier'])
                            ->value('public_id');
                        $url = $recordAccess->signedRoute(
                            'patients.file',
                            'fichas',
                            (string) $fichaPublicId,
                            ['fichaPublicId' => $fichaPublicId],
                            $request
                        );
                    }
                } else {
                    $url = route('inventory.index', ['buscar' => $result['identifier']]);
                }

                return [
                    'tipo' => match ($result['type']) {
                        'patient' => 'Paciente',
                        'product' => 'Medicamento / insumo',
                        'lot' => 'Lote',
                    },
                    'titulo' => $result['title'],
                    'detalle' => $result['detail'],
                    'url' => $url,
                ];
            })
            ->values()
            ->all();

        return response()->json($results);
    }
}
