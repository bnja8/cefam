<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

namespace App\Http\Controllers\Search;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Rules\AvailableStaffRut;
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
        abort_if($request->query->has('sede_id'), 404);

        $data = $request->validate([
            'rut' => ['required', 'string', 'max:12'],
            'tipo' => ['nullable', Rule::in(['usuarios', 'pacientes', 'personal_salud', 'personas_autorizadas'])],
            'sede_creacion' => ['nullable', 'boolean'],
            'sede_public_id' => ['nullable', 'uuid'],
        ]);
        $rut = Rut::limpiarRut($data['rut']);
        if (! Rut::validarRut($rut)) {
            return response()->json(['message' => 'El RUT ingresado no es válido.'], 422);
        }

        $siteScopeId = null;
        if ($request->query->has('sede')) {
            $publicId = $request->query('sede');
            abort_unless(is_string($publicId), 404);
            $siteScopeId = DB::table('sedes')
                ->where('public_id', $publicId)
                ->where('activa', true)
                ->value('sede_id');
            abort_unless($siteScopeId !== null, 404);
        }

        $records = [];
        $user = $request->user();
        $type = $data['tipo'] ?? null;
        $sedeContext = app(SedeContext::class);
        $hasInstitutionalPersonnelScope = $user instanceof Usuario
            && ($user->isSystemAdmin()
                || ($user->isGerencia() && ! $sedeContext->isAuditingSite($user)));
        $staffSiteId = $hasInstitutionalPersonnelScope ? null : $sedeContext->currentSedeId($user);
        if ($type === 'personal_salud' && $hasInstitutionalPersonnelScope && isset($data['sede_public_id'])) {
            $staffSiteId = DB::table('sedes')->where('public_id', $data['sede_public_id'])
                ->where('activa', true)->value('sede_id');
            abort_if($staffSiteId === null, 404);
        }
        $tablePermissions = [
            'usuarios' => 'users.view',
            'pacientes' => 'patients.view',
            'personal_salud' => 'personal.view',
            'personas_autorizadas' => 'authorized-people.view',
        ];
        foreach ([
            'usuarios' => ['usuarios.rut', 'personas.nombres as nombre', 'personas.apellido_paterno as apellidoPaterno', 'personas.apellido_materno as apellidoMaterno', 'personas.fecha_nacimiento', 'personas.telefono'],
            'pacientes' => ['pacientes.rut', 'pacientes.public_id', 'pacientes.activo', 'personas.nombres as nombre', 'personas.apellido_paterno as apellidoPaterno', 'personas.apellido_materno as apellidoMaterno', 'personas.fecha_nacimiento', 'personas.telefono', 'pacientes.direccion', 'pacientes.comuna', 'pacientes.sexo_registral', 'pacientes.prevision'],
            'personal_salud' => ['personal_salud.rut', 'personas.nombres as nombre', 'personas.apellido_paterno as apellidoPaterno', 'personas.apellido_materno as apellidoMaterno', 'personas.fecha_nacimiento', 'personas.telefono', 'personal_salud.tipo_profesional'],
            'personas_autorizadas' => ['personas_autorizadas.rut', 'personas.nombres as nombre', 'personas.apellido_paterno as apellidoPaterno', 'personas.apellido_materno as apellidoMaterno', 'personas.fecha_nacimiento', 'personas.telefono', 'personas_autorizadas.vinculo'],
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

            $query = DB::table($table)->join('personas', 'personas.persona_id', '=', "{$table}.persona_id");
            Rut::whereEquals($query, "{$table}.rut", $rut);
            if ($table === 'pacientes' && $type === 'pacientes' && $user->hasPermission('patients.edit')) {
                $columns[] = 'pacientes.email';
                $columns[] = 'pacientes.email_consent_at';
            }
            if ($table === 'usuarios' && $type === 'personal_salud') {
                if ($staffSiteId === null) {
                    continue;
                }
                $query->where('usuarios.sede_id', $staffSiteId);
            }
            if ($table === 'usuarios' && $type === 'usuarios') {
                if (($data['sede_creacion'] ?? false) && $user->hasPermission('sites.manage')) {
                    // La creación de una sede requiere detectar cuentas existentes a nivel institucional.
                    // No se aplica filtro por sede cuando el RUT ya pertenece a la misma organización.
                } else {
                $accountSiteId = $this->accountLookupSiteId($user, $siteScopeId, 'users.view');
                if ($accountSiteId === null) {
                    continue;
                }
                $query->where('usuarios.sede_id', $accountSiteId);
                }
            }
            $staffLookupSedeId = null;
            if ($table === 'personal_salud') {
                if ($type === 'personal_salud') {
                    $query->leftJoin('sedes', 'sedes.sede_id', '=', 'personal_salud.sede_id');
                    $columns[] = 'personal_salud.especialidad';
                    $columns[] = 'sedes.public_id as sede_public_id';
                    $columns[] = 'sedes.nombre as sede_nombre';
                }
                if ($type === 'usuarios') {
                    $staffLookupSedeId = $this->accountLookupSiteId(
                        $user,
                        $siteScopeId
                    );
                } elseif (! ($type === 'personal_salud' && $hasInstitutionalPersonnelScope)) {
                    $staffLookupSedeId = $sedeContext->currentSedeId($user);
                }

                if ($staffLookupSedeId === null && ! ($type === 'personal_salud' && $hasInstitutionalPersonnelScope)) {
                    continue;
                }
                if ($staffLookupSedeId !== null) {
                    $query->where('personal_salud.sede_id', $staffLookupSedeId);
                }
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
            if ($record && property_exists($record, 'email_consent_at')) {
                $record->email_consent = $record->email_consent_at !== null;
                unset($record->email_consent_at);
            }
            if ($table === 'personal_salud'
                && $type === 'personal_salud'
                && $record === null
                && $staffLookupSedeId !== null) {
                $globalQuery = DB::table('personal_salud');
                Rut::whereEquals($globalQuery, 'personal_salud.rut', $rut);
                $record = $globalQuery->first(['rut']);
            }
            if ($table === 'personal_salud' && $record) {
                // No se expone el RUT vinculado; basta un indicador para mostrar el estado de asociación.
                $record->tiene_cuenta = isset($record->usuario_rut) && $record->usuario_rut !== null;
                unset($record->usuario_rut);
            }
            if ($table === 'pacientes' && $record && is_string($record->public_id) && $record->public_id !== '') {
                $fichaPublicId = DB::table('fichas_pacientes')
                    ->where('paciente_rut', $record->rut)
                    ->value('public_id');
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

        $response = ['records' => $records];
        if ($user instanceof Usuario && (
            ($type === 'personal_salud' && $user->hasPermission('personal.create'))
            || ($type === 'usuarios' && $user->hasPermission('users.manage'))
        )) {
            $targetSiteId = $type === 'personal_salud'
                ? $staffSiteId
                : ($siteScopeId ?? $sedeContext->currentSedeId($user));
            // No se revelan la identidad ni la sede de registros fuera del alcance local.
            $response['conflict'] = (new AvailableStaffRut($type, $targetSiteId))->conflict($rut);
            if ($type === 'usuarios' && $response['conflict'] && $targetSiteId !== null
                && ! isset($records['usuarios']) && ! isset($records['personal_salud'])
                && $hasInstitutionalPersonnelScope && $user->hasPermission('personal.view')
                && ! ($data['sede_creacion'] ?? false)) {
                // Solo para visualización institucional. Una ficha de otra sede nunca es candidata a vinculación.
                $staff = DB::table('personal_salud')
                    ->join('personas', 'personas.persona_id', '=', 'personal_salud.persona_id')
                    ->where('personal_salud.activo', true);
                Rut::whereEquals($staff, 'personal_salud.rut', $rut);
                $response['staffIdentity'] = $staff->first([
                    'personas.nombres as nombre', 'personas.apellido_paterno as apellidoPaterno',
                    'personas.apellido_materno as apellidoMaterno', 'personas.fecha_nacimiento', 'personas.telefono',
                ]);
            }
        }

        return response()->json($response);
    }

    private function accountLookupSiteId(
        Usuario $user,
        ?int $requestedSiteId,
        string $requiredPermission = 'users.manage'
    ): ?int {
        $context = app(SedeContext::class);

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

        abort_unless($user->hasPermission($requiredPermission), 403);
        abort_unless($currentSiteId !== null && ($requestedSiteId === null || $requestedSiteId === $currentSiteId), 404);

        return $currentSiteId;
    }
}
