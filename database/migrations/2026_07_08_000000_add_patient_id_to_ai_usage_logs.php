<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M-005 (LFPDPPP / NOM-024): ancla cada llamada de IA al paciente cuyo PHI se transfirió al
 * proveedor (Gemini). Antes solo existía la cadena libre `context` ("paciente:123"), no
 * consultable ni verificable. Con `patient_id` se puede auditar "qué PHI de qué paciente salió
 * a un tercero y cuándo" — requisito de la LFPDPPP para transferencias.
 *
 * `nullOnDelete`: la bitácora de la transferencia debe SOBREVIVIR al borrado del paciente
 * (ARCO/§5 audit_log): al ejercer el derecho de cancelación el rastro del envío permanece, con
 * patient_id en NULL, en vez de romper la fila o desaparecer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_usage_logs', function (Blueprint $table) {
            $table->foreignId('patient_id')->nullable()->after('branch_id')
                ->constrained('patients')->nullOnDelete();
            $table->index(['patient_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('ai_usage_logs', function (Blueprint $table) {
            $table->dropIndex(['patient_id', 'created_at']);
            $table->dropConstrainedForeignId('patient_id');
        });
    }
};
