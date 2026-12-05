<?php

namespace App\Http\Controllers;

use App\Models\FormDraft;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Autoguardado transversal de formularios (healthcare: nunca perder captura).
 * El front (composable useAutosave) hace upsert silencioso del estado del form;
 * al enviar con éxito, lo descarta. Un borrador por (usuario, form_key).
 */
class FormDraftController extends Controller
{
    /** Recuperar el borrador del usuario para un formulario (o null). */
    public function show(string $formKey)
    {
        $draft = FormDraft::where('user_id', Auth::id())
            ->where('form_key', $formKey)
            ->first();

        return response()->json([
            'payload' => $draft?->payload,
            'updated_at' => $draft?->updated_at?->toIso8601String(),
        ]);
    }

    /** Guardar/actualizar el borrador (upsert idempotente). */
    public function store(Request $request, string $formKey)
    {
        $validated = $request->validate([
            'payload' => 'required|array',
        ]);

        // Revisión de seguridad 2026-11-25: el borrador no tenía tope y PHP acepta cuerpos de
        // hasta 1.1 GB (por las subidas de documentos): cualquier sesión metía cientos de MB por
        // petición a la base. Un formulario real cabe de sobra en el tope (el navegador, además,
        // no manda más de 64 KB con `keepalive`).
        $maxKb = max(1, (int) config('subidas.borrador_max_kb', 256));
        if (strlen((string) json_encode($validated['payload'])) > $maxKb * 1024) {
            return response()->json(['message' => "El borrador pasa de {$maxKb} KB y no se guardó en el servidor (sigue en este navegador)."], 413);
        }

        FormDraft::updateOrCreate(
            ['user_id' => Auth::id(), 'form_key' => $formKey],
            ['payload' => $validated['payload']],
        );

        // Y no sin fin: se conservan los más recientes. La clave lleva el id del paciente en
        // algunos formularios, así que sin tope cada expediente abierto sumaba una fila.
        $tope = max(1, (int) config('subidas.borradores_por_usuario', 200));
        $sobran = FormDraft::where('user_id', Auth::id())->orderByDesc('updated_at')->orderByDesc('id')->skip($tope)->take(PHP_INT_MAX)->pluck('id');
        if ($sobran->isNotEmpty()) {
            FormDraft::whereIn('id', $sobran)->delete();
        }

        return response()->json(['saved' => true]);
    }

    /** Descartar el borrador (tras envío exitoso o por decisión del usuario). */
    public function destroy(string $formKey)
    {
        FormDraft::where('user_id', Auth::id())
            ->where('form_key', $formKey)
            ->delete();

        return response()->json(['deleted' => true]);
    }
}
