<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Material;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * UN CONSUMO RECHAZADO NO PUEDE QUEDARSE CALLADO.
 *
 * ── DE DÓNDE SALE ────────────────────────────────────────────────────────────────────
 * Beta test del 03-sep-2026. Se cargaron cuatro insumos a una cirugía y se guardó:
 * el servidor respondió 200 y en pantalla no pasó NADA. Los renglones siguieron ahí. No se
 * había guardado nada: la existencia era cero y el servicio rechazó el consumo.
 *
 * El mensaje sí viajaba —`withErrors(['items' => ...])`— pero la vista sólo definía
 * `onSuccess`: llegaba y nadie lo pintaba. El éxito avisaba en verde; el rechazo callaba.
 *
 * En la clínica ése es el estado NORMAL del primer mes: 402 insumos sin existencia capturada.
 * Cada cirugía habría «consumido» insumos que el sistema rechazaba en silencio — sin descuento
 * de almacén, sin gasto quirúrgico en el expediente, sin costo en el cobro, y con enfermería
 * convencida de que registró todo. Se descubre meses después, en una conciliación.
 *
 * Esta prueba fija el contrato del SERVIDOR (que el rechazo viaje con su mensaje y deje
 * constancia); que la vista lo pinte se corrigió en `Interpretations.vue` con `onError`.
 */
class MaterialConsumptionRejectionIsVisibleTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_rechazo_por_falta_de_existencia_viaja_con_su_mensaje(): void
    {
        $admin = User::factory()->create(['role' => UserRole::ADMIN]);
        $branch = Branch::factory()->create(['name' => 'Unidad Principal']);
        $servicio = StudyType::factory()->create(['name' => 'Lipoescultura', 'is_qx' => true]);

        $study = Study::create([
            'patient_id' => Patient::factory()->create()->id,
            'branch_id' => $branch->id,
            'payer_id' => Payer::factory()->create()->id,
            'study_date' => now(),
            'status' => StudyStatus::EN_PROCESO,
        ]);
        $study->studyTypes()->attach($servicio->id);

        // Insumo del catálogo real: existe, y su existencia es CERO.
        $gasa = Material::create(['name' => 'GASA SIMPLE 10X10', 'active' => true]);

        $respuesta = $this->actingAs($admin)->put("/studies/{$study->id}/materials", [
            'items' => [['material_id' => $gasa->id, 'quantity' => 10]],
        ]);

        $respuesta->assertSessionHasErrors('items');

        $this->assertNotEmpty(
            session('errors')->get('items'),
            'El rechazo llegó sin mensaje: la pantalla no tendría qué decirle a enfermería.'
        );

        // La constancia del intento importa tanto como el aviso: un consumo que no cuadra con
        // la existencia casi siempre significa una entrada sin capturar en almacén.
        $this->assertTrue(
            AuditLog::where('action', 'STUDY_MATERIALS_REJECTED')->where('study_id', $study->id)->exists(),
            'El rechazo no dejó constancia en la bitácora.'
        );

        $this->assertSame(
            0,
            $study->materialConsumptions()->count(),
            'Se guardó el consumo pese a no haber existencia: el rechazo era la parte correcta.'
        );
    }

    /**
     * Guardia de la vista: `saveMaterials` debe manejar el error.
     *
     * Es una prueba de archivo porque no hay corredor de JS en este repo. Sin ella, quitar el
     * `onError` volvería a dejar el rechazo mudo y todo lo demás seguiría en verde.
     */
    public function test_la_vista_de_insumos_maneja_el_error(): void
    {
        $vista = (string) file_get_contents(resource_path('js/Pages/Interpretations.vue'));

        $bloque = substr($vista, strpos($vista, 'const saveMaterials = (mode) => {'), 900);

        $this->assertStringContainsString(
            'onError',
            $bloque,
            '`saveMaterials` volvió a guardar sin manejar el error: el rechazo se vuelve invisible.'
        );
        $this->assertStringContainsString(
            'materialsError',
            $vista,
            'Falta el aviso en pantalla para el consumo rechazado.'
        );
    }
}
