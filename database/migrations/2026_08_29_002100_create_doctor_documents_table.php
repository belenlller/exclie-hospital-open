<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DOCUMENTOS DEL MÉDICO CREDENCIALIZADO — la segunda pestaña que pide la spec (§3):
 * «cargar todos sus documentos en PDF o imagen».
 *
 * Hoy el título, la cédula y la póliza de responsabilidad civil de cada médico viven en una
 * carpeta física. Cuando una aseguradora o una revisión los pide, se buscan a mano y nadie
 * sabe si el que se manda sigue vigente.
 *
 * NO es `company_documents`: aquellos son los papeles de la EMPRESA (CSF, licencias). Estos
 * cuelgan de una PERSONA y se van con ella si se da de baja (`cascadeOnDelete`).
 *
 * `expires_on` porque una certificación de consejo o una póliza vencida es el hallazgo que
 * una revisión levanta primero, y un archivo sin vigencia no avisa.
 *
 * 🔴 Dos tipos (`bancario`, `csf`) son ellos mismos datos sensibles: la carátula bancaria
 * trae la CLABE y la constancia fiscal el domicilio del médico. El modelo los marca como
 * sensibles y el controlador ni los lista ni los deja descargar a quien no tiene la vista
 * `medicos.bancarios`. Un documento no puede ser más público que el campo que contiene.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('doctor_documents')) {
            return;
        }

        Schema::create('doctor_documents', function (Blueprint $table) {
            $table->id();
            // La FK se declara junto con la columna: `constrained` genera la columna Y la
            // restricción en el mismo ALTER, así que el orden nunca queda invertido.
            $table->foreignId('doctor_id')->constrained('doctors')->cascadeOnDelete();
            // cedula | titulo | especialidad | certificacion | identificacion | curriculum |
            // poliza | csf | bancario | otro. Texto y no enum por la misma razón que en
            // `company_documents`: el siguiente papel que pidan no está en esta lista.
            $table->string('type', 30)->default('otro');
            $table->string('name');
            $table->string('file_path');
            $table->string('original_name')->nullable();
            $table->string('mime', 120)->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->date('issued_on')->nullable();
            $table->date('expires_on')->nullable();
            $table->text('notes')->nullable();
            // El usuario puede borrarse; el documento y su rastro no deben irse con él.
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // La pestaña lista los documentos de UN médico ordenados por vigencia.
            $table->index(['doctor_id', 'expires_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('doctor_documents');
    }
};
