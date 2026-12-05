<?php

namespace App\Http\Controllers;

use App\Models\ClinicalNote;
use App\Models\Study;
use App\Support\Clinical\NoteSchema;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * Historia clínica estructurada (formato de la clínica p. 8-9).
 *
 * La captura y el guardado usan el mismo camino que las demás notas del procedimiento
 * (`ProcedureClinicalController::storeClinicalNote`, tipo `historia_clinica`, con su
 * versionado NOM-004). Aquí solo vive la PRECARGA: una historia nueva no arranca en blanco
 * si el expediente ya sabe cosas del paciente.
 */
class ClinicalHistoryController extends Controller
{
    /**
     * Precarga para una historia nueva, en orden de preferencia:
     *   1. La última historia clínica estructurada del paciente (otro procedimiento): los
     *      antecedentes no cambian de una cirugía a otra; el médico revisa y corrige.
     *   2. Si no hay, los antecedentes sueltos del expediente (`patient_antecedents`, texto
     *      libre por tipo) en el campo que les corresponde.
     * En ambos casos se completa con las alergias registradas y el grupo sanguíneo del
     * paciente (`patients.blood_type`, si existe), sin pisar lo que ya traiga la historia.
     */
    public function prefill(Study $study): JsonResponse
    {
        Gate::authorize('view', $study);
        $patient = $study->patient()->with(['antecedents', 'allergies'])->firstOrFail();

        $prev = ClinicalNote::where('patient_id', $patient->id)
            ->where('type', 'historia_clinica')->where('is_current', true)
            ->whereNotNull('structured')->latest('id')->first();

        $s = NoteSchema::sanitize('historia_clinica', is_array($prev?->structured) ? $prev->structured : []);
        // Lo que cambia con cada ingreso no se arrastra de la historia anterior.
        foreach (['fecha_elaboracion', 'padecimiento_actual', 'signos_vitales', 'exploracion_fisica', 'diagnosticos', 'observaciones', 'pronostico'] as $k) {
            $s[$k] = NoteSchema::sanitize('historia_clinica', [])[$k];
        }
        $source = $prev ? 'historia clínica del ' . $prev->created_at->format('d/m/Y') : null;

        // Sin historia previa, lo que el PACIENTE declaró en el portal (pre-registro ya vinculado
        // por Admisión). Mismas llaves que la historia; el médico lo revisa y lo asienta él.
        $intake = $prev ? null : \App\Models\PatientRegistration::where('patient_id', $patient->id)
            ->where('status', 'vinculado')->latest('reviewed_at')->first();
        if ($intake) {
            foreach (\App\Models\PatientRegistration::sanitizeQuestionnaire($intake->questionnaire) as $k => $v) {
                if (NoteSchema::hasContent($v)) {
                    $s[$k] = $v;
                }
            }
            $s['generales'] = array_merge($s['generales'] ?? [], array_filter([
                'ocupacion' => (string) $intake->occupation, 'escolaridad' => (string) $intake->education,
                'estado_civil' => (string) $intake->civil_status, 'religion' => (string) $intake->religion,
            ]));
            $extra = array_filter([
                $intake->current_medications ? "Medicamentos actuales (declarados): {$intake->current_medications}" : null,
                $intake->weight_kg ? "Peso declarado: {$intake->weight_kg} kg" : null,
                $intake->height_cm ? "Estatura declarada: {$intake->height_cm} cm" : null,
            ]);
            if ($extra) {
                $s['no_patologicos_otros'] = trim(($s['no_patologicos_otros'] ?? '') . "\n" . implode("\n", $extra));
            }
            $source = 'cuestionario que llenó el paciente en el portal (' . ($intake->submitted_at ?? $intake->updated_at)->format('d/m/Y') . ')';
        }

        if (! $prev && ! $intake) {
            $by = $patient->antecedents->groupBy('type')->map(fn ($g) => $g->pluck('description')->implode('; '));
            $s['heredofamiliares'] = (string) ($by['heredofamiliar'] ?? '');
            if (! empty($by['patologico'])) {
                $s['personales_patologicos']['otras'] = ['v' => 'si', 'detail' => $by['patologico']];
            }
            if (! empty($by['quirurgico'])) {
                $s['personales_patologicos']['cirugias_previas'] = ['v' => 'si', 'detail' => $by['quirurgico']];
            }
            $s['no_patologicos_otros'] = (string) ($by['no_patologico'] ?? '');
            $s['gineco_obstetricos']['otros'] = (string) ($by['ginecoobstetrico'] ?? '');
            if ($by->isNotEmpty()) {
                $source = 'antecedentes del expediente';
            }
        }

        if ($patient->allergies->isNotEmpty() && ($s['personales_patologicos']['alergias']['v'] ?? '') === '') {
            $s['personales_patologicos']['alergias'] = ['v' => 'si', 'detail' => $patient->allergies->pluck('substance')->implode(', ')];
        }
        $blood = $patient->getAttribute('blood_type');
        if ($blood && $s['grupo_sanguineo'] === '') {
            $s['grupo_sanguineo'] = (string) $blood;
        }
        $s['fecha_elaboracion'] = now()->toDateString();

        return response()->json(['structured' => $s, 'source' => $source]);
    }
}
