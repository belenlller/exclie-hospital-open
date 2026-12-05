<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Anesthesiologist;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Doctor;
use App\Models\Modality;
use App\Models\Pathologist;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Payment;
use App\Models\Study;
use App\Models\StudyCost;
use App\Models\StudyType;
use App\Models\Surgeon;
use App\Models\User;
use App\Support\Cafeteria;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Listas de la clínica (25-sep-2026): catálogo de patólogos y consumo de cafetería cobrado por
 * la vía normal. Una prueba por invariante.
 */
class ListasClinicaTest extends TestCase
{
    use RefreshDatabase;

    // ── Patólogos ─────────────────────────────────────────────────────────────

    public function test_el_catalogo_de_patologos_se_administra_y_se_da_de_baja(): void
    {
        $admin = User::factory()->create(['role' => UserRole::ADMIN]);

        $this->actingAs($admin)->post('/catalogs/pathologists', [
            'name' => 'Dra. Patóloga Prueba', 'phone' => '614 000 0000', 'active' => true,
        ])->assertSessionHasNoErrors();

        $p = Pathologist::where('name', 'Dra. Patóloga Prueba')->firstOrFail();
        $this->actingAs($admin)->get('/catalogs')->assertOk()->assertInertia(
            fn ($page) => $this->assertContains('Dra. Patóloga Prueba', collect($page->toArray()['props']['pathologists'])->pluck('name')->all())
        );

        $this->actingAs($admin)->delete("/catalogs/pathologists/{$p->id}")->assertSessionHasNoErrors();
        $this->assertNull(Pathologist::find($p->id), 'Sin referencias: se borra de verdad.');
    }

    // ── Cafetería ─────────────────────────────────────────────────────────────

    private function estudio(float $precio = 1000.0): Study
    {
        $branch = Branch::create(['name' => 'Unidad Cafetería']);
        $payer = Payer::create(['name' => 'Particular Cafetería']);
        $modality = Modality::create(['name' => 'Cirugía', 'code' => 'CIRX', 'active' => true]);
        $type = StudyType::create(['modality_id' => $modality->id, 'name' => 'Rinoplastia prueba', 'active' => true]);
        $patient = Patient::create([
            'first_name' => 'Bruno', 'paternal_last_name' => 'Salas', 'birth_date' => '1979-03-11', 'gender' => 'M',
            'municipality' => 'MIGUEL HIDALGO', 'state' => 'CIUDAD DE MÉXICO', 'phone_primary' => '5550000000',
        ]);
        $study = Study::create(['patient_id' => $patient->id, 'branch_id' => $branch->id, 'payer_id' => $payer->id, 'study_date' => now()]);
        $study->studyTypes()->attach($type->id);
        StudyCost::create(['study_id' => $study->id, 'study_type_id' => $type->id, 'price' => $precio]);

        return $study->fresh();
    }

    private function caja(Study $study): User
    {
        return User::factory()->create(['role' => UserRole::ADMIN, 'active' => true, 'branch_id' => $study->branch_id]);
    }

    public function test_la_cafeteria_se_suma_y_se_cobra_con_el_iva_correcto(): void
    {
        $study = $this->estudio(1000.0);
        $caja = $this->caja($study);

        // Ticket de $770.00 con IVA → se guarda sin IVA; el cobro lo vuelve a sumar.
        $this->actingAs($caja)->post("/studies/{$study->id}/cafeteria", ['amount' => 770])->assertSessionHasNoErrors();

        $renglon = StudyCost::where('study_id', $study->id)->where('study_type_id', Cafeteria::id())->firstOrFail();
        $this->assertEqualsWithDelta(663.79, (float) $renglon->price, 0.001);
        $this->assertFalse((bool) Cafeteria::studyType()->active, 'No debe aparecer en agenda ni cotizaciones.');
        $this->assertTrue(AuditLog::where('action', 'STUDY_CAFETERIA_CHARGE')->exists());

        $total = round((1000 + 663.79) * 1.16, 2); // 1930.00
        $this->actingAs($caja)->post('/payments', [
            'study_ids' => [$study->id],
            'tenders' => [['method' => 'efectivo', 'amount' => $total]],
            'discount_type' => 'pesos', 'discount_amount' => 0,
        ])->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta($total, (float) Payment::firstOrFail()->total, 0.01);
    }

    public function test_recepcion_al_volver_a_guardar_no_borra_la_cafeteria(): void
    {
        $study = $this->estudio(1000.0);
        $caja = $this->caja($study);
        $this->actingAs($caja)->post("/studies/{$study->id}/cafeteria", ['amount' => 116])->assertSessionHasNoErrors();

        // La defensa del cobro en $0 (y la de recepción) reconstruyen SIN tocar la cafetería.
        $cafId = Cafeteria::id();
        Cafeteria::sinCafeteria($study->costs())->delete();
        $this->assertSame(1, StudyCost::where('study_id', $study->id)->where('study_type_id', $cafId)->count());
        $this->assertSame(0, StudyCost::where('study_id', $study->id)->where('study_type_id', '!=', $cafId)->count());
    }

    public function test_monto_cero_quita_el_cargo_y_un_estudio_cobrado_ya_no_se_toca(): void
    {
        $study = $this->estudio(1000.0);
        $caja = $this->caja($study);

        $this->actingAs($caja)->post("/studies/{$study->id}/cafeteria", ['amount' => 250])->assertSessionHasNoErrors();
        $this->actingAs($caja)->post("/studies/{$study->id}/cafeteria", ['amount' => 0])->assertSessionHasNoErrors();
        $this->assertSame(0, StudyCost::where('study_id', $study->id)->where('study_type_id', Cafeteria::id())->count());

        $this->actingAs($caja)->post('/payments', [
            'study_ids' => [$study->id], 'tenders' => [['method' => 'efectivo', 'amount' => 1160]],
            'discount_type' => 'pesos', 'discount_amount' => 0,
        ])->assertSessionHasNoErrors();

        $this->actingAs($caja)->post("/studies/{$study->id}/cafeteria", ['amount' => 100])->assertSessionHasErrors('amount');
        $this->actingAs($caja)->post("/studies/{$study->id}/cafeteria", ['amount' => -5])->assertSessionHasErrors('amount');
    }

    public function test_quien_no_cobra_no_agrega_cafeteria(): void
    {
        $study = $this->estudio();
        $medico = User::factory()->create(['role' => UserRole::MEDICO, 'branch_id' => $study->branch_id]);

        $this->actingAs($medico)->post("/studies/{$study->id}/cafeteria", ['amount' => 100])->assertForbidden();
    }
}
