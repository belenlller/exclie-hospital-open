<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\ClinicalNote;
use App\Models\MedicalOrder;
use App\Models\NursingDevice;
use App\Models\NursingKardex;
use App\Models\NursingRecord;
use App\Models\NursingSolution;
use App\Models\Study;
use App\Services\Nursing\NursingChartService;
use App\Support\Clinical\NoteSchema;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * Impresos de los formatos de enfermería, historia clínica e indicaciones que el papel de la
 * clínica tiene y el sistema no imprimía (F3c, p. 8-26). Mismo membrete (`print.layout`),
 * misma regla que `ProcedureDocumentController`: control de objeto (`StudyPolicy`) + acceso
 * a PHI auditado, y sin captura sale el FORMATO EN BLANCO para llenarse a mano.
 *
 * Vive en su propio controlador para no crecer más el de documentos del procedimiento; las
 * rutas cuelgan del mismo grupo `proc.print.*` con la guardia `view:` de su pestaña.
 */
class ClinicalFormPrintController extends Controller
{
    private function study(int $id, string $action): Study
    {
        $study = Study::with(['patient', 'doctor', 'studyTypes'])->findOrFail($id);
        Gate::authorize('view', $study);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => $action,
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'model_type' => Study::class,
            'model_id' => $study->id,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);

        return $study;
    }

    /**
     * Historia clínica (p. 8-9). La del procedimiento; si no tiene, la vigente del paciente
     * (la historia es del paciente, puede venir del Expediente o de otra cirugía).
     */
    public function clinicalHistory(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_CLINICAL_HISTORY_PDF');
        $note = ClinicalNote::with('author')->where('type', 'historia_clinica')->where('is_current', true)
            ->where('study_id', $id)->latest('id')->first()
            ?? ClinicalNote::with('author')->where('type', 'historia_clinica')->where('is_current', true)
                ->where('patient_id', $study->patient_id)->latest('id')->first();

        return view('print.procedure.clinical-history', [
            'study' => $study,
            'patient' => $study->patient,
            'note' => $note,
            'schema' => NoteSchema::fields('historia_clinica'),
            'isBlank' => ! $note,
        ]);
    }

    /** Registro Clínico de Enfermería (p. 12): una hoja por día clínico con datos. */
    public function nursingChart(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_NURSING_CHART_PDF');
        $study->loadMissing(['currentBedAssignment.bed']);
        $sheets = NursingChartService::sheets($id);
        $devices = NursingDevice::where('study_id', $id)->orderBy('id')->get();
        $solutions = NursingSolution::where('study_id', $id)->orderBy('started_at')->orderBy('id')->get();
        $kardex = NursingKardex::with('meds')->where('study_id', $id)->first();
        $observations = NursingRecord::with('nurse:id,name')->where('study_id', $id)
            ->whereNotNull('observations')->orderBy('created_at')->get();

        $isBlank = ! $sheets && $devices->isEmpty() && $solutions->isEmpty();

        return view('print.procedure.nursing-chart', compact('study', 'sheets', 'devices', 'solutions', 'kardex', 'observations', 'isBlank'));
    }

    /** Registro de Procedimiento Trans-operatorio (p. 14). */
    public function transoperative(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_TRANSOP_NURSING_PDF');
        $study->loadMissing(['surgery.surgeon', 'surgery.anesthesiologist', 'surgery.assistantSurgeon',
            'surgery.secondAssistantSurgeon', 'surgery.instrumentista', 'surgery.circulante',
            'surgicalNote.surgeonRef', 'surgicalNote.anesthesiologistRef', 'surgicalNote.assistantSurgeon', 'surgicalNote.secondAssistantSurgeon',
            'surgicalNote.instrumentista', 'surgicalNote.circulante']);
        $records = NursingRecord::with('nurse:id,name')->where('study_id', $id)->orderBy('created_at')->get()
            ->filter(fn ($rec) => NoteSchema::hasContent($rec->intraop ?? []))->values();

        return view('print.procedure.transoperative-nursing', [
            'study' => $study, 'records' => $records, 'isBlank' => $records->isEmpty(),
        ]);
    }

    /** Registro de Enfermería en Corta Estancia + time-out (p. 18). */
    public function shortStay(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_SHORT_STAY_NURSING_PDF');
        $study->loadMissing(['patient.allergies', 'admissionRecord', 'surgery.surgeon']);
        $records = NursingRecord::with('nurse:id,name')->where('study_id', $id)->orderBy('created_at')->get()
            ->filter(fn ($rec) => NoteSchema::hasContent($rec->short_stay ?? []))->values();
        $diagnoses = $study->diagnoses()->get();

        return view('print.procedure.short-stay-nursing', [
            'study' => $study, 'records' => $records, 'diagnoses' => $diagnoses, 'isBlank' => $records->isEmpty(),
        ]);
    }

    /** Hoja de Indicaciones médicas (p. 25): todas, incluidas las suspendidas (tachadas). */
    public function medicalOrders(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_MEDICAL_ORDERS_PDF');
        $orders = MedicalOrder::with(['acknowledger:id,name', 'applier:id,name', 'suspender:id,name'])
            ->where('study_id', $id)->orderBy('ordered_at')->orderBy('id')->get();

        return view('print.procedure.medical-orders', [
            'study' => $study, 'orders' => $orders, 'isBlank' => $orders->isEmpty(),
        ]);
    }
}
