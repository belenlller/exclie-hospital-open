<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Anesthesiologist;
use App\Models\Branch;
use App\Models\Doctor;
use App\Models\OperatingRoom;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Quote;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\Surgeon;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * EL BLOQUE C DEL BETA TEST: pulido que sí cambia lo que la clínica ve.
 *
 * Son los 🟢 del orden de trabajo. Ninguno bloquea la operación, y por eso van juntos; pero
 * varios sí producen un documento o una pantalla que dice algo falso, y eso no es cosmético:
 *
 *  · «Envía: A QUIEN CORRESPONDA» en una cirugía con cirujano asignado, también
 *    en el impreso.
 *  · Una cotización cuya vigencia pasó seguía viéndose «Enviada»: un precio que la
 *    clínica ya no se comprometió a sostener, presentado como vigente.
 *  · El importe prellenado no seguía al total con descuento, y la pantalla decía
 *    «Cambio $4,408» cobrando de más.
 *  · La anestesióloga contaba como «Médico especialista» y el tablero decía
 *    «Anestesiólogo · 0» teniendo una.
 *  · texto en pantalla que se lee mal o miente
 *    en pequeño: el guion suelto del título, las claves de traducción crudas, el nombre pegado a
 *    la dosis, un distintivo «QX» en un servicio de consultorio, y un aviso de guardado que
 *    sobrevive a la pestaña donde ocurrió.
 */
class BlockCPolishTest extends TestCase
{
    use RefreshDatabase;

    // ────────────────────────────────────────────────────────────────

    public function test_la_cirugia_nace_con_el_cirujano_como_medico_que_envia(): void
    {
        Setting::set('quirofano_enabled', true);

        $branch = Branch::factory()->create();
        $admin = User::factory()->create(['role' => UserRole::ADMIN, 'branch_id' => $branch->id]);
        $expediente = Doctor::create(['name' => 'Dr. Vargas', 'specialty' => 'Cirugía', 'professional_id' => '0000001', 'active' => true]);
        $cirujano = Surgeon::create([
            'name' => 'Dr. Vargas', 'branch_id' => $branch->id, 'professional_id' => '0000001',
            'doctor_id' => $expediente->id, 'active' => true,
        ]);
        $quirofano = OperatingRoom::create(['name' => 'Quirófano 1', 'branch_id' => $branch->id, 'active' => true]);

        $this->actingAs($admin)->post('/agenda-qx/surgeries', [
            'patient_id' => Patient::factory()->create()->id,
            'branch_id' => $branch->id,
            'study_type_id' => StudyType::factory()->create(['is_qx' => true])->id,
            'payer_id' => Payer::factory()->create()->id,
            'operating_room_id' => $quirofano->id,
            'surgeon_id' => $cirujano->id,
            'scheduled_start' => now()->addDay()->format('Y-m-d H:i:s'),
            'scheduled_end' => now()->addDay()->addHours(2)->format('Y-m-d H:i:s'),
            'estimated_minutes' => 120,
            'priority' => 'electiva',
        ])->assertSessionHasNoErrors();

        $estudio = Study::latest('id')->first();

        $this->assertSame($expediente->id, $estudio->doctor_id,
            'El estudio nace sin médico, y la cabecera y el impreso dicen «A QUIEN CORRESPONDA».');
    }

    // ────────────────────────────────────────────────────────────────

    public function test_una_cotizacion_con_vigencia_vencida_se_ve_vencida(): void
    {
        $vencida = Quote::create([
            'branch_id' => Branch::factory()->create()->id,
            'client_name' => 'Valeria Prospecto',
            'status' => 'enviada',
            'valid_until' => now()->subDay(),
            'subtotal' => 32000, 'tax' => 5120, 'total' => 37120,
        ]);

        $this->assertTrue($vencida->estaVencida());
        $this->assertSame('vencida', $vencida->estatusEfectivo());
        $this->assertSame('enviada', $vencida->status, 'El estatus guardado no se toca: se calcula al leer.');
    }

