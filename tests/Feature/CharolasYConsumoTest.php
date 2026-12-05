<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Material;
use App\Models\MaterialStock;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Setting;
use App\Models\SterilizationLoad;
use App\Models\Study;
use App\Models\SurgicalTray;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Charolas (CEYE por charola, no por pieza) y consumo que se descuenta AL TERMINAR el
 * procedimiento, con «guardar avance» intermedio que no mueve inventario (19-oct-2026).
 */
class CharolasYConsumoTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);
        $this->branch = Branch::create(['name' => 'Unidad Principal']);
        $this->admin = User::factory()->create(['role' => UserRole::ADMIN, 'branch_id' => $this->branch->id]);
    }

    private function material(string $name, float $stock): Material
    {
        $m = Material::create(['name' => $name, 'provider' => 'X', 'measure_unit' => 'Pieza', 'presentation' => 'Pza',
            'cost' => 10, 'min_quantity' => 0, 'active' => true, 'is_high_risk' => false]);
        MaterialStock::create(['material_id' => $m->id, 'branch_id' => $this->branch->id, 'quantity' => $stock]);

        return $m;
    }

    private function estudio(): Study
    {
        $p = Patient::factory()->create();

        return Study::forceCreate(['patient_id' => $p->id, 'branch_id' => $this->branch->id,
            'payer_id' => Payer::firstOrCreate(['name' => 'Particular'], ['active' => true])->id,
            'study_date' => now(), 'status' => \App\Enums\StudyStatus::EN_PROCESO]);
    }

    private function stock(Material $m): float
    {
        return (float) MaterialStock::where('material_id', $m->id)->value('quantity');
    }

    public function test_ciclo_de_la_charola_y_consumo_al_terminar(): void
    {
        $gasa = $this->material('Gasa', 100);
        $sutura = $this->material('Sutura', 10);

        // CEYE define la charola: nace «por esterilizar».
        $this->actingAs($this->admin)->post('/inventory/charolas', [
            'code' => 'ch-rino-01', 'name' => 'Rinoplastia', 'items' => [
                ['kind' => 'consumible', 'material_id' => $gasa->id, 'quantity' => 20],
                ['kind' => 'consumible', 'material_id' => $sutura->id, 'quantity' => 2],
            ],
        ])->assertSessionHasNoErrors();
        $tray = SurgicalTray::where('code', 'CH-RINO-01')->firstOrFail();
        $this->assertSame('por_esterilizar', $tray->status);

        // Carga de autoclave conforme → disponible, recordando la carga.
        $wh = Warehouse::create(['branch_id' => $this->branch->id, 'name' => 'CEYE', 'type' => 'ceye']);
        $load = SterilizationLoad::create(['warehouse_id' => $wh->id, 'load_date' => now(), 'status' => 'pendiente']);
        $this->post("/ceye/loads/{$load->id}/link-tray", ['code' => 'CH-RINO-01'])->assertSessionHasNoErrors();
        $this->assertSame('en_esterilizacion', $tray->fresh()->status);
        $this->post("/ceye/loads/{$load->id}/status", ['chemical_indicator' => true, 'biological_indicator' => true]);
        $this->assertSame('disponible', $tray->fresh()->status);
        $this->assertSame($load->id, $tray->fresh()->last_sterilization_load_id);

        // Se liga a la cirugía: en uso, y la carga queda ligada al paciente.
        $study = $this->estudio();
        $this->post("/studies/{$study->id}/charolas", ['tray_id' => $tray->id])->assertSessionHasNoErrors();
        $this->assertSame('en_uso', $tray->fresh()->status);
        $this->assertTrue($load->studies()->where('studies.id', $study->id)->exists());

        // Avance: NO descuenta.
        $this->put("/studies/{$study->id}/materials", ['mode' => 'avance', 'items' => [
            ['material_id' => $gasa->id, 'quantity' => 20], ['material_id' => $sutura->id, 'quantity' => 2],
        ]])->assertSessionHasNoErrors();
        $this->assertSame(100.0, $this->stock($gasa));
        $this->assertCount(2, $study->fresh()->materials_draft);

        // Terminado con lo REALMENTE usado (12 gasas, 1 sutura).
        $this->put("/studies/{$study->id}/materials", ['mode' => 'terminado', 'items' => [
            ['material_id' => $gasa->id, 'quantity' => 12], ['material_id' => $sutura->id, 'quantity' => 1],
        ]])->assertSessionHasNoErrors();
        $this->assertSame(88.0, $this->stock($gasa));
        $this->assertSame(9.0, $this->stock($sutura));
        $this->assertNotNull($study->fresh()->materials_closed_at);
        $this->assertNull($study->fresh()->materials_draft);
        $this->assertSame('por_esterilizar', $tray->fresh()->status);

        // Cerrado: no se cambia sin reabrir (con motivo).
        $this->put("/studies/{$study->id}/materials", ['mode' => 'avance', 'items' => []])->assertSessionHasErrors('items');
        $this->post("/studies/{$study->id}/materials/reabrir", [])->assertSessionHasErrors('reason');
        $this->post("/studies/{$study->id}/materials/reabrir", ['reason' => 'Faltó registrar una sutura'])->assertSessionHasNoErrors();
        $this->put("/studies/{$study->id}/materials", ['mode' => 'terminado', 'items' => [
            ['material_id' => $gasa->id, 'quantity' => 12], ['material_id' => $sutura->id, 'quantity' => 2],
        ]])->assertSessionHasNoErrors();
        $this->assertSame(88.0, $this->stock($gasa), 'Solo el delta.');
        $this->assertSame(8.0, $this->stock($sutura));
    }

    public function test_no_se_liga_una_charola_que_no_esta_esteril(): void
    {
        $tray = SurgicalTray::create(['code' => 'CH-X', 'name' => 'X', 'status' => 'por_esterilizar', 'active' => true]);
        $study = $this->estudio();
        $this->actingAs($this->admin)->post("/studies/{$study->id}/charolas", ['tray_id' => $tray->id])->assertSessionHasErrors('items');
        $this->assertSame(0, $study->trays()->count());
    }

    public function test_carga_no_conforme_regresa_la_charola_a_esterilizar(): void
    {
        $tray = SurgicalTray::create(['code' => 'CH-Y', 'name' => 'Y', 'status' => 'por_esterilizar', 'active' => true]);
        $wh = Warehouse::create(['branch_id' => $this->branch->id, 'name' => 'CEYE', 'type' => 'ceye']);
        $load = SterilizationLoad::create(['warehouse_id' => $wh->id, 'load_date' => now(), 'status' => 'pendiente']);
        $this->actingAs($this->admin)->post("/ceye/loads/{$load->id}/link-tray", ['code' => 'ch-y']);
        $this->post("/ceye/loads/{$load->id}/status", ['chemical_indicator' => true, 'biological_indicator' => false])
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'CH-Y'));
        $this->assertSame('por_esterilizar', $tray->fresh()->status);
    }
}
