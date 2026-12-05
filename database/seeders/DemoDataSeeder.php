<?php

namespace Database\Seeders;

use App\Enums\StudyStatus;
use App\Models\Doctor;
use App\Models\Interpretation;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Payment;
use App\Models\PaymentCategory;
use App\Models\PriceList;
use App\Models\StudyType;
use App\Models\Study;
use App\Models\StudyCost;
use App\Models\IncomeEntry;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Datos demo RICOS (sin PHI real) para que dashboard, reportes (Sábana/Corte) y worklist
 * se vean vivos. Respeta la matemática del cobro: IVA 16% server-side, payment_categories s/IVA.
 * Repartido en los últimos ~60 días. Idempotente-ish: pensado para correr tras migrate:fresh.
 */
class DemoDataSeeder extends Seeder
{
    public function run(): void
    {
        $branches = Branch::all();
        $payers = Payer::all()->keyBy('name');
        $studyTypes = StudyType::where('active', true)->get();
        // Cobradores y médico que interpreta: usuarios @his.test (DemoUsersSeeder corre antes).
        $cobradores = User::whereIn('email', ['admin@his.test', 'recepcion@his.test', 'admin.caja@his.test', 'captura@his.test'])->get();
        $radiologo = User::where('email', 'medico@his.test')->first();

        if ($branches->isEmpty() || $studyTypes->isEmpty() || $cobradores->isEmpty()) {
            $this->command->warn('DemoDataSeeder: faltan catálogos base; corre DatabaseSeeder primero.');
            return;
        }

        // Tarifario multi-convenio: copia precios de Público a IMSS/ISSSTE/Pensiones con factor.
        $publico = $payers->get('Público en General');
        $factores = ['IMSS' => 0.85, 'ISSSTE' => 0.80, 'Pensiones' => 0.90];
        if ($publico) {
            foreach (PriceList::where('payer_id', $publico->id)->get() as $pl) {
                foreach ($factores as $name => $f) {
                    $p = $payers->get($name);
                    if ($p && ! PriceList::where('study_type_id', $pl->study_type_id)->where('payer_id', $p->id)->exists()) {
                        PriceList::create([
                            'study_type_id' => $pl->study_type_id,
                            'payer_id' => $p->id,
                            'price' => round($pl->price * $f, 2),
                        ]);
                    }
                }
            }
        }
        $priceMap = PriceList::all()->groupBy('study_type_id')->map(fn ($g) => $g->keyBy('payer_id'));

        // Algunos médicos que envían.
        $doctores = collect();
        for ($i = 0; $i < 8; $i++) {
            $doctores->push(Doctor::create([
                'name' => 'Dr. ' . fake()->firstName() . ' ' . fake()->lastName(),
                'specialty' => fake()->randomElement(['Traumatología', 'Medicina Interna', 'Ortopedia', 'General', 'Neurología']),
                'active' => true,
            ]));
        }

        $payerPool = array_merge(
            array_fill(0, 6, 'Público en General'),
            ['IMSS', 'IMSS', 'ISSSTE', 'Pensiones'],
        );

        $this->command->info('DemoDataSeeder: generando pacientes, estudios y cobros demo...');

        $folio = 1000;
        for ($i = 0; $i < 75; $i++) {
            $registro = Carbon::now()->subDays(rand(0, 60))->subMinutes(rand(0, 1440));
            $gender = fake()->randomElement(['M', 'F']);
            $patient = new Patient([
                'first_name' => $gender === 'M' ? fake()->firstNameMale() : fake()->firstNameFemale(),
                'paternal_last_name' => fake()->lastName(),
                'maternal_last_name' => fake()->lastName(),
                'gender' => $gender,
                // Adultos 18-72: edades coherentes con cirugía plástica electiva (nada de liposucciones a niños).
                'birth_date' => fake()->dateTimeBetween('-72 years', '-18 years')->format('Y-m-d'),
                'municipality' => fake()->randomElement(['Chihuahua', 'Chihuahua', 'Delicias', 'Anáhuac', 'Camargo']),
                'state' => 'CHIHUAHUA',
                'phone_primary' => fake()->numerify('625#######'),
                'email' => fake()->boolean(40) ? fake()->safeEmail() : null,
                'occupation' => fake()->randomElement(['Empleado', 'Comerciante', 'Ama de casa', 'Jubilado', 'Agricultor', 'Maestro']),
            ]);
            $patient->created_at = $registro;
            $patient->updated_at = $registro;
            $patient->save();

            // 1 a 4 estudios por paciente en el periodo.
            $numStudies = rand(1, 4);
            for ($s = 0; $s < $numStudies; $s++) {
                $fecha = Carbon::now()->subDays(rand(0, 58))->setTime(rand(8, 18), rand(0, 59));
                $branch = $branches->random();
                $payer = $payers->get(fake()->randomElement($payerPool));
                $types = $studyTypes->random(rand(1, 2));

                $study = new Study([
                    'patient_id' => $patient->id,
                    'branch_id' => $branch->id,
                    'payer_id' => $payer->id,
                    'doctor_id' => fake()->boolean(70) ? $doctores->random()->id : null,
                    'technician_id' => fake()->boolean(60) ? $cobradores->random()->id : null,
                    'radiologist_id' => $radiologo?->id,
                    'study_date' => $fecha,
                    'status' => StudyStatus::EN_PROCESO,
                ]);
                $study->created_at = $fecha;
                $study->updated_at = $fecha;
                $study->save();
                $study->studyTypes()->attach($types->pluck('id')->all());

                // Costos por servicio (precio s/IVA desde tarifario por convenio).
                $subtotal = 0.0;
                $costsByType = [];
                foreach ($types as $t) {
                    $price = (float) ($priceMap[$t->id][$payer->id]->price
                        ?? $priceMap[$t->id]?->first()?->price
                        ?? rand(400, 4000));
                    $subtotal += $price;
                    $costsByType[$t->id] = $price;
                    StudyCost::create([
                        'study_id' => $study->id,
                        'study_type_id' => $t->id,
                        'price' => $price,
                        'doctor_fee' => round($price * 0.20, 2),
                        'technician_fee' => round($price * 0.08, 2),
                        'material_cost' => 0.00,
                    ]);
                }

                // ~72% cobrado; el resto pendiente (cuenta por cobrar de la Sábana).
                if (fake()->boolean(72) && $subtotal > 0) {
                    $discount = fake()->boolean(15) ? round($subtotal * fake()->randomFloat(2, 0.05, 0.2), 2) : 0.0;
                    $net = $subtotal - $discount;
                    $tax = round($net * 0.16, 2);
                    $total = round($net * 1.16, 2);
                    $cobrador = $cobradores->random();
                    $pagoFecha = (clone $fecha)->addMinutes(rand(10, 240));

                    $payment = new Payment([
                        'branch_id' => $branch->id,
                        'collected_by' => $cobrador->id,
                        'payment_method' => fake()->randomElement(['efectivo', 'efectivo', 'debito', 'credito']),
                        'subtotal' => $subtotal,
                        'tax' => $tax,
                        'discount_amount' => $discount,
                        'discount_type' => 'pesos',
                        'total' => $total,
                        'billing_folio' => 'F-' . (++$folio),
                    ]);
                    $payment->created_at = $pagoFecha;
                    $payment->updated_at = $pagoFecha;
                    $payment->save();
                    $payment->studies()->attach($study->id);

                    $factor = $subtotal > 0 ? ($net / $subtotal) : 1.0;
                    foreach ($costsByType as $typeId => $price) {
                        PaymentCategory::create([
                            'payment_id' => $payment->id,
                            'study_type_id' => $typeId,
                            'amount' => round($price * $factor, 2),
                        ]);
                    }

                    $income = new IncomeEntry([
                        'payment_id' => $payment->id,
                        'branch_id' => $branch->id,
                        'user_id' => $cobrador->id,
                        'amount' => $total,
                        'concept' => 'Cobro POS - Estudio #' . $study->id,
                        'type' => 3,
                    ]);
                    $income->entry_date = $pagoFecha;
                    $income->created_at = $pagoFecha;
                    $income->updated_at = $pagoFecha;
                    $income->save();

                    $study->status = StudyStatus::PARA_ENTREGA;
                    $study->saveQuietly();

                    // ~40% de los pagados llevan interpretación.
                    if (fake()->boolean(40)) {
                        $t = $types->first();
                        Interpretation::create([
                            'study_id' => $study->id,
                            'study_type_id' => $t->id,
                            'user_id' => $radiologo?->id,
                            'text' => 'Hallazgos demo: ' . fake()->sentence(12),
                            'is_current' => true,
                            'version' => 1,
                            'status' => fake()->boolean(70) ? 11 : 9,
                            'approved_at' => fake()->boolean(70) ? $pagoFecha : null,
                            'approved_by' => null, // demo: se backfillea o queda null (fallback al autor)
                        ]);
                    }
                } else {
                    $study->status = fake()->randomElement([StudyStatus::EN_PROCESO, StudyStatus::AGENDADO, StudyStatus::EN_ESPERA]);
                    $study->saveQuietly();
                }
            }
        }

        $this->command->info(sprintf(
            'DemoDataSeeder listo: %d pacientes, %d estudios, %d pagos, $%s cobrados.',
            Patient::count(),
            Study::count(),
            Payment::count(),
            number_format((float) Payment::sum('total'), 2),
        ));
    }
}
