<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

namespace Tests\Feature;

use App\Mail\SystemMessage;
use App\Services\Notifications\PatientEmailNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class PatientEmailNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.administrator_initial_password' => 'Institutional-test-password-2026']);
        $this->seed();
    }

    public function test_patient_document_email_requires_consent_and_verified_address(): void
    {
        Mail::fake();
        $patientRut = (string) DB::table('pacientes')->value('rut');
        $treatmentId = $this->createTreatment($patientRut);
        $notifications = app(PatientEmailNotificationService::class);

        DB::table('pacientes')->where('rut', $patientRut)->update(['email' => 'patient@example.test']);
        $notifications->treatmentCreated($patientRut, $treatmentId);
        Mail::assertNothingQueued();
        $this->assertDatabaseCount('patient_email_document_links', 0);

        DB::table('pacientes')->where('rut', $patientRut)->update([
            'email_verified_at' => now(),
            'email_consent_at' => now(),
        ]);
        $notifications->treatmentCreated($patientRut, $treatmentId);

        $message = null;
        Mail::assertQueued(SystemMessage::class, function (SystemMessage $mail) use (&$message): bool {
            $message = $mail;

            return $mail->title === 'Plan de tratamiento disponible';
        });
        $this->assertStringNotContainsString('Ejercicios en el hogar', (string) $message?->message);
        $token = basename((string) parse_url((string) $message?->actionUrl, PHP_URL_PATH));
        $this->get(route('patient.email-document.show', ['token' => $token]))
            ->assertOk()
            ->assertSee('Ejercicios en el hogar')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');

        DB::table('pacientes')->where('rut', $patientRut)->update(['email_consent_at' => null]);
        $this->get(route('patient.email-document.show', ['token' => $token]))->assertNotFound();
    }

    private function createTreatment(string $patientRut): int
    {
        return (int) DB::table('tratamientos')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'paciente_rut' => $patientRut,
            'descripcion' => 'Plan de atención no farmacológica',
            'nombre' => 'Ejercicios en el hogar',
            'tipo_tratamiento' => 'NO_FARMACOLOGICO',
            'objetivo' => 'Realizar ejercicios respiratorios según indicación.',
            'fecha_inicio' => now()->toDateString(),
            'fecha_termino' => now()->addMonth()->toDateString(),
            'activo' => true,
            'estado' => 'ACTIVO',
            'sede_id' => DB::table('sedes')->value('sede_id'),
        ]);
    }
}
