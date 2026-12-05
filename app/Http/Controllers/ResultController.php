<?php

namespace App\Http\Controllers;

use App\Models\Analyte;
use App\Models\AuditLog;
use App\Models\Result;
use App\Models\Study;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Captura de resultados de analito (M-008 corte 3). Fina capa HTTP sobre la capa de
 * dominio ya verificada: TODA la traducción paciente→(sexo, edad) y el versionado
 * inmutable viven en `Result::recordForStudy()`/`record()`; aquí solo se valida la
 * entrada, se comprueba la integridad (el analito pertenece a un estudio ordenado) y
 * se sella la escritura de PHI en `audit_log`.
 *
 * Verdades respetadas:
 *  - #3 versionado inmutable: reescribir un valor crea versión nueva y sella la previa
 *    (lo hace `record()`); nada se edita en sitio (NOM-004 append-only).
 *  - flag NO cacheado: la bandera se deriva en lectura (`Result::flag()`), no se persiste.
 *  - sexo/edad NO vienen del cliente: los fija el expediente al momento de medir.
 *  - unidad NO viene del cliente: se toma del catálogo del analito (fuente de verdad).
 *
 * Autorización por rol vía gate `capturar-resultado` (ruta `can:`); ver AppServiceProvider.
 */
class ResultController extends Controller
{
    /**
     * Vista de captura de un estudio (M-008 corte 4): JSON ligero que alimenta la UI de
     * captura, espejando el patrón del endpoint de pines (color/etiqueta resueltos en el
     * backend, §6 — sin duplicar mapas en Vue). Lista los analitos realmente ordenados en
     * el estudio con su resultado VIGENTE (si existe) y la bandera fuera-de-rango YA
     * DERIVADA y pintada server-side. El flag nunca se cachea: se recalcula aquí en lectura.
     *
     * Autorización por rol vía gate `capturar-resultado` (ruta `can:`).
     */
    public function index(Study $study)
    {
        // Candado de objeto (revisión 2026-11-23): solo procedimientos que se alcanzan a ver.
        \Illuminate\Support\Facades\Gate::authorize('view', $study);

        return response()->json($this->captureData($study));
    }

    /**
     * Página de captura (M-008 corte 5): misma verdad server-side que `index()` pero
     * entregada como render de Inertia para la UI Vue de captura. Reutiliza el builder
     * `captureData()` (una sola fuente de verdad del payload; la bandera se sigue
     * derivando y pintando en el backend, §6). Autorización por rol vía gate
     * `capturar-resultado` (ruta `can:`). Sin cachear el flag: se recalcula en lectura.
     */
    public function capture(Study $study)
    {
        \Illuminate\Support\Facades\Gate::authorize('view', $study);

        return Inertia::render('Results/Capture', [
            ...$this->captureData($study),
            'successMessage' => session('success'),
        ]);
    }

    /**
     * Fuente única del payload de captura (§6): analitos ordenados del estudio con su
     * resultado VIGENTE y la bandera fuera-de-rango YA DERIVADA y pintada server-side.
     * El flag nunca se cachea: se recalcula aquí en lectura. Lo consumen tanto el JSON
     * de `index()` como el render de Inertia de `capture()`.
     *
     * @return array{study: array, analytes: \Illuminate\Support\Collection}
     */
    private function captureData(Study $study): array
    {
        $study->load('patient');

        // Resultados vigentes del estudio, indexados por analito para O(1) en el arme.
        $current = $study->results()
            ->where('is_current', true)
            ->with('enteredBy:id,name')
            ->get()
            ->keyBy('analyte_id');

        // Analitos ordenados = los de los tipos de estudio realmente pedidos en la orden.
        $analytes = Analyte::query()
            ->whereIn('study_type_id', $study->studyTypes()->pluck('study_types.id'))
            ->orderBy('name')
            ->get()
            ->map(function (Analyte $analyte) use ($current) {
                /** @var Result|null $result */
                $result = $current->get($analyte->id);

                return [
                    'analyte_id' => $analyte->id,
                    'name' => $analyte->name,
                    'loinc_code' => $analyte->loinc_code,
                    'unit_ucum' => $analyte->unit_ucum,
                    'result' => $result === null ? null : [
                        'id' => $result->id,
                        'value_num' => $result->value_num,
                        'value_text' => $result->value_text,
                        'unit_ucum' => $result->unit_ucum,
                        'version' => $result->version,
                        'measured_at' => $result->measured_at?->toIso8601String(),
                        'entered_by' => $result->enteredBy?->name,
                        // Bandera derivada en lectura y pintada en el backend (§6).
                        'flag' => $result->flagDescriptor(),
                    ],
                ];
            });

        return [
            'study' => [
                'id' => $study->id,
                'patient' => $study->patient === null ? null : [
                    'id' => $study->patient->id,
                    'name' => $study->patient->full_name,
                ],
            ],
            'analytes' => $analytes,
        ];
    }

