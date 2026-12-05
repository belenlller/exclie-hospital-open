<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Solicitud de estudios de laboratorio/gabinete del procedimiento (NOM-026:
 * estudios preoperatorios). Los resultados llegan de laboratorios EXTERNOS:
 * se cargan como documento (clinical_files) y/o valores clave capturados.
 */
class LabOrder extends Model
{
    /** Catálogo de estudios con código LOINC (interoperabilidad NOM-024 / FHIR). */
    public const TESTS = [
        'bh' => ['name' => 'Biometría hemática completa', 'loinc' => '58410-2'],
        'qs' => ['name' => 'Química sanguínea', 'loinc' => '24323-8'],
        'tiempos' => ['name' => 'Tiempos de coagulación (TP/TTPa/INR)', 'loinc' => '34528-0'],
        'ego' => ['name' => 'Examen general de orina', 'loinc' => '24356-8'],
        'grupo_rh' => ['name' => 'Grupo sanguíneo y Rh', 'loinc' => '34530-6'],
        'ekg' => ['name' => 'Electrocardiograma', 'loinc' => '11524-6'],
        'tele_torax' => ['name' => 'Telerradiografía de tórax', 'loinc' => '30746-2'],
        'hiv_vdrl' => ['name' => 'Serología (VIH / VDRL)', 'loinc' => '75622-1'],
        'embarazo' => ['name' => 'Prueba de embarazo (β-hCG)', 'loinc' => '2118-8'],
        'otro' => ['name' => 'Otro estudio', 'loinc' => null],
    ];

    /**
     * Estudios MÍNIMOS del protocolo preoperatorio (cirugía mayor ambulatoria).
     * El semáforo preoperatorio exige que estén cargados.
     */
    public const REQUIRED_PREOP = ['bh', 'qs', 'tiempos', 'ego'];

    protected $fillable = ['study_id', 'patient_id', 'ordered_by', 'status', 'notes'];

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function orderer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ordered_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(LabOrderItem::class);
    }

    /** Recalcula el estatus a partir de los renglones (solicitado/parcial/completo). */
    public function refreshStatus(): void
    {
        $items = $this->items()->get();
        $loaded = $items->where('status', 'cargado')->count();
        $this->update(['status' => $loaded === 0 ? 'solicitado' : ($loaded < $items->count() ? 'parcial' : 'completo')]);
    }
}
