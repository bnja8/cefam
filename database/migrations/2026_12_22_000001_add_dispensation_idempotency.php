<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $hasIdempotencyKey = Schema::hasColumn('entregas', 'idempotency_key');
        $hasRequestHash = Schema::hasColumn('entregas', 'request_hash');
        $hasUniqueIndex = Schema::hasIndex('entregas', 'entregas_usuario_idempotency_unique');
        if ($hasIdempotencyKey && $hasRequestHash && $hasUniqueIndex) {
            return;
        }

        Schema::table('entregas', function (Blueprint $table) use ($hasIdempotencyKey, $hasRequestHash, $hasUniqueIndex): void {
            if (! $hasIdempotencyKey) {
                $table->string('idempotency_key', 36)->nullable();
            }
            if (! $hasRequestHash) {
                $table->char('request_hash', 64)->nullable();
            }
            if (! $hasUniqueIndex) {
                $table->unique(['usuario_rut', 'idempotency_key'], 'entregas_usuario_idempotency_unique');
            }
        });
    }

    public function down(): void
    {
        $hasIdempotencyKey = Schema::hasColumn('entregas', 'idempotency_key');
        $hasRequestHash = Schema::hasColumn('entregas', 'request_hash');
        if (! $hasIdempotencyKey && ! $hasRequestHash) {
            return;
        }

        Schema::table('entregas', function (Blueprint $table): void {
            if (Schema::hasIndex('entregas', 'entregas_usuario_idempotency_unique')) {
                $table->dropUnique('entregas_usuario_idempotency_unique');
            }
            $columns = array_values(array_filter([
                Schema::hasColumn('entregas', 'idempotency_key') ? 'idempotency_key' : null,
                Schema::hasColumn('entregas', 'request_hash') ? 'request_hash' : null,
            ]));
            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
