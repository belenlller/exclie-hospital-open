<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ClinicalPhoto;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\Study;
use App\Models\User;
use App\Support\ViewRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Pestaña «Antes / Después» portada de otro sistema de la familia.
 *
 * ── La decisión de diseño que esta prueba defiende ───────────────────────────
 * La clínica YA tenía fotografía clínica: la pestaña «Fotografías clínicas», la tabla
 * `clinical_photos` y el impreso `fotografias`. Antes/Después NO se portó como un
 * modelo nuevo —eso habría dejado la fotografía de una misma paciente viviendo en dos
 * tablas— sino como OTRA VISTA sobre el mismo modelo, separada por el eje `purpose`:
 *
 *   `expediente`  → la documental. Es la única que entra al impreso.
 *   `comparativa` → el set protocolizado. NO se imprime NUNCA.
 *
 * ── La regla que se hereda del origen, y por qué es dura ─────────────────────
 * En el sistema de origen el PDF traía las fotos del estudio SIN FILTRO, y ese PDF se manda por
 * correo y se sirve al paciente: el set preoperatorio de mama y abdomen acababa fuera
 * del expediente. La regla («el set preop/postop no se imprime») no es una preferencia
 * de diseño, es contención de una fuga. Aquí se ancla con la prueba que faltaba allá.
 */
class ClinicalPhotoBeforeAfterTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // Setting memoiza por PROCESO: con RefreshDatabase la BD se revierte pero el
        // cache no (mismo motivo documentado en ProcedureDocumentPrintTest).
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);
        Setting::set('expediente_qx_enabled', true);
    }

    private function admin(): User
    {
        return User::forceCreate([
            'name' => 'Admin Fotos',
            'email' => 'fotos'.(++self::$seq).'@test.local',
            'password' => bcrypt('secret'),
            'role' => UserRole::ADMIN,
            'active' => true,
        ]);
    }

    private function study(): Study
    {
        $branchId = DB::table('branches')->insertGetId([
            'name' => 'Unidad Fotos', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $payerId = DB::table('payers')->insertGetId([
            'name' => 'Particular', 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $patient = Patient::forceCreate([
            'first_name' => 'Rosa', 'paternal_last_name' => 'Luna', 'maternal_last_name' => 'Mata',
            'gender' => 'Femenino', 'birth_date' => '1985-05-05',
            'municipality' => 'Chihuahua', 'phone_primary' => '6141112233',
        ]);

        return Study::forceCreate([
            'patient_id' => $patient->id, 'branch_id' => $branchId, 'payer_id' => $payerId,
            'study_date' => now(), 'status' => 1,
        ]);
    }

    private function foto(Study $study, string $purpose, string $category, string $nota, ?string $view = null): ClinicalPhoto
    {
        return ClinicalPhoto::create([
            'study_id' => $study->id,
            'patient_id' => $study->patient_id,
            'category' => $category,
            'purpose' => $purpose,
            'view' => $view,
            'photo_set_uid' => $purpose === ClinicalPhoto::PURPOSE_COMPARATIVA ? 'set-uno' : null,
            'path' => 'photos/'.$study->id.'/'.md5($nota).'.jpg',
            'original_name' => 'foto.jpg',
            'mime' => 'image/jpeg',
            'size' => 100,
            'captured_at' => now(),
            'notes' => $nota,
        ]);
    }

    // ── 1. LA REGLA: el set comparativo NO se imprime ───────────────────────────

    /**
     * 🔴 El corazón del asunto. La Hoja de Fotografías Clínicas lleva la documental y
     * SOLO la documental; el set Antes/Después no aparece ni por descuido de la vista,
     * porque el filtro vive en la CONSULTA (ProcedureDocumentController::photos).
     */
    public function test_el_set_comparativo_no_entra_al_impreso_de_fotografias(): void
    {
        $study = $this->study();
        $this->foto($study, ClinicalPhoto::PURPOSE_EXPEDIENTE, 'pre_qx', 'DOCUMENTAL-VISIBLE');
        $this->foto($study, ClinicalPhoto::PURPOSE_COMPARATIVA, 'pre_qx', 'COMPARATIVA-PROHIBIDA', 'frente');
        $this->foto($study, ClinicalPhoto::PURPOSE_COMPARATIVA, 'post_qx_inmediato', 'COMPARATIVA-PROHIBIDA-2', 'frente');

        $html = $this->actingAs($this->admin())
            ->get("/studies/{$study->id}/print/fotografias")
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('DOCUMENTAL-VISIBLE', $html,
            'La fotografía documental del expediente SÍ se imprime.');
        $this->assertStringNotContainsString('COMPARATIVA-PROHIBIDA', $html,
            '🔴 El set preop/postop salió impreso. Ese impreso se entrega al paciente.');
    }

    /**
     * Y si el procedimiento SOLO tiene set comparativo, el impreso sale como FORMATO EN
     * BLANCO — no como una hoja con el set. El «no se imprime» no tiene rendija.
     */
    public function test_con_solo_set_comparativo_el_impreso_sale_en_blanco(): void
    {
        $study = $this->study();
        $this->foto($study, ClinicalPhoto::PURPOSE_COMPARATIVA, 'pre_qx', 'SOLO-COMPARATIVA', 'perfil_der');

        $html = $this->actingAs($this->admin())
            ->get("/studies/{$study->id}/print/fotografias")
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('SOLO-COMPARATIVA', $html);
        $this->assertStringContainsString('Hoja de Fotografías Clínicas', $html);
    }

    /** El scope es la fuente única de la regla: quien consulte para imprimir usa esto. */
    public function test_el_scope_imprimibles_excluye_el_set_comparativo(): void
    {
        $study = $this->study();
        $this->foto($study, ClinicalPhoto::PURPOSE_EXPEDIENTE, 'seguimiento', 'doc');
        $this->foto($study, ClinicalPhoto::PURPOSE_COMPARATIVA, 'pre_qx', 'cmp', 'frente');

        $this->assertSame(1, ClinicalPhoto::where('study_id', $study->id)->imprimibles()->count());
        $this->assertSame(1, ClinicalPhoto::where('study_id', $study->id)->delSetComparativo()->count());
        $this->assertSame(2, ClinicalPhoto::where('study_id', $study->id)->count());
    }

    // ── 2. Las dos pestañas no se mezclan ───────────────────────────────────────

    /**
     * La galería documental y el set comparativo comparten tabla, pero cada pestaña
     * lee lo suyo: la galería del expediente no es lugar para el set de mama.
     */
    public function test_cada_pestana_lee_solo_sus_fotos(): void
    {
        $study = $this->study();
        $this->foto($study, ClinicalPhoto::PURPOSE_EXPEDIENTE, 'pre_qx', 'doc');
        $this->foto($study, ClinicalPhoto::PURPOSE_COMPARATIVA, 'pre_qx', 'cmp', 'frente');

        $admin = $this->admin();

        $documental = $this->actingAs($admin)->getJson("/studies/{$study->id}/photos")->assertOk()->json('photos');
        $this->assertCount(1, $documental);
        $this->assertSame('doc', $documental[0]['notes']);

        $comparativa = $this->actingAs($admin)
            ->getJson("/studies/{$study->id}/photos?purpose=comparativa")->assertOk()->json('photos');
        $this->assertCount(1, $comparativa);
        $this->assertSame('cmp', $comparativa[0]['notes']);
        $this->assertSame('frente', $comparativa[0]['view']);
        $this->assertSame('Frente', $comparativa[0]['view_label']);
    }

    // ── 3. La pantalla existe DE VERDAD (plantilla y script concuerdan) ─────────

    /**
     * Lección cara de esta casa: el backend responde perfecto mientras la pantalla está
     * rota. Esta prueba LEE el archivo y exige que la pestaña esté completa: disparador,
     * contenido, componente importado y llave dada de alta en la lista de pestañas.
     */
    public function test_la_pestana_antes_despues_esta_completa_en_la_pantalla(): void
    {
        $vue = file_get_contents(resource_path('js/Pages/Interpretations.vue'));

        $this->assertStringContainsString("isTab('antes_despues')", $vue,
            'Falta el disparador de la pestaña.');
        $this->assertStringContainsString('Antes / Después', $vue,
            'La pestaña debe rotularse «Antes / Después».');
        $this->assertStringContainsString('<TabsContent value="antes_despues">', $vue,
            'El disparador existe pero no hay contenido: la pestaña abriría vacía.');
        $this->assertStringContainsString('<BeforeAfterTab', $vue,
            'El contenido debe montar el componente de la comparativa.');
        $this->assertStringContainsString(
            "import BeforeAfterTab from '@/Components/clinical/BeforeAfterTab.vue'", $vue,
            '🔴 Plantilla y script no concuerdan: se usa el componente sin importarlo.');
        $this->assertMatchesRegularExpression("/ALL_PROC_TABS\s*=\s*\[[^\]]*'antes_despues'/s", $vue,
            'Sin la llave en ALL_PROC_TABS la pestaña nunca es visible para ningún perfil.');

        $comp = resource_path('js/Components/clinical/BeforeAfterTab.vue');
        $this->assertFileExists($comp);
        $cont = file_get_contents($comp);
        $this->assertStringContainsString('purpose=comparativa', $cont,
            'El componente debe pedir SOLO el set comparativo.');
        $this->assertStringContainsString('no se imprime', $cont,
            'La pantalla le dice al médico que este set no sale impreso.');
    }

    /** Regla de la casa: pantalla nueva CON su entrada de menú, en el mismo commit. */
    public function test_la_pestana_esta_dada_de_alta_en_el_registro_de_vistas(): void
    {
        $def = collect(ViewRegistry::all())->firstWhere('key', 'proc.antes_despues');

        $this->assertNotNull($def, 'La pestaña no existe en ViewRegistry: ningún perfil puede concederla.');
        $this->assertSame('Antes / Después', $def['label']);
        $this->assertSame('Procedimientos', $def['group']);
        $this->assertTrue($def['sensitive'] ?? false,
            'Es el set más sensible del expediente fotográfico: un override por usuario no debe poder abrirlo.');

        // Y el perfil que la usa la trae sembrada: es del cirujano, no del mostrador.
        $medico = \Database\Seeders\AccessProfileSeeder::MATRIX['medico'];
        $this->assertContains('proc.antes_despues', $medico['editar']);
        $this->assertNotContains('proc.antes_despues', \Database\Seeders\AccessProfileSeeder::MATRIX['admision']['editar'] ?? []);
    }

    // ── 4. La migración es aditiva de verdad y reversible ──────────────────────

    public function test_la_migracion_es_reversible_up_down_up(): void
    {
        $nuevas = ['purpose', 'view', 'body_area', 'photo_set_uid'];
        $migracion = require database_path('migrations/2026_08_29_170000_add_comparison_fields_to_clinical_photos.php');

        foreach ($nuevas as $col) {
            $this->assertTrue(Schema::hasColumn('clinical_photos', $col), "Falta `{$col}` tras el up inicial.");
        }

        $migracion->down();
        foreach ($nuevas as $col) {
            $this->assertFalse(Schema::hasColumn('clinical_photos', $col), "`{$col}` sobrevivió al down.");
        }

        $migracion->up();
        foreach ($nuevas as $col) {
            $this->assertTrue(Schema::hasColumn('clinical_photos', $col), "`{$col}` no volvió en el segundo up.");
        }
    }

    /**
     * Aditiva significa que lo viejo no se entera: una fila escrita sin `purpose`
     * cae en `expediente` y sigue imprimiéndose igual que ayer.
     */
    public function test_una_foto_sin_purpose_sigue_siendo_documental_e_imprimible(): void
    {
        $study = $this->study();

        DB::table('clinical_photos')->insert([
            'study_id' => $study->id, 'patient_id' => $study->patient_id,
            'category' => 'pre_qx', 'path' => 'photos/legacy.jpg',
            'notes' => 'FILA-HEREDADA', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $foto = ClinicalPhoto::where('notes', 'FILA-HEREDADA')->first();
        $this->assertSame(ClinicalPhoto::PURPOSE_EXPEDIENTE, $foto->purpose);

        $html = $this->actingAs($this->admin())
            ->get("/studies/{$study->id}/print/fotografias")->assertOk()->getContent();
        $this->assertStringContainsString('FILA-HEREDADA', $html);
    }

    // ── 5. Lo que el responsable del producto pidió NO portar sigue sin existir ────────────────────

    /**
     * *«Omitimos Resultados Esperados y Videos.»* No hay nada que quitar —nunca
     * existieron en la clínica— pero sí algo que impedir: que se cuelen al portar
     * el resto de la fotografía clínica del sistema origen.
     */
    public function test_resultados_esperados_y_videos_siguen_sin_existir(): void
    {
        $vue = file_get_contents(resource_path('js/Pages/Interpretations.vue'));

        $this->assertStringNotContainsString('Resultados esperados', $vue);
        $this->assertStringNotContainsString('Resultados Esperados', $vue);
        $this->assertStringNotContainsString("isTab('resultados_esperados')", $vue);
        $this->assertStringNotContainsString("isTab('videos')", $vue);

        $llaves = array_column(ViewRegistry::all(), 'key');
        $this->assertNotContains('proc.resultados_esperados', $llaves);
        $this->assertNotContains('proc.videos', $llaves);
    }
}
