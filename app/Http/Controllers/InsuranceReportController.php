<?php

namespace App\Http\Controllers;

use App\Domain\Ai\Exceptions\AiProviderException;
use App\Domain\Ai\Services\InsuranceReportService;
use App\Models\Study;
use App\Models\StudyInsuranceReport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Informes médicos para aseguradoras: el médico dicta viendo el PDF oficial de la aseguradora al
 * lado (pantalla dividida), en vez de partir de una consulta ya capturada — aquí Study es el
 * procedimiento quirúrgico, no hay SOAP previo que reutilizar.
 */
class InsuranceReportController extends Controller
{
    public function index(Study $study, InsuranceReportService $service): Response
    {
        // IDOR: control a nivel de objeto (sucursal / médico asignado).
        \Illuminate\Support\Facades\Gate::authorize('view', $study);
        $study->load(['patient', 'payer:id,name,category', 'doctor:id,name']);

        return Inertia::render('InsuranceReports', [
            'study' => $study,
            'templates' => $service->availableTemplates(),
            'reports' => StudyInsuranceReport::where('study_id', $study->id)
                ->latest()->get(),
        ]);
    }

    /** Sirve el PDF en blanco de la aseguradora para el panel izquierdo. */
    public function templatePdf(string $aseguradoraKey)
    {
        $path = InsuranceReportService::templatesPath().'/'.basename($aseguradoraKey).'.pdf';
        abort_unless(file_exists($path), 404);

        return response()->file($path, ['Content-Type' => 'application/pdf']);
    }

    public function dictate(Request $request, Study $study, InsuranceReportService $service)
    {
        // Candado de objeto (revisión 2026-11-23): el dictado manda datos del paciente a la IA.
        \Illuminate\Support\Facades\Gate::authorize('view', $study);

        $data = $request->validate([
            'audio' => 'required|file|max:25600',
            'aseguradora_key' => 'required|string',
        ]);

        $user = Auth::user();

        try {
            $result = $service->dictateFields(
                audioBinary: file_get_contents($request->file('audio')->getRealPath()),
                mime: $request->file('audio')->getMimeType() ?: 'audio/webm',
                aseguradoraKey: $data['aseguradora_key'],
                study: $study,
                userId: $user->id,
                branchId: $user->branch_id ?? null,
            );
        } catch (AiProviderException $e) {
            return response()->json(['error' => $e->getMessage()], $e->getCode() ?: 502);
        }

        return response()->json($result);
    }

    public function generate(Request $request, Study $study, InsuranceReportService $service)
    {
        \Illuminate\Support\Facades\Gate::authorize('view', $study);

        $data = $request->validate([
            'aseguradora_key' => 'required|string',
            'fields' => 'required|array',
            'fields_total' => 'nullable|integer',
            'ai_model' => 'nullable|string',
            'input_tokens' => 'nullable|integer',
            'output_tokens' => 'nullable|integer',
        ]);

        try {
            $relativePath = $service->fillPdf($data['aseguradora_key'], $data['fields'], $study->id);
        } catch (AiProviderException $e) {
            return response()->json(['error' => $e->getMessage()], $e->getCode() ?: 500);
        }

        $report = StudyInsuranceReport::create([
            'study_id' => $study->id,
            'user_id' => Auth::id(),
            'aseguradora_key' => $data['aseguradora_key'],
            'aseguradora_name' => $data['aseguradora_key'],
            'pdf_path' => $relativePath,
            'pdf_filename' => basename($relativePath),
            'fields_total' => $data['fields_total'] ?? count($data['fields']),
            'fields_filled' => count($data['fields']),
            'ai_model' => $data['ai_model'] ?? null,
            'input_tokens' => $data['input_tokens'] ?? 0,
            'output_tokens' => $data['output_tokens'] ?? 0,
            'mapped_fields' => $data['fields'],
        ]);

        return response()->json(['report' => $report]);
    }

    public function download(StudyInsuranceReport $report)
    {
        // IDOR: el informe hereda la autorización de su procedimiento.
        \Illuminate\Support\Facades\Gate::authorize('view', $report->study);
        // el PDF vive en el disco de uploads; los generados antes del cambio quedaron
        // en el disco local del contenedor (respaldo mientras existan).
        $disk = Storage::disk(InsuranceReportService::uploadsDisk());
        $key = InsuranceReportService::diskKey($report->pdf_path);
        if ($disk->exists($key)) {
            return $disk->download($key, $report->pdf_filename);
        }

        $path = storage_path('app/private/informes/'.$report->pdf_path);
        abort_unless(file_exists($path), 404);

        return response()->download($path, $report->pdf_filename);
    }
}
