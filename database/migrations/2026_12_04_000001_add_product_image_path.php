<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('productos', 'imagen_producto')) {
            Schema::table('productos', function (Blueprint $table): void {
                $table->string('imagen_producto')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('productos', 'imagen_producto')) {
            Schema::table('productos', function (Blueprint $table): void {
                $table->dropColumn('imagen_producto');
            });
        }
    }
};
