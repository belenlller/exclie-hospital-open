<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\ClinicalFile;
use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\Study;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

/**
 * Gestión de estudios de laboratorio/gabinete del procedimiento (NOM-026):
 * solicitud, carga documental de resultados externos (clinical_files) y captura
 * de valores clave con alerta de anormales. Todo acceso queda en audit_log.
 */
class LabOrderController extends Controller
{
    /** Crear solicitud de estudios (con renglones del catálogo y/u otros). */
    public function store(Request $request, int $studyId)
    {
        $study = Study::findOrFail($studyId);
        // Candado de objeto (revisión 2026-11-23): solo en el procedimiento que se alcanza a ver.
        Gate::authorize('view', $study);

        $validated = $request->validate([
            'tests' => 'required|array|min:1',           // llaves del catálogo
            'tests.*' => 'string|in:' . implode(',', array_keys(LabOrder::TESTS)),
            'other_name' => 'nullable|string|max:255',   // nombre si viene 'otro'
            'notes' => 'nullable|string',
        ]);

        DB::transaction(function () use ($study, $validated, $request) {
            $order = LabOrder::create([
                'study_id' => $study->id,
                'patient_id' => $study->patient_id,
                'ordered_by' => Auth::id(),
                'notes' => $validated['notes'] ?? null,
            ]);

            foreach (array_unique($validated['tests']) as $key) {
                $def = LabOrder::TESTS[$key];
                $order->items()->create([
                    'test_key' => $key,
                    'test_name' => $key === 'otro' ? ($validated['other_name'] ?: 'Otro estudio') : $def['name'],
                    'loinc' => $def['loinc'],
                ]);
            }

            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'LAB_ORDER_CREATE',
                'patient_id' => $study->patient_id,
                'study_id' => $study->id,
                'description' => 'Solicitud de estudios #' . $order->id . ' (' . count($validated['tests']) . ' estudios)',
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        return redirect()->back()->with('success', 'Solicitud de estudios creada.');
    }

    /**
     * Cargar resultado de un renglón: documento (PDF/imagen → clinical_files) y/o
     * valores clave. La anormalidad se calcula SERVER-SIDE contra el rango capturado.
     */
    public function result(Request $request, LabOrderItem $item)
    {
        $order = $item->order()->with('study')->firstOrFail();
        Gate::authorize('view', $order->study);

        $validated = $request->validate([
            'file' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:20480',
            'values' => 'nullable|array',
            'values.*.label' => 'required_with:values|string|max:120',
            'values.*.value' => 'nullable|string|max:60',
            'values.*.unit' => 'nullable|string|max:30',
            'values.*.ref_low' => 'nullable|numeric',
            'values.*.ref_high' => 'nullable|numeric',
        ]);

        $fileId = $item->clinical_file_id;
        if ($request->hasFile('file')) {
            $path = $request->file('file')->store('lab-results', config('filesystems.uploads_disk'));
            $file = ClinicalFile::create([
                'patient_id' => $order->patient_id,
                'study_id' => $order->study_id,
                'uploaded_by' => Auth::id(),
                'kind' => 'laboratorio',
                'title' => $item->test_name . ' — resultado',
                'file_path' => $path,
                'mime' => $request->file('file')->getClientMimeType(),
                'size' => $request->file('file')->getSize(),
            ]);
            $fileId = $file->id;
        }

        // Bandera de anormalidad: valor numérico fuera del rango de referencia capturado.
        $values = collect($validated['values'] ?? [])->map(function ($v) {
            $num = is_numeric(str_replace(',', '.', (string) ($v['value'] ?? ''))) ? (float) str_replace(',', '.', $v['value']) : null;
            $v['abnormal'] = $num !== null && (
                (isset($v['ref_low']) && $v['ref_low'] !== null && $num < (float) $v['ref_low']) ||
                (isset($v['ref_high']) && $v['ref_high'] !== null && $num > (float) $v['ref_high'])
            );

            return $v;
        })->values()->all();

        if (! $fileId && ! count($values)) {
            return redirect()->back()->withErrors(['error' => 'Adjunta el documento del resultado o captura valores.']);
        }

        $item->update([
            'clinical_file_id' => $fileId,
            'values' => count($values) ? $values : $item->values,
            'has_abnormal' => collect($values)->contains('abnormal', true) ?: $item->has_abnormal,
            'status' => 'cargado',
            'resulted_at' => $item->resulted_at ?? Carbon::now(),
        ]);
        $order->refreshStatus();

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'LAB_RESULT_UPLOAD',
            'patient_id' => $order->patient_id,
            'study_id' => $order->study_id,
            'description' => "Resultado cargado: {$item->test_name}" . ($item->has_abnormal ? ' (VALORES ANORMALES)' : ''),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Resultado cargado.');
    }

    /** Eliminar una solicitud completa (sin resultados cargados). */
    public function destroy(Request $request, LabOrder $labOrder)
    {
        Gate::authorize('view', $labOrder->study);

        if ($labOrder->items()->where('status', 'cargado')->exists()) {
            return redirect()->back()->withErrors(['error' => 'No se puede eliminar: ya tiene resultados cargados.']);
        }

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'LAB_ORDER_DELETE',
            'patient_id' => $labOrder->patient_id,
            'study_id' => $labOrder->study_id,
            'description' => 'Solicitud de estudios #' . $labOrder->id . ' eliminada',
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
        $labOrder->delete();

        return redirect()->back()->with('success', 'Solicitud eliminada.');
    }

    /** Impreso de la solicitud de estudios (orden para el paciente/laboratorio). */
    public function print(Request $request, LabOrder $labOrder)
    {
        $labOrder->load(['items', 'orderer:id,name', 'study.patient', 'study.doctor', 'study.surgery.surgeon']);
        // IDOR: la orden hereda la autorización de su procedimiento.
        \Illuminate\Support\Facades\Gate::authorize('view', $labOrder->study);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'LAB_ORDER_PRINT',
            'patient_id' => $labOrder->patient_id,
            'study_id' => $labOrder->study_id,
            'description' => 'Impresión de solicitud de estudios #' . $labOrder->id,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return view('print.procedure.lab-order', [
            'study' => $labOrder->study,
            'order' => $labOrder,
        ]);
    }
}
