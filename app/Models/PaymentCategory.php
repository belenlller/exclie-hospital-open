<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentCategory extends Model
{
    use HasFactory;

    protected $fillable = [
        'payment_id',
        'study_type_id',
        'amount',
        // F2 · detalle del renglón (NULL en cobros anteriores: servicio al 16 %).
        'study_id',
        'kind',
        'study_charge_id',
        'description',
        'quantity',
        'unit_price',
        'iva_rate',
        'tax',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'quantity' => 'decimal:2',
        'unit_price' => 'decimal:2',
        'iva_rate' => 'decimal:4',
        'tax' => 'decimal:2',
    ];

    /** Tasa del renglón; un renglón anterior a F2 era un servicio al 16 %. */
    public function ivaRate(): float
    {
        return $this->iva_rate === null ? 0.16 : (float) $this->iva_rate;
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function studyType(): BelongsTo
    {
        return $this->belongsTo(StudyType::class);
    }
}
