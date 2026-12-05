<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\LabOrderItem;
use App\Models\NursingRecord;
use App\Models\Patient;
use App\Models\Study;
use App\Models\Surgery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * API FHIR R4 de LECTURA (interoperabilidad NOM-024-SSA3): expone el expediente en
 * recursos estándar — Patient, Encounter, Procedure, Observation, DiagnosticReport,
 * AllergyIntolerance. Solo lectura, autenticada y con bitácora de acceso PHI.
 * Base para integraciones futuras (laboratorios, aseguradoras, otros SIRES).
 */
class FhirController extends Controller
{
    /** Bitácora de acceso PHI por consulta FHIR. */
    private function audit(Request $request, string $resource, ?int $patientId): void
    {
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'FHIR_READ',
            'patient_id' => $patientId,
            'description' => "Consulta FHIR {$resource}" . ($patientId ? " del paciente #{$patientId}" : ''),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }

    private function bundle(array $resources): JsonResponse
    {
        return response()->json([
            'resourceType' => 'Bundle',
            'type' => 'searchset',
            'total' => count($resources),
            'entry' => array_map(fn ($r) => ['resource' => $r], $resources),
        ], 200, ['Content-Type' => 'application/fhir+json']);
    }

    private function patientResource(Patient $p): array
    {
        return [
            'resourceType' => 'Patient',
            'id' => (string) $p->id,
            'identifier' => array_values(array_filter([
                ['system' => 'urn:exclie-his:expediente', 'value' => 'EXP-' . str_pad((string) $p->id, 6, '0', STR_PAD_LEFT)],
                $p->curp ? ['system' => 'urn:oid:2.16.840.1.113883.4.629', 'value' => $p->curp] : null, // CURP
            ])),
            'name' => [[
                'family' => trim(($p->paternal_last_name ?? '') . ' ' . ($p->maternal_last_name ?? '')),
                'given' => [$p->first_name],
            ]],
            'gender' => match (strtoupper((string) $p->gender)) { 'F' => 'female', 'M' => 'male', default => 'unknown' },
            'birthDate' => $p->birth_date ? substr((string) $p->birth_date, 0, 10) : null,
            'telecom' => $p->phone ? [['system' => 'phone', 'value' => $p->phone]] : [],
        ];
    }

    public function patient(Request $request, Patient $patient): JsonResponse
    {
        Gate::authorize('view', $patient); // IDOR: alcance a nivel de objeto
        $this->audit($request, 'Patient', $patient->id);

        return response()->json($this->patientResource($patient), 200, ['Content-Type' => 'application/fhir+json']);
    }

    /** Encounter: cada Study (procedimiento/encuentro) del paciente. */
    public function encounters(Request $request): JsonResponse
    {
        $patient = Patient::findOrFail($request->integer('patient'));
        Gate::authorize('view', $patient); // IDOR: alcance a nivel de objeto
        $this->audit($request, 'Encounter', $patient->id);

        $resources = $this->estudios($request)->where('patient_id', $patient->id)->orderByDesc('study_date')->get()
            ->map(fn ($s) => [
                'resourceType' => 'Encounter',
                'id' => (string) $s->id,
                'status' => 'finished',
                'class' => ['system' => 'http://terminology.hl7.org/CodeSystem/v3-ActCode', 'code' => 'AMB', 'display' => 'ambulatory'],
                'subject' => ['reference' => "Patient/{$patient->id}"],
                'period' => ['start' => optional($s->study_date)->format('Y-m-d')],
            ])->all();

        return $this->bundle($resources);
    }

