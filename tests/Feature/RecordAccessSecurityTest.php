<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

namespace Tests\Feature;

use App\Models\Usuario;
use App\Services\Patients\PatientFileService;
use App\Services\Records\RecordAccessService;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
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
        $this->insertCanonicalIdentity($otherUserRut, 'Otro', 'Usuario', 'Prueba');
        DB::table('usuarios')->insert([
            'rut' => $otherUserRut,
            'persona_id' => DB::table('personas')->where('rut', $otherUserRut)->value('persona_id'),
            'public_id' => (string) Str::uuid(),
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
        $this->insertCanonicalIdentity($readerRut, 'Lector', 'Paciente', 'Prueba');
        DB::table('usuarios')->insert([
            'rut' => $readerRut,
            'persona_id' => DB::table('personas')->where('rut', $readerRut)->value('persona_id'),
            'public_id' => (string) Str::uuid(),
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

    public function test_patient_file_hides_clinical_history_from_users_with_only_general_patient_access(): void
    {
        $this->actingAs($this->administrator());
        $this->seed(DemoDataSeeder::class);

        $prescription = DB::table('recetas')
            ->where('numero_receta', 'DEMO-REC-001')
            ->first(['paciente_rut', 'numero_receta']);
        $this->assertNotNull($prescription);

        $fichaId = app(PatientFileService::class)->ensureForPatient($prescription->paciente_rut);
        DB::table('recetas')
            ->where('numero_receta', $prescription->numero_receta)
            ->update(['ficha_id' => $fichaId]);

        $readerRoleId = DB::table('roles')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'nombre' => 'Solo lectura general de pacientes',
            'descripcion' => 'Sin acceso clínico para probar la ficha de pacientes',
            'slug' => 'solo-lectura-general-pacientes',
            'permissions_initialized' => true,
        ]);
        DB::table('permission_role')->insert([
            'rol_id' => $readerRoleId,
            'permission_id' => DB::table('permissions')->where('slug', 'patients.view')->value('permission_id'),
        ]);
        $readerRut = '176543218';
        $this->insertCanonicalIdentity($readerRut, 'Lector', 'General', 'Prueba');
        DB::table('usuarios')->insert([
            'rut' => $readerRut,
            'persona_id' => DB::table('personas')->where('rut', $readerRut)->value('persona_id'),
            'public_id' => (string) Str::uuid(),
            'password_hash' => Hash::make('Reader-user-secret-2026'),
            'activo' => true,
        ]);
        DB::table('usuario_rol')->insert(['usuario_rut' => $readerRut, 'rol_id' => $readerRoleId]);

        $this->actingAs(Usuario::query()->findOrFail($readerRut));
        $patientPublicId = DB::table('pacientes')->where('rut', $prescription->paciente_rut)->value('public_id');
        $patientData = $this->getJson('/api/v1/patients')->assertOk()->json('data');
        $patientEntry = collect($patientData)->firstWhere('public_id', $patientPublicId);
        $this->assertIsArray($patientEntry);
        $fileUrl = $patientEntry['file_url'];
        $this->assertIsString($fileUrl);

        $this->getJson($fileUrl)
            ->assertOk()
            ->assertJsonPath('data.intakes', [])
            ->assertJsonPath('data.prescriptions', [])
            ->assertJsonPath('data.deliveries', [])
            ->assertJsonPath('data.backgroundVersions', [])
            ->assertJsonPath('data.activePrograms', []);

        $this->get($fileUrl)
            ->assertOk()
            ->assertSee('La consulta del historial requiere permiso de acceso clínico o permisos operativos específicos de recetas y dispensaciones.')
            ->assertDontSee('historial-ingresos')
            ->assertDontSee('ficha-recetas')
            ->assertDontSee('ficha-dispensaciones')
            ->assertDontSee($prescription->numero_receta);
    }

    public function test_patient_file_retains_clinical_history_for_users_with_clinical_permission(): void
    {
        $this->actingAs($this->administrator());
        $this->seed(DemoDataSeeder::class);

        $prescription = DB::table('recetas')
            ->where('numero_receta', 'DEMO-REC-001')
            ->first(['paciente_rut', 'numero_receta']);
        $this->assertNotNull($prescription);
        $fichaId = app(PatientFileService::class)->ensureForPatient($prescription->paciente_rut);
        DB::table('recetas')
            ->where('numero_receta', $prescription->numero_receta)
            ->update(['ficha_id' => $fichaId]);

        $patientPublicId = DB::table('pacientes')->where('rut', $prescription->paciente_rut)->value('public_id');
        $patientData = $this->getJson('/api/v1/patients')->assertOk()->json('data');
        $patientEntry = collect($patientData)->firstWhere('public_id', $patientPublicId);
        $this->assertIsArray($patientEntry);
        $fileUrl = $patientEntry['file_url'];
        $this->assertIsString($fileUrl);

        $this->getJson($fileUrl)
            ->assertOk()
            ->assertJsonPath('data.prescriptions.0.numero_receta', $prescription->numero_receta);

        $fichaPublicId = DB::table('fichas_pacientes')
            ->where('paciente_rut', $prescription->paciente_rut)
            ->value('public_id');
        $this->get($fileUrl)
            ->assertOk()
            ->assertSee('action="'.route('patients.file', ['fichaPublicId' => $fichaPublicId], false).'"', false)
            ->assertSee('name="contexto"', false)
            ->assertSee('name="expires"', false)
            ->assertSee('name="signature"', false);

        $this->get($fileUrl.'&tipo_registro=receta')
            ->assertOk()
            ->assertSee('id="ficha-recetas"', false)
            ->assertDontSee('id="historial-ingresos"', false)
            ->assertDontSee('id="historial-antecedentes"', false)
            ->assertSee($prescription->numero_receta);
    }

    public function test_pharmacy_history_permissions_do_not_grant_clinical_history_or_print_access(): void
    {
        $this->actingAs($this->administrator());
        $this->seed(DemoDataSeeder::class);

        $prescription = DB::table('recetas')
            ->where('numero_receta', 'DEMO-REC-001')
            ->first(['receta_id', 'paciente_rut', 'numero_receta', 'public_id']);
        $this->assertNotNull($prescription);
        $fichaId = app(PatientFileService::class)->ensureForPatient($prescription->paciente_rut);
        DB::table('recetas')->where('receta_id', $prescription->receta_id)->update(['ficha_id' => $fichaId]);
        $ficha = DB::table('fichas_pacientes')->where('ficha_id', $fichaId)->first(['public_id']);
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');

        $deliveryId = DB::table('entregas')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteId,
            'paciente_rut' => $prescription->paciente_rut,
            'ficha_id' => $fichaId,
            'receta_id' => $prescription->receta_id,
            'usuario_rut' => '12345674',
            'estado' => 'CONFIRMADA',
            'estado_ficha' => 'RECIENTE',
            'fecha_hora' => now(),
        ]);
        $orderPublicId = (string) Str::uuid();
        DB::table('ordenes_entrega')->insert([
            'public_id' => $orderPublicId,
            'entrega_id' => $deliveryId,
            'numero_orden' => 'ORDER-SECURITY-TEST',
            'plantilla' => 'COMPROBANTE_FARMACIA_V1',
        ]);

        $roleId = DB::table('roles')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteId,
            'nombre' => 'Consulta operativa de farmacia',
            'descripcion' => 'Consulta de recetas y dispensaciones sin acceso clínico ni impresión',
            'slug' => 'consulta-operativa-farmacia',
            'permissions_initialized' => true,
            'activo' => true,
        ]);
        foreach (['patients.view', 'recipes.view', 'dispensations.view'] as $permission) {
            DB::table('permission_role')->insert([
                'rol_id' => $roleId,
                'permission_id' => DB::table('permissions')->where('slug', $permission)->value('permission_id'),
            ]);
        }
        $readerRut = '155555552';
        $this->insertCanonicalIdentity($readerRut, 'Lector', 'Farmacia', 'Prueba');
        DB::table('usuarios')->insert([
            'rut' => $readerRut,
            'persona_id' => DB::table('personas')->where('rut', $readerRut)->value('persona_id'),
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteId,
            'password_hash' => Hash::make('Pharmacy-reader-secret-2026'),
            'activo' => true,
        ]);
        DB::table('usuario_rol')->insert(['usuario_rut' => $readerRut, 'rol_id' => $roleId]);
        $this->actingAs(Usuario::query()->findOrFail($readerRut));

        $fileUrl = $this->signedRecordUrl('patients.file', 'fichas', 'fichaPublicId', $ficha->public_id);
        $this->getJson($fileUrl)
            ->assertOk()
            ->assertJsonPath('data.canViewClinical', false)
            ->assertJsonPath('data.prescriptions.0.numero_receta', $prescription->numero_receta)
            ->assertJsonPath('data.deliveries.0.numero_orden', 'ORDER-SECURITY-TEST')
            ->assertJsonPath('data.intakes', [])
            ->assertJsonPath('data.backgroundVersions', [])
            ->assertJsonMissingPath('data.prescriptions.0.print_url')
            ->assertJsonMissingPath('data.deliveries.0.order_url');

        $this->get($fileUrl)
            ->assertOk()
            ->assertSee('id="ficha-recetas"', false)
            ->assertSee('id="ficha-dispensaciones"', false)
            ->assertSee('Sin permiso para imprimir')
            ->assertDontSee('data-print-prescription-url', false)
            ->assertDontSee('data-print-order-url', false)
            ->assertDontSee('historial-antecedentes', false);

        $prescriptionUrl = $this->signedRecordUrl(
            'recipes.print',
            'recetas',
            'prescriptionPublicId',
            $prescription->public_id
        );
        $this->get($prescriptionUrl)->assertForbidden();

        $orderUrl = $this->signedRecordUrl(
            'delivery-orders.receipt',
            'entregas',
            'orderPublicId',
            $orderPublicId
        );
        $this->get($orderUrl)->assertForbidden();

        $orderDataUrl = $this->signedRecordUrl(
            'api.v1.delivery-orders.show',
            'entregas',
            'orderPublicId',
            $orderPublicId
        );
        $this->getJson($orderDataUrl)->assertOk();

        foreach (['recipes.print', 'dispensations.print'] as $permission) {
            DB::table('permission_role')->insert([
                'rol_id' => $roleId,
                'permission_id' => DB::table('permissions')->where('slug', $permission)->value('permission_id'),
            ]);
        }
        $this->actingAs(Usuario::query()->findOrFail($readerRut));
        $this->get($this->signedRecordUrl(
            'recipes.print',
            'recetas',
            'prescriptionPublicId',
            $prescription->public_id
        ))->assertOk();
        $this->get($this->signedRecordUrl(
            'delivery-orders.receipt',
            'entregas',
            'orderPublicId',
            $orderPublicId
        ))->assertOk();
    }

    public function test_inter_site_history_requires_an_explicit_site_grant_and_an_assigned_active_episode(): void
    {
        $this->actingAs($this->administrator());
        $this->seed(DemoDataSeeder::class);

        $siteAId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $siteBId = DB::table('sedes')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'nombre' => 'Sede con antecedentes del paciente',
            'activa' => true,
        ]);
        $sourcePrescription = DB::table('recetas')
            ->where('numero_receta', 'DEMO-REC-001')
            ->first(['paciente_rut', 'profesional_rut']);
        $this->assertNotNull($sourcePrescription);
        $fichaId = app(PatientFileService::class)->ensureForPatient($sourcePrescription->paciente_rut);
        $prescriptionId = DB::table('recetas')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'paciente_rut' => $sourcePrescription->paciente_rut,
            'profesional_rut' => $sourcePrescription->profesional_rut,
            'numero_receta' => 'INTERSITE-TEST-'.Str::uuid(),
            'fecha_emision' => now()->toDateString(),
            'fecha_vencimiento' => now()->addYear()->toDateString(),
            'tipo_receta' => 'ESTANDAR',
            'ficha_id' => $fichaId,
            'sede_id' => $siteBId,
        ]);
        $prescription = DB::table('recetas')
            ->where('receta_id', $prescriptionId)
            ->first(['receta_id', 'public_id', 'paciente_rut', 'ficha_id']);
        $ficha = DB::table('fichas_pacientes')->where('ficha_id', $fichaId)->first(['public_id']);
        $patientPublicId = DB::table('pacientes')->where('rut', $sourcePrescription->paciente_rut)->value('public_id');

        $roleId = DB::table('roles')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteAId,
            'nombre' => 'Profesional con historial local',
            'descripcion' => 'Permiso clínico sin acceso institucional intersede',
            'slug' => 'profesional-historial-local',
            'permissions_initialized' => true,
            'activo' => true,
        ]);
        foreach ([
            'patients.view',
            'patients.clinical.view',
            'recipes.view',
            'recipes.print',
            'dispensations.view',
            'dispensations.print',
        ] as $permission) {
            DB::table('permission_role')->insert([
                'rol_id' => $roleId,
                'permission_id' => DB::table('permissions')->where('slug', $permission)->value('permission_id'),
            ]);
        }
        $userRut = '145555553';
        $this->insertCanonicalIdentity($userRut, 'Profesional', 'Local', 'Prueba');
        DB::table('usuarios')->insert([
            'rut' => $userRut,
            'persona_id' => DB::table('personas')->where('rut', $userRut)->value('persona_id'),
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteAId,
            'password_hash' => Hash::make('Local-clinical-reader-secret-2026'),
            'activo' => true,
        ]);
        DB::table('usuario_rol')->insert(['usuario_rut' => $userRut, 'rol_id' => $roleId]);
        $deliveryId = DB::table('entregas')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteBId,
            'paciente_rut' => $prescription->paciente_rut,
            'ficha_id' => $fichaId,
            'receta_id' => $prescription->receta_id,
            'usuario_rut' => $userRut,
            'estado' => 'CONFIRMADA',
            'estado_ficha' => 'RECIENTE',
            'fecha_hora' => now(),
        ]);
        $orderPublicId = (string) Str::uuid();
        DB::table('ordenes_entrega')->insert([
            'public_id' => $orderPublicId,
            'entrega_id' => $deliveryId,
            'numero_orden' => 'ORDER-INTERSITE-TEST',
            'plantilla' => 'COMPROBANTE_FARMACIA_V1',
        ]);
        $user = Usuario::query()->findOrFail($userRut);
        $this->actingAs($user);

        $fileUrl = $this->signedRecordUrl('patients.file', 'fichas', 'fichaPublicId', $ficha->public_id);
        $this->getJson($fileUrl)
            ->assertOk()
            ->assertJsonPath('data.canViewClinical', true)
            ->assertJsonPath('data.canViewInterSite', false)
            ->assertJsonPath('data.prescriptions', [])
            ->assertJsonPath('data.deliveries', []);
        $prescriptionUrl = $this->signedRecordUrl(
            'recipes.print',
            'recetas',
            'prescriptionPublicId',
            $prescription->public_id
        );
        $this->get($prescriptionUrl)->assertNotFound();
        $orderDataUrl = $this->signedRecordUrl(
            'api.v1.delivery-orders.show',
            'entregas',
            'orderPublicId',
            $orderPublicId
        );
        $receiptUrl = $this->signedRecordUrl(
            'delivery-orders.receipt',
            'entregas',
            'orderPublicId',
            $orderPublicId
        );
        $this->getJson($orderDataUrl)->assertNotFound();
        $this->get($receiptUrl)->assertNotFound();

        $interSitePermissionId = DB::table('permissions')
            ->where('slug', 'patients.clinical.inter_site.view')
            ->value('permission_id');
        $this->assertNotNull($interSitePermissionId);
        DB::table('permission_role')->insert(['rol_id' => $roleId, 'permission_id' => $interSitePermissionId]);

        $activeIntakeId = DB::table('ingresos_pacientes')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteAId,
            'paciente_rut' => $prescription->paciente_rut,
            'tipo_atencion' => 'CONTROL',
            'motivo_consulta' => 'Contexto asistencial asignado',
            'estado' => 'EN_EVALUACION',
            'registrado_por_rut' => $userRut,
            'atendido_por_rut' => $userRut,
            'fecha_hora_ingreso' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('ingresos_pacientes')->where('ingreso_id', $activeIntakeId)->update([
            'numero_ingreso' => 'CTX-'.$activeIntakeId,
        ]);
        $remoteIntakePublicId = (string) Str::uuid();
        DB::table('ingresos_pacientes')->insert([
            'public_id' => $remoteIntakePublicId,
            'sede_id' => $siteBId,
            'paciente_rut' => $prescription->paciente_rut,
            'tipo_atencion' => 'CONTROL',
            'motivo_consulta' => 'Detalle clínico privado de prueba',
            'estado' => 'REGISTRADO',
            'registrado_por_rut' => $userRut,
            'fecha_hora_ingreso' => now()->subDay(),
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);

        $this->actingAs(Usuario::query()->findOrFail($userRut));
        $this->getJson($fileUrl)
            ->assertOk()
            ->assertJsonPath('data.canViewInterSite', true)
            ->assertJsonPath('data.prescriptions.0.sede_nombre', 'Sede con antecedentes del paciente')
            ->assertJsonPath('data.deliveries.0.sede_nombre', 'Sede con antecedentes del paciente')
            ->assertJsonFragment(['tipo' => 'Receta']);
        $filteredFileUrl = $fileUrl.'&sede_id='.$siteBId.'&tipo_registro=receta';
        $this->getJson($filteredFileUrl)
            ->assertOk()
            ->assertJsonCount(1, 'data.prescriptions')
            ->assertJsonPath('data.intakes', [])
            ->assertJsonPath('data.deliveries', []);
        $this->get($filteredFileUrl)
            ->assertOk()
            ->assertSee('Historial cronológico')
            ->assertSee('Sede con antecedentes del paciente')
            ->assertSee('Receta');
        $this->get($prescriptionUrl)->assertOk();
        $this->getJson($orderDataUrl)->assertOk()->assertJsonPath('data.order.numero_orden', 'ORDER-INTERSITE-TEST');
        $this->get($receiptUrl)->assertOk();

        $request = request();
        $request->setUserResolver(static fn () => auth()->user());
        $request->setLaravelSession(app('session.store'));
        $documentUrl = app(RecordAccessService::class)->signedRoute(
            'patients.intakes.document',
            'ingresos_pacientes',
            $remoteIntakePublicId,
            ['patientPublicId' => $patientPublicId, 'intakePublicId' => $remoteIntakePublicId],
            $request
        );
        $this->get($documentUrl)->assertOk()->assertSee('Detalle clínico privado de prueba');

        $this->assertDatabaseHas('auditoria', [
            'accion' => 'CONSULTA_HISTORIAL_CLINICO_INTERSEDE',
            'entidad' => 'fichas_pacientes',
            'registro_id' => $fichaId,
            'resultado' => 'EXITOSO',
        ]);
        $auditDetail = DB::table('auditoria')
            ->where('accion', 'CONSULTA_HISTORIAL_CLINICO_INTERSEDE')
            ->where('entidad', 'fichas_pacientes')
            ->value('detalle');
        $this->assertIsString($auditDetail);
        $this->assertStringNotContainsString('Detalle clínico privado de prueba', $auditDetail);

        $interSitePermissionId = (int) DB::table('permissions')
            ->where('slug', 'patients.clinical.inter_site.view')
            ->value('permission_id');
        DB::table('permission_role')
            ->where('rol_id', $roleId)
            ->where('permission_id', $interSitePermissionId)
            ->delete();
        $this->actingAs(Usuario::query()->findOrFail($userRut));
        $this->getJson($fileUrl)
            ->assertOk()
            ->assertJsonPath('data.canViewInterSite', false)
            ->assertJsonPath('data.prescriptions', []);
        $this->get($prescriptionUrl)->assertNotFound();

        DB::table('permission_role')->insert([
            'rol_id' => $roleId,
            'permission_id' => $interSitePermissionId,
        ]);
        DB::table('roles')->where('rol_id', $roleId)->update(['activo' => false]);
        $this->actingAs(Usuario::query()->findOrFail($userRut));
        $this->getJson($fileUrl)->assertForbidden();
        DB::table('roles')->where('rol_id', $roleId)->update(['activo' => true]);

        DB::table('usuarios')->where('rut', $userRut)->update(['activo' => false]);
        $this->actingAs(Usuario::query()->findOrFail($userRut));
        $this->getJson($fileUrl)->assertUnauthorized();
        DB::table('usuarios')->where('rut', $userRut)->update(['activo' => true]);

        $otherProfessionalRut = (string) DB::table('usuarios')
            ->where('rut', '!=', $userRut)
            ->value('rut');
        DB::table('ingresos_pacientes')->where('ingreso_id', $activeIntakeId)->update([
            'atendido_por_rut' => $otherProfessionalRut,
        ]);
        $this->actingAs(Usuario::query()->findOrFail($userRut));
        $this->getJson($fileUrl)->assertForbidden();
        DB::table('ingresos_pacientes')->where('ingreso_id', $activeIntakeId)->update([
            'atendido_por_rut' => $userRut,
        ]);

        DB::table('sedes')->where('sede_id', $siteAId)->update(['activa' => false]);
        $this->actingAs(Usuario::query()->findOrFail($userRut));
        $this->getJson($fileUrl)->assertForbidden();
        DB::table('sedes')->where('sede_id', $siteAId)->update(['activa' => true]);

        DB::table('ingresos_pacientes')->where('ingreso_id', $activeIntakeId)->update([
            'estado' => 'LISTO_MEDICO',
            'atendido_por_rut' => null,
        ]);
        $this->actingAs(Usuario::query()->findOrFail($userRut));
        $this->getJson($fileUrl)->assertForbidden();
        $this->get($prescriptionUrl)->assertForbidden();
        $this->getJson($orderDataUrl)->assertForbidden();
        $this->get($receiptUrl)->assertForbidden();
    }

    public function test_shipment_documents_require_effective_permission_and_are_scoped_to_the_active_site_and_shipment(): void
    {
        $this->actingAs($this->administrator());
        $this->seed(DemoDataSeeder::class);
        Storage::fake('local');

        $siteAId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $siteBId = DB::table('sedes')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'nombre' => 'Sede con documentos de remesa',
            'activa' => true,
        ]);
        $shipments = DB::table('remesas')
            ->whereIn('codigo_remesa', ['DEMO-REM-001', 'DEMO-REM-002'])
            ->orderBy('codigo_remesa')
            ->get(['remesa_id', 'public_id', 'codigo_remesa']);
        $this->assertCount(2, $shipments);
        $localShipment = $shipments[0];
        $remoteShipment = $shipments[1];
        DB::table('remesas')->where('remesa_id', $remoteShipment->remesa_id)->update(['sede_id' => $siteBId]);

        $localPath = 'recepcion-documentos/local-invoice.pdf';
        $remotePath = 'recepcion-documentos/remote-invoice.pdf';
        Storage::disk('local')->put($localPath, 'local shipment document');
        Storage::disk('local')->put($remotePath, 'remote shipment document');
        $localDocumentId = DB::table('documentos_remesa')->insertGetId([
            'remesa_id' => $localShipment->remesa_id,
            'nombre_original' => 'local-invoice.pdf',
            'ruta' => $localPath,
            'mime' => 'application/pdf',
            'bytes' => 23,
            'usuario_rut' => '12345674',
            'created_at' => now(),
        ]);
        $remoteDocumentId = DB::table('documentos_remesa')->insertGetId([
            'remesa_id' => $remoteShipment->remesa_id,
            'nombre_original' => 'remote-invoice.pdf',
            'ruta' => $remotePath,
            'mime' => 'application/pdf',
            'bytes' => 24,
            'usuario_rut' => '12345674',
            'created_at' => now(),
        ]);

        $roleId = DB::table('roles')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteAId,
            'nombre' => 'Consulta de remesas',
            'descripcion' => 'Acceso de lectura limitado a la sede',
            'slug' => 'consulta-remesas-documentos',
            'permissions_initialized' => true,
            'activo' => true,
        ]);
        $permissionId = DB::table('permissions')->where('slug', 'supplies.view')->value('permission_id');
        $this->assertNotNull($permissionId);
        DB::table('permission_role')->insert([
            'rol_id' => $roleId,
            'permission_id' => $permissionId,
        ]);
        $userRut = '155555551';
        $this->insertCanonicalIdentity($userRut, 'Consulta', 'Remesas', 'Prueba');
        DB::table('usuarios')->insert([
            'rut' => $userRut,
            'persona_id' => DB::table('personas')->where('rut', $userRut)->value('persona_id'),
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteAId,
            'password_hash' => Hash::make('Shipment-document-reader-secret-2026'),
            'activo' => true,
        ]);
        DB::table('usuario_rol')->insert(['usuario_rut' => $userRut, 'rol_id' => $roleId]);

        $reader = Usuario::query()->findOrFail($userRut);
        $this->actingAs($reader);
        $downloadUrl = function (string $shipmentPublicId, int $documentId): string {
            $request = request();
            $request->setUserResolver(static fn () => auth()->user());
            $request->setLaravelSession(app('session.store'));

            return app(RecordAccessService::class)->signedRoute(
                'supplies.shipments.documents.show',
                'remesas',
                $shipmentPublicId,
                ['shipmentPublicId' => $shipmentPublicId, 'documentId' => $documentId],
                $request
            );
        };

        $this->get($downloadUrl($localShipment->public_id, $localDocumentId))
            ->assertOk()
            ->assertDownload('local-invoice.pdf');
        $this->get($downloadUrl($remoteShipment->public_id, $remoteDocumentId))->assertNotFound();
        $this->get($downloadUrl($localShipment->public_id, $remoteDocumentId))->assertNotFound();

        DB::table('permission_role')->where('rol_id', $roleId)->delete();
        $this->actingAs(Usuario::query()->findOrFail($userRut));
        $this->get($downloadUrl($localShipment->public_id, $localDocumentId))->assertForbidden();
        $this->assertDatabaseHas('auditoria', [
            'accion' => 'ACCESO_DENEGADO',
            'entidad' => 'remesas',
            'resultado' => 'RECHAZADO',
        ]);
    }

    public function test_site_role_permissions_do_not_leak_into_another_active_site(): void
    {
        $this->actingAs($this->administrator());
        $siteAId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $siteBId = DB::table('sedes')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'nombre' => 'Segunda sede para permisos',
            'activa' => true,
        ]);
        $technicianRoleId = (int) DB::table('roles')
            ->where('sede_id', $siteAId)
            ->where('nombre', 'Técnico Farmacéutico')
            ->value('rol_id');
        $pharmacistRoleId = DB::table('roles')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteBId,
            'nombre' => 'Químico Farmacéutico',
            'descripcion' => 'Rol de farmacia limitado a otra sede',
            'slug' => 'quimico-farmaceutico-sede-'.$siteBId,
            'permissions_initialized' => true,
            'activo' => true,
        ]);
        DB::table('permission_role')->insert([
            'rol_id' => $pharmacistRoleId,
            'permission_id' => DB::table('permissions')->where('slug', 'controlled-ledger.view')->value('permission_id'),
        ]);
        $siteAdministratorRoleId = DB::table('roles')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteBId,
            'nombre' => 'Administrador de sede',
            'descripcion' => 'Rol administrativo limitado a otra sede',
            'slug' => 'admin-sede-'.$siteBId,
            'permissions_initialized' => true,
            'activo' => true,
        ]);
        DB::table('permission_role')->insert([
            'rol_id' => $siteAdministratorRoleId,
            'permission_id' => DB::table('permissions')->where('slug', 'users.view')->value('permission_id'),
        ]);

        $userRut = '177777774';
        $this->insertCanonicalIdentity($userRut, 'Funcionario', 'Multisede', 'Prueba');
        DB::table('usuarios')->insert([
            'rut' => $userRut,
            'persona_id' => DB::table('personas')->where('rut', $userRut)->value('persona_id'),
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteAId,
            'password_hash' => Hash::make('Multi-site-role-secret-2026'),
            'activo' => true,
        ]);
        DB::table('usuario_rol')->insert([
            ['usuario_rut' => $userRut, 'rol_id' => $technicianRoleId],
            ['usuario_rut' => $userRut, 'rol_id' => $pharmacistRoleId],
            ['usuario_rut' => $userRut, 'rol_id' => $siteAdministratorRoleId],
        ]);
        $user = Usuario::query()->findOrFail($userRut);
        $this->actingAs($user);

        $this->assertTrue($user->hasPermission('dispensations.view'));
        $this->assertFalse($user->isSiteAdmin());
        $this->assertFalse($user->hasPermission('users.view'));
        $this->get(route('users.index'))->assertForbidden();
        $this->assertFalse($user->hasPermission('controlled-ledger.view'));
        $this->assertFalse($user->hasAnyRoleInSite(['Químico Farmacéutico'], $siteAId));
        $this->assertTrue($user->hasAnyRoleInSite(['Químico Farmacéutico'], (int) $siteBId));
        $this->get(route('controlled-ledger.index'))->assertForbidden();
    }

    public function test_patient_file_reads_do_not_archive_records_and_scheduled_command_still_archives_them(): void
    {
        $this->actingAs($this->administrator());
        $this->seed(DemoDataSeeder::class);

        $prescription = DB::table('recetas')
            ->where('numero_receta', 'DEMO-REC-001')
            ->first(['receta_id', 'paciente_rut']);
        $this->assertNotNull($prescription);
        $fichaId = app(PatientFileService::class)->ensureForPatient($prescription->paciente_rut);
        DB::table('recetas')->where('receta_id', $prescription->receta_id)->update([
            'ficha_id' => $fichaId,
            'fecha_registro' => now()->subDays(31),
            'estado_ficha' => 'RECIENTE',
        ]);
        DB::table('entregas')->insert([
            'public_id' => (string) Str::uuid(),
            'sede_id' => DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id'),
            'paciente_rut' => $prescription->paciente_rut,
            'ficha_id' => $fichaId,
            'receta_id' => $prescription->receta_id,
            'usuario_rut' => '12345674',
            'estado' => 'CONFIRMADA',
            'estado_ficha' => 'RECIENTE',
            'fecha_hora' => now()->subDays(31),
        ]);
        $fichaPublicId = DB::table('fichas_pacientes')->where('ficha_id', $fichaId)->value('public_id');
        $fileUrl = $this->signedRecordUrl('patients.file', 'fichas', 'fichaPublicId', $fichaPublicId);

        $this->get($fileUrl)->assertOk();
        $this->assertDatabaseHas('recetas', [
            'receta_id' => $prescription->receta_id,
            'estado_ficha' => 'RECIENTE',
        ]);
        $this->assertDatabaseHas('entregas', [
            'paciente_rut' => $prescription->paciente_rut,
            'estado_ficha' => 'RECIENTE',
        ]);

        $this->artisan('farmacia:archivar-registros-paciente')
            ->expectsOutput('Registros de pacientes con más de 30 días archivados.')
            ->assertExitCode(0);
        $this->assertDatabaseHas('recetas', [
            'receta_id' => $prescription->receta_id,
            'estado_ficha' => 'ARCHIVADA',
        ]);
        $this->assertDatabaseHas('entregas', [
            'paciente_rut' => $prescription->paciente_rut,
            'estado_ficha' => 'ARCHIVADA',
        ]);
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

    private function insertCanonicalIdentity(
        string $rut,
        string $nombres,
        string $apellidoPaterno,
        string $apellidoMaterno
    ): void {
        DB::table('personas')->insert([
            'rut' => $rut,
            'nombres' => $nombres,
            'apellido_paterno' => $apellidoPaterno,
            'apellido_materno' => $apellidoMaterno,
        ]);
    }

    private function administrator(): Usuario
    {
        $sedeId = DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $this->assertNotNull($sedeId, 'The default site must exist in the test database.');
        session(['auditor_site_id' => (int) $sedeId]);
        $siteAdminRoleId = DB::table('roles')
            ->where('sede_id', $sedeId)
            ->where('slug', 'admin-sede-'.$sedeId)
            ->value('rol_id');
        $this->assertNotNull($siteAdminRoleId, "The default site's local administrator role must exist.");
        DB::table('usuario_rol')->insertOrIgnore([
            'usuario_rut' => '12345674',
            'rol_id' => $siteAdminRoleId,
        ]);

        return Usuario::query()->findOrFail('12345674');
    }

    private function signedRecordUrl(string $routeName, string $section, string $parameter, string $publicId): string
    {
        $request = request();
        $request->setUserResolver(static fn () => auth()->user());
        $request->setLaravelSession(app('session.store'));

        return app(RecordAccessService::class)->signedRoute(
            $routeName,
            $section,
            $publicId,
            [$parameter => $publicId],
            $request
        );
    }

    private function queryParameter(string $url, string $parameter): ?string
    {
        $query = [];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return isset($query[$parameter]) ? (string) $query[$parameter] : null;
    }
}
