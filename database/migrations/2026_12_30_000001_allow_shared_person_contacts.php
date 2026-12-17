<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'person_contact_claims';

    private const TEMPORARY_TABLE = 'person_contact_claims_shared_tmp';

    private const SHARED_PRIMARY_KEY = ['contact_type', 'normalized_value', 'rut'];

    public function up(): void
    {
        $this->recoverInterruptedRebuild();
        $this->assertTableExists();

        if ($this->hasPrimaryKey(self::SHARED_PRIMARY_KEY)) {
            return;
        }

        $this->rebuild(self::SHARED_PRIMARY_KEY);
    }

    public function down(): void
    {
        $this->recoverInterruptedRebuild();
        $this->assertTableExists();

        if (! $this->hasPrimaryKey(self::SHARED_PRIMARY_KEY)) {
            return;
        }

        $hasSharedValues = DB::table(self::TABLE)
            ->select(['contact_type', 'normalized_value'])
            ->groupBy('contact_type', 'normalized_value')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($hasSharedValues) {
            throw new RuntimeException(
                'No se puede revertir la unicidad de contactos: hay contactos compartidos. '
                .'Consolida o exporta esos registros antes de revertir.'
            );
        }

        $this->rebuild(['contact_type', 'normalized_value']);
    }

    private function assertTableExists(): void
    {
        if (! Schema::hasTable(self::TABLE) || ! Schema::hasTable('personas')) {
            throw new RuntimeException('No se puede normalizar person_contact_claims: faltan sus tablas requeridas.');
        }
    }

    private function hasPrimaryKey(array $columns): bool
    {
        return collect(Schema::getIndexes(self::TABLE))->contains(
            static fn (array $index): bool => ($index['primary'] ?? false)
                && $index['columns'] === $columns
        );
    }

    private function rebuild(array $primaryKey): void
    {
        if (Schema::hasTable(self::TEMPORARY_TABLE)) {
            Schema::drop(self::TEMPORARY_TABLE);
        }

        $indexSuffix = count($primaryKey) === 3 ? 'shared' : 'legacy';
        Schema::create(self::TEMPORARY_TABLE, function (Blueprint $table) use ($primaryKey, $indexSuffix): void {
            $table->string('contact_type', 16);
            $table->string('normalized_value', 254);
            $table->string('rut', 12);
            $table->primary($primaryKey, 'person_contact_claims_'.$indexSuffix.'_primary');
            $table->index('rut', 'person_contact_claims_'.$indexSuffix.'_rut_index');
            $table->foreign('rut', 'person_contact_claims_'.$indexSuffix.'_person_fk')
                ->references('rut')
                ->on('personas');
        });

        DB::table(self::TABLE)
            ->orderBy('contact_type')
            ->orderBy('normalized_value')
            ->chunk(250, function ($claims): void {
                DB::table(self::TEMPORARY_TABLE)->insertOrIgnore(
                    $claims->map(static fn (object $claim): array => (array) $claim)->all()
                );
            });

        Schema::drop(self::TABLE);
        Schema::rename(self::TEMPORARY_TABLE, self::TABLE);
    }

    private function recoverInterruptedRebuild(): void
    {
        if (! Schema::hasTable(self::TABLE) && Schema::hasTable(self::TEMPORARY_TABLE)) {
            Schema::rename(self::TEMPORARY_TABLE, self::TABLE);
        }
    }
};