    /** Procedure: cirugías (Surgery) del paciente. */
    public function procedures(Request $request): JsonResponse
    {
        $patient = Patient::findOrFail($request->integer('patient'));
        Gate::authorize('view', $patient); // IDOR: alcance a nivel de objeto
        $this->audit($request, 'Procedure', $patient->id);

        $resources = Surgery::with('surgeon:id,name')->where('patient_id', $patient->id)
            ->where(fn ($q) => $q->whereIn('study_id', $this->estudios($request)->select('studies.id'))
                ->orWhere(fn ($n) => $n->whereNull('study_id')->when(! $request->user()->seesAllBranches(),
                    fn ($u) => $u->where('branch_id', $request->user()->branch_id ?? -1))))->get()
            ->map(fn ($s) => [
                'resourceType' => 'Procedure',
                'id' => (string) $s->id,
                'status' => $s->status === 'finalizada' ? 'completed' : ($s->status === 'cancelada' ? 'not-done' : 'in-progress'),
                'code' => ['text' => $s->procedure_planned ?: 'Procedimiento quirúrgico'],
                'subject' => ['reference' => "Patient/{$patient->id}"],
                'encounter' => $s->study_id ? ['reference' => "Encounter/{$s->study_id}"] : null,
                'performedPeriod' => [
                    'start' => optional($s->entered_room_at ?? $s->scheduled_start)?->toIso8601String(),
                    'end' => optional($s->exit_at)?->toIso8601String(),
                ],
                'performer' => $s->surgeon ? [['actor' => ['display' => $s->surgeon->name]]] : [],
            ])->all();

        return $this->bundle($resources);
    }

