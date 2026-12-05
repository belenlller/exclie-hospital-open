<?php

namespace App\Services;

use App\Models\ControlledSubstanceEntry;
use App\Models\Doctor;
use App\Models\Material;
use App\Models\MaterialStock;
use App\Models\Prescription;
use App\Models\Study;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * LIBRO DE CONTROL de estupefacientes y psicotrópicos — la ÚNICA puerta por la que se asienta.
 *
 * Fracciones I, II y III del art. 226 de la Ley General de Salud (lo que ya sabe responder
 * `Material::requiresControlBook()`). Todo lo demás —fracción IV, V, VI y los productos sin
 * clasificar— no genera asiento: un libro de control con material de curación adentro es un
 * libro que nadie revisa, y esconde justo lo que debería resaltar.
 *
 * ── LAS DOS PUERTAS ──────────────────────────────────────────────────────────────────────
 *  1. `asentarReceta()` — al FINALIZAR una receta con medicamento controlado. Se asienta al
 *     finalizar y no al guardar el borrador a propósito: un borrador se edita diez veces
 *     antes de existir como documento, y diez asientos de la misma receta convertirían el
 *     libro en basura. La receta finalizada es inmutable y está sellada (NOM-004): esa es la
 *     que corresponde a un renglón.
 *  2. `asentarSalida()` — cuando el almacén DESCUENTA de verdad. La llama
 *     `MaterialConsumptionService` dentro de la misma transacción que mueve la existencia, y
 *     recibe el saldo YA calculado por el almacén. El libro no recalcula por su cuenta: si
 *     lo hiciera, tendría su propia aritmética y podría contradecir al inventario, que es
 *     exactamente el defecto que este módulo existe para no cometer.
 *
 * ── PRESCRIBIR NO ES SURTIR ──────────────────────────────────────────────────────────────
 * El asiento de prescripción NO mueve existencias (`balance_after` copia la existencia del
 * momento, sin restar). El medicamento se receta hoy y se surte —o no— después, quizá en otra
 * farmacia. Restarlo dos veces descuadraría el libro contra el almacén; no asentarlo dejaría
 * fuera del libro justo el dato que la autoridad busca (quién recetó qué, con qué cédula).
 */
class ControlledSubstanceBookService
{
    /** Por debajo de esto no hay cantidad que asentar: es ruido de coma flotante. */
    private const EPSILON = 0.001;

    /**
     * Asienta en el libro los renglones CONTROLADOS de una receta finalizada.
     *
     * Idempotente por (receta, producto): volver a llamarla —una nueva versión que repite el
     * mismo medicamento, un reintento— no duplica el renglón. Un libro con el mismo asiento
     * dos veces es un libro que no cuadra.
     *
     * @param  array<int, array<string, mixed>>  $items  renglones de la receta ya validados
     * @return array<int, ControlledSubstanceEntry>  los asientos creados en esta llamada
     */
    public function asentarReceta(Prescription $rx, array $items, ?Study $study = null): array
    {
        $study ??= $rx->study;
        $doctor = $rx->doctor_id ? Doctor::find($rx->doctor_id) : null;
        $paciente = $rx->patient;
        $branchId = $study?->branch_id;

        $creados = [];

        foreach ($items as $item) {
            $material = $this->materialControlado($item['material_id'] ?? null);
            if (! $material) {
                continue;
            }

            $cantidad = (float) ($item['quantity_num'] ?? 0);
            if ($cantidad <= self::EPSILON) {
                continue;
            }

            // Idempotencia: este producto ya tiene su renglón por esta receta.
            $yaAsentado = ControlledSubstanceEntry::where('prescription_id', $rx->id)
                ->where('material_id', $material->id)
                ->exists();
            if ($yaAsentado) {
                continue;
            }

            $creados[] = ControlledSubstanceEntry::create([
                'material_id' => $material->id,
                'branch_id' => $branchId,
                'material_name' => $material->name,
                'presentation' => $item['presentation'] ?: $material->presentation,
                'cofepris_fraction' => (int) $material->cofepris_fraction,
                'movement' => ControlledSubstanceEntry::MOV_PRESCRIPCION,
                'quantity' => round($cantidad, 2),
                // Prescribir no mueve el almacén: el saldo es el que hay, sin restar.
                'balance_after' => $this->existencia($material->id, $branchId),
                'occurred_at' => $rx->finalized_at ?: Carbon::now(),
                'patient_id' => $paciente?->id,
                'patient_name' => $paciente?->full_name ?? trim((string) $paciente?->first_name.' '.(string) $paciente?->paternal_last_name),
                'patient_address' => $paciente?->address,
                'doctor_id' => $doctor?->id,
                'prescriber_name' => $doctor?->name ?? $rx->prescriber?->name,
                // La cédula se COPIA del módulo de médicos credencializados; no se captura aquí.
                'prescriber_license' => $doctor?->professional_id,
                'prescription_id' => $rx->id,
                'study_id' => $study?->id,
                'folio' => $rx->folio,
                'recorded_by' => Auth::id(),
            ]);
        }

        return $creados;
    }