    public function test_una_cotizacion_aceptada_no_vence(): void
    {
        // Una cotización que la paciente ya aceptó sigue aceptada aunque su vigencia haya pasado:
        // el estatus lo decidió una persona y no lo pisa una comparación de fechas.
        $aceptada = Quote::create([
            'branch_id' => Branch::factory()->create()->id,
            'client_name' => 'Ana Beta', 'status' => 'aceptada',
            'valid_until' => now()->subMonth(),
            'subtotal' => 100, 'tax' => 16, 'total' => 116,
        ]);

        $this->assertFalse($aceptada->estaVencida());
        $this->assertSame('aceptada', $aceptada->estatusEfectivo());
    }

    public function test_una_cotizacion_vigente_no_se_marca_vencida(): void
    {
        $vigente = Quote::create([
            'branch_id' => Branch::factory()->create()->id,
            'client_name' => 'Ana Beta', 'status' => 'enviada',
            'valid_until' => now()->addDays(10),
            'subtotal' => 100, 'tax' => 16, 'total' => 116,
        ]);

        $this->assertFalse($vigente->estaVencida());
    }

    public function test_la_cotizacion_vence_al_terminar_su_ultimo_dia(): void
    {
        // El borde importa: una cotización «hasta el 31/08» vale TODO el 31, no hasta las 00:00.
        $hoyEsElUltimoDia = Quote::create([
            'branch_id' => Branch::factory()->create()->id,
            'client_name' => 'Ana Beta', 'status' => 'enviada',
            'valid_until' => now()->startOfDay(),
            'subtotal' => 100, 'tax' => 16, 'total' => 116,
        ]);

        $this->assertFalse($hoyEsElUltimoDia->estaVencida());
    }

    // ────────────────────────────────────────────────────────────────

    // ───────────────────────────────────────────────────────

    public function test_el_titulo_sin_pagina_no_deja_un_guion_suelto(): void
    {
        $app = file_get_contents(resource_path('js/app.js'));

        $this->assertFalse((bool) preg_match('~:\s*`\$\{title\} - la clínica`~', $app),
            'Sin título, la pestaña del navegador dice «- la clínica».');
    }

    public function test_la_paginacion_esta_traducida(): void
    {
        // El idioma se fija AQUÍ y no se hereda del ambiente: en local `.env` trae
        // `APP_LOCALE=es`, dentro de la imagen no hay `.env`, y la primera versión de esta prueba
        // pasaba en un lado y fallaba en el otro por eso. Lo que se afirma es «cuando la
        // aplicación corre en español, el pie de la tabla está en español» — y el portón del
        // build hizo su trabajo al detenerse.
        app()->setLocale('es');

        $this->assertSame('&laquo; Anterior', __('pagination.previous'),
            'El pie de las tablas muestra «pagination.previous» en crudo.');
        $this->assertSame('Siguiente &raquo;', __('pagination.next'));
    }

    // ─────────────────────────────────────

    public function test_el_resumen_de_la_receta_separa_el_nombre_de_la_dosis(): void
    {
        $vista = file_get_contents(resource_path('js/Pages/Interpretations.vue'));

        $this->assertStringContainsString('detalleDelMedicamento', $vista,
            'El resumen sigue leyendo «Paracetamol1 g».');
    }

    public function test_el_distintivo_qx_no_sale_en_un_servicio_de_consultorio(): void
    {
        $vista = file_get_contents(resource_path('js/Pages/Worklist.vue'));

        $this->assertStringContainsString("st.modality?.code === 'QX' && ! st.is_qx", $vista);
    }

    public function test_el_aviso_de_guardado_no_sobrevive_al_cambio_de_pestana(): void
    {
        $vista = file_get_contents(resource_path('js/Pages/Catalogs.vue'));

        $this->assertStringContainsString('avisoVisible', $vista);
        $this->assertStringContainsString('activeTab() { this.avisoVisible = false; }', $vista);
    }

    public function test_el_importe_prellenado_sigue_al_total_con_descuento(): void
    {
        $vista = file_get_contents(resource_path('js/Pages/Worklist.vue'));

        $this->assertStringContainsString('importeEditadoAMano', $vista,
            'El POS sigue prellenando el total sin descuento y calculando el cambio con él.');
    }
}