    /**
     * IMPRESO del reporte de laboratorio: resultados VIGENTES con su rango de
     * referencia (resuelto con el sexo/edad capturados al medir — snapshot
     * reproducible) y la bandera derivada en lectura. Impresión de PHI → audit_log.
     */
    public function print(Request $request, Study $study)
    {
        \Illuminate\Support\Facades\Gate::authorize('view', $study);
        $study->load(['patient', 'doctor', 'studyTypes']);

        $rows = $study->results()
            ->where('is_current', true)
            ->with('analyte')
            ->get()
            ->sortBy(fn (Result $r) => $r->analyte?->name)
            ->map(function (Result $r) {
                $range = ($r->age_days !== null)
                    ? $r->analyte?->resolveRangeFor($r->sex, $r->age_days, $r->measured_at)
                    : null;
                $flag = $r->flagDescriptor();
                $reference = $range === null ? 'Sin referencia'
                    : trim(($range->low !== null ? (float) $range->low : '').' – '.($range->high !== null ? (float) $range->high : ''), ' –')
                        .($range->low === null ? ' (máx.)' : ($range->high === null ? ' (mín.)' : ''));

                return [
                    'name' => $r->analyte?->name ?? '—',
                    'loinc' => $r->analyte?->loinc_code,
                    'value' => $r->value_num !== null
                        ? number_format((float) $r->value_num, (int) ($r->analyte?->decimals ?? 2))
                        : (string) $r->value_text,
                    'unit' => $r->unit_ucum,
                    'reference' => $reference,
                    'flag_label' => $flag['label'],
                    'flag_symbol' => $flag['symbol'],
                    'out_of_range' => $flag['out_of_range'],
                ];
            })->values();

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'RESULT_PRINT',
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'description' => "Impresión del reporte de laboratorio del estudio #{$study->id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return view('print.lab-results', ['study' => $study, 'rows' => $rows]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'study_id' => 'required|integer|exists:studies,id',
            'analyte_id' => 'required|integer|exists:analytes,id',
            // Al menos uno de los dos: numérico (para bandera) o textual (cualitativo).
            'value_num' => 'nullable|numeric|required_without:value_text',
            'value_text' => 'nullable|string|max:255|required_without:value_num',
            'notes' => 'nullable|string|max:1000',
            'measured_at' => 'nullable|date',
        ]);

        $study = Study::with('patient')->findOrFail($validated['study_id']);
        \Illuminate\Support\Facades\Gate::authorize('view', $study);
        $analyte = Analyte::findOrFail($validated['analyte_id']);

        // Integridad clínica: el analito debe pertenecer a un tipo de estudio realmente
        // ordenado en este estudio. Evita capturar un analito ajeno a la orden.
        $belongsToStudy = $study->studyTypes()
            ->whereKey($analyte->study_type_id)
            ->exists();

        if (! $belongsToStudy) {
            throw ValidationException::withMessages([
                'analyte_id' => 'El analito no corresponde a ningún estudio ordenado en esta orden.',
            ]);
        }

        $result = DB::transaction(function () use ($study, $analyte, $validated, $request) {
            // La unidad la fija el catálogo del analito (server-side), no el cliente.
            // El sexo/edad y `entered_by` los deriva `recordForStudy()` del expediente.
            $result = Result::recordForStudy(
                $study,
                $analyte->id,
                [
                    'value_num' => $validated['value_num'] ?? null,
                    'value_text' => $validated['value_text'] ?? null,
                    'unit_ucum' => $analyte->unit_ucum,
                    'notes' => $validated['notes'] ?? null,
                ],
                Auth::user(),
                $validated['measured_at'] ?? null,
            );

            // Escritura de PHI → bitácora append-only (audit_log sobrevive al paciente).
            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'RESULT_CAPTURE',
                'patient_id' => $study->patient_id,
                'study_id' => $study->id,
                'model_type' => Result::class,
                'model_id' => $result->id,
                'description' => "Resultado de '{$analyte->name}' capturado (v{$result->version}) en estudio #{$study->id}",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return $result;
        });

        return redirect()->back()->with('success', "Resultado capturado (versión {$result->version}).");
    }
}
