<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

namespace App\Http\Controllers\Prescriptions;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Services\Audit\AuditLogger;
use App\Services\Patients\ClinicalHistoryAccessService;
use App\Services\Patients\MedicalProfessionalService;
use App\Services\Patients\PatientRecordArchiver;
use App\Services\Prescriptions\PrescriptionQueryService;
use App\Services\Records\RecordAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PrescriptionController extends Controller
{
    public function index(
        Request $request,
        PatientRecordArchiver $recordArchiver,
        PrescriptionQueryService $queries,
        MedicalProfessionalService $medicalProfessionals,
        AuditLogger $audit,
        RecordAccessService $recordAccess
    ): View|JsonResponse {
        $this->authorizePermission('recipes.view', $audit, 'recetas');
        $screen = $request->route('screen', 'list');
        if ($screen === 'create') {
            $data = [
                'screen' => 'create',
            ] + $queries->patientOptions(true);
            $user = $request->user();
            $data['currentProfessional'] = $user instanceof Usuario
                ? $medicalProfessionals->findPrescriptionIssuerForUser($user)
                : null;
            $selectedPatient = $data['selectedPatient'];
            $storeRoute = $request->routeIs('api.v1.*')
                ? 'api.v1.prescriptions.store'
                : 'recipes.store';
            $data['selectedPatientStoreUrl'] = $selectedPatient
                ? $recordAccess->signedRoute(
                    $storeRoute,
                    'pacientes',
                    $selectedPatient->public_id,
                    ['patientPublicId' => $selectedPatient->public_id],
                    $request
                )
                : null;

            return ($request->routeIs('api.v1.*') || $request->expectsJson())
                ? response()->json(['data' => $data])
                : view('prescriptions.index', $data);
        }

        $recordArchiver->archiveExpired();
        $filters = $request->validate([
            'buscar' => ['nullable', 'string', 'max:100'],
            'estado' => ['nullable', Rule::in(['VIGENTE', 'VENCIDA', 'UTILIZADA', 'ANULADA'])],
            'tipo_receta' => ['nullable', Rule::in(['ESTANDAR', 'RETENIDA'])],
        ]);

        $prescriptions = $queries->prescriptions($filters);
        $printRoute = $request->routeIs('api.v1.*')
            ? 'api.v1.prescriptions.print'
            : 'recipes.print';
        $prescriptions->getCollection()->each(function ($prescription) use ($request, $recordAccess, $printRoute): void {
            if (! is_string($prescription->public_id) || $prescription->public_id === '') {
                $prescription->print_url = null;

                return;
            }

            $printParameters = ['prescriptionPublicId' => $prescription->public_id];
            if (! $request->routeIs('api.v1.*')) {
                $printParameters['vista_previa'] = '1';
            }
            $prescription->print_url = $recordAccess->signedRoute(
                $printRoute,
                'recetas',
                $prescription->public_id,
                $printParameters,
                $request
            );
        });
        $confirmedPrescriptionId = (int) ($request->session()->pull('recipe_prescription_id') ?: 0);
        $confirmedPrescriptionPublicId = $confirmedPrescriptionId > 0
            ? DB::table('recetas')->where('receta_id', $confirmedPrescriptionId)->value('public_id')
            : null;
        $canPrintConfirmedPrescription = $request->user()?->hasPermission('recipes.print') ?? false;
        $confirmedPrescriptionPrintParameters = $confirmedPrescriptionPublicId
            ? ['prescriptionPublicId' => $confirmedPrescriptionPublicId]
            : [];
        if (! $request->routeIs('api.v1.*') && $confirmedPrescriptionPublicId) {
            $confirmedPrescriptionPrintParameters['vista_previa'] = '1';
        }
        $data = [
            'screen' => 'list',
            'prescriptions' => $prescriptions,
            'filters' => $filters,
            'confirmedPrescriptionId' => $confirmedPrescriptionId,
            'confirmedPrescriptionPublicId' => $confirmedPrescriptionPublicId,
            'confirmedPrescriptionPrintUrl' => $confirmedPrescriptionPublicId && $canPrintConfirmedPrescription
                ? $recordAccess->signedRoute(
                    $printRoute,
                    'recetas',
                    $confirmedPrescriptionPublicId,
                    $confirmedPrescriptionPrintParameters,
                    $request
                )
                : null,
            'confirmedPrescriptionPreviewUrl' => $confirmedPrescriptionPublicId && $canPrintConfirmedPrescription
                ? $recordAccess->signedRoute(
                    $printRoute,
                    'recetas',
                    $confirmedPrescriptionPublicId,
                    ['prescriptionPublicId' => $confirmedPrescriptionPublicId, 'vista_previa' => '1'],
                    $request
                )
                : null,
        ] + $queries->patientOptions(false);

        return ($request->routeIs('api.v1.*') || $request->expectsJson())
            ? response()->json(['data' => $data])
            : view('prescriptions.index', $data);
    }

    public function searchProducts(Request $request, PrescriptionQueryService $queries): JsonResponse
    {
        $data = $request->validate([
            'q' => ['required', 'string', 'max:100'],
        ]);
        $term = trim($data['q']);
        if (mb_strlen($term) < 2) {
            return response()->json([]);
        }

        return response()->json($queries->searchProducts($term));
    }

    public function print(
        Request $request,
        string $prescriptionPublicId,
        PrescriptionQueryService $queries,
        ClinicalHistoryAccessService $clinicalHistory,
        AuditLogger $audit
    ): View|JsonResponse {
        $this->authorizePermission('recipes.print', $audit, 'recetas');
        $prescriptionId = DB::table('recetas')
            ->where('public_id', $prescriptionPublicId)
            ->value('receta_id');
        abort_unless($prescriptionId !== null, 404);
        $prescriptionId = (int) $prescriptionId;
        ['prescription' => $prescription, 'details' => $details] = $queries->printable($prescriptionId);
        $user = $request->user();
        abort_unless($user instanceof Usuario, 403);
        $scope = $clinicalHistory->scopeForPatient($user, (string) $prescription->paciente_rut);
        if (! $clinicalHistory->allowsRecordRead($user, (string) $prescription->paciente_rut, (int) $prescription->sede_id)) {
            $clinicalHistory->recordDenied(
                $user,
                'recetas',
                $prescriptionId,
                (int) ($scope['active_sede_id'] ?? 0),
                (int) $prescription->sede_id,
                $audit
            );
        }
        if ($scope['can_view_inter_site'] && (int) $prescription->sede_id !== $scope['active_sede_id']) {
            $audit->record('CONSULTA_DOCUMENTO_CLINICO_INTERSEDE', 'recetas', $prescriptionId, 'EXITOSO', [
                'sede_contexto_id' => $scope['active_sede_id'],
                'sede_origen_id' => (int) $prescription->sede_id,
                'contexto_ingreso_id' => $scope['context_intake_id'],
            ]);
        }

        return ($request->routeIs('api.v1.*') || $request->expectsJson())
            ? response()->json(['data' => compact('prescription', 'details')])
            : view('prescriptions.print', compact('prescription', 'details'));
    }

    // Valida y guarda un nuevo registro.

}
