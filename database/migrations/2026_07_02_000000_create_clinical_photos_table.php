<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fotografías clínicas del procedimiento (módulo de cirugía plástica, contrapropuesta §6):
 * Pre-QX / Post-QX inmediato / Seguimiento. Dato personal SENSIBLE (LFPDPPP): el archivo vive
 * en `uploads_disk` (GCS en nube), NUNCA público; el acceso se sirve por controlador con bitácora.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clinical_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_id')->constrained('studies')->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->string('category')->default('pre_qx'); // pre_qx | post_qx_inmediato | seguimiento
            $table->string('path');                 // ruta en uploads_disk (privado)
            $table->string('original_name')->nullable();
            $table->string('mime', 100)->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->dateTime('captured_at')->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['study_id', 'category']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clinical_photos');
    }
};
