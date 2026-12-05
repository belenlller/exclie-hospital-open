<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ConsentForm;
use App\Models\LegalDocument;
use App\Models\Patient;
use App\Models\RoleViewSetting;
use App\Models\Setting;
use App\Models\Study;
use App\Models\User;
use App\Support\ConsentTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * F3a — formatos impresos de la clínica (p. 1, 4-7, 22-23):
 * tipo de sangre y domicilio del responsable en la ficha, encabezado con cama/servicio/
 * diagnóstico, consentimientos con el texto de la clínica como plantilla versionada (sin
 * alterar los ya emitidos, NOM-004) y los dos impresos de CEYE por procedimiento.
 */
class ClinicFormatsF3aTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // Setting memoiza por proceso (ver ProcedureDocumentPrintTest).
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);
        Setting::set('expediente_qx_enabled', true);
    }

    private function user(UserRole $role, ?int $branchId = null): User
    {
        return User::forceCreate([
            'name' => 'Test '.$role->name,
            'email' => 'f3a'.(++self::$seq).'@test.local',
            'password' => bcrypt('secret'),
            'role' => $role,
            'branch_id' => $branchId,
            'active' => true,
        ]);
    }

    private function study(array $patient = []): Study
    {
        $branchId = DB::table('branches')->insertGetId(['name' => 'Unidad F3a '.(++self::$seq), 'created_at' => now(), 'updated_at' => now()]);
        $payerId = DB::table('payers')->insertGetId(['name' => 'Particular', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $p = Patient::forceCreate($patient + [
            'first_name' => 'Ana', 'paternal_last_name' => 'Pérez', 'maternal_last_name' => 'Ruiz',
            'gender' => 'Femenino', 'birth_date' => '1985-05-05', 'municipality' => 'Chihuahua',
            'phone_primary' => '6141234567',
        ]);

        return Study::forceCreate([
            'patient_id' => $p->id, 'branch_id' => $branchId, 'payer_id' => $payerId,
            'study_date' => now(), 'status' => 1,
        ]);
    }

    // --- 1. Tipo de sangre --------------------------------------------------------

    private function patientPayload(array $extra = []): array
    {
        return $extra + [
            'first_name' => 'Laura', 'paternal_last_name' => 'Sangre', 'maternal_last_name' => 'Prueba',
            'gender' => 'F', 'birth_date' => '1990-01-01', 'state' => 'CHIHUAHUA', 'municipality' => 'CHIHUAHUA',
            'phone_primary' => '6140000000',
        ];
    }

    public function test_el_tipo_de_sangre_se_valida_contra_el_catalogo(): void
    {
        $admin = $this->user(UserRole::ADMIN);

        $this->actingAs($admin)->post('/patients', $this->patientPayload(['blood_type' => 'Z+']))
            ->assertSessionHasErrors('blood_type');

        $this->actingAs($admin)->post('/patients', $this->patientPayload(['blood_type' => 'AB-']))
            ->assertSessionHasNoErrors();
        $this->assertSame('AB-', Patient::where('paternal_last_name', 'Sangre')->value('blood_type'));
    }

    public function test_la_ficha_imprime_tipo_de_sangre_y_domicilio_del_responsable(): void
    {
        $study = $this->study(['blood_type' => 'O+']);
        $admin = $this->user(UserRole::ADMIN, $study->branch_id);

        $this->actingAs($admin)->put("/studies/{$study->id}/admission", [
            'responsible_name' => 'Pedro Pérez', 'responsible_relationship' => 'Esposo',
            'responsible_address' => 'Av. Juárez 123, Col. Centro, Chihuahua, Chih.',
        ])->assertSessionHasNoErrors();

        $html = $this->actingAs($admin)->get("/studies/{$study->id}/print/ficha-identificacion")
            ->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<span class="v">O\+<\/span><span class="cap">Tipo de sangre/', $html);
        $this->assertStringContainsString('Av. Juárez 123, Col. Centro, Chihuahua, Chih.', $html);
    }

    // --- 2. Encabezado con cama / servicio / diagnóstico ---------------------------

    public function test_el_encabezado_lleva_cama_servicio_y_diagnostico_principal(): void
    {
        $study = $this->study();
        $admin = $this->user(UserRole::ADMIN, $study->branch_id);

        $modalityId = DB::table('modalities')->insertGetId(['name' => 'Cirugía', 'created_at' => now(), 'updated_at' => now()]);
        $typeId = DB::table('study_types')->insertGetId(['modality_id' => $modalityId, 'name' => 'Mamoplastia de aumento', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('study_study_type')->insert(['study_id' => $study->id, 'study_type_id' => $typeId]);

        $bedId = DB::table('beds')->insertGetId(['branch_id' => $study->branch_id, 'name' => 'REC-3', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('bed_assignments')->insert([
            'bed_id' => $bedId, 'study_id' => $study->id, 'patient_id' => $study->patient_id,
            'assigned_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $study->diagnoses()->create(['cie_code' => 'N64.8', 'cie_title' => 'Otros trastornos de la mama', 'kind' => 'postoperatorio']);
        $study->diagnoses()->create(['cie_code' => 'Q83.8', 'cie_title' => 'Hipoplasia mamaria', 'kind' => 'preoperatorio', 'is_primary' => true]);

        // El parcial lo comparten todos los impresos del procedimiento: se revisan dos distintos.
        foreach (['solicitud', 'insumos'] as $slug) {
            $html = $this->actingAs($admin)->get("/studies/{$study->id}/print/{$slug}")->assertOk()->getContent();
            $this->assertStringContainsString('REC-3', $html, $slug);
            $this->assertStringContainsString('Mamoplastia de aumento', $html, $slug);
            $this->assertStringContainsString('Q83.8 · Hipoplasia mamaria', $html, $slug);
        }
    }

    // --- 3. Consentimientos: plantillas versionadas ----------------------------

    public function test_las_plantillas_de_ejemplo_se_siembran_editables(): void
    {
        $templates = ConsentTemplates::all();

        $this->assertStringContainsString('NOM-006-SSA3-2011', $templates['anestesia']);
        $this->assertStringContainsString('5. Sé que este documento forma parte de mi expediente clínico', $templates['anestesia']);
        $this->assertStringContainsString('a los _____ días del mes de', $templates['ingreso_hospitalario']);
        $this->assertStringContainsString('principio de libertad prescriptiva', $templates['procedimiento']);
        foreach ($templates as $text) {
            $this->assertStringContainsString('NOM-004-SSA3-2012', $text);
            // Son textos de ejemplo y lo dicen: cada instalación pone los suyos.
            $this->assertStringContainsString('TEXTO DE EJEMPLO', $text);
        }

        // Son documentos versionados de Doc. Legales, no texto en la vista.
        $this->assertSame(3, LegalDocument::where('code', 'like', 'consent_%')->count());
    }

    public function test_la_estacion_recibe_las_plantillas_para_precargar(): void
    {
        $study = $this->study();
        $admin = $this->user(UserRole::ADMIN, $study->branch_id);

        $this->actingAs($admin)->get('/procedimientos')->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('consentTemplates.anestesia', fn ($t) => str_contains($t, 'Anestesia general:'))
                ->where('consentTemplates.ingreso_hospitalario', fn ($t) => str_contains($t, 'acepto ser ingresado en este establecimiento'))
                ->has('consentTemplates.procedimiento'));
    }

    public function test_cambiar_la_plantilla_no_altera_un_consentimiento_ya_emitido(): void
    {
        $study = $this->study();
        $admin = $this->user(UserRole::ADMIN, $study->branch_id);
        $original = ConsentTemplates::all()['procedimiento'];

        $this->actingAs($admin)->post("/studies/{$study->id}/consents", [
            'type' => 'procedimiento',
            'content' => $original,
            'details' => [
                'granted_by' => 'Ana Pérez Ruiz', 'urgency' => 'electiva',
                'previous_diagnosis' => 'Q83.8 · Hipoplasia mamaria', 'planned_procedure' => 'Mamoplastia de aumento',
                'risks' => 'Contractura capsular', 'benefits' => 'Simetría', 'alternatives' => 'Lipotransferencia',
            ],
        ])->assertSessionHasNoErrors();

        $consent = ConsentForm::where('study_id', $study->id)->firstOrFail();
        $doc = LegalDocument::where('code', 'consent_procedimiento')->firstOrFail();
        $this->assertSame($doc->currentVersion()->id, $consent->template_version_id);
        $this->assertSame('electiva', $consent->details['urgency']);

        // Se edita la plantilla en Doc. Legales → nueva versión.
        $this->actingAs($admin)->post("/documentoslegales/{$doc->id}", [
            'title' => $doc->title, 'content' => 'TEXTO NUEVO DE LA PLANTILLA', 'active' => true,
        ])->assertSessionHasNoErrors();
        $this->assertSame(2, $doc->fresh()->version);

        $consent->refresh();
        $this->assertSame($original, $consent->content);
        $this->assertSame(1, $consent->templateVersion->version);

        $html = $this->actingAs($admin)->get("/studies/{$study->id}/print/consentimiento")->assertOk()->getContent();
        $this->assertStringNotContainsString('TEXTO NUEVO DE LA PLANTILLA', $html);
        $this->assertStringContainsString('principio de libertad prescriptiva', $html);
        $this->assertStringContainsString('Ana Pérez Ruiz', $html);
        $this->assertStringContainsString('Electiva ( X )', $html);
        $this->assertStringContainsString('Lipotransferencia', $html);
        // La exclusión de transfusión (NOM-253) se conserva.
        $this->assertStringContainsString('NOM-253-SSA1-2012', $html);

        // Un consentimiento NUEVO sí toma la plantilla editada.
        $this->assertSame('TEXTO NUEVO DE LA PLANTILLA', ConsentTemplates::all()['procedimiento']);
    }

    public function test_el_consentimiento_en_blanco_sale_con_el_texto_de_la_plantilla(): void
    {
        $study = $this->study();
        $admin = $this->user(UserRole::ADMIN, $study->branch_id);

        $html = $this->actingAs($admin)->get("/studies/{$study->id}/print/consentimiento")->assertOk()->getContent();
        $this->assertStringContainsString('otorgo mi consentimiento informado para el procedimiento', $html);
        $this->assertStringContainsString('Electiva (   )', $html);
    }

    // --- 4. Impresos de CEYE por procedimiento -------------------------------------

    private function loadLinkedTo(Study $study): int
    {
        $warehouseId = DB::table('warehouses')->insertGetId([
            'branch_id' => $study->branch_id, 'name' => 'CEYE', 'type' => 'ceye', 'active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $loadId = DB::table('sterilization_loads')->insertGetId([
            'warehouse_id' => $warehouseId, 'autoclave' => 'AUTOCLAVE-2', 'cycle_number' => 'C-0457',
            'load_date' => now(), 'chemical_indicator' => true, 'biological_indicator' => true,
            'status' => 'conforme', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('sterilization_load_study')->insert([
            'sterilization_load_id' => $loadId, 'study_id' => $study->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $materialId = DB::table('materials')->insertGetId([
            'name' => 'Charola de plástica', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $pieceId = DB::table('material_pieces')->insertGetId([
            'material_id' => $materialId, 'code' => 'CH-PL-01', 'status' => 'en_ceye',
            'uses_count' => 0, 'cycles_count' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('sterilization_load_piece')->insert([
            'sterilization_load_id' => $loadId, 'material_piece_id' => $pieceId, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $loadId;
    }

    public function test_comprobacion_de_material_esteril_imprime_casillas_y_cargas_ligadas(): void
    {
        $study = $this->study();
        $this->loadLinkedTo($study);
        $admin = $this->user(UserRole::ADMIN, $study->branch_id);

        $html = $this->actingAs($admin)->get("/studies/{$study->id}/print/material-esteril")->assertOk()->getContent();
        foreach (['Bulto de ropa / campos extra', 'Campos C/4', 'Charolas de especialidad', 'Ortopedia',
            'Batas c/3', 'Material externo', 'Proveedor:', 'Personal que realiza', 'AUTOCLAVE-2', 'C-0457'] as $txt) {
            $this->assertStringContainsString($txt, $html);
        }
    }

    public function test_registro_de_indicadores_imprime_una_tarjeta_por_carga_y_completa_en_blanco(): void
    {
        $study = $this->study();
        $loadId = $this->loadLinkedTo($study);
        $admin = $this->user(UserRole::ADMIN, $study->branch_id);

        $html = $this->actingAs($admin)->get("/studies/{$study->id}/print/indicadores-esterilizacion")->assertOk()->getContent();
        $this->assertStringContainsString("CEYE #{$loadId} — Charola de plástica CH-PL-01", $html);
        $this->assertStringContainsString('C-0457', $html);
        $this->assertStringContainsString('AUTOCLAVE-2', $html);
        $this->assertStringContainsString('Químicos utilizados', $html);
        $this->assertSame(6, substr_count($html, '<div class="carga">'));
    }

    public function test_los_impresos_de_ceye_exigen_gate_de_rol_y_pestana(): void
    {
        $study = $this->study();

        foreach (['material-esteril', 'indicadores-esterilizacion'] as $slug) {
            // Sin el gate de rol (recepción no entra a Procedimientos): 403.
            $this->actingAs($this->user(UserRole::RECEPCION, $study->branch_id))
                ->get("/studies/{$study->id}/print/{$slug}")->assertForbidden();
        }

        // Con el rol, pero con Insumos y Enfermería apagadas: la guardia de pestaña corta (404).
        $cirujano = $this->user(UserRole::CIRUJANO, $study->branch_id);
        $this->actingAs($cirujano)->get("/studies/{$study->id}/print/material-esteril")->assertOk();
        foreach (['proc.materiales', 'proc.enfermeria'] as $key) {
            RoleViewSetting::create(['role' => UserRole::CIRUJANO->value, 'view_key' => $key, 'capability' => 'ver', 'enabled' => false]);
        }
        foreach (['material-esteril', 'indicadores-esterilizacion'] as $slug) {
            $this->actingAs($cirujano)->get("/studies/{$study->id}/print/{$slug}")->assertNotFound();
        }
    }
}
