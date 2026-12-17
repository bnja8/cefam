<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

namespace App\Http\Controllers\AuthorizedPeople;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Rules\PatientBirthDate;
use App\Services\Audit\AuditLogger;
use App\Services\People\PersonaService;
use App\Services\Records\RecordAccessService;
use App\Support\People\ChileanMobilePhone;
use App\Support\People\PersonName;
use App\Support\People\Rut;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AuthorizedPersonController extends Controller
{
    public function index(Request $request, RecordAccessService $recordAccess): View|JsonResponse
    {
        $user = Auth::user();
        abort_unless($user instanceof Usuario, 401);
        /** @var Usuario $user */
        $screen = $request->route('screen', 'list');
        if ($screen === 'create') {
            abort_unless($user->hasPermission('authorized-people.manage'), 403);

            if ($request->expectsJson()) {
                $patients = DB::table('pacientes')->where('activo', true)
                    ->tap(fn ($query) => PersonName::orderBy($query, 'pacientes'))
                    ->get(['rut', PersonName::expression('pacientes', 'nombre_completo')]);

                return response()->json([
                    'data' => [],
                    'options' => [
                        'patients' => $patients,
                        'activePatientCount' => $patients->count(),
                    ],
                ]);
            }

            $activePatientCount = DB::table('pacientes')->where('activo', true)->count();

            return view('authorized-people.index', [
                'screen' => 'create',
                'canRegister' => true,
                'activePatientCount' => $activePatientCount,
                'selectedPatient' => DB::table('pacientes')
                    ->where('rut', old('paciente_rut', $request->query('paciente_rut')))
                    ->where('activo', true)
                    ->first(['rut', PersonName::expression('pacientes', 'nombre_completo')]),
            ]);
        }

        $filters = $request->validate([
            'buscar' => ['nullable', 'string', 'max:100'],
            'paciente_rut' => ['nullable', 'string', 'max:12', 'exists:pacientes,rut'],
            'estado' => ['nullable', Rule::in(['activo', 'inactivo'])],
        ]);

        $authorizedPeople = DB::table('personas_autorizadas')
            ->join('pacientes', 'pacientes.rut', '=', 'personas_autorizadas.paciente_rut')
            ->when($filters['paciente_rut'] ?? null, fn ($query, $patientRut) => $query->where('pacientes.rut', $patientRut))
            ->when(($filters['estado'] ?? null) === 'activo', fn ($query) => $query->where('personas_autorizadas.activo', true))
            ->when(($filters['estado'] ?? null) === 'inactivo', fn ($query) => $query->where('personas_autorizadas.activo', false))
            ->when($filters['buscar'] ?? null, function ($query, string $search) {
                $term = '%'.$search.'%';
                $query->where(function ($query) use ($search, $term) {
                    $query->where(fn ($rutQuery) => Rut::whereMatches($rutQuery, 'personas_autorizadas.rut', $search))
                        ->orWhere(fn ($rutQuery) => Rut::whereMatches($rutQuery, 'pacientes.rut', $search))
                        ->orWhere('personas_autorizadas.vinculo', 'like', $term)
                        ->orWhere(function ($nameQuery) use ($search) {
                            PersonName::whereMatches($nameQuery, 'personas_autorizadas', $search);
                        })
                        ->orWhere(function ($nameQuery) use ($search) {
                            PersonName::whereMatches($nameQuery, 'pacientes', $search);
                        });
                });
            })
            ->join('personas', 'personas.persona_id', '=', 'personas_autorizadas.persona_id')
            ->orderByDesc('personas_autorizadas.persona_autorizada_id')
            ->paginate(app(\App\Support\Pagination\PaginationPageSize::class)->resolve('page'), [
                'personas_autorizadas.persona_autorizada_id',
                'personas_autorizadas.public_id',
                'personas_autorizadas.rut',
                'personas_autorizadas.vinculo',
                'personas_autorizadas.activo',
                'pacientes.rut as paciente_rut',
                PersonName::expression('personas_autorizadas', 'nombre_completo'),
                PersonName::expression('pacientes', 'paciente'),
            ])
            ->withQueryString();

        $selectedPatientFilter = isset($filters['paciente_rut'])
            ? DB::table('pacientes')->where('rut', $filters['paciente_rut'])
                ->first(['rut', PersonName::expression('pacientes', 'nombre_completo')])
            : null;

        $routePrefix = $request->routeIs('api.v1.*') ? 'api.v1.' : '';
        $authorizedPeople->getCollection()->each(function ($person) use ($recordAccess, $request, $routePrefix, $user): void {
            if (! $user->hasPermission('authorized-people.manage')
                || ! is_string($person->public_id)
                || $person->public_id === '') {
                return;
            }
            $person->edit_url = $recordAccess->signedRoute(
                $routePrefix.'authorized-people.edit', 'personas_autorizadas', $person->public_id,
                ['authorizedPersonPublicId' => $person->public_id], $request
            );
            $person->update_url = $recordAccess->signedRoute(
                $routePrefix.'authorized-people.update', 'personas_autorizadas', $person->public_id,
                ['authorizedPersonPublicId' => $person->public_id], $request
            );
            $person->toggle_url = $recordAccess->signedRoute(
                $routePrefix.'authorized-people.toggle', 'personas_autorizadas', $person->public_id,
                ['authorizedPersonPublicId' => $person->public_id], $request
            );
        });

        if ($request->expectsJson()) {
            return response()->json([
                'data' => $authorizedPeople->items(),
                'meta' => [
                    'current_page' => $authorizedPeople->currentPage(),
                    'last_page' => $authorizedPeople->lastPage(),
                    'per_page' => $authorizedPeople->perPage(),
                    'total' => $authorizedPeople->total(),
                ],
                'options' => [
                    'selectedPatient' => $selectedPatientFilter,
                ],
            ]);
        }

        return view('authorized-people.index', [
            'screen' => 'list',
            'showAdministratorActions' => $user->hasAnyRole(['Administrador']),
            'authorizedPeople' => $authorizedPeople,
            'filters' => $filters,
            'canRegister' => $user->hasPermission('authorized-people.manage'),
            'selectedPatientFilter' => $selectedPatientFilter,
        ]);
    }

    // Valida y guarda un nuevo registro.
    public function store(
        Request $request,
        AuditLogger $audit,
        RecordAccessService $recordAccess,
        PersonaService $personas
    ): RedirectResponse|JsonResponse
    {
        $user = Auth::user();
        if (! $user instanceof Usuario || ! $user->hasPermission('authorized-people.manage')) {
            $audit->record('ACCESO_DENEGADO', 'personas_autorizadas', null, 'RECHAZADO');
            abort(403);
        }

        $request->merge([
            'rut' => Rut::limpiarRut((string) $request->input('rut', '')),
            'telefono' => ChileanMobilePhone::normalize($request->input('telefono')),
        ]);
        $data = $request->validate([
            'paciente_rut' => ['required', 'string', 'max:12', 'exists:pacientes,rut,activo,1'],
            'return_patient_public_id' => [
                'nullable', 'string',
                Rule::exists('pacientes', 'public_id')->where(fn ($query) => $query
                    ->where('rut', $request->input('paciente_rut'))),
            ],
            'rut' => [
                'required',
                'string',
                'max:9',
                'regex:/^\d{7,8}[0-9K]$/',
                fn ($attribute, $value, $fail) => Rut::validarRut($value) ?: $fail('El RUT ingresado no es válido.'),
                Rule::unique('personas_autorizadas', 'rut')->where('paciente_rut', $request->input('paciente_rut')),
            ],
            'nombre' => ['required', 'string', 'max:50'],
            'apellidoPaterno' => ['required', 'string', 'max:50'],
            'apellidoMaterno' => ['required', 'string', 'max:50'],
            'fecha_nacimiento' => ['nullable', 'bail', new PatientBirthDate],
            'telefono' => ['nullable', 'string', 'regex:/^\+56 9 \d{8}$/'],
            'vinculo' => ['required', 'string', 'max:100'],
        ]);

        $returnPatientPublicId = $data['return_patient_public_id'] ?? null;
        unset($data['return_patient_public_id']);

        $authorizedPersonPublicId = (string) Str::uuid();
        $personData = $data;
        unset($personData['paciente_rut'], $personData['vinculo']);
        $authorizedData = $data;
        unset($authorizedData['nombre'], $authorizedData['apellidoPaterno'], $authorizedData['apellidoMaterno'], $authorizedData['fecha_nacimiento'], $authorizedData['telefono']);
        $authorizedPersonId = DB::transaction(function () use ($personas, $personData, $authorizedData, $authorizedPersonPublicId): int {
            $personaId = $personas->createIfMissing($personData);
            $id = DB::table('personas_autorizadas')->insertGetId($authorizedData + [
            'persona_id' => $personaId,
            'public_id' => $authorizedPersonPublicId,
            'activo' => true,
            ]);
            $personas->syncContactClaims((string) $authorizedData['rut']);

            return $id;
        });
        $audit->record('CREACION', 'personas_autorizadas', $authorizedPersonId, 'EXITOSO', [
            'rut' => $data['rut'],
            'paciente_rut' => $data['paciente_rut'],
        ]);

        if ($request->expectsJson()) {
            $routeName = $request->routeIs('api.v1.*')
                ? 'api.v1.authorized-people.edit'
                : 'authorized-people.edit';

            return response()->json([
                'message' => 'Persona autorizada registrada.',
                'data' => [
                    'public_id' => $authorizedPersonPublicId,
                    'edit_url' => $recordAccess->signedRoute(
                        $routeName,
                        'personas_autorizadas',
                        $authorizedPersonPublicId,
                        ['authorizedPersonPublicId' => $authorizedPersonPublicId],
                        $request
                    ),
                ] + $data,
            ], 201);
        }

        if (is_string($returnPatientPublicId) && $returnPatientPublicId !== '') {
            $fichaPublicId = DB::table('fichas_pacientes')->where('paciente_rut', $data['paciente_rut'])->value('public_id');
            abort_unless(is_string($fichaPublicId) && $fichaPublicId !== '', 404);

            return redirect()->to($recordAccess->signedRoute(
                'patients.file',
                'fichas',
                $fichaPublicId,
                ['fichaPublicId' => $fichaPublicId],
                $request
            ))->with('status', 'Persona autorizada asociada al paciente.');
        }

        return redirect()->route('authorized-people.index')->with('status', 'Persona autorizada registrada.');
    }

    public function edit(
        string $authorizedPersonPublicId,
        AuditLogger $audit,
        Request $request,
        RecordAccessService $recordAccess
    ): View|JsonResponse {
        $authorizedPerson = DB::table('personas_autorizadas')
            ->join('personas', 'personas.persona_id', '=', 'personas_autorizadas.persona_id')
            ->where('personas_autorizadas.public_id', $authorizedPersonPublicId)
            ->first([
                'personas_autorizadas.*',
                'personas.nombres as nombre',
                'personas.apellido_paterno as apellidoPaterno',
                'personas.apellido_materno as apellidoMaterno',
                'personas.fecha_nacimiento',
                'personas.telefono',
            ]);
        abort_unless($authorizedPerson, 404);
        $authorizedPersonId = (int) $authorizedPerson->persona_autorizada_id;
        $this->authorizePermission('authorized-people.manage', $audit, 'personas_autorizadas', $authorizedPersonId);
        $updateRoute = $request->routeIs('api.v1.*')
            ? 'api.v1.authorized-people.update'
            : 'authorized-people.update';
        $authorizedPerson->update_url = $recordAccess->signedRoute(
            $updateRoute, 'personas_autorizadas', $authorizedPersonPublicId,
            ['authorizedPersonPublicId' => $authorizedPersonPublicId], $request
        );

        $selectedPatient = DB::table('pacientes')
            ->where('rut', old('paciente_rut', $authorizedPerson->paciente_rut))
            ->first(['rut', PersonName::expression('pacientes', 'nombre_completo')]);
        if ($request->expectsJson()) {
            return response()->json([
                'data' => $authorizedPerson,
                'options' => [
                    'patients' => DB::table('pacientes')->where('activo', true)->tap(fn ($query) => PersonName::orderBy($query, 'pacientes'))
                        ->get(['rut', PersonName::expression('pacientes', 'nombre_completo')]),
                    'selectedPatient' => $selectedPatient,
                ],
            ]);
        }

        return view('authorized-people.edit', [
            'authorizedPerson' => $authorizedPerson,
            'selectedPatient' => $selectedPatient,
        ]);
    }

    // Valida y actualiza el registro existente.
    public function update(Request $request, string $authorizedPersonPublicId, AuditLogger $audit, PersonaService $personas): RedirectResponse|JsonResponse
    {
        $authorizedPerson = DB::table('personas_autorizadas')
            ->join('personas', 'personas.persona_id', '=', 'personas_autorizadas.persona_id')
            ->where('personas_autorizadas.public_id', $authorizedPersonPublicId)
            ->first([
                'personas_autorizadas.*',
                'personas.nombres as nombre',
                'personas.apellido_paterno as apellidoPaterno',
                'personas.apellido_materno as apellidoMaterno',
                'personas.fecha_nacimiento',
                'personas.telefono',
            ]);
        abort_unless($authorizedPerson, 404);
        $authorizedPersonId = (int) $authorizedPerson->persona_autorizada_id;
        $this->authorizePermission('authorized-people.manage', $audit, 'personas_autorizadas', $authorizedPersonId);
        $request->merge([
            'rut' => Rut::limpiarRut((string) $request->input('rut', '')),
            'telefono' => ChileanMobilePhone::normalize($request->input('telefono')),
        ]);
        $data = $request->validate([
            'paciente_rut' => ['required', 'string', 'max:12', 'exists:pacientes,rut,activo,1'],
            'rut' => [
                'required', 'string', 'max:9', 'regex:/^\d{7,8}[0-9K]$/',
                fn ($attribute, $value, $fail) => Rut::validarRut($value) ?: $fail('El RUT ingresado no es válido.'),
                fn ($attribute, $value, $fail) => $value === $authorizedPerson->rut ?: $fail('El RUT de la persona autorizada no se puede modificar.'),
                Rule::unique('personas_autorizadas', 'rut')
                    ->where('paciente_rut', $request->input('paciente_rut'))
                    ->ignore($authorizedPersonId, 'persona_autorizada_id'),
            ],
            'nombre' => ['required', 'string', 'max:50'],
            'apellidoPaterno' => ['required', 'string', 'max:50'],
            'apellidoMaterno' => ['required', 'string', 'max:50'],
            'fecha_nacimiento' => ['nullable', 'bail', new PatientBirthDate],
            'telefono' => ['nullable', 'string', 'regex:/^\+56 9 \d{8}$/'],
            'vinculo' => ['required', 'string', 'max:100'],
        ]);
        $data['activo'] = $request->boolean('activo');
        $personas->update($authorizedPerson->rut, $data);
        unset($data['nombre'], $data['apellidoPaterno'], $data['apellidoMaterno'], $data['fecha_nacimiento'], $data['telefono']);
        DB::table('personas_autorizadas')->where('persona_autorizada_id', $authorizedPersonId)->update($data);
        $personas->syncContactClaims($authorizedPerson->rut);
        $audit->record('ACTUALIZACION', 'personas_autorizadas', $authorizedPersonId, 'EXITOSO', [
            'rut' => $data['rut'],
            'paciente_rut' => $data['paciente_rut'],
            'activo' => $data['activo'],
        ]);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Datos de la persona autorizada actualizados.', 'data' => $data]);
        }

        return redirect()->route('authorized-people.index')->with('status', 'Datos de la persona autorizada actualizados.');
    }

    public function toggle(string $authorizedPersonPublicId, AuditLogger $audit, Request $request): RedirectResponse|JsonResponse
    {
        $authorizedPerson = DB::table('personas_autorizadas')->where('public_id', $authorizedPersonPublicId)->first();
        abort_unless($authorizedPerson, 404);
        $authorizedPersonId = (int) $authorizedPerson->persona_autorizada_id;
        $this->authorizePermission('authorized-people.manage', $audit, 'personas_autorizadas', $authorizedPersonId);

        $active = ! $authorizedPerson->activo;
        DB::table('personas_autorizadas')->where('persona_autorizada_id', $authorizedPersonId)->update(['activo' => $active]);
        $audit->record('CAMBIO_ESTADO', 'personas_autorizadas', $authorizedPersonId, 'EXITOSO', ['activo' => $active]);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Estado de la persona autorizada actualizado.', 'data' => ['activo' => $active]]);
        }

        return redirect()->route('authorized-people.index')->with('status', 'Estado de la persona autorizada actualizado.');
    }
}
