<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\MaterialPiece;
use App\Models\SterilizationLoad;
use App\Models\Study;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * CEYE: cargas de esterilización con indicadores y trazabilidad carga→estudio
 * y carga→pieza de instrumental.
 */
class CeyeController extends Controller
{
    /** La carga, si su almacén es de la unidad en alcance (revisión 2026-11-25). */
    private function cargaEnAlcance(int $id): SterilizationLoad
    {
        $load = SterilizationLoad::with('warehouse:id,branch_id')->findOrFail($id);
        \App\Support\UnitScope::autorizar($load->warehouse?->branch_id);

        return $load;
    }

    public function storeLoad(Request $request)
    {
        $validated = $request->validate([
            'warehouse_id' => 'required|exists:warehouses,id',
            'autoclave' => 'nullable|string|max:100',
            'cycle_number' => 'nullable|string|max:50',
            'load_date' => 'required|date',
            'notes' => 'nullable|string',
        ]);
        // Revisión 2026-11-25: la carga se registra en un almacén (CEYE) de la unidad en alcance.
        \App\Support\UnitScope::autorizar(\App\Models\Warehouse::whereKey($validated['warehouse_id'])->value('branch_id'));

        SterilizationLoad::create([
            ...$validated,
            'load_date' => Carbon::parse($validated['load_date']),
            'status' => 'pendiente',
            'created_by' => Auth::id(),
        ]);

        return redirect()->back()->with('success', 'Carga de esterilización registrada.');
    }

    /** Resultado de los indicadores → estado de la carga. */
    public function setStatus(Request $request, int $id)
    {
        $load = $this->cargaEnAlcance($id);

        // Revisión 2026-11-25: el resultado de los indicadores se registra UNA vez. Antes se podía
        // volver a capturar: una carga NO CONFORME pasaba a «conforme» y sus charolas quedaban
        // otra vez «disponibles» como estériles. Si el resultado se capturó mal, se reprocesa en
        // una carga nueva (lo mismo que ya exige ligar una charola a una carga con resultado).
        if ($load->status !== 'pendiente') {
            return redirect()->back()->withErrors([
                'status' => "La carga #{$load->id} ya tiene resultado ({$load->status}): no se cambia. Reprocese el material en una carga nueva.",
            ]);
        }

        $validated = $request->validate([
            'chemical_indicator' => 'required|boolean',
            'biological_indicator' => 'required|boolean',
        ]);

        $status = ($validated['chemical_indicator'] && $validated['biological_indicator'])
            ? 'conforme' : 'no_conforme';

        $load->update([...$validated, 'status' => $status]);

        // Charolas de la carga (19-oct): conforme → estériles y disponibles (recuerdan con qué
        // carga salieron); no conforme → regresan a «por esterilizar».
        $charolas = $load->trays()->get();
        foreach ($charolas as $tray) {
            $tray->update($status === 'conforme'
                ? ['status' => 'disponible', 'last_sterilization_load_id' => $load->id]
                : ['status' => 'por_esterilizar']);
        }
        $codigos = trim($load->pieces()->pluck('code')->merge($charolas->pluck('code'))->implode(', '));

        // Una carga NO CONFORME tiene que decir QUÉ instrumental reprocesar, no
        // solo a qué pacientes contactar: las piezas y charolas ligadas quedan en la bitácora.

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'CEYE_LOAD_STATUS',
            'description' => "Carga de esterilización #{$load->id} → {$status}"
                . ($status === 'no_conforme' ? ' (REVISAR procedimientos ligados)' : '')
                . ($status === 'no_conforme' && $codigos !== '' ? " · REPROCESAR piezas: {$codigos}" : ''),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', $status === 'conforme'
            ? 'Carga marcada como conforme.'
            : 'Carga NO conforme: revisa los procedimientos ligados a esta carga'
                . ($codigos !== '' ? " y reprocesa las piezas {$codigos}." : '.'));
    }

    /**
     * Registrar qué pieza de instrumental iba dentro de la carga. Sin esto, una
     * carga NO CONFORME no dice qué reprocesar. No cuenta el ciclo: el ciclo se
     * cuenta cuando la pieza regresa del CEYE (MaterialPieceController::move),
     * para no contarlo dos veces.
     */
    public function linkPiece(Request $request, int $id)
    {
        $load = $this->cargaEnAlcance($id);
        $validated = $request->validate(['code' => 'required|string|max:60']);

        $piece = MaterialPiece::where('code', trim($validated['code']))->first();

        if (! $piece) {
            return redirect()->back()->withErrors(['code' => "No existe una pieza con el código {$validated['code']}."]);
        }
        if ($piece->estaRetirada()) {
            return redirect()->back()->withErrors(['code' => "La pieza {$piece->code} está retirada: no entra a esterilizar."]);
        }

        $load->pieces()->syncWithoutDetaching([$piece->id]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'CEYE_LOAD_PIECE',
            'description' => "Pieza {$piece->code} registrada en la carga de esterilización #{$load->id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', "Pieza {$piece->code} registrada en la carga #{$load->id}.");
    }

    /** Meter una CHAROLA completa a la carga (19-oct): un código en vez de pieza por pieza. */
    public function linkTray(Request $request, int $id)
    {
        $load = $this->cargaEnAlcance($id);
        $validated = $request->validate(['code' => 'required|string|max:40']);
        $tray = \App\Models\SurgicalTray::where('code', strtoupper(trim($validated['code'])))->first();

        if (! $tray) {
            return redirect()->back()->withErrors(['code' => "No existe una charola con el código {$validated['code']}."]);
        }
        if (! $tray->active) {
            return redirect()->back()->withErrors(['code' => "La charola {$tray->code} está dada de baja."]);
        }
        if ($tray->status === 'en_uso') {
            return redirect()->back()->withErrors(['code' => "La charola {$tray->code} sigue en uso en una cirugía: se esteriliza cuando terminen el procedimiento."]);
        }
        if ($load->status !== 'pendiente') {
            return redirect()->back()->withErrors(['code' => 'Esa carga ya tiene resultado: registra la charola en una carga nueva.']);
        }

        $load->trays()->syncWithoutDetaching([$tray->id]);
        $tray->update(['status' => 'en_esterilizacion']);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'CEYE_LOAD_TRAY',
            'description' => "Charola {$tray->code} registrada en la carga de esterilización #{$load->id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', "Charola {$tray->code} en la carga #{$load->id}.");
    }

    /** Ligar la carga a un procedimiento (trazabilidad instrumental→paciente). */
    public function linkStudy(Request $request, int $id)
    {
        $load = $this->cargaEnAlcance($id);
        $validated = $request->validate(['study_id' => 'required|integer|exists:studies,id']);

        $study = Study::findOrFail($validated['study_id']);
        \App\Support\UnitScope::autorizar($study->branch_id, 'Ese procedimiento es de otra unidad.');
        $load->studies()->syncWithoutDetaching([$study->id]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'CEYE_LOAD_LINK',
            'study_id' => $study->id,
            'patient_id' => $study->patient_id,
            'description' => "Carga de esterilización #{$load->id} ligada al procedimiento #{$study->id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', "Carga ligada al procedimiento #{$study->id}.");
    }
}
