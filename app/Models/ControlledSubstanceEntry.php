<?php

namespace App\Models;

use App\Enums\CofeprisFraction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un RENGLÓN del libro de control de estupefacientes y psicotrópicos (COFEPRIS).
 *
 * El libro es el documento que una revisión pide para las fracciones I, II y III del art. 226
 * de la Ley General de Salud. Cada renglón responde: cuándo, a qué paciente, qué médico lo
 * prescribió y con qué cédula, qué medicamento y de qué fracción, en qué presentación, cuánto,
 * con qué folio de receta — y con qué EXISTENCIA quedó el almacén después. Esa última columna
 * es la que convierte una lista de movimientos en un libro auditable.
 *
 * ⚠️ ES UN DOCUMENTO HISTÓRICO. Los asientos no se editan ni se borran desde la aplicación:
 * ninguna ruta ofrece update ni destroy, y las columnas instantánea (`material_name`,
 * `presentation`, `cofepris_fraction`, `prescriber_name`, `prescriber_license`) existen para
 * que reclasificar un producto o corregir una cédula no reescriba lo que ya se imprimió.
 */
class ControlledSubstanceEntry extends Model
{
    /** Prescribir NO mueve existencias; surtir sí. El libro asienta las dos cosas. */
    public const MOV_PRESCRIPCION = 'prescripcion';

    public const MOV_SALIDA = 'salida';

    public const MOV_ENTRADA = 'entrada';

    /** Etiquetas de la columna «movimiento» tal como se leen en el impreso. */
    public const MOVEMENTS = [
        self::MOV_PRESCRIPCION => 'Prescripción',
        self::MOV_SALIDA => 'Salida (surtido)',
        self::MOV_ENTRADA => 'Entrada',
    ];

    protected $fillable = [
        'material_id', 'branch_id',
        'material_name', 'presentation', 'cofepris_fraction',
        'movement', 'quantity', 'balance_after', 'occurred_at',
        'patient_id', 'patient_name', 'patient_address',
        'doctor_id', 'prescriber_name', 'prescriber_license',
        'prescription_id', 'study_id', 'folio', 'lot_number', 'material_entry_id',
        'notes', 'recorded_by',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:2',
            'balance_after' => 'decimal:2',
            'cofepris_fraction' => 'integer',
            'occurred_at' => 'datetime',
        ];
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    public function prescription(): BelongsTo
    {
        return $this->belongsTo(Prescription::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /** El movimiento de almacén con el que este asiento tiene que cuadrar. */
    public function materialEntry(): BelongsTo
    {
        return $this->belongsTo(MaterialEntry::class);
    }

    /** La fracción del asiento (la que tenía el producto ese día), como enum. */
    public function fraction(): ?CofeprisFraction
    {
        return CofeprisFraction::tryFrom((int) $this->cofepris_fraction);
    }

    public function movementLabel(): string
    {
        return self::MOVEMENTS[$this->movement] ?? $this->movement;
    }

    /**
     * ¿El asiento resta existencia? Solo el surtido. La PRESCRIPCIÓN se asienta porque el
     * libro la exige, pero no toca el almacén: el medicamento se receta hoy y se surte —o
     * no— después. Contarla como salida descuadraría el libro contra el inventario.
     */
    public function isOutflow(): bool
    {
        return $this->movement === self::MOV_SALIDA;
    }

    /** Solo las fracciones que exigen libro (I–III). Defensa por si entra basura. */
    public function scopeControlled(Builder $query): Builder
    {
        return $query->whereIn('cofepris_fraction', [1, 2, 3]);
    }
}
