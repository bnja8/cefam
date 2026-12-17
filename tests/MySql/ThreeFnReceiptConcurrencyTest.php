<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

namespace Tests\MySql;

use App\Models\Usuario;
use App\Services\Records\RecordAccessService;
use App\Services\People\PersonaService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\MySqlTestSafety;
use Tests\TestCase;

class ThreeFnReceiptConcurrencyTest extends TestCase
{
    private array $barrierRunIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        MySqlTestSafety::assertCurrentConnection();

        if (! Schema::hasTable('dispensation_concurrency_barrier')) {
            Schema::create('dispensation_concurrency_barrier', function ($table): void {
                $table->string('run_id', 36);
                $table->string('worker_id', 16);
                $table->primary(['run_id', 'worker_id']);
            });
        }
    }

    protected function tearDown(): void
    {
        if (DB::getDriverName() === 'mysql'
            && config('database.connections.'.DB::getDefaultConnection().'.database') === MySqlTestSafety::expectedDatabase()
            && Schema::hasTable('dispensation_concurrency_barrier')) {
            if ($this->barrierRunIds !== []) {
                DB::table('dispensation_concurrency_barrier')
                    ->whereIn('run_id', $this->barrierRunIds)
                    ->delete();
            }
        }

        parent::tearDown();
    }

    public function test_parallel_receipts_cannot_exceed_an_approved_request(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $productId = (int) DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $locationId = (int) DB::table('ubicaciones')
            ->where('sede_id', $siteId)
            ->where('tipo', 'BODEGA')
            ->value('ubicacion_id');
        $requesterRut = $this->createOperator($siteId);
        $approverRut = $this->createOperator($siteId);
        $receiverRut = $this->createOperator($siteId);
        $this->grantSupplyPermissions([$requesterRut, $approverRut, $receiverRut], $siteId);

        $this->actingAs(Usuario::query()->findOrFail($requesterRut))
            ->withSession(['active_sede_id' => $siteId])
            ->post(route('supplies.requests.store'), [
                'motivo' => 'Recepción concurrente de prueba aislada.',
                'detalles' => [[
                    'producto_id' => $productId,
                    'cantidad_solicitada' => 40,
                    'ubicacion_destino_id' => $locationId,
                ]],
            ])
            ->assertRedirect(route('supplies.requests.index'));

        $request = DB::table('solicitudes_reposicion')
            ->where('usuario_rut', $requesterRut)
            ->latest('solicitud_id')
            ->first(['solicitud_id', 'public_id']);
        $this->assertNotNull($request);

        $this->actingAs(Usuario::query()->findOrFail($approverRut))
            ->withSession(['active_sede_id' => $siteId]);
        $resolutionUrl = app(RecordAccessService::class)->signedRoute(
            'supplies.requests.resolve',
            'reposiciones',
            $request->public_id,
            ['requestPublicId' => $request->public_id],
            request()
        );
        $this->post($resolutionUrl, ['decision' => 'AUTORIZAR'])
            ->assertRedirect(route('supplies.requests.index'));

        $runId = (string) Str::uuid();
        $this->barrierRunIds[] = $runId;
        $results = $this->runWorkers('supply-receipt-concurrency-worker.php', [
            'worker-one' => [
                $runId, 'worker-one', $receiverRut, (string) $siteId, (string) $request->solicitud_id,
                (string) $productId, (string) $locationId, '40',
            ],
            'worker-two' => [
                $runId, 'worker-two', $receiverRut, (string) $siteId, (string) $request->solicitud_id,
                (string) $productId, (string) $locationId, '40',
            ],
        ]);

        $this->assertSame(2, DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->count());
        $this->assertCount(1, collect($results)->where('status', 'succeeded'));
        $rejected = collect($results)->where('status', 'rejected')->values();
        $this->assertCount(1, $rejected);
        $this->assertSame(
            'La solicitud no está autorizada o ya fue atendida, rechazada o cancelada.',
            collect($rejected->first()['errors'])->flatten()->first()
        );
        $this->assertDatabaseHas('solicitudes_reposicion', [
            'solicitud_id' => $request->solicitud_id,
            'estado' => 'ATENDIDA',
        ]);
        $this->assertSame(1, DB::table('remesas')->where('solicitud_id', $request->solicitud_id)->count());
        $this->assertSame(1, DB::table('lotes')->where('numero_lote', 'like', 'CONC-'.$runId.'-%')->count());
    }

    public function test_parallel_quarantine_releases_cannot_exceed_the_pending_quantity(): void
    {
        Storage::fake('local');
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $productId = (int) DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $locationId = (int) DB::table('ubicaciones')
            ->where('sede_id', $siteId)
            ->where('tipo', 'BODEGA')
            ->value('ubicacion_id');
        $userRut = $this->createOperator($siteId);
        $this->grantSupplyPermissions([$userRut], $siteId);
        $runId = (string) Str::uuid();
        $this->barrierRunIds[] = $runId;

        $this->actingAs(Usuario::query()->findOrFail($userRut))
            ->withSession(['active_sede_id' => $siteId])
            ->post(route('supplies.receive'), [
                'codigo_remesa' => 'CONC-QUARANTINE-'.$runId,
                'origen' => 'Proveedor sintético',
                'fecha_recepcion' => now()->subMinute()->format('Y-m-d H:i:s'),
                'justificacion_sin_solicitud' => 'Prueba de liberación concurrente aislada.',
                'autoriza_sin_solicitud' => '1',
                'documentos' => [UploadedFile::fake()->create('respaldo.pdf', 12, 'application/pdf')],
                'revision_tecnica' => [
                    'producto_presentacion' => true,
                    'etiqueta' => true,
                    'lote_vencimiento' => true,
                    'cantidad' => true,
                    'integridad_envase' => true,
                    'embalaje' => true,
                    'documentacion' => true,
                    'transporte' => true,
                    'cadena_frio' => true,
                ],
                'detalles' => [[
                    'producto_id' => $productId,
                    'ubicacion_id' => $locationId,
                    'numero_lote' => 'CONC-QUARANTINE-LOT-'.$runId,
                    'fecha_vencimiento' => now()->addYear()->toDateString(),
                    'cantidad' => 10,
                    'cantidad_cuarentena' => 10,
                    'motivo_cuarentena' => 'Inspección de prueba.',
                ]],
            ])
            ->assertRedirect(route('supplies.index'));

        $shipment = DB::table('remesas')->where('codigo_remesa', 'CONC-QUARANTINE-'.$runId)->first();
        $this->assertNotNull($shipment);
        $detail = DB::table('remesa_detalle')->where('remesa_id', $shipment->remesa_id)->first();
        $this->assertNotNull($detail);

        $results = $this->runWorkers('quarantine-release-concurrency-worker.php', [
            'worker-one' => [
                $runId, 'worker-one', $userRut, (string) $siteId, $shipment->public_id,
                (string) $detail->remesa_detalle_id, '7',
            ],
            'worker-two' => [
                $runId, 'worker-two', $userRut, (string) $siteId, $shipment->public_id,
                (string) $detail->remesa_detalle_id, '7',
            ],
        ]);

        $this->assertSame(2, DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->count());
        $this->assertCount(1, collect($results)->where('status', 'succeeded'));
        $rejected = collect($results)->where('status', 'rejected')->values();
        $this->assertCount(1, $rejected);
        $this->assertSame(
            'La cantidad supera el saldo pendiente de resolución.',
            collect($rejected->first()['errors'])->flatten()->first()
        );
        $this->assertDatabaseHas('inventario', [
            'lote_id' => $detail->lote_id,
            'ubicacion_id' => $locationId,
            'cantidad' => 7,
        ]);
        $this->assertDatabaseHas('remesa_detalle', [
            'remesa_detalle_id' => $detail->remesa_detalle_id,
            'cantidad_aceptada' => 7,
            'cantidad_rechazada' => 0,
            'cantidad_cuarentena' => 3,
        ]);
    }

    public function test_concurrent_reassignments_of_a_resolved_detail_are_rejected_by_mysql(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $productId = (int) DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $userRut = $this->createOperator($siteId);
        $sourceShipmentId = $this->createShipment($siteId, $userRut, 'SOURCE');
        $targetShipmentId = $this->createShipment($siteId, $userRut, 'TARGET');
        $detailId = DB::table('remesa_detalle')->insertGetId([
            'remesa_id' => $sourceShipmentId,
            'producto_id' => $productId,
            'numero_lote' => 'REASSIGN-'.Str::uuid(),
            'fecha_vencimiento' => today()->addYear()->toDateString(),
            'cantidad' => 1,
            'cantidad_aceptada' => 0,
            'cantidad_rechazada' => 0,
            'cantidad_cuarentena' => 1,
            'cantidad_excedente' => 0,
        ]);
        DB::table('resoluciones_recepcion')->insert([
            'remesa_detalle_id' => $detailId,
            'decision' => 'RECHAZAR_CUARENTENA',
            'cantidad' => 1,
            'motivo' => 'Reasignación concurrente de prueba.',
            'usuario_rut' => $userRut,
        ]);

        $runId = (string) Str::uuid();
        $this->barrierRunIds[] = $runId;
        $results = $this->runWorkers('remesa-detail-reassignment-worker.php', [
            'worker-one' => [$runId, 'worker-one', (string) $detailId, (string) $targetShipmentId],
            'worker-two' => [$runId, 'worker-two', (string) $detailId, (string) $targetShipmentId],
        ]);

        $this->assertCount(2, collect($results)->where('status', 'rejected'));
        foreach ($results as $result) {
            $this->assertStringContainsString('No se puede reasignar', $result['message']);
        }
        $this->assertSame(
            $sourceShipmentId,
            (int) DB::table('remesa_detalle')->where('remesa_detalle_id', $detailId)->value('remesa_id')
        );
        $this->assertSame(1, DB::table('resoluciones_recepcion')->where('remesa_detalle_id', $detailId)->count());

        DB::table('resoluciones_recepcion')->where('remesa_detalle_id', $detailId)->delete();
        DB::table('remesa_detalle')->where('remesa_detalle_id', $detailId)->delete();
        DB::table('remesas')->whereIn('remesa_id', [$sourceShipmentId, $targetShipmentId])->delete();
    }

    private function createOperator(int $siteId): string
    {
        do {
            $body = (string) random_int(20000000, 89999999);
            $rut = $body.$this->rutVerifier($body);
        } while (DB::table('usuarios')->where('rut', $rut)->exists());

        $personaId = app(PersonaService::class)->createIfMissing([
            'rut' => $rut,
            'nombre' => 'Operador',
            'apellidoPaterno' => 'Prueba',
            'apellidoMaterno' => 'Aislada',
            'fecha_nacimiento' => '1990-01-01',
            'telefono' => null,
        ]);
        DB::table('usuarios')->insert([
            'rut' => $rut,
            'persona_id' => $personaId,
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteId,
            'password_hash' => Hash::make(Str::random(32)),
            'activo' => true,
        ]);

        return $rut;
    }

    private function grantSupplyPermissions(array $userRuts, int $siteId): void
    {
        $suffix = Str::lower(Str::random(8));
        $roleId = DB::table('roles')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteId,
            'nombre' => 'Recepción concurrente '.$suffix,
            'descripcion' => 'Rol de prueba de concurrencia.',
            'slug' => 'concurrent-receipt-'.$suffix,
            'permissions_initialized' => true,
            'activo' => true,
        ]);
        $permissionIds = DB::table('permissions')
            ->whereIn('slug', [
                'supplies.view',
                'supplies.request',
                'supplies.requests.resolve',
                'supplies.receive',
                'supplies.receive.unlinked',
                'supplies.quality.resolve',
            ])
            ->pluck('permission_id')
            ->map(static fn (int $permissionId): array => [
                'rol_id' => $roleId,
                'permission_id' => $permissionId,
            ]);
        DB::table('permission_role')->insert($permissionIds->all());
        foreach ($userRuts as $rut) {
            DB::table('usuario_rol')->insert(['usuario_rut' => $rut, 'rol_id' => $roleId]);
        }
    }

    private function createShipment(int $siteId, string $userRut, string $label): int
    {
        return (int) DB::table('remesas')->insertGetId([
            'codigo_remesa' => 'REASSIGN-'.$label.'-'.Str::uuid(),
            'origen' => 'Prueba de reasignación',
            'fecha_recepcion' => now(),
            'usuario_rut' => $userRut,
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteId,
        ]);
    }

    private function runWorkers(string $workerScript, array $workers): array
    {
        $connection = config('database.connections.'.DB::getDefaultConnection());
        $environment = getenv();
        $environment = is_array($environment) ? $environment : [];
        $environment = array_merge($environment, [
            'APP_ENV' => 'testing',
            'APP_KEY' => (string) config('app.key'),
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => (string) $connection['host'],
            'DB_PORT' => (string) $connection['port'],
            'DB_DATABASE' => (string) $connection['database'],
            'DB_USERNAME' => 'cefam_test',
            'DB_PASSWORD' => (string) ($connection['password'] ?? ''),
            'CEFA_MYSQL_TEST_DATABASE' => MySqlTestSafety::expectedDatabase(),
            'CEFA_MYSQL_TEST_ROOT_DATABASE' => MySqlTestSafety::rootDatabase(),
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'MAIL_MAILER' => 'array',
            'APP_DEBUG' => 'false',
        ]);
        $script = base_path('tests/Support/'.$workerScript);
        $children = [];

        foreach ($workers as $workerId => $arguments) {
            $command = escapeshellarg(PHP_BINARY).' '.escapeshellarg($script).' '
                .implode(' ', array_map('escapeshellarg', $arguments));
            $pipes = [];
            $process = proc_open($command, [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ], $pipes, base_path(), $environment);
            if (! is_resource($process)) {
                $this->fail("Unable to start {$workerId}.");
            }
            fclose($pipes[0]);
            $children[$workerId] = ['process' => $process, 'pipes' => $pipes];
        }

        $results = [];
        foreach ($children as $workerId => $child) {
            $stdout = stream_get_contents($child['pipes'][1]);
            $stderr = stream_get_contents($child['pipes'][2]);
            fclose($child['pipes'][1]);
            fclose($child['pipes'][2]);
            $exitCode = proc_close($child['process']);
            if ($exitCode !== 0) {
                $this->fail("{$workerId} exited with {$exitCode}: {$stderr}");
            }

            $result = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
            $this->assertIsArray($result);
            $results[] = $result;
        }

        return $results;
    }

    private function rutVerifier(string $body): string
    {
        $sum = 0;
        $factor = 2;
        for ($index = strlen($body) - 1; $index >= 0; $index--) {
            $sum += (int) $body[$index] * $factor;
            $factor = $factor === 7 ? 2 : $factor + 1;
        }

        $digit = 11 - ($sum % 11);

        return match ($digit) {
            11 => '0',
            10 => 'K',
            default => (string) $digit,
        };
    }
}
