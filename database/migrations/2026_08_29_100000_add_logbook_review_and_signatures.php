<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BITÁCORAS — REVISIÓN DE LA JEFATURA Y FIRMA DIGITAL.
 *
 * Decisiones del responsable del producto (2026-08-29), que son las que dan forma a estas tres piezas:
 *   1. Toda bitácora se captura A CRITERIO de quien la llena. No hay obligación por turno,
 *      así que aquí NO hay ninguna columna de «pendiente», «vencida» ni «turno obligatorio»:
 *      inventarla habría convertido una decisión de la clínica en un candado del sistema.
 *   2. La JEFA DE ENFERMERÍA revisa y COMPLEMENTA lo capturado.
 *   3. La firma final es de MÉDICO y JEFA DE ENFERMERÍA, y es DIGITAL: no se imprime para
 *      firmar a mano y volver a escanear.
 *
 * ── POR QUÉ «COMPLEMENTAR» ES UNA TABLA APARTE Y NO UN UPDATE ─────────────────────────
 * Complementar sobre la misma columna `content` sería sobrescribir el trabajo del turno: se
 * perdería QUÉ dijo el capturista y QUÉ agregó la jefatura. `log_entry_notes` es un renglón
 * por agregado, con su autor y su hora. El texto original nunca se toca, y en la pantalla y
 * en el impreso se lee quién escribió cada cosa y cuándo.
 *
 * Las notas son APPEND-ONLY: no hay ruta para editarlas ni para borrarlas, a propósito. Es
 * el mismo criterio de inmutabilidad que ya rige las checadas de personal y las notas del
 * expediente (NOM-004): lo escrito se corrige AGREGANDO, nunca reescribiendo.
 *
 * ── POR QUÉ LA FIRMA GUARDA EL CONTENIDO Y ADEMÁS SU HASH ────────────────────────────
 * Se evaluaron las dos salidas que pide el encargo (hash del contenido firmado, o versionar
 * el contenido al firmar) y se implementan LAS DOS, porque responden preguntas distintas y
 * ninguna basta sola:
 *
 *   · `content_hash` (sha256) responde «¿esto sigue diciendo lo que se firmó?». Es una
 *     comparación de 64 caracteres que la pantalla puede hacer en cada render sin costo.
 *   · `signed_content` responde «¿y qué decía?». Un hash que no cuadra prueba que hubo
 *     cambio, pero no reconstruye el texto firmado — y ante una verificación sanitaria eso
 *     es justo lo que hay que poder mostrar. Es la versión congelada del renglón.
 *
 * `signed_content` es EXACTAMENTE la cadena que se hasheó (`LogEntry::canonicalContent()`),
 * no un resumen bonito: si fueran textos distintos, el hash no probaría nada sobre lo que se
 * muestra. Lo que la cadena canónica incluye —y lo que deliberadamente NO incluye— está
 * documentado en el modelo.
 *
 * `signer_name` se copia al firmar y no se deriva del usuario: la firma tiene que seguir
 * diciendo quién firmó aunque después esa persona se dé de baja o cambie de apellido.
 *
 * SIN índice único por (bitácora, rol): las firmas son un LIBRO, no un campo. Si alguien
 * modifica la bitácora, la firma anterior queda marcada como NO VIGENTE y ahí se queda —
 * no se borra ni se pisa —, y quien corresponda vuelve a firmar el texto nuevo en un
 * renglón nuevo. Una firma que se puede sobrescribir no es evidencia de nada.
 *
 * Migración ADITIVA: no toca ni una columna existente. `down()` suelta la FK con
 * `dropConstrainedForeignId` (en SQLite la restricción vive dentro del CREATE TABLE y un
 * `dropColumn` a secas falla con «unknown column in foreign key definition»).
 */
return new class extends Migration
{
    public function up(): void
    {
        // ── 1. Revisión de la jefatura sobre la bitácora ya capturada ────────────
        // NO es un candado: la bitácora sirve igual sin revisar (decisión 2 del responsable del producto).
        // Es un estado ADICIONAL que dice «la jefatura ya la vio», con nombre y hora.
        if (Schema::hasTable('log_entries')) {
            Schema::table('log_entries', function (Blueprint $table) {
                if (! Schema::hasColumn('log_entries', 'reviewed_at')) {
                    $table->timestamp('reviewed_at')->nullable()->after('created_by');
                }
                if (! Schema::hasColumn('log_entries', 'reviewed_by')) {
                    $table->foreignId('reviewed_by')->nullable()->after('reviewed_at')
                        ->constrained('users')->nullOnDelete();
                }
            });
        }

        // ── 2. Complementos: lo que la jefatura agrega SIN borrar lo del capturista ──
        if (! Schema::hasTable('log_entry_notes')) {
            Schema::create('log_entry_notes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('log_entry_id')->constrained('log_entries')->cascadeOnDelete();
                // `complemento` antes de firmar; `aclaracion` cuando ya hay firma. Lo decide
                // el SERVIDOR con el hecho (¿había firma vigente?), no un radio del formulario:
                // así la etiqueta no puede mentir sobre el momento en que se escribió.
                $table->string('kind', 20)->default('complemento');
                $table->text('body');
                $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
                // Copiado al escribir: el rastro debe seguir diciendo quién agregó qué aunque
                // la persona se dé de baja después.
                $table->string('author_name', 160)->nullable();
                $table->timestamps();

                // La pantalla y el impreso leen los agregados de una bitácora en orden.
                $table->index(['log_entry_id', 'id']);
            });
        }

        // ── 3. Firmas digitales (médico + jefatura de enfermería) ────────────────
        if (! Schema::hasTable('log_entry_signatures')) {
            Schema::create('log_entry_signatures', function (Blueprint $table) {
                $table->id();
                $table->foreignId('log_entry_id')->constrained('log_entries')->cascadeOnDelete();
                // 'medico' | 'jefatura'. Dos firmas distintas sobre el mismo hecho.
                $table->string('role', 20);
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                // Quién firmó, congelado. Ver la nota de cabecera.
                $table->string('signer_name', 160);
                $table->timestamp('signed_at');
                // sha256 hex = 64 caracteres exactos.
                $table->string('content_hash', 64);
                // La versión del texto que se firmó, literal.
                $table->text('signed_content');
                $table->timestamps();

                $table->index(['log_entry_id', 'role']);
            });
        }
    }

    public function down(): void
    {
        // Al revés que el up(): primero las tablas hijas, al final las columnas agregadas.
        Schema::dropIfExists('log_entry_signatures');
        Schema::dropIfExists('log_entry_notes');

        if (Schema::hasTable('log_entries')) {
            Schema::table('log_entries', function (Blueprint $table) {
                if (Schema::hasColumn('log_entries', 'reviewed_by')) {
                    // `dropConstrainedForeignId` y no `dropColumn`: la FK que `constrained()`
                    // agrega a una tabla ya existente queda como restricción de TABLA en
                    // SQLite, y el DROP COLUMN pelado falla. Este método hace el orden
                    // correcto para cada driver.
                    $table->dropConstrainedForeignId('reviewed_by');
                }
                if (Schema::hasColumn('log_entries', 'reviewed_at')) {
                    $table->dropColumn('reviewed_at');
                }
            });
        }
    }
};