    /** Observation: valores de laboratorio capturados + signos vitales de enfermería. */
    public function observations(Request $request): JsonResponse
    {
        $patient = Patient::findOrFail($request->integer('patient'));
        Gate::authorize('view', $patient); // IDOR: alcance a nivel de objeto
        $this->audit($request, 'Observation', $patient->id);

        $resources = [];

        // Valores de laboratorio (LabOrderItem.values), con LOINC del estudio padre.
        $items = LabOrderItem::whereHas('order', fn ($q) => $this->delAlcance($q->where('patient_id', $patient->id), $request))
            ->where('status', 'cargado')->get();
        foreach ($items as $item) {
            foreach ((array) $item->values as $i => $v) {
                $num = is_numeric(str_replace(',', '.', (string) ($v['value'] ?? ''))) ? (float) str_replace(',', '.', $v['value']) : null;
                $resources[] = [
                    'resourceType' => 'Observation',
                    'id' => "lab-{$item->id}-{$i}",
                    'status' => 'final',
                    'category' => [['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/observation-category', 'code' => 'laboratory']]]],
                    'code' => array_filter([
                        'text' => ($v['label'] ?? $item->test_name),
                        'coding' => $item->loinc ? [['system' => 'http://loinc.org', 'code' => $item->loinc, 'display' => $item->test_name]] : null,
                    ]),
                    'subject' => ['reference' => "Patient/{$patient->id}"],
                    'effectiveDateTime' => optional($item->resulted_at)->toIso8601String(),
                    ...($num !== null
                        ? ['valueQuantity' => array_filter(['value' => $num, 'unit' => $v['unit'] ?? null])]
                        : ['valueString' => (string) ($v['value'] ?? '')]),
                    'interpretation' => ! empty($v['abnormal'])
                        ? [['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/v3-ObservationInterpretation', 'code' => 'A', 'display' => 'Abnormal']]]]
                        : [],
                ];
            }
        }

        // Signos vitales de las hojas de enfermería.
        $nursing = NursingRecord::whereHas('study', fn ($q) => \App\Policies\StudyPolicy::constrain($q->where('patient_id', $patient->id), $request->user()))->get();
        $vitalCodes = ['ta' => '85354-9', 'fc' => '8867-4', 'fr' => '9279-1', 'temp' => '8310-5', 'spo2' => '59408-5'];
        foreach ($nursing as $rec) {
            foreach ((array) $rec->vitals as $i => $v) {
                foreach ($vitalCodes as $key => $loinc) {
                    if (empty($v[$key])) {
                        continue;
                    }
                    $resources[] = [
                        'resourceType' => 'Observation',
                        'id' => "vital-{$rec->id}-{$i}-{$key}",
                        'status' => 'final',
                        'category' => [['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/observation-category', 'code' => 'vital-signs']]]],
                        'code' => ['coding' => [['system' => 'http://loinc.org', 'code' => $loinc]], 'text' => strtoupper($key)],
                        'subject' => ['reference' => "Patient/{$patient->id}"],
                        'effectiveDateTime' => $v['t'] ?? null,
                        'valueString' => (string) $v[$key],
                    ];
                }
            }
        }

        return $this->bundle($resources);
    }

    /** DiagnosticReport: estudios de laboratorio/gabinete con resultado. */
    public function diagnosticReports(Request $request): JsonResponse
    {
        $patient = Patient::findOrFail($request->integer('patient'));
        Gate::authorize('view', $patient); // IDOR: alcance a nivel de objeto
        $this->audit($request, 'DiagnosticReport', $patient->id);

        $items = LabOrderItem::with('order')
            ->whereHas('order', fn ($q) => $this->delAlcance($q->where('patient_id', $patient->id), $request))
            ->where('status', 'cargado')->get();

        $resources = $items->map(fn ($item) => [
            'resourceType' => 'DiagnosticReport',
            'id' => (string) $item->id,
            'status' => 'final',
            'code' => array_filter([
                'text' => $item->test_name,
                'coding' => $item->loinc ? [['system' => 'http://loinc.org', 'code' => $item->loinc]] : null,
            ]),
            'subject' => ['reference' => "Patient/{$patient->id}"],
            'encounter' => ['reference' => "Encounter/{$item->order->study_id}"],
            'effectiveDateTime' => optional($item->resulted_at)->toIso8601String(),
            'conclusion' => $item->has_abnormal ? 'Con valores fuera de rango de referencia.' : null,
        ])->all();

        return $this->bundle($resources);
    }

    /** Condition: diagnósticos CIE-10/11 de los procedimientos del paciente. */
    public function conditions(Request $request): JsonResponse
    {
        $patient = Patient::findOrFail($request->integer('patient'));
        Gate::authorize('view', $patient); // IDOR: alcance a nivel de objeto
        $this->audit($request, 'Condition', $patient->id);

        $diagnoses = \App\Models\StudyDiagnosis::whereHas('study', fn ($q) => \App\Policies\StudyPolicy::constrain($q->where('patient_id', $patient->id), $request->user()))->get();

        $resources = $diagnoses->map(fn ($d) => [
            'resourceType' => 'Condition',
            'id' => (string) $d->id,
            'clinicalStatus' => ['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/condition-clinical', 'code' => 'active']]],
            'code' => array_filter([
                'text' => $d->cie_title,
                'coding' => $d->cie_code ? [[
                    'system' => 'http://hl7.org/fhir/sid/icd-10',
                    'code' => $d->cie_code,
                    'display' => $d->cie_title,
                ]] : null,
            ]),
            'subject' => ['reference' => "Patient/{$patient->id}"],
            'encounter' => ['reference' => "Encounter/{$d->study_id}"],
        ])->all();

        return $this->bundle($resources);
    }

    /** MedicationRequest: recetas vigentes del paciente. */
    public function medicationRequests(Request $request): JsonResponse
    {
        $patient = Patient::findOrFail($request->integer('patient'));
        Gate::authorize('view', $patient); // IDOR: alcance a nivel de objeto
        $this->audit($request, 'MedicationRequest', $patient->id);

        $prescriptions = \App\Models\Prescription::with('prescriber:id,name')
            ->whereHas('study', fn ($q) => \App\Policies\StudyPolicy::constrain($q->where('patient_id', $patient->id), $request->user()))
            ->where('is_current', true)->get();

        $resources = [];
        foreach ($prescriptions as $rx) {
            foreach ((array) $rx->items as $i => $item) {
                $resources[] = [
                    'resourceType' => 'MedicationRequest',
                    'id' => "rx-{$rx->id}-{$i}",
                    'status' => $rx->finalized_at ? 'active' : 'draft',
                    'intent' => 'order',
                    'medicationCodeableConcept' => ['text' => $item['medication'] ?? ''],
                    'subject' => ['reference' => "Patient/{$patient->id}"],
                    'encounter' => ['reference' => "Encounter/{$rx->study_id}"],
                    'authoredOn' => $rx->created_at->toIso8601String(),
                    'requester' => $rx->prescriber ? ['display' => $rx->prescriber->name] : null,
                    'dosageInstruction' => [[
                        'text' => trim(implode(' ', array_filter([
                            $item['dose'] ?? null, $item['route'] ?? null, $item['frequency'] ?? null,
                            $item['duration'] ?? null, $item['instructions'] ?? null,
                        ]))),
                    ]],
                ];
            }
        }

        return $this->bundle($resources);
    }

    /** DocumentReference: documentos adjuntos del expediente (PDF de laboratorios, etc.). */
    public function documentReferences(Request $request): JsonResponse
    {
        $patient = Patient::with('clinicalFiles')->findOrFail($request->integer('patient'));
        Gate::authorize('view', $patient); // IDOR: alcance a nivel de objeto
        $this->audit($request, 'DocumentReference', $patient->id);

        $resources = $patient->clinicalFiles->map(fn ($f) => [
            'resourceType' => 'DocumentReference',
            'id' => (string) $f->id,
            'status' => 'current',
            'type' => ['text' => $f->kind],
            'description' => $f->title,
            'subject' => ['reference' => "Patient/{$patient->id}"],
            'date' => $f->created_at->toIso8601String(),
            'content' => [[
                'attachment' => [
                    'contentType' => $f->mime,
                    'url' => url("/clinical-files/{$f->id}"), // descarga autenticada y auditada
                    'title' => $f->title,
                    'size' => $f->size,
                ],
            ]],
        ])->all();

        return $this->bundle($resources);
    }

    /**
     * Procedimientos que el usuario alcanza (revisión de seguridad 2026-11-25). Ver al paciente
     * (PatientPolicy, ya por unidad) no es ver los procedimientos que tuvo en otra unidad o que
     * no tiene asignados: lo que cuelga de un procedimiento sale solo si StudyPolicy lo deja ver,
     * igual que el listado de firmados por paciente (H5).
     */
    private function estudios(Request $request): \Illuminate\Database\Eloquent\Builder
    {
        return \App\Policies\StudyPolicy::constrain(Study::query(), $request->user());
    }

    /** Órdenes de laboratorio: las de un procedimiento alcanzable, o las que no cuelgan de ninguno. */
    private function delAlcance(\Illuminate\Database\Eloquent\Builder $ordenes, Request $request): \Illuminate\Database\Eloquent\Builder
    {
        return $ordenes->where(fn ($q) => $q->whereIn('study_id', $this->estudios($request)->select('studies.id'))->orWhereNull('study_id'));
    }

    /** CapabilityStatement: qué recursos expone este servidor FHIR (GET /fhir/metadata). */
    public function metadata(Request $request): JsonResponse
    {
        $resources = ['Patient', 'Encounter', 'Procedure', 'Observation', 'DiagnosticReport',
            'AllergyIntolerance', 'Condition', 'MedicationRequest', 'DocumentReference'];

        return response()->json([
            'resourceType' => 'CapabilityStatement',
            'status' => 'active',
            'date' => now()->toIso8601String(),
            'kind' => 'instance',
            'software' => ['name' => (string) config('brand.product'), 'version' => '1.0'],
            'implementation' => ['description' => \App\Support\Institution::displayName().' (FHIR de lectura)'],
            'fhirVersion' => '4.0.1',
            'format' => ['application/fhir+json'],
            'rest' => [[
                'mode' => 'server',
                'resource' => array_map(fn ($r) => [
                    'type' => $r,
                    'interaction' => [['code' => $r === 'Patient' ? 'read' : 'search-type']],
                    ...($r !== 'Patient' ? ['searchParam' => [['name' => 'patient', 'type' => 'reference']]] : []),
                ], $resources),
            ]],
        ], 200, ['Content-Type' => 'application/fhir+json']);
    }

    /** AllergyIntolerance: alergias registradas del paciente. */
    public function allergies(Request $request): JsonResponse
    {
        $patient = Patient::with('allergies')->findOrFail($request->integer('patient'));
        Gate::authorize('view', $patient); // IDOR: alcance a nivel de objeto
        $this->audit($request, 'AllergyIntolerance', $patient->id);

        $resources = $patient->allergies->map(fn ($a) => [
            'resourceType' => 'AllergyIntolerance',
            'id' => (string) $a->id,
            'clinicalStatus' => ['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/allergyintolerance-clinical', 'code' => 'active']]],
            'code' => ['text' => $a->substance],
            'patient' => ['reference' => "Patient/{$patient->id}"],
            'criticality' => match ($a->severity) { 'grave' => 'high', 'moderada' => 'low', default => 'unable-to-assess' },
            'reaction' => $a->reaction ? [['manifestation' => [['text' => $a->reaction]]]] : [],
        ])->all();

        return $this->bundle($resources);
    }
}
