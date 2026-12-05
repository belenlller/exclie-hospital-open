<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Material;
use App\Models\MaterialPiece;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Piezas del instrumental reutilizable: alta, uso, ciclo por CEYE y retiro.
 *
 * Cada acción queda en bitácora porque una pieza es un activo: quién la usó,
 * cuántas veces y quién decidió retirarla son preguntas que alguien va a hacer.
 */
class MaterialPieceController extends Controller
{
    public function store(Request $request)
    {
        $validated = $request->validate([
            'material_id' => 'required|exists:materials,id',
            'code' => 'required|string|max:60|unique:material_pieces,code',
            'branch_id' => 'nullable|exists:branches,id',
            'warehouse_id' => 'nullable|exists:warehouses,id',
            'acquired_at' => 'nullable|date|before_or_equal:today',
            'acquisition_cost' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:500',
        ], [
            'code.unique' => 'Ya existe una pieza con ese código. Cada pieza se identifica una sola vez.',
        ]);
        // Revisión 2026-11-25: la pieza nace en una unidad en alcance.
        \App\Support\UnitScope::autorizar($validated['branch_id'] ?? null);

        $validated['code'] = trim($validated['code']);
        $material = Material::findOrFail($validated['material_id']);

        // Una gasa no es una pieza: obligar a registrarlas individualmente haría el
        // inventario inusable, y el tipo del producto ya lo dice.
        if (! $material->llevaPiezas()) {
            return redirect()->back()->withErrors([
                'material_id' => 'Solo el instrumental reutilizable se registra pieza por pieza. '
                    .'Si este producto sí se reutiliza, cambia antes su tipo de uso en el catálogo.',
            ]);
        }

        $piece = MaterialPiece::create([
            ...$validated,
            'branch_id' => $validated['branch_id'] ?? $request->user()?->branch_id,
            'status' => 'disponible',
        ]);

        $this->bitacora($request, 'MATERIAL_PIECE_CREATE', "Pieza {$piece->code} dada de alta ({$material->name})");

        return redirect()->back()->with('success', "Pieza {$piece->code} registrada.");
    }

    /** Registrar que la pieza se usó en un procedimiento. */
    public function use(Request $request, int $id)
    {
        $piece = MaterialPiece::with('material')->findOrFail($id);
        \App\Support\UnitScope::autorizar($piece->branch_id);
        abort_if($piece->estaRetirada(), 422, 'Esta pieza ya fue retirada del inventario.');

        $agotadaAntes = $piece->agotada();
        $piece->registrarUso();

        // AVISA, NO BLOQUEA — misma regla que el consumo de producto caducado:
        // frenar un procedimiento por un contador mal capturado es peor que el
        // riesgo que evita. Pero queda en bitácora, que es lo que se audita.
        if ($agotadaAntes) {
            $this->bitacora($request, 'MATERIAL_PIECE_OVERUSE',
                "⚠ Uso de pieza AGOTADA {$piece->code}: lleva {$piece->uses_count} de "
                .($piece->material?->max_uses ?? '?').' usos');

            return redirect()->back()->with('success',
                "⚠ ATENCIÓN: la pieza {$piece->code} ya había llegado a su límite de usos. "
                .'Se registró el uso y quedó en bitácora; conviene retirarla.');
        }

        $this->bitacora($request, 'MATERIAL_PIECE_USE', "Uso de pieza {$piece->code} ({$piece->uses_count} acumulados)");

        $restantes = $piece->usosRestantes();

        return redirect()->back()->with('success', $restantes !== null
            ? "Uso registrado. A la pieza {$piece->code} le quedan {$restantes} usos."
            : "Uso registrado en la pieza {$piece->code}.");
    }

    /** Mover la pieza entre piso y CEYE. */
    public function move(Request $request, int $id)
    {
        $piece = MaterialPiece::findOrFail($id);
        \App\Support\UnitScope::autorizar($piece->branch_id);
        abort_if($piece->estaRetirada(), 422, 'Esta pieza ya fue retirada del inventario.');

        $validated = $request->validate(['destino' => 'required|in:ceye,disponible']);

        if ($validated['destino'] === 'ceye') {
            $piece->enviarACeye();
            $mensaje = "Pieza {$piece->code} enviada a CEYE.";
        } else {
            // El ciclo de autoclave se cuenta aparte de los usos: una pieza puede
            // esterilizarse sin haberse usado.
            $piece->regresarDeCeye();
            $mensaje = "Pieza {$piece->code} de vuelta en piso ({$piece->cycles_count} ciclos).";
        }

        $this->bitacora($request, 'MATERIAL_PIECE_MOVE', $mensaje);

        return redirect()->back()->with('success', $mensaje);
    }

    /** Sacarla del inventario para siempre — sin borrarla. */
    public function retire(Request $request, int $id)
    {
        $piece = MaterialPiece::findOrFail($id);
        \App\Support\UnitScope::autorizar($piece->branch_id);
        abort_if($piece->estaRetirada(), 422, 'Esta pieza ya estaba retirada.');

        // Retirar exige decir por qué: sin motivo, el histórico de vida útil real
        // no sirve para nada (¿se agotó, se dañó, se perdió?).
        $validated = $request->validate([
            'motivo' => 'required|string|min:5|max:255',
        ], [
            'motivo.required' => 'Escribe por qué se retira la pieza.',
            'motivo.min' => 'Escribe por qué se retira la pieza (al menos 5 caracteres).',
        ]);

        $piece->retirar(trim($validated['motivo']));

        $this->bitacora($request, 'MATERIAL_PIECE_RETIRE',
            "Pieza {$piece->code} RETIRADA tras {$piece->uses_count} usos y {$piece->cycles_count} ciclos: {$piece->retired_reason}");

        return redirect()->back()->with('success', "Pieza {$piece->code} retirada del inventario.");
    }

    private function bitacora(Request $request, string $accion, string $descripcion): void
    {
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => $accion,
            'description' => $descripcion,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
