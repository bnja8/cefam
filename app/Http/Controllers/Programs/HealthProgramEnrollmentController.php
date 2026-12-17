<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

namespace App\Http\Controllers\Programs;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Rules\FourDigitDate;
use App\Services\Audit\AuditLogger;
use App\Services\Patients\MedicalProfessionalService;
use App\Services\Programs\HealthProgramEnrollmentService;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class HealthProgramEnrollmentController extends Controller
{
    public function options(
        string $programPublicId,
        SedeContext $sedeContext,
        AuditLogger $audit
    ): JsonResponse {
        $user = Auth::user();
        if (! $user instanceof Usuario || ! $user->hasPermission('programs.enroll')) {
            $audit->record('ACCESO_DENEGADO', 'programas_salud', null, 'RECHAZADO');
            abort(403);
        }
        $sedeId = $sedeContext->writeSedeId();
        $program = DB::table('programas_salud')
            ->where('public_id', $programPublicId)
            ->where('sede_id', $sedeId)
            ->where('activo', true)
            ->whereNotNull('fecha_inicio')
            ->whereNotNull('fecha_termino')
            ->whereDate('fecha_termino', '>=', now()->toDateString())
            ->first(['programa_id', 'public_id', 'nombre', 'fecha_inicio', 'fecha_termino']);
        abort_unless($program, 404);

        return response()->json([
            'data' => [
                'program' => $program,
                'products' => DB::table('programa_productos')
                    ->join('productos', 'productos.producto_id', '=', 'programa_productos.producto_id')
                    ->where('programa_productos.programa_id', $program->programa_id)
                    ->where('productos.sede_id', $sedeId)
                    ->where('productos.activo', true)
                    ->orderBy('productos.nombre')
                    ->get([
                        'programa_productos.producto_id',
                        'programa_productos.cantidad_maxima',
                        'productos.nombre',
                    ]),
            ],
        ]);
    }

    public function enrollFromConsultation(
        Request $request,
        string $patientPublicId,
        string $intakePublicId,
        string $consultationPublicId,
        SedeContext $sedeContext,
        MedicalProfessionalService $professionals,
        HealthProgramEnrollmentService $enrollment,
        RecordAccessService $recordAccess,
        AuditLogger $audit
    ): RedirectResponse|JsonResponse {
        $user = Auth::user();
        if (! $user instanceof Usuario
            || ! $user->hasPermission('patients.consultations.attend')
            || ! $user->hasPermission('programs.enroll')) {
            $audit->record('ACCESO_DENEGADO', 'paciente_programa', null, 'RECHAZADO');
            abort(403);
        }

        $sedeId = $sedeContext->writeSedeId();
        $userId = (string) $user->getAuthIdentifier();
        $professional = $professionals->forAttendingUser($user, $sedeId);
        $patient = DB::table('pacientes')->where('public_id', $patientPublicId)->where('activo', true)->first(['rut']);
        abort_unless($patient, 404);
        $intake = DB::table('ingresos_pacientes')
            ->where('public_id', $intakePublicId)
            ->where('paciente_rut', $patient->rut)
            ->where('sede_id', $sedeId)
            ->where('estado', 'EN_CONSULTA')
            ->where('atendido_por_rut', $userId)
            ->first(['ingreso_id']);
        abort_unless($intake, 404);
        $consultation = DB::table('consultas_medicas')
            ->where('public_id', $consultationPublicId)
            ->where('ingreso_id', $intake->ingreso_id)
            ->where('usuario_rut', $userId)
            ->where('estado', 'BORRADOR')
            ->when(
                $professional !== null,
                fn ($query) => $query->where('profesional_rut', $professional->rut),
                fn ($query) => $query->whereNull('profesional_rut')
            )
            ->first(['consulta_id']);
        abort_unless($consultation, 404);

        $data = $request->validate([
            'programa_public_id' => [
                'required',
                'string',
                Rule::exists('programas_salud', 'public_id')
                    ->where('sede_id', $sedeId)
                    ->where('activo', true),
            ],
            'fecha_inicio' => ['required', 'bail', new FourDigitDate],
            'fecha_termino' => ['required', 'bail', new FourDigitDate, 'after_or_equal:fecha_inicio'],
            'cobertura' => ['nullable', 'string', 'max:255'],
            'detalles' => ['required', 'array', 'min:1', 'max:30'],
            'detalles.*' => ['required', 'array'],
            'detalles.*.producto_id' => ['required', 'integer', 'distinct'],
            'detalles.*.periodo_inicio' => ['required', 'bail', new FourDigitDate],
            'detalles.*.periodo_termino' => ['required', 'bail', new FourDigitDate],
            'detalles.*.cantidad_autorizada' => ['required', 'numeric', 'decimal:0,2', 'gt:0'],
        ]);
        foreach ($data['detalles'] as $index => $detail) {
            if ($detail['periodo_termino'] < $detail['periodo_inicio']) {
                throw ValidationException::withMessages([
                    "detalles.$index.periodo_termino" => 'El término del producto debe ser igual o posterior a su inicio.',
                ]);
            }
        }
        $program = DB::table('programas_salud')
            ->where('public_id', $data['programa_public_id'])
            ->where('sede_id', $sedeId)
            ->where('activo', true)
            ->first(['programa_id']);
        abort_unless($program, 404);

        $data['programa_id'] = (int) $program->programa_id;
        $data['paciente_rut'] = (string) $patient->rut;
        $enrollmentId = $enrollment->enroll($data, $audit, $sedeId);
        $message = 'Paciente afiliado al programa. Productos autorizados: '.count($data['detalles']).'.';

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'data' => ['paciente_programa_id' => $enrollmentId],
            ], 201);
        }

        return redirect()->to($recordAccess->signedRoute(
            'patients.consultations.show',
            'ingresos_pacientes',
            $intakePublicId,
            [
                'patientPublicId' => $patientPublicId,
                'intakePublicId' => $intakePublicId,
                'consultationPublicId' => $consultationPublicId,
            ],
            $request
        ))->with('status', $message);
    }
}
