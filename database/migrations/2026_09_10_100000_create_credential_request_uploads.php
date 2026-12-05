<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BORRADORES DE ARCHIVOS DEL REGISTRO PÚBLICO — un archivo por petición.
 *
 * ── POR QUÉ ──────────────────────────────────────────────────────────────────────────
 * El registro mandaba los ~20 documentos en UN solo envío. Cloud Run corta toda petición de
 * más de 32 MB en el balanceador, antes de que llegue al servicio: el segundo médico real que
 * llenó el formulario, con 22 documentos, vio «Request Entity Too Large» y nada quedó en
 * ningún registro. Con 26 archivos de hasta 10 MB ese diseño no podía funcionar.
 *
 * Ahora cada archivo se sube SOLO, en cuanto se elige, con su propia validación y su propio
 * aviso, y queda aquí como borrador atado a un `token` que el navegador genera al abrir el
 * formulario. El envío final ya no lleva archivos: lleva los datos y la lista de borradores,
 * y el servidor los convierte en documentos de la solicitud. Un envío final rechazado por un
 * campo de texto ya no obliga a volver a subir nada.
 *
 * Tabla aparte y no una columna en `credential_request_documents`: un borrador no pertenece a
 * ninguna solicitud todavía, y su limpieza (48 h sin consumir) debe poder borrar filas sin
 * tocar documentos de solicitudes reales.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credential_request_uploads', function (Blueprint $table) {
            $table->id();
            // Lo genera el navegador (UUID v4). Sin él no se puede ni subir ni consumir.
            $table->uuid('token');
            $table->string('kind', 20);
            $table->string('type', 50);
            $table->string('side', 10)->nullable();
            $table->string('file_path');
            $table->string('original_name');
            $table->string('mime', 100)->nullable();
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->string('ip_address', 45)->nullable();
            $table->timestamps();

            $table->index(['token', 'type', 'side']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credential_request_uploads');
    }
};
