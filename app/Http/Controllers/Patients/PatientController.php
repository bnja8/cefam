<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

namespace App\Http\Controllers\Patients;

use App\Http\Controllers\Controller;
use App\Rules\PatientBirthDate;
use App\Services\Audit\AuditLogger;
use App\Services\People\PersonaService;
use App\Services\Patients\PatientFileService;
use App\Services\Notifications\EmailContactService;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeContext;
use App\Support\People\ChileanMobilePhone;
use App\Support\People\PersonName;
use App\Support\People\Rut;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PatientController extends Controller
{
    private const SEX_OPTIONS = [
        'FEMENINO' => 'Femenino',
        'MASCULINO' => 'Masculino',
        'INTERSEXUAL' => 'Intersexual',
        'NO_INFORMADO' => 'No informado',
    ];

    private const INSURANCE_OPTIONS = [
        'FONASA' => 'FONASA',
        'ISAPRE' => 'ISAPRE',
        'DIPRECA' => 'DIPRECA',
        'CAPREDENA' => 'CAPREDENA',
        'PARTICULAR' => 'Particular',
        'OTRA' => 'Otra',
        'SIN_PREVISION' => 'Sin previsión',
        'NO_INFORMADA' => 'No informada',
    ];

    public function search(Request $request, RecordAccessService $recordAccess): JsonResponse
    {
        $request->merge(['q' => trim((string) $request->query('q', ''))]);
        $filters = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:100'],
        ]);
        $term = $filters['q'];
        $query = DB::table('pacientes')->where('activo', true);
        if (preg_match('/^[0-9Kk.\s-]+$/u', $term)) {
            $rut = Rut::limpiarRut($term);
            if (Rut::validarRut($rut)) {
                $query->where('pacientes.rut', $rut);
            } elseif (preg_match('/^\d{6,8}$/', $rut) && ! str_contains($term, '-')) {
                // El prefijo sobre el RUT normalizado permite usar el índice y acota las sugerencias.
                $query->where('pacientes.rut', 'like', $rut.'%')->orderBy('pacientes.rut');
            } else {
                return response()->json([]);
            }
        } else {
            PersonName::whereMatches($query, 'pacientes', $term);
            PersonName::orderBy($query, 'pacientes');
        }

        $patients = $query
            ->limit(10)
            ->get(['rut', 'public_id', PersonName::expression('pacientes', 'nombre_completo')])
            ->each(function ($patient) use ($request, $recordAccess): void {
                $user = $request->user();
                if (! is_string($patient->public_id) || $patient->public_id === '') {
                    return;
                }

                if ($user?->hasPermission('dispensations.view') && $user?->hasPermission('dispensations.create')) {
                    $patient->dispensation_options_url = $recordAccess->signedRoute(
                        'dispensations.patient-options',
                        'pacientes',
                        $patient->public_id,
                        ['patientPublicId' => $patient->public_id],
                        $request
                    );
                    $patient->dispensation_store_url = $recordAccess->signedRoute(
                        'dispensations.store',
                        'pacientes',
                        $patient->public_id,
                        ['patientPublicId' => $patient->public_id],
                        $request,
                        60
                    );
                }
                if ($user?->hasPermission('patients.intakes.register')) {
                    $patient->intake_url = $recordAccess->signedRoute(
                        'patients.intakes.create',
                        'pacientes',
                        $patient->public_id,
                        ['patientPublicId' => $patient->public_id],
                        $request
                    );
                    $patient->intake_prefill_url = $recordAccess->signedRoute(
                        'patients.intakes.prefill',
                        'pacientes',
                        $patient->public_id,
                        ['patientPublicId' => $patient->public_id],
                        $request
                    );
                }
                if ($user?->hasPermission('recipes.view') && $user?->hasPermission('recipes.create')) {
                    $patient->prescription_store_url = $recordAccess->signedRoute(
                        'recipes.store',
                        'pacientes',
                        $patient->public_id,
                        ['patientPublicId' => $patient->public_id],
                        $request
                    );
                }
            });

        return response()->json($patients);
    }

    public function index(
        Request $request,
        RecordAccessService $recordAccess
    ): View|JsonResponse {
        $screen = $request->boolean('mostrar_formulario') ? 'create' : $request->route('screen', 'list');
        if ($screen === 'create') {
            abort_unless(auth()->user()?->hasPermission('patients.create'), 403);

            if ($request->expectsJson()) {
                return response()->json(['data' => ['activePrograms' => []]]);
            }

            return view('patients.index', [
                'screen' => 'create',
                'patients' => null,
                'activePrograms' => collect(),
                ...$this->demographicOptions(),
                'canViewQueue' => false,
                'canCreatePatient' => true,
            ]);
        }

        $canViewPrograms = $request->user()?->hasPermission('programs.view') ?? false;
        $canViewAuthorizedPeople = $request->user()?->hasPermission('authorized-people.view') ?? false;
        $filters = $request->validate([
            'buscar' => ['nullable', 'string', 'max:100'],
            'programa_id' => $canViewPrograms
                ? ['nullable', 'integer', 'exists:programas_salud,programa_id']
                : ['prohibited'],
            'estado' => ['nullable', Rule::in(['todos', 'activo', 'inactivo'])],
            'programa_estado' => $canViewPrograms
                ? ['nullable', Rule::in(['todos', 'con_programa', 'sin_programa'])]
                : ['prohibited'],
        ]);
        $today = now()->toDateString();
        $activeProgramEnrollment = fn ($query) => $query
            ->selectRaw('1')
            ->from('paciente_programa')
            ->join('programas_salud', 'programas_salud.programa_id', '=', 'paciente_programa.programa_id')
            ->whereColumn('paciente_programa.paciente_rut', 'pacientes.rut')
            ->where('paciente_programa.activo', true)
            ->where('programas_salud.activo', true)
            ->whereDate('paciente_programa.fecha_inicio', '<=', $today)
            ->where(function ($query) use ($today) {
                $query->whereNull('paciente_programa.fecha_termino')
                    ->orWhereDate('paciente_programa.fecha_termino', '>=', $today);
            });
        $activePrograms = $canViewPrograms
            ? app(SedeContext::class)->scope(DB::table('programas_salud'))
                ->where('activo', true)
                ->orderBy('nombre')
                ->get(['programa_id', 'nombre'])
            : collect();

        $patients = DB::table('pacientes')
            ->join('personas', 'personas.persona_id', '=', 'pacientes.persona_id')
            ->leftJoin('fichas_pacientes', 'fichas_pacientes.paciente_rut', '=', 'pacientes.rut')
            ->select('pacientes.*', 'personas.fecha_nacimiento', PersonName::expression('pacientes', 'nombre_completo'))
            ->addSelect('fichas_pacientes.public_id as ficha_public_id')
            ->when(($filters['estado'] ?? 'todos') === 'activo', fn ($query) => $query->where('pacientes.activo', true))
            ->when(($filters['estado'] ?? 'todos') === 'inactivo', fn ($query) => $query->where('pacientes.activo', false))
            ->when(($filters['programa_estado'] ?? 'todos') === 'con_programa' || ($filters['programa_id'] ?? null), function ($query) use ($activeProgramEnrollment, $filters) {
                $query->whereExists(fn ($activeEnrollment) => $activeProgramEnrollment($activeEnrollment)
                    ->when($filters['programa_id'] ?? null, fn ($programQuery, $programId) => $programQuery->where('programas_salud.programa_id', $programId)));
            })
            ->when(($filters['programa_estado'] ?? 'todos') === 'sin_programa', fn ($query) => $query->whereNotExists($activeProgramEnrollment))
            ->when($filters['buscar'] ?? null, function ($query, string $search) {
                $term = '%'.$search.'%';
                $query->where(function ($query) use ($search) {
                    $query->where(fn ($rutQuery) => Rut::whereMatches($rutQuery, 'pacientes.rut', $search))
                        ->orWhere(fn ($nameQuery) => PersonName::whereMatches($nameQuery, 'pacientes', $search));
                });
            })
            ->orderByDesc('fichas_pacientes.ficha_id')
            ->orderByDesc('pacientes.rut')
            ->paginate(app(\App\Support\Pagination\PaginationPageSize::class)->resolve('page'))
            ->withQueryString();

        $patientRuts = $patients->getCollection()->pluck('rut')->filter()->values()->all();
        $activeEnrollments = $canViewPrograms && $patientRuts !== []
            ? DB::table('paciente_programa')
                ->join('programas_salud', 'programas_salud.programa_id', '=', 'paciente_programa.programa_id')
                ->whereIn('paciente_programa.paciente_rut', $patientRuts)
                ->where('paciente_programa.activo', true)
                ->where('programas_salud.activo', true)
                ->whereDate('paciente_programa.fecha_inicio', '<=', now()->toDateString())
                ->where(function ($query) {
                    $query->whereNull('paciente_programa.fecha_termino')
                        ->orWhereDate('paciente_programa.fecha_termino', '>=', now()->toDateString());
                })
                ->get(['paciente_programa.paciente_rut', 'programas_salud.nombre'])
            : collect();
        $programsByPatient = $activeEnrollments->groupBy('paciente_rut');
        $authorizedPeople = $canViewAuthorizedPeople && $patientRuts !== []
            ? DB::table('personas_autorizadas')
                ->whereIn('paciente_rut', $patientRuts)
                ->tap(fn ($query) => PersonName::orderBy($query, 'personas_autorizadas'))
                ->get([
                    'paciente_rut',
                    'rut',
                    PersonName::expression('personas_autorizadas', 'nombre_completo'),
                    'vinculo',
                    'activo',
                ])
            : collect();
        $authorizedPeopleByPatient = $authorizedPeople->groupBy('paciente_rut');
        $patients->getCollection()->transform(function ($patient) use ($programsByPatient, $authorizedPeopleByPatient) {
            $patient->programas = $programsByPatient->get($patient->rut, collect());
            $patient->personas_autorizadas = $authorizedPeopleByPatient->get($patient->rut, collect());

            return $patient;
        });

        $patients->getCollection()->each(function ($patient) use ($request, $recordAccess): void {
            $patient->intake_url = null;
            $patient->file_url = is_string($patient->ficha_public_id) && $patient->ficha_public_id !== ''
                ? $recordAccess->signedRoute(
                    'patients.file', 'fichas', $patient->ficha_public_id,
                    ['fichaPublicId' => $patient->ficha_public_id], $request
                )
                : null;
            if ($request->expectsJson() && auth()->user()?->hasPermission('patients.edit')) {
                $patient->edit_url = $recordAccess->signedRoute(
                    'api.v1.patients.edit', 'pacientes', $patient->public_id,
                    ['patientPublicId' => $patient->public_id], $request
                );
                $patient->update_url = $recordAccess->signedRoute(
                    'api.v1.patients.update', 'pacientes', $patient->public_id,
                    ['patientPublicId' => $patient->public_id], $request
                );
            }
            if (auth()->user()?->hasPermission('patients.intakes.register')
                && is_string($patient->public_id)
                && $patient->public_id !== '') {
                $patient->intake_url = $recordAccess->signedRoute(
                    'patients.intakes.create',
                    'pacientes',
                    $patient->public_id,
                    ['patientPublicId' => $patient->public_id],
                    $request
                );
            }
        });

        if ($request->expectsJson()) {
            return response()->json([
                'data' => $patients->items(),
                'meta' => [
                    'current_page' => $patients->currentPage(),
                    'last_page' => $patients->lastPage(),
                    'per_page' => $patients->perPage(),
                    'total' => $patients->total(),
                ],
                'options' => ['activePrograms' => $activePrograms],
            ]);
        }

        return view('patients.index', [
            'patients' => $patients,
            'activePrograms' => $activePrograms,
            'screen' => $screen,
            'canViewQueue' => $request->user()->hasRoutePermissions('patients.queue.index'),
            'canViewFollowUps' => $request->user()->hasRoutePermissions('patients.followups.index'),
            'canCreatePatient' => $request->user()->hasPermission('patients.create'),
            'canViewPrograms' => $canViewPrograms,
            'canViewAuthorizedPeople' => $canViewAuthorizedPeople,
        ]);
    }

    // Valida y guarda un nuevo registro.
    public function store(
        Request $request,
        AuditLogger $audit,
        PatientFileService $patientFiles,
        RecordAccessService $recordAccess,
        EmailContactService $emailContacts,
        PersonaService $personas
    ): RedirectResponse|JsonResponse {
        $this->authorizePermission('patients.create', $audit, 'pacientes');
        $emailInput = $request->input('email');
        $request->merge([
            'rut' => Rut::limpiarRut((string) $request->input('rut', '')),
            'telefono' => ChileanMobilePhone::normalize($request->input('telefono')),
            'email' => is_string($emailInput) ? mb_strtolower(trim($emailInput)) : $emailInput,
        ]);
        $data = $request->validate([
            'rut' => [
                'required',
                'string',
                'max:9',
                'regex:/^\d{7,8}[0-9K]$/',
                fn ($attribute, $value, $fail) => Rut::validarRut($value) ?: $fail('El RUT ingresado no es válido.'),
                Rule::unique('pacientes', 'rut'),
            ],
            'nombre' => ['required', 'string', 'max:50'],
            'apellidoPaterno' => ['required', 'string', 'max:50'],
            'apellidoMaterno' => ['required', 'string', 'max:50'],
            'fecha_nacimiento' => ['required', 'bail', new PatientBirthDate],
            'telefono' => ['nullable', 'string', 'regex:/^\+56 9 \d{8}$/'],
            'email' => ['nullable', 'required_if:email_consent,1', 'email:rfc', 'max:254'],
            'email_consent' => ['nullable', 'boolean'],
            'direccion' => ['nullable', 'string', 'max:180'],
            'comuna' => ['nullable', 'string', 'max:100'],
            'sexo_registral' => ['nullable', Rule::in(array_keys(self::SEX_OPTIONS))],
            'prevision' => ['nullable', Rule::in(array_keys(self::INSURANCE_OPTIONS))],
        ]);
        $emailConsent = $request->boolean('email_consent');
        unset($data['email_consent']);
        $personData = $data;
        unset($personData['email'], $personData['email_consent_at'], $personData['email_verified_at'], $personData['direccion'], $personData['comuna'], $personData['sexo_registral'], $personData['prevision']);
        $patientData = $data;
        unset($patientData['nombre'], $patientData['apellidoPaterno'], $patientData['apellidoMaterno'], $patientData['fecha_nacimiento'], $patientData['telefono']);

        DB::transaction(function () use ($data, $personData, $patientData, $personas, $audit, $patientFiles, $emailConsent) {
            $personaId = $personas->createIfMissing($personData);
            DB::table('pacientes')->insert($patientData + [
                'persona_id' => $personaId,
                'public_id' => (string) Str::uuid(),
                'activo' => true,
                'email_verified_at' => null,
                'email_consent_at' => $emailConsent ? now() : null,
            ]);
            $personas->syncContactClaims($data['rut']);
            $patientFiles->ensureForPatient($data['rut']);
            $audit->record('CREACION', 'pacientes', $data['rut'], 'EXITOSO', ['rut' => $data['rut']]);
        });
        if ($emailConsent && ! empty($data['email'])) {
            $emailContacts->sendVerification('paciente', $data['rut']);
        }

        if ($request->expectsJson()) {
            $patient = DB::table('pacientes')->where('rut', $data['rut'])->first(['public_id']);
            $fichaPublicId = DB::table('fichas_pacientes')
                ->where('paciente_rut', $data['rut'])
                ->value('public_id');
            $data['public_id'] = $patient?->public_id;
            $data['file_url'] = $recordAccess->signedRoute(
                'patients.file',
                'fichas',
                (string) $fichaPublicId,
                ['fichaPublicId' => $fichaPublicId],
                $request
            );

            return response()->json(['message' => 'Paciente registrado correctamente.', 'data' => $data], 201);
        }

        $patient = DB::table('pacientes')->where('rut', $data['rut'])->first(['public_id']);
        $fichaPublicId = DB::table('fichas_pacientes')->where('paciente_rut', $data['rut'])->value('public_id');
        abort_unless($patient && is_string($patient->public_id) && $patient->public_id !== '', 404);
        abort_unless(is_string($fichaPublicId) && $fichaPublicId !== '', 404);

        return redirect()->to($recordAccess->signedRoute(
            'patients.file',
            'fichas',
            $fichaPublicId,
            ['fichaPublicId' => $fichaPublicId],
            $request
        ))->with('status', 'Paciente registrado. Desde su ficha puedes ingresar la primera atención al historial.');
    }

    public function edit(
        string $patientPublicId,
        AuditLogger $audit,
        Request $request,
        RecordAccessService $recordAccess
    ): View|JsonResponse {
        $this->authorizePermission('patients.edit', $audit, 'pacientes');
        $patient = DB::table('pacientes')
            ->join('personas', 'personas.persona_id', '=', 'pacientes.persona_id')
            ->where('pacientes.public_id', $patientPublicId)
            ->first([
                'pacientes.*',
                'personas.nombres as nombre',
                'personas.apellido_paterno as apellidoPaterno',
                'personas.apellido_materno as apellidoMaterno',
                'personas.fecha_nacimiento',
                'personas.telefono',
            ]);
        abort_unless($patient, 404);
        $patient->ficha_public_id = DB::table('fichas_pacientes')
            ->where('paciente_rut', $patient->rut)
            ->value('public_id');

        $updateRoute = $request->routeIs('api.v1.*') ? 'api.v1.patients.update' : 'patients.update';
        $patient->update_url = $recordAccess->signedRoute(
            $updateRoute,
            'pacientes',
            $patient->public_id,
            ['patientPublicId' => $patient->public_id],
            $request
        );

        if ($request->expectsJson()) {
            return response()->json(['data' => $patient]);
        }

        return view('patients.edit', [
            'patient' => $patient,
            'cancelUrl' => $recordAccess->signedRoute('patients.file', 'fichas', $patient->ficha_public_id, [
                'fichaPublicId' => $patient->ficha_public_id,
            ], $request),
            ...$this->demographicOptions(),
        ]);
    }

    // Valida y actualiza el registro existente.
    public function update(
        Request $request,
        string $patientPublicId,
        AuditLogger $audit,
        RecordAccessService $recordAccess,
        EmailContactService $emailContacts,
        PersonaService $personas
    ): RedirectResponse|JsonResponse {
        $this->authorizePermission('patients.edit', $audit, 'pacientes');
        $patient = DB::table('pacientes')
            ->join('personas', 'personas.persona_id', '=', 'pacientes.persona_id')
            ->where('pacientes.public_id', $patientPublicId)
            ->first([
                'pacientes.*',
                'personas.nombres as nombre',
                'personas.apellido_paterno as apellidoPaterno',
                'personas.apellido_materno as apellidoMaterno',
                'personas.fecha_nacimiento',
                'personas.telefono',
            ]);
        abort_unless($patient, 404);
        $emailInput = $request->input('email', $patient->email);
        $request->merge([
            'rut' => Rut::limpiarRut((string) $request->input('rut', '')),
            'telefono' => ChileanMobilePhone::normalize($request->input('telefono')),
            'email' => is_string($emailInput) ? mb_strtolower(trim($emailInput)) : $emailInput,
        ]);
        $data = $request->validate([
            'rut' => [
                'required', 'string', 'max:9', 'regex:/^\d{7,8}[0-9K]$/',
                fn ($attribute, $value, $fail) => Rut::validarRut($value) ?: $fail('El RUT ingresado no es válido.'),
                Rule::unique('pacientes', 'rut')->ignore($patient->rut, 'rut'),
                fn ($attribute, $value, $fail) => $value === $patient->rut ?: $fail('El RUT no se puede modificar porque identifica al paciente.'),
            ],
            'nombre' => ['required', 'string', 'max:50'],
            'apellidoPaterno' => ['required', 'string', 'max:50'],
            'apellidoMaterno' => ['required', 'string', 'max:50'],
            'fecha_nacimiento' => ['required', 'bail', new PatientBirthDate],
            'telefono' => ['nullable', 'string', 'regex:/^\+56 9 \d{8}$/'],
            'email' => ['nullable', 'required_if:email_consent,1', 'email:rfc', 'max:254'],
            'email_consent' => ['sometimes', 'nullable', 'boolean'],
            'direccion' => ['nullable', 'string', 'max:180'],
            'comuna' => ['nullable', 'string', 'max:100'],
            'sexo_registral' => ['nullable', Rule::in(array_keys(self::SEX_OPTIONS))],
            'prevision' => ['nullable', Rule::in(array_keys(self::INSURANCE_OPTIONS))],
        ]);
        $emailChanged = mb_strtolower((string) ($patient->email ?? '')) !== mb_strtolower((string) ($data['email'] ?? ''));
        $emailConsent = $request->has('email_consent')
            ? $request->boolean('email_consent')
            : $patient->email_consent_at !== null;
        $data['activo'] = $request->boolean('activo');
        $data['email_verified_at'] = $emailChanged ? null : $patient->email_verified_at;
        $data['email_consent_at'] = ! $emailConsent || empty($data['email'])
            ? null
            : (($emailChanged || $patient->email_consent_at === null) ? now() : $patient->email_consent_at);
        unset($data['email_consent']);
        $personData = $data;
        unset($personData['email'], $personData['email_consent_at'], $personData['email_verified_at'], $personData['activo'], $personData['direccion'], $personData['comuna'], $personData['sexo_registral'], $personData['prevision']);
        $patientData = $data;
        unset($patientData['nombre'], $patientData['apellidoPaterno'], $patientData['apellidoMaterno'], $patientData['fecha_nacimiento'], $patientData['telefono']);
        if ($emailChanged) {
            DB::table('email_verification_tokens')
                ->where('subject_type', 'paciente')
                ->where('subject_rut', $patient->rut)
                ->delete();
        }
        DB::transaction(function () use ($patientData, $personData, $personas, $patient): void {
            $personas->update($patient->rut, $personData);
            DB::table('pacientes')->where('rut', $patient->rut)->update($patientData);
            $personas->syncContactClaims($patient->rut);
        });
        if (! empty($data['email']) && $emailConsent && ($emailChanged || $patient->email_consent_at === null)) {
            $emailContacts->sendVerification('paciente', $patient->rut);
        }
        $audit->record('ACTUALIZACION', 'pacientes', null, 'EXITOSO', ['public_id' => $patientPublicId, 'activo' => $data['activo']]);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Datos del paciente actualizados.', 'data' => $data]);
        }

        $fichaPublicId = DB::table('fichas_pacientes')->where('paciente_rut', $patient->rut)->value('public_id');
        abort_unless(is_string($fichaPublicId) && $fichaPublicId !== '', 404);

        return redirect()->to($recordAccess->signedRoute(
            'patients.file',
            'fichas',
            $fichaPublicId,
            ['fichaPublicId' => $fichaPublicId],
            $request
        ))->with('status', 'Datos del paciente actualizados.');
    }

    private function demographicOptions(): array
    {
        return [
            'sexOptions' => self::SEX_OPTIONS,
            'insuranceOptions' => self::INSURANCE_OPTIONS,
            'communeSuggestions' => DB::table('ciudades')->orderBy('nombre')->distinct()->pluck('nombre')
                ->merge(DB::table('pacientes')->whereNotNull('comuna')->where('comuna', '<>', '')->distinct()->pluck('comuna'))
                ->map(static fn ($name): string => trim((string) $name))
                ->filter()->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE)->values(),
        ];
    }
}
