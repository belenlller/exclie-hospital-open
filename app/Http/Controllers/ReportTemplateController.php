<?php

namespace App\Http\Controllers;

use App\Models\ReportTemplate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Plantillas de reporte de interpretación: globales institucionales + personales del médico.
 * Se cargan/guardan desde la pestaña Interpretación.
 */
class ReportTemplateController extends Controller
{
    /** Plantillas disponibles para el médico (globales + propias), opcionalmente por tipo de estudio. */
    public function index(Request $request)
    {
        $studyTypeId = $request->integer('study_type_id') ?: null;

        $templates = ReportTemplate::where('active', true)
            ->where(function ($q) {
                $q->where('scope', 'global')
                    ->orWhere(fn ($p) => $p->where('scope', 'personal')->where('user_id', Auth::id()));
            })
            // Las del tipo de estudio primero; las generales (sin tipo) también aplican.
            ->orderByRaw('CASE WHEN study_type_id = ? THEN 0 WHEN study_type_id IS NULL THEN 1 ELSE 2 END', [$studyTypeId])
            ->orderBy('scope')
            ->orderBy('name')
            ->get(['id', 'name', 'scope', 'study_type_id', 'tecnica', 'body', 'impresion']);

        return response()->json(['templates' => $templates]);
    }

    /** Guarda una plantilla (personal por defecto; global solo admin). */
    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'scope' => 'nullable|in:global,personal',
            'study_type_id' => 'nullable|exists:study_types,id',
            'tecnica' => 'nullable|string|max:20000',
            'body' => 'nullable|string|max:60000',
            'impresion' => 'nullable|string|max:20000',
        ]);

        // Revisión 2026-11-25: «global» lo decide el permiso `es-admin` (perfil Administrador),
        // no el número de rol del enum: con perfiles, el rol 1 ya no es la fuente de verdad.
        $isAdmin = Auth::user()->can('es-admin');
        $scope = ($data['scope'] ?? 'personal') === 'global' && $isAdmin ? 'global' : 'personal';

        $template = ReportTemplate::create([
            'name' => $data['name'],
            'scope' => $scope,
            'user_id' => $scope === 'personal' ? Auth::id() : null,
            'study_type_id' => $data['study_type_id'] ?? null,
            'tecnica' => $data['tecnica'] ?? null,
            'body' => $data['body'] ?? null,
            'impresion' => $data['impresion'] ?? null,
            'active' => true,
        ]);

        return back()->with('success', 'Plantilla guardada.');
    }

    public function destroy(int $id)
    {
        $template = ReportTemplate::findOrFail($id);
        // Solo el dueño borra su plantilla personal (o administración cualquiera, con `es-admin`).
        $isAdmin = Auth::user()->can('es-admin');
        abort_unless($isAdmin || ($template->scope === 'personal' && $template->user_id === Auth::id()), 403);
        $template->delete();

        return back()->with('success', 'Plantilla eliminada.');
    }
}
