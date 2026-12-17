<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

namespace Tests\MySql;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\MySqlTestSafety;
use Tests\TestCase;

class ReceiptResolutionIntegrityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        MySqlTestSafety::assertCurrentConnection();
    }

    public function test_mysql_uses_the_detail_fk_and_protects_resolved_shipment_history(): void
    {
        $this->assertSame('mysql', DB::getDriverName());
        $this->assertFalse(Schema::hasColumn('resoluciones_recepcion', 'remesa_id'));
        $this->assertFalse(Schema::hasIndex('remesa_detalle', 'remesa_detail_parent_unique'));

        $foreignKeys = collect(Schema::getForeignKeys('resoluciones_recepcion'));
        $this->assertTrue($foreignKeys->contains(
            static fn (array $foreignKey): bool => ($foreignKey['columns'] ?? []) === ['remesa_detalle_id']
                && ($foreignKey['foreign_table'] ?? null) === 'remesa_detalle'
                && ($foreignKey['foreign_columns'] ?? []) === ['remesa_detalle_id']
        ));
        $this->assertFalse($foreignKeys->contains(
            static fn (array $foreignKey): bool => ($foreignKey['columns'] ?? []) === ['remesa_detalle_id', 'remesa_id']
        ));
        $this->assertTrue(collect(Schema::getIndexes('resoluciones_recepcion'))->contains(
            static fn (array $index): bool => ($index['columns'] ?? []) === ['remesa_detalle_id']
                && ! ($index['unique'] ?? false)
        ));

        $userRut = DB::table('usuarios')->where('rut', '12345674')->value('rut');
        $siteId = DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $this->assertNotNull($userRut);
        $this->assertNotNull($siteId);
        $this->assertNotNull($productId);

        $shipmentIds = [];
        $detailIds = [];

        try {
            $firstShipmentId = $this->createShipment((int) $siteId, (string) $userRut);
            $shipmentIds[] = $firstShipmentId;
            $secondShipmentId = $this->createShipment((int) $siteId, (string) $userRut);
            $shipmentIds[] = $secondShipmentId;
            $resolvedDetailId = $this->createDetail($firstShipmentId, (int) $productId, 'RESOLVED');
            $detailIds[] = $resolvedDetailId;
            $unresolvedDetailId = $this->createDetail($firstShipmentId, (int) $productId, 'UNRESOLVED');
            $detailIds[] = $unresolvedDetailId;

            foreach ([0.50, 0.75] as $quantity) {
                DB::table('resoluciones_recepcion')->insert([
                    'remesa_detalle_id' => $resolvedDetailId,
                    'decision' => 'RECHAZAR_CUARENTENA',
                    'cantidad' => $quantity,
                    'motivo' => 'Verificación MySQL aislada.',
                    'usuario_rut' => $userRut,
                ]);
            }

            $resolvedRows = DB::table('resoluciones_recepcion as r')
                ->join('remesa_detalle as d', 'd.remesa_detalle_id', '=', 'r.remesa_detalle_id')
                ->where('r.remesa_detalle_id', $resolvedDetailId)
                ->orderBy('r.resolucion_recepcion_id')
                ->get(['r.resolucion_recepcion_id', 'd.remesa_id']);
            $this->assertCount(2, $resolvedRows);
            $this->assertSame(
                [$firstShipmentId, $firstShipmentId],
                $resolvedRows->pluck('remesa_id')->map(static fn ($id): int => (int) $id)->all()
            );

            try {
                DB::table('remesa_detalle')
                    ->where('remesa_detalle_id', $resolvedDetailId)
                    ->update(['remesa_id' => $secondShipmentId]);
                $this->fail('MySQL must reject reassignment of a detail with resolutions.');
            } catch (QueryException) {
                $this->assertSame(
                    $firstShipmentId,
                    (int) DB::table('remesa_detalle')->where('remesa_detalle_id', $resolvedDetailId)->value('remesa_id')
                );
            }

            DB::table('remesa_detalle')
                ->where('remesa_detalle_id', $unresolvedDetailId)
                ->update(['remesa_id' => $secondShipmentId]);
            $this->assertSame(
                $secondShipmentId,
                (int) DB::table('remesa_detalle')->where('remesa_detalle_id', $unresolvedDetailId)->value('remesa_id')
            );
        } finally {
            if ($detailIds !== []) {
                DB::table('resoluciones_recepcion')->whereIn('remesa_detalle_id', $detailIds)->delete();
                DB::table('remesa_detalle')->whereIn('remesa_detalle_id', $detailIds)->delete();
            }
            if ($shipmentIds !== []) {
                DB::table('remesas')->whereIn('remesa_id', $shipmentIds)->delete();
            }
        }
    }

    private function createShipment(int $siteId, string $userRut): int
    {
        return (int) DB::table('remesas')->insertGetId([
            'codigo_remesa' => 'PHASE2A-MYSQL-'.Str::uuid(),
            'origen' => 'Prueba de integridad',
            'fecha_recepcion' => now(),
            'usuario_rut' => $userRut,
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteId,
        ]);
    }

    private function createDetail(int $shipmentId, int $productId, string $label): int
    {
        return (int) DB::table('remesa_detalle')->insertGetId([
            'remesa_id' => $shipmentId,
            'producto_id' => $productId,
            'numero_lote' => 'PHASE2A-'.$label.'-'.Str::uuid(),
            'fecha_vencimiento' => today()->addYear()->toDateString(),
            'cantidad' => 2,
            'cantidad_aceptada' => 0,
            'cantidad_rechazada' => 0,
            'cantidad_cuarentena' => 2,
            'cantidad_excedente' => 0,
        ]);
    }
}
