<?php

namespace App\Http\Controllers\Patients;

use App\Http\Controllers\Controller;
use App\Services\DeliveryOrders\DeliveryOrderData;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class PatientEmailDocumentController extends Controller
{
    public function show(string $token, DeliveryOrderData $deliveryOrderData): Response
    {
        $link = DB::table('patient_email_document_links')
            ->where('token_hash', hash('sha256', $token))
            ->where('expires_at', '>', now())
            ->first();
        abort_unless($link, 404);

        $patient = DB::table('pacientes')
            ->where('rut', $link->paciente_rut)
            ->where('email', $link->email)
            ->whereNotNull('email_verified_at')
            ->whereNotNull('email_consent_at')
            ->first(['rut', 'nombre', 'apellidoPaterno', 'apellidoMaterno']);
        abort_unless($patient, 404);

        $data = match ($link->document_type) {
            'tratamiento' => $this->treatmentData($link, $patient),
            'receta' => $this->prescriptionData($link, $patient),
            'dispensacion' => $this->dispensationData($link, $patient, $deliveryOrderData),
            default => abort(404),
        };

        return response()
            ->view('patients.email-document', $data)
            ->header('Cache-Control', 'no-store, private')
            ->header('X-Robots-Tag', 'noindex, nofollow, noarchive');
    }

    private function treatmentData(object $link, object $patient): array
    {
        $treatment = DB::table('tratamientos')
            ->where('tratamiento_id', $link->document_id)
            ->where('paciente_rut', $patient->rut)
            ->first([
                'nombre',
                'objetivo',
                'tipo_tratamiento',
                'fecha_inicio',
                'fecha_termino',
                'frecuencia_seguimiento',
                'proximo_control',
                'observaciones',
            ]);
        abort_unless($treatment, 404);

        $medications = DB::table('tratamiento_medicamentos')
            ->join('productos', 'productos.producto_id', '=', 'tratamiento_medicamentos.producto_id')
            ->where('tratamiento_medicamentos.tratamiento_id', $link->document_id)
            ->orderBy('tratamiento_medicamentos.tratamiento_medicamento_id')
            ->get([
                'productos.nombre as producto',
                'tratamiento_medicamentos.unidades_por_toma',
                'tratamiento_medicamentos.via_administracion',
                'tratamiento_medicamentos.frecuencia',
                'tratamiento_medicamentos.fecha_inicio',
                'tratamiento_medicamentos.fecha_termino',
                'tratamiento_medicamentos.indicaciones',
            ]);
        $indications = DB::table('tratamiento_indicaciones')
            ->where('tratamiento_id', $link->document_id)
            ->orderBy('orden')
            ->pluck('indicacion');

        return [
            'patient' => $patient,
            'documentType' => 'Plan de tratamiento',
            'record' => $treatment,
            'medications' => $medications,
            'indications' => $indications,
        ];
    }

    private function prescriptionData(object $link, object $patient): array
    {
        $prescription = DB::table('recetas')
            ->leftJoin('personal_salud', 'personal_salud.rut', '=', 'recetas.profesional_rut')
            ->where('recetas.receta_id', $link->document_id)
            ->where('recetas.paciente_rut', $patient->rut)
            ->first([
                'recetas.numero_receta',
                'recetas.fecha_emision',
                'recetas.fecha_vencimiento',
                'personal_salud.nombre as profesional_nombre',
                'personal_salud.apellidoPaterno as profesional_apellido_paterno',
                'personal_salud.apellidoMaterno as profesional_apellido_materno',
            ]);
        abort_unless($prescription, 404);

        $details = DB::table('receta_detalle')
            ->where('receta_id', $link->document_id)
            ->orderBy('receta_detalle_id')
            ->get([
                'producto_nombre_snapshot',
                'dosis',
                'frecuencia',
                'duracion_dias',
                'horario',
                'indicaciones',
            ]);

        return [
            'patient' => $patient,
            'documentType' => 'Receta médica',
            'record' => $prescription,
            'medications' => $details,
            'indications' => collect(),
        ];
    }

    private function dispensationData(object $link, object $patient, DeliveryOrderData $deliveryOrderData): array
    {
        $order = DB::table('ordenes_entrega')
            ->join('entregas', 'entregas.entrega_id', '=', 'ordenes_entrega.entrega_id')
            ->where('ordenes_entrega.orden_entrega_id', $link->document_id)
            ->where('entregas.paciente_rut', $patient->rut)
            ->value('ordenes_entrega.orden_entrega_id');
        abort_unless($order !== null, 404);
        $data = $deliveryOrderData->forOrder((int) $order);

        return [
            'patient' => $patient,
            'documentType' => 'Comprobante de dispensación',
            'record' => $data['order'],
            'medications' => $data['details'],
            'indications' => collect(),
        ];
    }
}
