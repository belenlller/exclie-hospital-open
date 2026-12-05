<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Implant;
use App\Models\Study;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * Trazabilidad de implantes/prótesis del procedimiento (serie/lote/caducidad).
 * Acceso/alta/baja auditados (PHI + tecnovigilancia). Vinculado al estudio (expediente).
 */
class ImplantController extends Controller
{
    public function index(Study $study)
    {
        // Candado de objeto (revisión 2026-11-23): solo en el procedimiento que se alcanza a ver.
        Gate::authorize('view', $study);
        $implants = $study->implants()->get()->map(fn (Implant $i) => [
            'id' => $i->id,
            'description' => $i->description,
            'brand' => $i->brand,
            'model' => $i->model,
            'serial_number' => $i->serial_number,
            'lot_number' => $i->lot_number,
            'expiry_date' => optional($i->expiry_date)->format('d/m/Y'),
            'laterality' => $i->laterality,
            'quantity' => $i->quantity,
            'notes' => $i->notes,
        ]);

        return response()->json(['implants' => $implants]);
    }

    public function store(Request $request, Study $study)
    {
        Gate::authorize('view', $study);
        $data = $request->validate([
            'description' => 'required|string|max:255',
            'brand' => 'nullable|string|max:120',
            'model' => 'nullable|string|max:120',
            'serial_number' => 'nullable|string|max:120',
            'lot_number' => 'nullable|string|max:120',
            // Trazabilidad regulatoria del dispositivo (UDI/tecnovigilancia).
            'udi' => 'nullable|string|max:255',
            'surface' => 'nullable|in:lisa,microtexturizada,texturizada',
            'plane' => 'nullable|in:subglandular,subfascial,dual,submuscular,na',
            'volume_cc' => 'nullable|integer|min:1|max:2000',
            'access_route' => 'nullable|in:surco,periareolar,axilar,na',
            'warranty_ref' => 'nullable|string|max:255',
            'expiry_date' => 'nullable|date',
            'laterality' => 'nullable|in:izquierdo,derecho,bilateral,na',
            'quantity' => 'required|integer|min:1',
            'notes' => 'nullable|string|max:500',
        ]);

        $implant = $study->implants()->create($data + [
            'patient_id' => $study->patient_id,
            'registered_by' => Auth::id(),
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'IMPLANT_REGISTER',
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'description' => "Implante '{$implant->description}' (serie {$implant->serial_number}, lote {$implant->lot_number}) registrado en el procedimiento #{$study->id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return back()->with('success', 'Implante registrado.');
    }

    public function destroy(Request $request, Implant $implant)
    {
        Gate::authorize('view', $implant->study);
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'IMPLANT_DELETE',
            'patient_id' => $implant->patient_id,
            'study_id' => $implant->study_id,
            'description' => "Implante #{$implant->id} eliminado del procedimiento #{$implant->study_id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        $implant->delete();

        return back()->with('success', 'Implante eliminado.');
    }

    /** Marca la tarjeta de implante como entregada a la paciente (trazabilidad + bitácora). */
    public function cardDelivered(\App\Models\Implant $implant)
    {
        Gate::authorize('view', $implant->study);
        $implant->update(['card_delivered_at' => now()]);

        \App\Models\AuditLog::create([
            'user_id' => \Illuminate\Support\Facades\Auth::id(),
            'action' => 'IMPLANT_CARD_DELIVERED',
            'patient_id' => $implant->patient_id,
            'study_id' => $implant->study_id,
            'model_type' => \App\Models\Implant::class,
            'model_id' => $implant->id,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Tarjeta de implante marcada como entregada.');
    }
}
