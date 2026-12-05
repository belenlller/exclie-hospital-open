<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BITÁCORAS POR ÁREA (especificación de la clínica, §3).
 *
 * POR QUÉ EL CATÁLOGO ES UNA TABLA Y NO UN `enum` NI UNA CONSTANTE.
 * La spec de la clínica dice, literalmente: «(Pedir clasificación de bitácoras a enfermería y
 * biomédica)». O sea: la lista definitiva de áreas NO EXISTE todavía. Quemarla en código
 * significaría que el día que enfermería la entregue haya que tocar el repo, migrar y
 * desplegar para capturar un nombre. Por eso `log_areas` es una tabla editable desde pantalla:
 * cuando llegue la clasificación se captura, no se programa.
 *
 * `provisional` es la parte honesta de esa decisión. El seeder siembra cinco áreas evidentes
 * del dominio (quirófano, recuperación, hospitalización, almacén, biomédica) para que la
 * pantalla no nazca vacía, y las deja MARCADAS como provisionales. La pantalla las pinta con
 * su etiqueta: nadie las confunde con la clasificación oficial, y quitar la marca es el gesto
 * con el que enfermería/biomédica confirman cada una. Sin esa bandera, una suposición del
 * seeder pasaría por dato del cliente en tres semanas.
 *
 * ÁMBITO (`log_area_user`). La regla de la spec §2 es que la JEFA de enfermería sube bitácoras
 * de TODAS las áreas y las demás enfermeras solo las de su ámbito. El «todas» se resuelve con
 * una capacidad del registro de vistas (`scope.bitacoras_todas`), no con un rol nuevo — la
 * recomendación del auditor en §2 es explícita: capacidades, no seis roles más en el enum.
 * El «su ámbito» necesita un dato que hoy no existe en ningún lado: QUÉ áreas cubre cada
 * persona. Eso es esta tabla pivote, y también se administra desde la pantalla.
 *
 * `retired_at` replica el borrado en 3 niveles del resto de los catálogos: un área con
 * bitácoras históricas no se borra (se llevaría el histórico), se retira.
 *
 * Guardas `hasTable`: varias ventanas trabajan este repo a la vez y una migración que
 * revienta a medias deja la base inservible. Orden: madre → pivote → hija → adjuntos, porque
 * cada FK necesita que su destino ya exista. El `down()` va exactamente al revés.
 */
return new class extends Migration
{
    public function up(): void
    {
        // 1. Catálogo de áreas. Es la madre de todo lo demás.
        if (! Schema::hasTable('log_areas')) {
            Schema::create('log_areas', function (Blueprint $table) {
                $table->id();
                // Longitud explícita: SQLite local no la valida, MySQL en prod sí.
                $table->string('name', 80)->unique();
                $table->string('description', 255)->nullable();
                $table->unsignedInteger('sort')->default(0);
                $table->boolean('active')->default(true);
                // Sembrada por el seeder a falta de la clasificación oficial de enfermería
                // y biomédica. Se apaga desde la pantalla cuando ellas la confirman.
                $table->boolean('provisional')->default(false);
                $table->timestamp('retired_at')->nullable();
                $table->timestamps();

                // La pantalla lista las vigentes en orden: ese es el índice de esa consulta.
                $table->index(['active', 'sort']);
            });
        }

        // 2. Ámbito: qué áreas cubre cada usuario. Sin esto, «su ámbito» no es un dato.
        if (! Schema::hasTable('log_area_user')) {
            Schema::create('log_area_user', function (Blueprint $table) {
                $table->id();
                $table->foreignId('log_area_id')->constrained('log_areas')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->timestamps();

                // Una persona se asigna a un área UNA vez. El índice único evita que
                // guardar dos veces el mismo formulario duplique el ámbito.
                $table->unique(['log_area_id', 'user_id']);
            });
        }

        // 3. La bitácora. Área + fecha + responsable + contenido (SPEC §3).
        if (! Schema::hasTable('log_entries')) {
            Schema::create('log_entries', function (Blueprint $table) {
                $table->id();
                // restrict: un área con bitácoras no se borra, se retira. Borrarla en
                // cascada se llevaría el histórico que justamente hay que conservar.
                $table->foreignId('log_area_id')->constrained('log_areas')->restrictOnDelete();
                // DATETIME y no DATE: una bitácora de quirófano sin hora no sirve para
                // reconstruir el turno. La hora se formatea SIEMPRE en el servidor.
                $table->dateTime('logged_at');
                $table->string('shift', 20)->nullable();
                $table->string('title', 160)->nullable();
                $table->text('content');
                // Responsable como USUARIO cuando lo es…
                $table->foreignId('responsible_user_id')->nullable()->constrained('users')->nullOnDelete();
                // …y como TEXTO cuando no: biomédica suele ser un técnico externo que no
                // tiene cuenta en el sistema, y la spec pide el responsable, no una cuenta.
                $table->string('responsible_name', 120)->nullable();
                // Autoría de la captura (quién escribió), distinta del responsable del turno.
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                // La pantalla es «una pestaña por área» ordenada por fecha: ese es el índice.
                $table->index(['log_area_id', 'logged_at']);
                $table->index('logged_at');
            });
        }

        // 4. Adjuntos («y adjuntos si aplica»). Tabla aparte y no una columna: una bitácora
        //    de biomédica trae la orden de servicio Y la foto del equipo, no un archivo.
        if (! Schema::hasTable('log_entry_attachments')) {
            Schema::create('log_entry_attachments', function (Blueprint $table) {
                $table->id();
                // cascade: el adjunto no tiene vida propia sin su bitácora. El ARCHIVO en
                // disco lo borra el controlador antes de borrar la fila.
                $table->foreignId('log_entry_id')->constrained('log_entries')->cascadeOnDelete();
                $table->string('file_path');
                $table->string('original_name')->nullable();
                $table->string('mime', 120)->nullable();
                $table->unsignedBigInteger('size_bytes')->nullable();
                $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        // Al revés que el up(): las hijas primero o las FK impiden soltar las madres.
        Schema::dropIfExists('log_entry_attachments');
        Schema::dropIfExists('log_entries');
        Schema::dropIfExists('log_area_user');
        Schema::dropIfExists('log_areas');
    }
};
