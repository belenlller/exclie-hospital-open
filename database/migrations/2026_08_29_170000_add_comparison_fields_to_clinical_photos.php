<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pestaña «Antes / Después»: el set fotográfico protocolizado del paciente.
 *
 * ── Por qué NO es una tabla nueva ni un modelo nuevo ──────────────────────────
 * La clínica YA tiene fotografía clínica (`clinical_photos`, pestaña «Fotografías
 * clínicas» e impreso `fotografias`). Antes/Después es OTRA VISTA sobre el mismo
 * modelo, no otro modelo: la misma foto, del mismo paciente, en el mismo
 * expediente. Duplicar la tabla habría dejado dos lugares donde vive la
 * fotografía de una paciente — y ese es exactamente el defecto que se evita.
 *
 * ── Por qué sí hace falta un eje nuevo (`purpose`) ────────────────────────────
 * La regla que se porta del origen (`StudyPhoto` de otro sistema de la familia) es dura: el set
 * protocolizado preop/postop **NO se imprime**. El impreso se manda por correo y
 * se sirve al paciente; con un cirujano plástico ese set incluye mama y abdomen.
 *
 * `category` (pre_qx / post_qx_inmediato / seguimiento) NO puede sostener esa
 * regla: dice CUÁNDO se tomó la foto, no PARA QUÉ es. Filtrar el impreso por
 * `category` dejaría fuera fotos documentales legítimas del expediente.
 * Por eso entra `purpose`, que es el eje ortogonal:
 *
 *   - `expediente`  (DEFAULT) → la fotografía documental. SÍ entra a la Hoja de
 *                    Fotografías Clínicas. Es lo que hacen hoy TODAS las filas.
 *   - `comparativa` → el set protocolizado Antes/Después. NUNCA se imprime.
 *
 * Alternativa descartada: deducir «no imprimir» de que la foto tenga `view` o
 * `photo_set_uid`. Sería una regla de privacidad que depende de si alguien llenó
 * un combo — frágil por diseño. Aquí la exclusión es explícita y auditable.
 *
 * ── Aditiva de verdad ────────────────────────────────────────────────────────
 * Todo nulo o con default y SIN backfill: las fotos que ya existen quedan en
 * `expediente` y siguen imprimiéndose exactamente igual que ayer. Longitudes
 * explícitas, que MySQL valida y SQLite no.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clinical_photos', function (Blueprint $table) {
            // Para qué es la foto. Default = comportamiento de hoy.
            $table->string('purpose', 20)->default('expediente')->after('category');
            // Vista del set protocolizado (frente, perfil_der…). Comparar un frente
            // contra un perfil no dice nada clínicamente: la pantalla se arma POR VISTA.
            $table->string('view', 30)->nullable()->after('purpose');
            // Región anatómica del set (rostro, mama, abdomen…).
            $table->string('body_area', 30)->nullable()->after('view');
            // Sesión fotográfica: las fotos que entran juntas comparten uid.
            $table->string('photo_set_uid', 36)->nullable()->after('body_area');
        });

        Schema::table('clinical_photos', function (Blueprint $table) {
            $table->index(['study_id', 'purpose'], 'clinical_photos_study_purpose_idx');
            $table->index('photo_set_uid', 'clinical_photos_set_uid_idx');
        });
    }

    public function down(): void
    {
        Schema::table('clinical_photos', function (Blueprint $table) {
            $table->dropIndex('clinical_photos_study_purpose_idx');
            $table->dropIndex('clinical_photos_set_uid_idx');
        });

        Schema::table('clinical_photos', function (Blueprint $table) {
            $table->dropColumn(['purpose', 'view', 'body_area', 'photo_set_uid']);
        });
    }
};
