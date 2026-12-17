<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Stable internal keys are retained for relations; signed browser URLs use these public UUIDs instead.
     * The sede column may already exist, while older installations may not have it or its index.
     */
    private const TABLES = [
        'sedes' => 'sede_id',
        'edificios' => 'edificio_id',
        'boxes' => 'box_id',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $tableName => $primaryKey) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            if (! Schema::hasColumn($tableName, 'public_id')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->uuid('public_id')->nullable();
                });
            }

            DB::table($tableName)
                ->select($primaryKey)
                ->whereNull('public_id')
                ->orderBy($primaryKey)
                ->chunkById(200, function ($rows) use ($tableName, $primaryKey): void {
                    foreach ($rows as $row) {
                        DB::table($tableName)
                            ->where($primaryKey, $row->{$primaryKey})
                            ->update(['public_id' => (string) Str::uuid()]);
                    }
                }, $primaryKey);

            if (! $this->hasUniquePublicIdIndex($tableName)) {
                try {
                    Schema::table($tableName, function (Blueprint $table): void {
                        $table->unique('public_id');
                    });
                } catch (QueryException $exception) {
                    if (! str_contains(strtolower($exception->getMessage()), 'already exists')) {
                        throw $exception;
                    }
                }
            }
        }
    }

    private function hasUniquePublicIdIndex(string $tableName): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            foreach (DB::select('PRAGMA index_list('.$tableName.')') as $index) {
                if ((bool) ($index->unique ?? false)
                    && collect(DB::select('PRAGMA index_info('.$index->name.')'))
                        ->pluck('name')
                        ->all() === ['public_id']) {
                    return true;
                }
            }

            return false;
        }

        foreach (Schema::getIndexes($tableName) as $index) {
            if (($index['unique'] ?? false) && ($index['columns'] ?? []) === ['public_id']) {
                return true;
            }
        }

        return false;
    }

    public function down(): void
    {
        // Keep issued UUIDs so rolling back this feature cannot break copied links or references.
    }
};
