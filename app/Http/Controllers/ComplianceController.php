<?php

namespace App\Http\Controllers;

use App\Models\ComplianceItem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Cumplimiento regulatorio (Alta Directiva COFEPRIS para establecimientos con
 * procedimientos quirúrgicos estéticos): checklist vivo con vigencias y semáforo.
 * Solo administradores (misma regla que Configuración).
 */
class ComplianceController extends Controller
{
    /** Gate `es-admin` (perfil, o rol si no tiene perfil), igual que SettingsController (B3). */
    private function authorizeAdmin(): void
    {
        abort_unless(Auth::user()?->can('es-admin'), 403);
    }

    public function store(Request $request)
    {
        $this->authorizeAdmin();
        $data = $request->validate([
            'category' => 'required|string|max:60',
            'name' => 'required|string|max:255',
            'doc_ref' => 'nullable|string|max:255',
            'expires_at' => 'nullable|date',
            'status' => 'required|in:vigente,pendiente,vencido',
            'notes' => 'nullable|string|max:1000',
        ]);

        ComplianceItem::create($data);

        return redirect()->back()->with('success', 'Requisito de cumplimiento agregado.');
    }

    public function update(Request $request, ComplianceItem $complianceItem)
    {
        $this->authorizeAdmin();
        $data = $request->validate([
            'doc_ref' => 'nullable|string|max:255',
            'expires_at' => 'nullable|date',
            'status' => 'required|in:vigente,pendiente,vencido',
            'notes' => 'nullable|string|max:1000',
        ]);

        $complianceItem->update($data);

        return redirect()->back()->with('success', 'Requisito actualizado.');
    }

    public function destroy(ComplianceItem $complianceItem)
    {
        $this->authorizeAdmin();
        $complianceItem->delete();

        return redirect()->back()->with('success', 'Requisito eliminado.');
    }
}
