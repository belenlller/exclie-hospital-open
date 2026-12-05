<?php

namespace App\Http\Controllers;

use App\Domain\Ai\Exceptions\AiProviderException;
use App\Domain\Ai\Services\FormDictationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Dictado inteligente genérico disponible en CUALQUIER formulario del sistema. El front manda el
 * audio + el esquema de campos de la sección; la IA reparte el contenido dictado entre esos campos.
 * Devuelve JSON (lo consume el componente SmartDictateButton por fetch). Saldo por 'ai.balance'.
 */
class AiDictationController extends Controller
{
    /**
     * B6 (revisión 2026-11-23): quién puede dictar. Estaba abierto a cualquier autenticado con
     * saldo, y el dictado manda audio con datos de pacientes al proveedor de IA. El botón vive
     * en Procedimientos, Urgencias, Banco de Sangre y la captura de resultados: dicta quien
     * puede ESCRIBIR en alguna de esas pantallas. En Procedimientos ver la estación no basta
     * (la dependencia la ve en solo lectura): hace falta además el permiso de editar o el de
     * escribir notas o diagnósticos.
     */
    public static function canDictate(?\App\Models\User $user): bool
    {
        if (! $user) {
            return false;
        }

        return ($user->can('ver-interpretaciones') && $user->can('editar'))
            || $user->can('escribir-nota-clinica')
            || $user->can('escribir-interpretacion')
            || $user->can('ver-urgencias')
            || $user->can('gestionar-banco-sangre')
            || $user->can('capturar-resultado');
    }

    public function dictateForm(Request $request, FormDictationService $service): JsonResponse
    {
        abort_unless(self::canDictate($request->user()), 403, 'Tu puesto no captura en ninguna pantalla con dictado.');

        $data = $request->validate([
            'audio' => ['required', 'file', 'max:25600'], // 25 MB ~ 10 min webm/opus
            'fields' => ['required', 'array', 'min:1'],
            'fields.*.key' => ['required', 'string', 'max:100'],
            'fields.*.label' => ['required', 'string', 'max:200'],
            'fields.*.type' => ['nullable', 'string', 'in:text,textarea,number,date,list'],
            'fields.*.hint' => ['nullable', 'string', 'max:300'],
            // type=list: renglones repetibles (soluciones, medicamentos); item_fields declara
            // las columnas de cada renglón.
            'fields.*.item_fields' => ['nullable', 'array', 'max:20'],
            'fields.*.item_fields.*.key' => ['required', 'string', 'max:100'],
            'fields.*.item_fields.*.label' => ['required', 'string', 'max:200'],
            'fields.*.item_fields.*.type' => ['nullable', 'string', 'in:text,textarea,number,date'],
            'context' => ['nullable', 'string', 'max:500'],
        ]);

        $audio = $request->file('audio');
        $user = Auth::user();

        try {
            $result = $service->dictateForm(
                audioBinary: (string) file_get_contents($audio->getRealPath()),
                mime: $audio->getMimeType() ?: 'audio/webm',
                fields: $data['fields'],
                context: $data['context'] ?? null,
                userId: $user?->id,
                branchId: $user?->branch_id,
            );
        } catch (AiProviderException $e) {
            return response()->json(['error' => $e->getMessage()], $e->getCode() ?: 502);
        }

        return response()->json($result);
    }
}
