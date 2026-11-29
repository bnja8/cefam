<?php

namespace App\Http\Controllers\Search;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeContext;
use App\Support\People\Rut;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PersonLookupController extends Controller
{
    public function __invoke(Request $request, RecordAccessService $recordAccess): JsonResponse
    {
        $data = $request->validate([
            'rut' => ['required', 'string', 'max:12'],
            'tipo' => ['nullable', Rule::in(['usuarios', 'pacientes', 'personal_salud', 'personas_autorizadas'])],
            'sede_id' => ['nullable', 'integer'],
        ]);
        $rut = Rut::limpiarRut($data['rut']);
        if (! Rut::validarRut($rut)) {
            return response()->json(['message' => 'El RUT ingresado no es válido.'], 422);
        }

        $records = [];
        $user = $request->user();
        $type = $data['tipo'] ?? null;
        $tablePermissions = [
            'usuarios' => 'users.view',
            'pacientes' => 'patients.view',
            'personal_salud' => 'personal.view',
            'personas_autorizadas' => 'authorized-people.view',
        ];
        foreach ([
            'usuarios' => ['rut', 'nombre', 'apellidoPaterno', 'apellidoMaterno', 'telefono'],
            'pacientes' => ['rut', 'public_id', 'activo', 'nombre', 'apellidoPaterno', 'apellidoMaterno', 'fecha_nacimiento', 'telefono', 'direccion', 'comuna', 'sexo_registral', 'prevision'],
            'personal_salud' => ['rut', 'nombre', 'apellidoPaterno', 'apellidoMaterno', 'tipo_profesional'],
            'personas_autorizadas' => ['rut', 'nombre', 'apellidoPaterno', 'apellidoMaterno', 'vinculo'],
        ] as $table => $columns) {
            if (! $user instanceof Usuario) {
                continue;
            }

            $canManageUsers = $user->hasPermission('users.manage');
            $canLookupAccountForProfessional = $type === 'personal_salud' && $user->hasPermission('personal.create');
            $canLookupTable = $table === 'usuarios'
                ? ($user->hasPermission($tablePermissions[$table]) || $canManageUsers || $canLookupAccountForProfessional)
                : ($table === 'personal_salud' && $type === 'usuarios'
                    ? false
                    : $user->hasPermission($tablePermissions[$table]));
            $canLookupStaffForAccount = $table === 'personal_salud' && $type === 'usuarios' && $canManageUsers;
            if (! $canLookupTable && ! $canLookupStaffForAccount) {
                continue;
            }

            $query = DB::table($table)->where('rut', $rut);
            if ($table === 'usuarios' && $type === 'personal_salud') {
                $siteId = app(SedeContext::class)->currentSedeId($user);
                if ($siteId === null) {
                    continue;
                }
                $query->where('usuarios.sede_id', $siteId);
            }
            if ($table === 'personal_salud') {
                $siteId = $type === 'usuarios'
                    ? $this->accountLookupSiteId($user, $data['sede_id'] ?? null)
                    : app(SedeContext::class)->currentSedeId($user);
                if ($siteId === null) {
                    continue;
                }
                $query->where('personal_salud.sede_id', $siteId);
                if ($type === 'usuarios') {
                    // Las cuentas solo se vinculan a fichas activas de la sede administrada.
                    $query->where('personal_salud.activo', true);
                }
            }
            if ($table === 'personas_autorizadas') {
                $query->orderBy('persona_autorizada_id');
            }
            $record = $table === 'personal_salud'
                ? $query->first(array_merge($columns, ['usuario_rut']))
                : $query->first($columns);
            if ($table === 'personal_salud' && $record) {
                // No se expone el RUT vinculado; basta un indicador para mostrar el estado de asociación.
                $record->tiene_cuenta = $record->usuario_rut !== null;
                unset($record->usuario_rut);
            }
            if ($table === 'pacientes' && $record && is_string($record->public_id) && $record->public_id !== '') {
                $fichaPublicId = DB::table('fichas_pacientes')->where('paciente_rut', $rut)->value('public_id');
                if (is_string($fichaPublicId) && $fichaPublicId !== '') {
                    $record->file_url = $recordAccess->signedRoute(
                        'patients.file', 'fichas', $fichaPublicId,
                        ['fichaPublicId' => $fichaPublicId], $request
                    );
                }
                if (($record->activo ?? true) && $user->hasPermission('patients.intakes.register')) {
                    $record->intake_url = $recordAccess->signedRoute(
                        'patients.intakes.create', 'pacientes', $record->public_id,
                        ['patientPublicId' => $record->public_id], $request
                    );
                }
            }
            if ($record) {
                $records[$table] = $record;
            }
        }

        return response()->json(['records' => $records]);
    }

    private function accountLookupSiteId(Usuario $user, mixed $requestedSiteId): ?int
    {
        $context = app(SedeContext::class);
        $requestedSiteId = $requestedSiteId === null || $requestedSiteId === '' ? null : (int) $requestedSiteId;

        if ($requestedSiteId !== null) {
            abort_unless(DB::table('sedes')->where('sede_id', $requestedSiteId)->where('activa', true)->exists(), 404);
        }

        if ($user->isSystemAdmin()) {
            return $requestedSiteId ?? $context->currentSedeId($user);
        }

        $currentSiteId = $context->currentSedeId($user);
        if ($user->isGerencia()) {
            if ($context->isAuditingSite($user)) {
                abort_unless($requestedSiteId === null || $requestedSiteId === $currentSiteId, 404);

                return $currentSiteId;
            }

            if ($requestedSiteId !== null) {
                abort_unless($user->hasPermission('sites.manage'), 403);
            }

            return $requestedSiteId ?? $currentSiteId;
        }

        abort_unless($user->hasPermission('users.manage'), 403);
        abort_unless($currentSiteId !== null && ($requestedSiteId === null || $requestedSiteId === $currentSiteId), 404);

        return $currentSiteId;
    }
}
