<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('email_verification_tokens')) {
            Schema::create('email_verification_tokens', function (Blueprint $table): void {
                $table->bigIncrements('email_verification_token_id');
                $table->string('subject_type', 16);
                $table->string('subject_rut', 12);
                $table->string('email');
                $table->char('token_hash', 64)->unique();
                $table->timestamp('expires_at');
                $table->timestamp('created_at')->useCurrent();
                $table->unique(['subject_type', 'subject_rut'], 'email_verification_subject_unique');
            });
        }

        if (! Schema::hasTable('password_recovery_tokens')) {
            Schema::create('password_recovery_tokens', function (Blueprint $table): void {
                $table->string('usuario_rut', 12)->primary();
                $table->char('token_hash', 64)->unique();
                $table->timestamp('expires_at');
                $table->timestamp('created_at')->useCurrent();
                $table->foreign('usuario_rut', 'password_recovery_user_fk')
                    ->references('rut')
                    ->on('usuarios')
                    ->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('patient_email_document_links')) {
            Schema::create('patient_email_document_links', function (Blueprint $table): void {
                $table->char('token_hash', 64)->primary();
                $table->string('paciente_rut', 12);
                $table->string('email');
                $table->string('document_type', 16);
                $table->unsignedBigInteger('document_id');
                $table->timestamp('expires_at');
                $table->timestamp('created_at')->useCurrent();
                $table->index(['paciente_rut', 'document_type', 'document_id'], 'patient_email_document_idx');
                $table->foreign('paciente_rut', 'patient_email_document_patient_fk')
                    ->references('rut')
                    ->on('pacientes')
                    ->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('patient_email_document_links');
        Schema::dropIfExists('password_recovery_tokens');
        Schema::dropIfExists('email_verification_tokens');
    }
};
