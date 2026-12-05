<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Renglón de la solicitud de estudios: un estudio, su resultado documental
 * (adjunto en clinical_files) y/o los valores clave capturados con bandera
 * de anormalidad (alerta de valores fuera de rango).
 */
class LabOrderItem extends Model
{
    protected $fillable = [
        'lab_order_id', 'test_key', 'test_name', 'loinc', 'status',
        'clinical_file_id', 'values', 'has_abnormal', 'resulted_at',
    ];

    protected function casts(): array
    {
        return [
            'values' => 'array',
            'has_abnormal' => 'boolean',
            'resulted_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(LabOrder::class, 'lab_order_id');
    }

    public function file(): BelongsTo
    {
        return $this->belongsTo(ClinicalFile::class, 'clinical_file_id');
    }
}
