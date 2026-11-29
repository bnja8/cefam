<?php

namespace Tests\Feature;

use App\Models\Usuario;
use App\Services\Records\RecordAccessService;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\TestCase;

class RecordAccessSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.administrator_initial_password' => 'Record-access-test-secret-2026']);
        $this->seed();
    }

    public function test_signed_patient_links_allow_original_records_and_reject_tampering_or_cross_section_contexts(): void
    {
        config(['record_access.link_ttl_minutes' => 10]);
        $this->actingAs($this->administrator());
        $this->seed(DemoDataSeeder::class);

        $patients = $this->getJson('/api/v1/patients')->assertOk()->json('data');
        $this->assertGreaterThanOrEqual(2, count($patients));
        $url = $patients[0]['edit_url'];
        $secondUrl = $patients[1]['edit_url'];
        $publicId = $patients[0]['public_id'];
        $query = [];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $this->assertNotSame($query['contexto'], $this->queryParameter($secondUrl, 'contexto'));
        $this->getJson($url)->assertOk()->assertJsonPath('data.public_id', $publicId);
        $this->getJson($secondUrl)->assertOk();

        $tamperedUuidUrl = str_replace($publicId, (string) Str::uuid(), $url);
        $this->getJson($tamperedUuidUrl)->assertForbidden();

        $tamperedSignatureUrl = preg_replace_callback(
            '/([?&]signature=)([a-f0-9])/',
            static fn (array $matches): string => $matches[1].($matches[2] === '0' ? '1' : '0'),
            $url
        );
        $this->assertIsString($tamperedSignatureUrl);
        $this->getJson($tamperedSignatureUrl)->assertForbidden();

        $crossSectionUrl = URL::temporarySignedRoute(
            'api.v1.prescriptions.print',
            now()->addMinutes(5),
            [
                'prescriptionPublicId' => (string) Str::uuid(),
                'contexto' => $query['contexto'],
            ]
        );
        $this->getJson($crossSectionUrl)->assertForbidden();

        $prescription = DB::table('recetas')
            ->where('numero_receta', 'DEMO-REC-001')
            ->first(['public_id']);
        $this->assertNotNull($prescription);
        $prescriptionUrl = app(RecordAccessService::class)->signedRoute(
            'api.v1.prescriptions.print',
            'recetas',
            $prescription->public_id,
            ['prescriptionPublicId' => $prescription->public_id],
            request()
        );
        $this->getJson($prescriptionUrl)
            ->assertOk()
            ->assertJsonPath('data.prescription.public_id', $prescription->public_id);
        $tamperedPdfUrl = str_replace($prescription->public_id, (string) Str::uuid(), $prescriptionUrl);
        $this->getJson($tamperedPdfUrl)->assertForbidden();

        foreach ([
            'pacientes', 'personal_salud', 'usuarios', 'roles',
            'notificaciones', 'programas_salud', 'personas_autorizadas', 'alertas',
            'ubicaciones', 'categorias_producto', 'solicitudes_ajuste_grupos',
            'solicitudes_ajuste_inventario', 'fichas_pacientes', 'recetas', 'entregas',
            'entrega_detalle', 'remesas', 'solicitudes_reposicion', 'preparaciones_unidosis',
            'ordenes_entrega', 'productos', 'lotes', 'sedes', 'edificios', 'boxes',
        ] as $table) {
            $this->assertSame(0, DB::table($table)->whereNull('public_id')->count(), "{$table} contains records without public IDs.");
        }

        $this->assertDatabaseHas('auditoria', [
            'accion' => 'ACCESO_DENEGADO',
            'entidad' => 'pacientes',
            'resultado' => 'RECHAZADO',
        ]);
    }

    public function test_record_context_cannot_be_reused_from_another_session_or_by_another_user(): void
    {
        $this->actingAs($this->administrator());
        $url = $this->getJson('/api/v1/patients')->assertOk()->json('data.0.edit_url');

        $this->withSession(['registro_contextos' => []])
            ->getJson($url)
            ->assertForbidden();

        $this->actingAs($this->administrator());
        $url = $this->getJson('/api/v1/patients')->assertOk()->json('data.0.edit_url');
        $otherUserRut = '198765432';
        DB::table('usuarios')->insert([
            'rut' => $otherUserRut,
            'public_id' => (string) Str::uuid(),
            'nombre' => 'Otro',
            'apellidoPaterno' => 'Usuario',
            'apellidoMaterno' => 'Prueba',
            'password_hash' => Hash::make('Other-user-secret-2026'),
            'activo' => true,
        ]);

        $this->actingAs(Usuario::query()->findOrFail($otherUserRut))
            ->getJson($url)
            ->assertForbidden();
    }

    public function test_expired_links_and_users_without_edit_permission_are_denied(): void
    {
        config(['record_access.link_ttl_minutes' => 1]);
        $this->actingAs($this->administrator());
        $expiredUrl = $this->getJson('/api/v1/patients')->assertOk()->json('data.0.edit_url');
        $this->travel(2)->minutes();
        $this->getJson($expiredUrl)->assertForbidden();
        $this->travelBack();

        $roleId = DB::table('roles')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'nombre' => 'Solo lectura de pacientes',
            'descripcion' => 'Rol para probar policies de acceso a registros',
            'slug' => 'solo-lectura-pacientes',
            'permissions_initialized' => true,
        ]);
        DB::table('permission_role')->insert([
            'rol_id' => $roleId,
            'permission_id' => DB::table('permissions')->where('slug', 'patients.view')->value('permission_id'),
        ]);
        $readerRut = '187654321';
        DB::table('usuarios')->insert([
            'rut' => $readerRut,
            'public_id' => (string) Str::uuid(),
            'nombre' => 'Lector',
            'apellidoPaterno' => 'Paciente',
            'apellidoMaterno' => 'Prueba',
            'password_hash' => Hash::make('Reader-user-secret-2026'),
            'activo' => true,
        ]);
        DB::table('usuario_rol')->insert(['usuario_rut' => $readerRut, 'rol_id' => $roleId]);

        $reader = Usuario::query()->findOrFail($readerRut);
        $this->actingAs($reader)->getJson('/api/v1/patients')->assertOk();
        $patientPublicId = (string) DB::table('pacientes')->value('public_id');
        $updateUrl = app(RecordAccessService::class)->signedRoute(
            'api.v1.patients.update',
            'pacientes',
            $patientPublicId,
            ['patientPublicId' => $patientPublicId],
            request()
        );

        $this->putJson($updateUrl, ['nombre' => 'No autorizado'])->assertForbidden();
    }

    public function test_create_links_cannot_be_changed_to_target_a_different_patient_from_the_request_body(): void
    {
        $this->actingAs($this->administrator());
        $searchResults = $this->getJson(route('patients.api.search', ['q' => 'An']))
            ->assertOk()
            ->json();
        $this->assertNotEmpty($searchResults);

        $selectedPatient = $searchResults[0];
        $otherPatientRut = DB::table('pacientes')
            ->where('public_id', '!=', $selectedPatient['public_id'])
            ->value('rut');
        $this->assertNotNull($otherPatientRut);

        $this->postJson($selectedPatient['dispensation_store_url'], [
            'paciente_rut' => $otherPatientRut,
        ])->assertForbidden();

        $this->postJson($selectedPatient['prescription_store_url'], [
            'paciente_rut' => $otherPatientRut,
        ])->assertForbidden();
    }

    private function administrator(): Usuario
    {
        // Gerencia sólo recibe permisos clínicos locales tras entrar al modo de auditoría de una sede.
        $sedeId = DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $this->assertNotNull($sedeId, 'The default site must exist in the test database.');
        session(['auditor_site_id' => (int) $sedeId]);

        return Usuario::query()->findOrFail('12345674');
    }

    private function queryParameter(string $url, string $parameter): ?string
    {
        $query = [];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return isset($query[$parameter]) ? (string) $query[$parameter] : null;
    }
}
