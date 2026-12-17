<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('usuarios')) {
            return;
        }

        Schema::table('usuarios', function (Blueprint $table): void {
            if (! Schema::hasColumn('usuarios', 'password_change_required')) {
                $table->boolean('password_change_required')->default(false);
            }
            if (! Schema::hasColumn('usuarios', 'temporary_password_expires_at')) {
                $table->timestamp('temporary_password_expires_at')->nullable();
            }
        });

    }

    public function down(): void
    {
        if (! Schema::hasTable('usuarios')) {
            return;
        }

        $columns = array_values(array_filter(
            ['password_change_required', 'temporary_password_expires_at'],
            static fn (string $column): bool => Schema::hasColumn('usuarios', $column)
        ));
        if ($columns !== []) {
            Schema::table('usuarios', static function (Blueprint $table) use ($columns): void {
                $table->dropColumn($columns);
            });
        }
    }
};
