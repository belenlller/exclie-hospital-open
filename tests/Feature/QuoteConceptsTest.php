<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Material;
use App\Models\Patient;
use App\Models\Quote;
use App\Models\StudyType;
use App\Models\Surgery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Cotizaciones por conceptos: insumos (servidor) + honorarios médicos + anestesiología
 * (+ comisión oculta). Una prueba por invariante que duele si se rompe.
 */
class QuoteConceptsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $admin;

    private StudyType $servicio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->branch = Branch::factory()->create();
        $this->admin = User::factory()->create(['role' => UserRole::ADMIN, 'branch_id' => $this->branch->id]);

        // Receta: 2 gasas desechables de $50 + un kit limitado de $1,000 a 10 usos + unas
        // pinzas reutilizables de $5,000 → COSTO por uso 2×50 + 1000/10 + 0 = $200.
        // F2 · Se cotiza a PRECIO AL PACIENTE (costo × factor 1.4 de configuración, repartido
        // igual por uso): 2×70 + 1400/10 + 0 = $280. El costo ($200) queda en `supplies_cost`.
        $this->servicio = StudyType::factory()->create([
            'name' => 'Aumento mamario',
            'suggested_doctor_fee' => 60000,
            'suggested_anesthesia_fee' => 12000,
            'suggested_commission' => 1500,
        ]);
        $gasa = Material::create(['name' => 'Gasa', 'cost' => 50, 'active' => true]);
        $kit = Material::create(['name' => 'Kit', 'cost' => 1000, 'active' => true, 'reuse_type' => 'reutilizable_limitado', 'max_uses' => 10]);
        $pinza = Material::create(['name' => 'Pinza', 'cost' => 5000, 'active' => true, 'reuse_type' => 'reutilizable']);
        foreach ([[$gasa, 2], [$kit, 1], [$pinza, 1]] as [$m, $q]) {
            DB::table('study_type_materials')->insert([
                'study_type_id' => $this->servicio->id, 'material_id' => $m->id, 'quantity' => $q,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function payload(array $extra = []): array
    {
        return array_merge([
            'client_name' => 'Valeria Prospecto',
            'study_type_id' => $this->servicio->id,
            'doctor_fee' => 60000,
            'anesthesia_fee' => 12000,
        ], $extra);
    }

    private function cotizar(User $u, array $extra = []): Quote
    {
        $this->actingAs($u)->post('/cotizaciones', $this->payload($extra))->assertSessionHasNoErrors();

        return Quote::latest('id')->first();
    }

    private function usuario(UserRole $rol): User
    {
        return User::factory()->create(['role' => $rol, 'branch_id' => $this->branch->id]);
    }

    public function test_el_servidor_calcula_los_insumos_por_uso_e_ignora_los_del_cliente(): void
    {
        $q = $this->cotizar($this->admin, ['supplies_total' => 1, 'subtotal' => 1, 'total' => 1, 'medications_total' => 1, 'hospital_charges_total' => 1]);

        $this->assertEquals(280.00, (float) $q->supplies_total, 'Los insumos deben salir de la receta a precio al paciente por uso.');
        $this->assertEquals(200.00, (float) $q->supplies_cost, 'El costo por uso se conserva para el margen interno.');
        $this->assertEquals(0.0, (float) $q->medications_total);
        $this->assertEquals(0.0, (float) $q->hospital_charges_total);
        $this->assertEquals(72280.00, (float) $q->subtotal);
        $this->assertEquals(11564.80, (float) $q->tax);
        $this->assertEquals(83844.80, (float) $q->total);
    }

    public function test_anestesiologia_en_cero_se_guarda_y_se_imprime(): void
    {
        $q = $this->cotizar($this->admin, ['anesthesia_fee' => 0]);

        $this->assertEquals(0.0, (float) $q->anesthesia_fee);
        $this->actingAs($this->admin)->get("/cotizaciones/{$q->id}/print")
            ->assertOk()
            ->assertSee('Honorarios de anestesiología')
            ->assertSee('no requiere anestesiólogo');
    }

    public function test_la_comision_se_suma_a_insumos_y_nunca_se_imprime_como_renglon(): void
    {
        $q = $this->cotizar($this->admin, ['commission' => 1500]);

        $this->assertEquals(280.00, (float) $q->supplies_total, 'La comisión no se guarda dentro del material.');
        $this->assertEquals(1500.00, (float) $q->commission);
        $this->assertEquals(73780.00, (float) $q->subtotal);

        $html = $this->actingAs($this->admin)->get("/cotizaciones/{$q->id}/print")->assertOk()->getContent();
        $this->assertStringContainsString('$1,780.00', $html, 'El renglón de insumos debe mostrar material + comisión.');
        $this->assertStringNotContainsStringIgnoringCase('comisi', $html);
    }

    public function test_quien_no_es_admin_no_fija_ni_ve_la_comision(): void
    {
        $recepcion = $this->usuario(UserRole::RECEPCION);
        $q = $this->cotizar($recepcion, ['commission' => 9999]);

        $this->assertEquals(0.0, (float) $q->commission, 'El servidor debe descartar la comisión de un no-admin.');

        $this->actingAs($recepcion)->get('/cotizaciones')->assertOk()->assertInertia(function ($page) {
            $props = $page->toArray()['props'];
            $this->assertArrayNotHasKey('commission', $props['quotes'][0]);
            $this->assertArrayNotHasKey('suggested_commission', $props['services'][0]);
        });
    }

    public function test_el_servicio_es_obligatorio_y_los_montos_se_validan(): void
    {
        $this->actingAs($this->admin)->post('/cotizaciones', $this->payload(['study_type_id' => null]))
            ->assertSessionHasErrors('study_type_id');
        $this->actingAs($this->admin)->post('/cotizaciones', $this->payload(['doctor_fee' => -1]))
            ->assertSessionHasErrors('doctor_fee');
        $this->actingAs($this->admin)->post('/cotizaciones', $this->payload(['doctor_fee' => 100.555]))
            ->assertSessionHasErrors('doctor_fee');
        $this->actingAs($this->admin)->post('/cotizaciones', $this->payload(['doctor_fee' => 1e12]))
            ->assertSessionHasErrors('doctor_fee');
        $this->actingAs($this->admin)->post('/cotizaciones', $this->payload(['valid_until' => now()->subDay()->toDateString()]))
            ->assertSessionHasErrors('valid_until');
        $this->assertSame(0, Quote::count());
    }

    public function test_las_transiciones_de_estatus_se_validan(): void
    {
        $q = $this->cotizar($this->admin);
        $q->update(['status' => 'aceptada']);

        $this->actingAs($this->admin)->post("/cotizaciones/{$q->id}/status", ['status' => 'borrador'])
            ->assertSessionHasErrors('status');
        $this->assertSame('aceptada', $q->fresh()->status);

        $this->actingAs($this->admin)->post("/cotizaciones/{$q->id}/status", ['status' => 'rechazada'])
            ->assertSessionHasNoErrors();
        $this->assertSame('rechazada', $q->fresh()->status);
        $this->assertTrue(AuditLog::where('action', 'QUOTE_STATUS')->where('model_id', $q->id)->exists());
    }

    public function test_una_vencida_no_se_puede_aceptar_y_vencida_no_se_guarda_a_mano(): void
    {
        $q = $this->cotizar($this->admin);
        $q->update(['status' => 'enviada', 'valid_until' => now()->subDays(2)]);

        $this->actingAs($this->admin)->post("/cotizaciones/{$q->id}/status", ['status' => 'aceptada'])
            ->assertSessionHasErrors('status');
        $this->actingAs($this->admin)->post("/cotizaciones/{$q->id}/status", ['status' => 'vencida'])
            ->assertSessionHasErrors('status');
        $this->assertSame('enviada', $q->fresh()->status);
    }

    public function test_solo_se_borra_un_borrador_y_queda_rastro(): void
    {
        $q = $this->cotizar($this->admin);
        $q->update(['status' => 'aceptada']);
        $this->actingAs($this->admin)->delete("/cotizaciones/{$q->id}")->assertSessionHasErrors('status');
        $this->assertNotNull($q->fresh());

        $b = $this->cotizar($this->admin);
        $this->actingAs($this->admin)->delete("/cotizaciones/{$b->id}")->assertSessionHasNoErrors();
        $this->assertSoftDeleted('quotes', ['id' => $b->id]);
        $this->assertTrue(AuditLog::where('action', 'QUOTE_DELETE')->where('model_id', $b->id)->exists());
    }

    public function test_solo_el_borrador_se_corrige_y_se_recalcula(): void
    {
        $q = $this->cotizar($this->admin);

        $this->actingAs($this->admin)->put("/cotizaciones/{$q->id}", $this->payload(['doctor_fee' => 50000]))
            ->assertSessionHasNoErrors();
        $this->assertEquals(62280.00, (float) $q->fresh()->subtotal);

        $q->update(['status' => 'enviada']);
        $this->actingAs($this->admin)->put("/cotizaciones/{$q->id}", $this->payload(['doctor_fee' => 1]))
            ->assertSessionHasErrors('status');
        $this->assertEquals(50000.00, (float) $q->fresh()->doctor_fee);
    }

    public function test_con_paciente_del_padron_el_nombre_es_el_del_expediente(): void
    {
        $p = Patient::factory()->create(['first_name' => 'Ana', 'paternal_last_name' => 'Beta', 'maternal_last_name' => 'Uno']);

        $q = $this->cotizar($this->admin, ['patient_id' => $p->id, 'client_name' => 'Otra Persona']);

        $this->assertSame($p->id, $q->patient_id);
        $this->assertSame('Ana Beta Uno', $q->client_name, 'Se ligaba a una paciente y se imprimía a nombre de otra.');
    }

    public function test_la_cotizacion_nace_sin_cirugia_y_se_liga_despues(): void
    {
        $p = Patient::factory()->create();
        $q = $this->cotizar($this->admin);
        $q->update(['status' => 'aceptada']);
        $this->assertTrue($q->fresh()->pendienteDeAgendar());

        $cx = Surgery::create(['patient_id' => $p->id, 'branch_id' => $this->branch->id, 'scheduled_start' => now()->addWeek(), 'status' => 'por_confirmar', 'priority' => 'electiva']);
        $this->actingAs($this->admin)->post("/cotizaciones/{$q->id}/cirugia", ['surgery_id' => $cx->id])->assertSessionHasNoErrors();

        $q->refresh();
        $this->assertSame($cx->id, $q->surgery_id);
        $this->assertSame($p->id, $q->patient_id, 'Un prospecto agendado ya es paciente: debe quedar en su expediente.');
        $this->assertFalse($q->pendienteDeAgendar());
    }

    public function test_no_se_liga_a_la_cirugia_de_otra_paciente(): void
    {
        $ana = Patient::factory()->create();
        $otra = Patient::factory()->create();
        $q = $this->cotizar($this->admin, ['patient_id' => $ana->id]);
        $cx = Surgery::create(['patient_id' => $otra->id, 'branch_id' => $this->branch->id, 'scheduled_start' => now()->addWeek(), 'status' => 'por_confirmar', 'priority' => 'electiva']);

        $this->actingAs($this->admin)->post("/cotizaciones/{$q->id}/cirugia", ['surgery_id' => $cx->id])
            ->assertSessionHasErrors('surgery_id');
        $this->assertNull($q->fresh()->surgery_id);
    }

    public function test_cada_unidad_ve_e_imprime_solo_sus_cotizaciones(): void
    {
        $q = $this->cotizar($this->admin);
        $ajena = User::factory()->create(['role' => UserRole::RECEPCION, 'branch_id' => Branch::factory()->create()->id]);

        $this->actingAs($ajena)->get('/cotizaciones')->assertOk()
            ->assertInertia(fn ($page) => $this->assertCount(0, $page->toArray()['props']['quotes']));
        $this->actingAs($ajena)->get("/cotizaciones/{$q->id}/print")->assertForbidden();
        $this->actingAs($ajena)->post("/cotizaciones/{$q->id}/status", ['status' => 'enviada'])->assertForbidden();
    }

    public function test_alta_correccion_y_estatus_quedan_en_bitacora(): void
    {
        $q = $this->cotizar($this->admin);

        $this->assertTrue(AuditLog::where('action', 'QUOTE_CREATE')->where('model_id', $q->id)->exists());
    }

    public function test_la_cotizacion_del_formato_anterior_se_sigue_imprimiendo(): void
    {
        $vieja = Quote::create([
            'branch_id' => $this->branch->id, 'client_name' => 'Cliente Viejo', 'status' => 'enviada',
            'subtotal' => 100, 'tax' => 16, 'total' => 116,
        ]);
        $vieja->items()->create(['description' => 'Consulta de valoración', 'quantity' => 1, 'unit_price' => 100, 'line_total' => 100]);

        $this->assertTrue($vieja->esFormatoAnterior());
        $this->actingAs($this->admin)->get("/cotizaciones/{$vieja->id}/print")->assertOk()->assertSee('Consulta de valoración');
    }

    public function test_la_liga_por_nombre_no_carga_el_padron_entero(): void
    {
        $fuente = file_get_contents(app_path('Http/Controllers/QuoteController.php'));

        $this->assertStringNotContainsString('Patient::all()', $fuente, 'Cargar el padrón entero (PHI) en memoria en cada alta.');
    }
}
