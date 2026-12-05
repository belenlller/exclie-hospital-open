<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Cotización de un procedimiento, por conceptos: insumos + honorarios médicos + honorarios
 * de anestesiología (+ comisión oculta), con IVA al final.
 *
 * Los conceptos son COLUMNAS, no renglones (ver la migración 2026_09_24_100100). Las
 * cotizaciones anteriores al cambio conservan sus `items` de texto libre y se siguen
 * mostrando e imprimiendo con ese detalle: `esFormatoAnterior()`.
 */
class Quote extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'branch_id', 'patient_id', 'client_name', 'study_type_id', 'surgery_id', 'status', 'valid_until',
        'supplies_total', 'doctor_fee', 'anesthesia_fee', 'commission', 'commission_user_id',
        'subtotal', 'tax', 'total', 'notes', 'created_by',
        // F2: medicamentos (sin IVA) y cargos hospitalarios como conceptos; costo interno; IVA por tasa.
        'medications_total', 'hospital_charges_total', 'supplies_cost', 'tax_breakdown',
    ];

    protected function casts(): array
    {
        return [
            'valid_until' => 'date',
            'supplies_total' => 'decimal:2',
            'doctor_fee' => 'decimal:2',
            'anesthesia_fee' => 'decimal:2',
            'commission' => 'decimal:2',
            'subtotal' => 'decimal:2',
            'tax' => 'decimal:2',
            'total' => 'decimal:2',
            'medications_total' => 'decimal:2',
            'hospital_charges_total' => 'decimal:2',
            'supplies_cost' => 'decimal:2',
            'tax_breakdown' => 'array',
        ];
    }

    public const STATUSES = [
        'borrador' => 'Borrador',
        'enviada' => 'Enviada',
        'aceptada' => 'Aceptada',
        'rechazada' => 'Rechazada',
        'vencida' => 'Vencida',
    ];

    /** Los que puede elegir una persona. «Vencida» se deduce de la fecha, no se guarda. */
    public const STATUSES_EDITABLES = ['borrador', 'enviada', 'aceptada', 'rechazada'];

    /**
     * Transiciones permitidas. Antes cualquier estatus pasaba a cualquier otro: una aceptada
     * volvía a borrador y una rechazada se aceptaba sin rastro.
     *  · aceptada → rechazada: la paciente se arrepiente; es lo único que se le puede hacer.
     *  · rechazada → borrador: reabrirla para volver a negociar.
     */
    public const TRANSITIONS = [
        'borrador' => ['enviada', 'aceptada', 'rechazada'],
        'enviada' => ['borrador', 'aceptada', 'rechazada'],
        'aceptada' => ['rechazada'],
        'rechazada' => ['borrador'],
    ];

    /**
     * ¿Está vencida ahora mismo?
     *
     * Se calcula al LEER y no con una tarea nocturna: el dato es una comparación de fechas, y una
     * tarea programada sólo agrega una pieza que puede fallar en silencio. Los estatus decididos
     * por una persona —aceptada, rechazada— no se tocan: una cotización aceptada sigue aceptada
     * aunque su vigencia haya pasado.
     */
    public function estaVencida(): bool
    {
        return $this->valid_until !== null
            && in_array($this->status, ['borrador', 'enviada'], true)
            && $this->valid_until->endOfDay()->isPast();
    }

    /** El estatus que se muestra: el guardado, o «vencida» cuando la vigencia ya pasó. */
    public function estatusEfectivo(): string
    {
        return $this->estaVencida() ? 'vencida' : $this->status;
    }

    /** ¿Puede pasar a `$destino`? Una vencida no se acepta: ese precio ya no se sostiene. */
    public function puedePasarA(string $destino): bool
    {
        if (! in_array($destino, self::TRANSITIONS[$this->status] ?? [], true)) {
            return false;
        }

        return ! ($destino === 'aceptada' && $this->estaVencida());
    }

    /** Solo el borrador se corrige o se borra: lo enviado ya lo vio alguien. */
    public function esEditable(): bool
    {
        return $this->status === 'borrador';
    }

    /** Sin evento de AgendaQX nadie le da seguimiento: la pantalla lo destaca. */
    public function pendienteDeAgendar(): bool
    {
        return $this->surgery_id === null
            && ! $this->esFormatoAnterior()
            && in_array($this->estatusEfectivo(), ['enviada', 'aceptada'], true);
    }

    /** Cotización capturada antes del cambio a conceptos fijos (renglones libres). */
    public function esFormatoAnterior(): bool
    {
        return $this->study_type_id === null;
    }

    /**
     * El renglón de insumos TAL COMO SE MUESTRA: material + comisión, un solo número.
     *
     * 🔴 Esta suma vive aquí y solo aquí. Paciente y médico no deben ver el monto de la
     * comisión, así que nunca se imprime como renglón aparte; tampoco se guarda sumada, porque
     * `supplies_total` es el costo real del material y con él se costea.
     */
    public function insumosVisibles(): float
    {
        return round((float) $this->supplies_total + (float) $this->commission, 2);
    }

    /** F2 · ¿Se cotizó con IVA por concepto (medicamentos/cargos hospitalarios)? */
    public function tieneDesgloseF2(): bool
    {
        return $this->tax_breakdown !== null;
    }

    public function items(): HasMany
    {
        return $this->hasMany(QuoteItem::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function studyType(): BelongsTo
    {
        return $this->belongsTo(StudyType::class);
    }

    public function surgery(): BelongsTo
    {
        return $this->belongsTo(Surgery::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** A quién se le paga la comisión. */
    public function commissionUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'commission_user_id');
    }
}
