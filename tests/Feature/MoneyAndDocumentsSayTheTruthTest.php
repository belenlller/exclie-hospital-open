<?php

namespace Tests\Feature;

use App\Domain\Personal\Services\AttendanceCalcService;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyCost;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LOS NÚMEROS Y LOS DOCUMENTOS DICEN LA VERDAD.
 *
 * Beta test del 03-sep-2026. Cuatro documentos que la clínica entrega o firma decían cosas que
 * no eran ciertas. Ninguno rompía nada: todos se veían bien y estaban mal.
 *
 *  · BT-053 — el estado de cuenta de una paciente con la cuenta SALDADA mostraba
 *    «Saldo $-1,672.00» y debajo «Saldo pendiente: $0.00». Comparaba el precio de lista sin
 *    IVA y sin descuento contra el cobro con IVA y ya descontado: dos bases en la misma resta.
 *  · BT-039 — el corte de caja imprimía «3,800 %» en la columna «% Desc.»: `discount_amount`
 *    guarda pesos, y se le pegaba un «%».
 *  · BT-051 — «Asistencia del día» marcaba «Falta» a las 11:49 de la mañana, y también en
 *    fechas FUTURAS. El impreso del art. 132 LFT —que se entrega a la autoridad laboral—
 *    afirmaba una falta del día en curso.
 *  · BT-055 — la nota quirúrgica decía «Tipo de paciente: Convenio» para una paciente de
 *    Público en General.
 */
class MoneyAndDocumentsSayTheTruthTest extends TestCase
{
    use RefreshDatabase;

    /** cuenta saldada = saldo cero, sin importe negativo. */
    public function test_el_estado_de_cuenta_no_inventa_saldos_a_favor(): void
    {
        $admin = User::factory()->create(['role' => UserRole::ADMIN]);
        $branch = Branch::factory()->create();
        $paciente = Patient::factory()->create();
        $servicio = StudyType::factory()->create(['name' => 'Lipoescultura de abdomen']);

        $study = Study::create([
            'patient_id' => $paciente->id,
            'branch_id' => $branch->id,
            'payer_id' => Payer::factory()->create()->id,
            'study_date' => now(),
            'status' => StudyStatus::APROBADO,
        ]);
        $study->studyTypes()->attach($servicio->id);

        // Los números exactos del beta test: lista $38,000, 10 % de descuento, total $39,672.
        StudyCost::create([
            'study_id' => $study->id, 'study_type_id' => $servicio->id, 'price' => 38000,
        ]);
        $pago = Payment::create([
            'branch_id' => $branch->id,
            'collected_by' => $admin->id,
            'payment_method' => 'efectivo',
            'subtotal' => 38000,
            'discount_amount' => 3800,
            'discount_type' => 'percentage',
            'tax' => 5472,
            'total' => 39672,
        ]);
        $pago->studies()->attach($study->id);

        $html = $this->actingAs($admin)->get("/patients/{$paciente->id}/statement")->getContent();

        $this->assertStringNotContainsString(
            '-1,672.00',
            $html,
            'El estado de cuenta volvió a mostrar un saldo a favor que no existe.'
        );
        // Todos los importes del estado de cuenta llevan IVA, y por eso cuadran entre sí:
        // lista $44,080 − descuento $4,408 = cargo $39,672 = lo cobrado. Saldo cero.
        $this->assertStringContainsString('44,080.00', $html, 'Falta el precio de lista con IVA.');
        $this->assertStringContainsString('4,408.00', $html, 'El descuento debe verse: sin él la resta no se entiende.');
        $this->assertStringContainsString('39,672.00', $html, 'Falta el importe realmente cobrado.');
    }

    /** el porcentaje de descuento es un porcentaje. */
    public function test_el_corte_no_imprime_porcentajes_imposibles(): void
    {
        $admin = User::factory()->create(['role' => UserRole::ADMIN]);
        $branch = Branch::factory()->create();

        $pago = Payment::create([
            'branch_id' => $branch->id,
            'collected_by' => $admin->id,
            'payment_method' => 'efectivo',
            'subtotal' => 38000,
            'discount_amount' => 3800,
            'discount_type' => 'percentage',
            'tax' => 5472,
            'total' => 39672,
        ]);

        $texto = (new \ReflectionClass(\App\Http\Controllers\CorteController::class))
            ->getMethod('descuentoTxt');
        $texto->setAccessible(true);
        $resultado = $texto->invoke(app(\App\Http\Controllers\CorteController::class), $pago);

        $this->assertStringStartsWith('10%', $resultado, "El corte imprimió «{$resultado}» donde debía ir 10 %.");
        $this->assertStringContainsString('$3,800.00', $resultado, 'Los pesos descontados también deben verse.');
    }

    /** una falta se declara cuando el turno terminó, no antes. */
    public function test_no_hay_faltas_en_dias_que_no_han_terminado(): void
    {
        Setting::set('personal_enabled', true);
        $branch = Branch::factory()->create();

        $plantilla = \App\Models\ScheduleTemplate::create(['nombre' => 'Matutino 8-16', 'activa' => true]);
        foreach (range(0, 6) as $dow) {
            $plantilla->days()->create([
                'weekday' => $dow, 'entrada' => '08:00', 'salida' => '16:00', 'descanso_min' => 30,
            ]);
        }

        $empleado = Employee::create([
            'branch_id' => $branch->id, 'nombre' => 'Enf. Daniela Ruvalcaba',
            'puesto' => 'Enfermería', 'fecha_ingreso' => now()->subYear()->toDateString(), 'activo' => true,
        ]);
        $empleado->schedules()->create([
            'template_id' => $plantilla->id, 'vigente_desde' => now()->subMonth()->toDateString(),
        ]);

        $calc = app(AttendanceCalcService::class);

        $futuro = $calc->recalcularDia($empleado, now()->addDays(4));
        $this->assertNotSame(
            'falta',
            $futuro?->status,
            'Se marcó «Falta» en una fecha futura: el turno no ha ocurrido.'
        );

        $ayer = $calc->recalcularDia($empleado, now()->subDay());
        $this->assertSame(
            'falta',
            $ayer?->status,
            'Un día que ya cerró sin checadas SÍ es falta: el arreglo no puede tapar las faltas reales.'
        );
    }

    /** «Público en General» es paciente particular, no convenio. */
    public function test_publico_en_general_nace_como_paciente_particular(): void
    {
        $this->seed(\Database\Seeders\ProductionBaseSeeder::class);

        $this->assertSame(
            'particular',
            Payer::where('name', 'Público en General')->value('category'),
            'La nota quirúrgica dirá «Tipo de paciente: Convenio» a una paciente particular.'
        );
    }
}
