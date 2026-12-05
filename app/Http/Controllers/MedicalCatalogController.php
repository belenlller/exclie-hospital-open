<?php

namespace App\Http\Controllers;

use App\Models\MedicalCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Buscador y alta de diagnósticos CIE-10 / CIE-11 + PERSONAL (ad-hoc del médico).
 * Sirve al componente DiagnosisManager de las interpretaciones.
 */
class MedicalCatalogController extends Controller
{
    public function search(Request $request)
    {
        $data = $request->validate([
            'q' => 'required|string|min:2',
            'type' => 'nullable|in:CIE10,CIE11,PERSONAL,ALL',
            'limit' => 'nullable|integer|min:1|max:50',
        ]);
        $term = trim($data['q']);
        $type = $data['type'] ?? 'ALL';
        $limit = $data['limit'] ?? 25;
        $uid = Auth::id();

        $results = MedicalCatalog::query()
            ->where(function ($q) use ($term) {
                $q->where('code', 'like', $term.'%')
                    ->orWhere('description', 'like', '%'.$term.'%');
            })
            ->when($type !== 'ALL', fn ($q) => $q->where('type', $type))
            // Revisión 2026-11-25: con type=PERSONAL salían los diagnósticos personales de TODOS
            // los médicos (texto libre que escribió otro). Los personales son solo de quien busca.
            ->when($type === 'PERSONAL', fn ($q) => $q->where('user_id', $uid))
            ->when($type === 'ALL', fn ($q) => $q->where(function ($w) use ($uid) {
                $w->whereIn('type', ['CIE10', 'CIE11'])
                    ->orWhere(fn ($p) => $p->where('type', 'PERSONAL')->where('user_id', $uid));
            }))
            // 1.º las coincidencias por código (búsqueda tipo "G44"); 2.º AGRUPADAS por sistema
            // (personales del médico → CIE-10 → CIE-11) para que no aparezcan intercaladas; 3.º por código.
            ->orderByRaw('CASE WHEN code LIKE ? THEN 0 ELSE 1 END', [$term.'%'])
            ->orderByRaw("CASE type WHEN 'PERSONAL' THEN 0 WHEN 'CIE10' THEN 1 WHEN 'CIE11' THEN 2 ELSE 3 END")
            ->orderBy('code')
            ->limit($limit)
            ->get(['id', 'code', 'description', 'type']);

        return response()->json(['results' => $results]);
    }

    /** Crea un diagnóstico PERSONAL del médico (cuando no existe en CIE). */
    public function store(Request $request)
    {
        $data = $request->validate([
            'description' => 'required|string|max:255',
            'code' => 'nullable|string|max:50',
        ]);

        $catalog = MedicalCatalog::create([
            'description' => $data['description'],
            'code' => $data['code'] ?? 'PERS-'.substr(md5($data['description'].Auth::id()), 0, 10),
            'type' => 'PERSONAL',
            'user_id' => Auth::id(),
        ]);

        return response()->json(['catalog' => $catalog->only(['id', 'code', 'description', 'type'])], 201);
    }
}
