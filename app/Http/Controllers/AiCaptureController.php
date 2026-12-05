<?php

namespace App\Http\Controllers;

use App\Domain\Ai\Exceptions\AiProviderException;
use App\Domain\Ai\Services\PatientIdExtractorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Endpoints de captura asistida por IA. Hoy: foto de identificación → borrador de datos del paciente.
 * Devuelve JSON (lo consume el front por fetch/axios, no es navegación Inertia). El saldo se valida
 * con el middleware 'ai.balance'.
 */
class AiCaptureController extends Controller
{
    public function scanPatientId(Request $request, PatientIdExtractorService $extractor): JsonResponse
    {
        // B6 (revisión 2026-11-23): estaba abierta a cualquier autenticado. La foto de una
        // identificación es dato personal que viaja al proveedor de IA y gasta créditos: la
        // usa solo quien puede dar de alta a la paciente (mismo criterio que el alta rápida).
        abort_unless(PatientsController::canRegisterPatients($request->user()), 403,
            'Tu puesto no da de alta pacientes.');

        $request->validate([
            // Foto del documento. HEIC/HEIF por fotos de iPhone.
            'image' => ['required', 'file', 'mimes:jpeg,jpg,png,webp,heic,heif', 'max:10240'], // 10 MB
        ]);

        $file = $request->file('image');
        $user = Auth::user();

        try {
            $result = $extractor->extract(
                imageBase64: base64_encode((string) file_get_contents($file->getRealPath())),
                mime: $file->getMimeType() ?: 'image/jpeg',
                userId: $user?->id,
                branchId: $user?->branch_id,
            );
        } catch (AiProviderException $e) {
            return response()->json([
                'error' => 'No se pudo leer la identificación. Intenta con una foto más clara.',
                'detail' => $e->getMessage(),
            ], 422);
        }

        return response()->json($result);
    }
}
