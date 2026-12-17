<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\Notifications;

use App\Mail\SystemMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class PatientEmailNotificationService
{
    public function treatmentCreated(string $patientRut, int $treatmentId): void
    {
        $this->sendDocumentLink($patientRut, 'tratamiento', $treatmentId, 'Plan de tratamiento disponible');
    }

    public function prescriptionCreated(string $patientRut, int $prescriptionId): void
    {
        $this->sendDocumentLink($patientRut, 'receta', $prescriptionId, 'Receta médica disponible');
    }

    public function dispensationCreated(string $patientRut, int $orderId): void
    {
        $this->sendDocumentLink($patientRut, 'dispensacion', $orderId, 'Comprobante de dispensación disponible');
    }

    private function sendDocumentLink(string $patientRut, string $type, int $documentId, string $subject): void
    {
        $patient = DB::table('pacientes')
            ->where('rut', $patientRut)
            ->whereNotNull('email')
            ->whereNotNull('email_verified_at')
            ->whereNotNull('email_consent_at')
            ->first(['email']);
        if (! $patient) {
            return;
        }

        $token = Str::random(64);
        DB::table('patient_email_document_links')->insert([
            'token_hash' => hash('sha256', $token),
            'paciente_rut' => $patientRut,
            'email' => $patient->email,
            'document_type' => $type,
            'document_id' => $documentId,
            'expires_at' => now()->addHours(72),
            'created_at' => now(),
        ]);

        Mail::to($patient->email)->queue(new SystemMessage(
            $subject,
            'Se registró nueva información de tu atención. Para proteger tu privacidad, el correo no incluye datos clínicos. Consulta el documento desde el enlace seguro, válido durante 72 horas.',
            'Consultar documento',
            route('patient.email-document.show', ['token' => $token])
        ));
    }
}
