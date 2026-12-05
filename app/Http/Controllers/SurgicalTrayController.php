<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\SurgicalTray;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Charolas quirúrgicas (Inventario → Charolas, 19-oct-2026). Un código para todo el set:
 * instrumental (reutilizable) + consumibles sugeridos. El contenido lo define CEYE.
 */
class SurgicalTrayController extends Controller
{
    public function store(Request $request)
    {
        return $this->save($request, null);
    }

    public function update(Request $request, SurgicalTray $tray)
    {
        return $this->save($request, $tray);
    }

    /** Cambio manual de estado (p. ej. fuera de servicio, o devolverla a disponible). */
    public function status(Request $request, SurgicalTray $tray)
    {
        $data = $request->validate(['status' => ['required', Rule::in(array_keys(SurgicalTray::STATUSES))]]);
        $tray->update(['status' => $data['status']]);
        $this->audit($request, 'TRAY_STATUS', $tray, "Charola {$tray->code} → ".SurgicalTray::STATUSES[$data['status']]);

        return back()->with('success', "Charola {$tray->code}: ".SurgicalTray::STATUSES[$data['status']].'.');
    }

    /** Baja: con historial (cirugías o cargas) se retira; sin él, se borra. */
    public function destroy(Request $request, SurgicalTray $tray)
    {
        if ($tray->studies()->exists() || $tray->loads()->exists()) {
            $tray->update(['active' => false, 'retired_at' => now()]);
            $this->audit($request, 'TRAY_RETIRE', $tray, "Charola {$tray->code} dada de baja (tiene historial)");

            return back()->with('success', "Charola {$tray->code} dada de baja: conserva su historial.");
        }
        $code = $tray->code;
        $tray->delete();
        $this->audit($request, 'TRAY_DELETE', null, "Charola {$code} eliminada");

        return back()->with('success', "Charola {$code} eliminada.");
    }

    private function save(Request $request, ?SurgicalTray $tray)
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:40', Rule::unique('surgical_trays', 'code')->ignore($tray?->id)],
            'name' => 'required|string|max:160',
            'description' => 'nullable|string|max:500',
            'branch_id' => 'nullable|exists:branches,id',
            'items' => 'present|array',
            'items.*.kind' => 'required|in:instrumental,consumible',
            'items.*.material_id' => 'required|exists:materials,id',
            'items.*.quantity' => 'required|numeric|min:0.01|max:9999',
        ], ['code.unique' => 'Ya existe una charola con ese código.']);

        $tray = DB::transaction(function () use ($data, $tray) {
            $attrs = [
                'code' => strtoupper(trim($data['code'])), 'name' => $data['name'],
                'description' => $data['description'] ?? null, 'branch_id' => $data['branch_id'] ?? null,
            ];
            if ($tray) {
                // Al editarla la clínica la hace suya: deja de ser ejemplo del sistema.
                $tray->update([...$attrs, 'provisional' => false]);
            } else {
                $tray = SurgicalTray::create([...$attrs, 'status' => 'por_esterilizar', 'active' => true]);
            }
            $tray->items()->delete();
            // Mismo material repetido en la misma sección: se suma.
            collect($data['items'])->groupBy(fn ($i) => $i['kind'].'|'.$i['material_id'])
                ->each(fn ($g) => $tray->items()->create([
                    'kind' => $g[0]['kind'], 'material_id' => $g[0]['material_id'], 'quantity' => $g->sum('quantity'),
                ]));

            return $tray;
        });
        $this->audit($request, 'TRAY_SAVE', $tray, "Charola {$tray->code} guardada (".count($data['items']).' renglones)');

        return back()->with('success', "Charola {$tray->code} guardada.".($tray->wasRecentlyCreated ? ' Nace «por esterilizar»: pásala por una carga de CEYE.' : ''));
    }

    private function audit(Request $request, string $action, ?SurgicalTray $tray, string $desc): void
    {
        AuditLog::create([
            'user_id' => Auth::id(), 'action' => $action, 'description' => $desc,
            'model_type' => $tray ? SurgicalTray::class : null, 'model_id' => $tray?->id,
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);
    }
}