    /**
     * Asienta un movimiento de ALMACÉN de un medicamento controlado (salida por surtido o
     * entrada por devolución/corrección).
     *
     * `$balanceAfter` lo manda quien movió la existencia — el asiento copia el saldo del
     * almacén, no lo vuelve a calcular. `$materialEntryId` amarra el renglón al movimiento
     * concreto con el que hay que carearlo si alguna vez los números difieren.
     *
     * La devolución también se asienta, y no por simetría estética: si el almacén devuelve
     * piezas y el libro no se entera, el último saldo del libro deja de coincidir con la
     * existencia real — y un libro cuyo saldo no cuadra con el almacén no prueba nada.
     */
    public function asentarMovimientoDeAlmacen(
        string $movimiento,
        Material $material,
        ?int $branchId,
        float $cantidad,
        float $balanceAfter,
        ?Study $study = null,
        ?int $materialEntryId = null,
        ?string $notas = null,
    ): ?ControlledSubstanceEntry {
        if (! $material->requiresControlBook() || $cantidad <= self::EPSILON) {
            return null;
        }

        $paciente = $study?->patient;
        // El médico del procedimiento, del catálogo de credencializados: de ahí sale la cédula.
        $doctor = $study?->doctor;

        return ControlledSubstanceEntry::create([
            'material_id' => $material->id,
            'branch_id' => $branchId,
            'material_name' => $material->name,
            'presentation' => $material->presentation,
            'cofepris_fraction' => (int) $material->cofepris_fraction,
            'movement' => $movimiento,
            'quantity' => round($cantidad, 2),
            'balance_after' => round($balanceAfter, 2),
            'occurred_at' => Carbon::now(),
            'patient_id' => $paciente?->id,
            'patient_name' => $paciente?->full_name ?? trim((string) $paciente?->first_name.' '.(string) $paciente?->paternal_last_name),
            'patient_address' => $paciente?->address,
            'doctor_id' => $doctor?->id,
            'prescriber_name' => $doctor?->name,
            'prescriber_license' => $doctor?->professional_id,
            'study_id' => $study?->id,
            'folio' => $study ? 'PROC-'.$study->id : null,
            'material_entry_id' => $materialEntryId,
            'notes' => $notas,
            'recorded_by' => Auth::id(),
        ]);
    }

    /**
     * ¿Qué renglones de una receta exigen libro de control? Devuelve el mapa
     * `material_id => Material` de los que sí, para que el controlador valide lo adicional
     * (cantidad numérica, médico con cédula) sin volver a consultar la base.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, Material>
     */
    public function materialesControladosDe(array $items): array
    {
        $ids = array_values(array_unique(array_filter(array_map(
            fn ($i) => isset($i['material_id']) ? (int) $i['material_id'] : null,
            $items,
        ))));

        if ($ids === []) {
            return [];
        }

        return Material::with('category')->whereIn('id', $ids)->get()
            ->filter(fn (Material $m) => $m->requiresControlBook())
            ->keyBy('id')
            ->all();
    }

    /** Existencia actual del producto en la unidad (la que el libro copia como saldo). */
    public function existencia(int $materialId, ?int $branchId): float
    {
        return (float) (MaterialStock::where('material_id', $materialId)
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->sum('quantity') ?? 0);
    }

    /** El material SOLO si existe y exige libro de control; si no, null (y no se asienta). */
    private function materialControlado(mixed $materialId): ?Material
    {
        if (! $materialId) {
            return null;
        }

        $material = Material::with('category')->find((int) $materialId);

        return $material?->requiresControlBook() ? $material : null;
    }
}
