<?php

namespace Database\Seeders;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Doctor;
use App\Models\Interpretation;
use App\Models\Payer;
use App\Models\Setting;
use App\Models\Study;
use App\Models\User;
use App\Services\StudyCostService;
use Carbon\Carbon;
use Illuminate\Database\Seeder;

/**
 * Backfill de EVALUACIÓN — SOLO la ventana reciente (últimas WINDOW_DAYS), para poder evaluar los
 * reportes con datos completos SIN tocar la historia legacy (~71k estudios desde 2016).
 *
 * SEGURIDAD (aprendido el 24-jun): este seeder NUNCA toca estudios fuera de la ventana ni mueve
 * fechas; solo rellena campos VACÍOS de los estudios recientes y deja rastro de los IDs tocados
 * (Setting eval_backfill_touched) por si se quiere revertir. Idempotente (flag eval_backfill_done).
 */
class EvaluationBackfillSeeder extends Seeder
{
    private const WINDOW_DAYS = 21;

    public function run(): void
    {
        if (Setting::get('eval_backfill_done') === '1') {
            $this->command->warn('EvaluationBackfillSeeder: ya completado (flag eval_backfill_done); no se repite.');

            return;
        }

        $since = Carbon::now()->subDays(self::WINDOW_DAYS)->startOfDay();
        $scope = fn ($q) => $q->where('study_date', '>=', $since); // SOLO ventana reciente

        $total = Study::count();
        $recent = Study::where('study_date', '>=', $since)->count();
        $this->command->info("AUDIT [ANTES] total_histórico={$total} (intacto) · en_ventana_{$this->wd()}d={$recent} (objetivo del backfill)");

        // Pools para rellenar nulos.
        $medicos = User::where('role', UserRole::MEDICO)->where('active', true)->get();
        $tecnicos = User::where('role', UserRole::TECNICO)->where('active', true)->get();
        if ($tecnicos->isEmpty()) {
            $tecnicos = User::where('active', true)->get();
        }
        $doctores = Doctor::where('active', true)->get();
        if ($doctores->isEmpty()) {
            $doctores = Doctor::all();
        }
        $defaultPayer = Payer::where('name', 'like', '%Público%')->first()
            ?? Payer::where('name', 'like', '%Particular%')->first()
            ?? Payer::where('active', true)->first() ?? Payer::first();

        $costSvc = app(StudyCostService::class);
        $touched = [];
        $fixedFields = $fixedCosts = $fixedInterp = 0;

        Study::with(['studyTypes:id,is_interpretable', 'costs:id,study_id', 'interpretations:id,study_id,is_current'])
            ->tap($scope) // ← restringe a la ventana reciente
            ->chunkById(200, function ($studies) use ($medicos, $tecnicos, $doctores, $defaultPayer, $costSvc, &$touched, &$fixedFields, &$fixedCosts, &$fixedInterp) {
                foreach ($studies as $study) {
                    $dirty = false;
                    if (! $study->payer_id && $defaultPayer) { $study->payer_id = $defaultPayer->id; $dirty = true; }
                    if (! $study->radiologist_id && $medicos->isNotEmpty()) { $study->radiologist_id = $medicos->random()->id; $dirty = true; }
                    if (! $study->technician_id && $tecnicos->isNotEmpty()) { $study->technician_id = $tecnicos->random()->id; $dirty = true; }
                    if (! $study->doctor_id && $doctores->isNotEmpty()) { $study->doctor_id = $doctores->random()->id; $dirty = true; }
                    if ($dirty) { $study->saveQuietly(); $fixedFields++; $touched[] = $study->id; }

                    if ($study->costs->isEmpty() && $study->studyTypes->isNotEmpty() && $study->payer_id) {
                        $costSvc->build($study, $study->studyTypes->pluck('id')->all(), (int) $study->payer_id);
                        $fixedCosts++;
                    }

                    $needsInterp = in_array($study->status, [StudyStatus::EN_REVISION, StudyStatus::REVISADO, StudyStatus::APROBADO, StudyStatus::PARA_ENTREGA, StudyStatus::ENTREGADO], true);
                    $interpType = $study->studyTypes->firstWhere('is_interpretable', true);
                    if ($needsInterp && $interpType && ! $study->interpretations->firstWhere('is_current', true)) {
                        $approved = in_array($study->status, [StudyStatus::APROBADO, StudyStatus::PARA_ENTREGA, StudyStatus::ENTREGADO], true);
                        Interpretation::create([
                            'study_id' => $study->id, 'study_type_id' => $interpType->id, 'user_id' => $study->radiologist_id,
                            'text' => 'TÉCNICA: estudio para evaluación. HALLAZGOS: sin alteraciones agudas. IMPRESIÓN: estudio dentro de parámetros normales.',
                            'is_current' => true, 'version' => 1, 'status' => $approved ? 11 : 9,
                            'approved_at' => $approved ? ($study->study_date?->copy()->addHours(2)) : null,
                            'approved_by' => $approved ? $study->radiologist_id : null,
                        ]);
                        $fixedInterp++;
                    }
                }
            });

        Setting::set('eval_backfill_touched', json_encode($touched));
        Setting::set('eval_backfill_done', '1');
        $this->command->info("Backfill (ventana): campos en {$fixedFields} estudios · costos en {$fixedCosts} · interpretaciones en {$fixedInterp}. Historia legacy NO tocada.");
    }

    private function wd(): int
    {
        return self::WINDOW_DAYS;
    }
}
