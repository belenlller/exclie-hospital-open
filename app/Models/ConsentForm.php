<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Consentimiento informado (NOM-004 §10). signed_at null = pendiente de firma. */
class ConsentForm extends Model
{
    public const TYPES = [
        'procedimiento' => 'Procedimiento quirúrgico',
        'anestesia' => 'Anestesia',
        'fotografia_clinica' => 'Fotografía clínica',
        'transfusion' => 'Transfusión',
        'datos_personales' => 'Datos personales (LFPDPPP)',
        'ingreso_hospitalario' => 'Ingreso hospitalario',
        'egreso_voluntario' => 'Egreso voluntario (NOM-004 §10.2)',
        'decision_implantes' => 'Decisión informada de implantes mamarios',
    ];

    /**
     * Plantilla del checklist de decisión de implantes mamarios (estilo FDA patient
     * decision checklist): riesgos del DISPOSITIVO, separados del consentimiento del
     * procedimiento. La paciente marca su comprensión punto por punto al firmar.
     */
    public const DECISION_IMPLANTES_TEMPLATE = <<<'TXT'
DECLARO QUE SE ME EXPLICÓ Y COMPRENDO CADA PUNTO SOBRE LOS IMPLANTES MAMARIOS:
1. Los implantes mamarios NO son dispositivos de por vida: es probable que requiera una o más cirugías adicionales (recambio o retiro) a lo largo de mi vida.
2. Linfoma anaplásico de células grandes asociado a implante (BIA-ALCL): riesgo poco frecuente, asociado sobre todo a implantes de superficie texturizada. Puede presentarse años después (en promedio 8-10) como inflamación o líquido alrededor del implante. Debo realizar autoexploración mensual y acudir ante cambios (aumento de volumen, dolor, asimetría de aparición tardía).
3. Se han reportado síntomas sistémicos atribuidos a implantes (fatiga, dolor articular, "enfermedad del implante mamario"); su relación causal está en estudio.
4. Contractura capsular (endurecimiento, escala Baker), ruptura o rotación del implante, cambios de sensibilidad del pezón, interferencia con la lactancia e interferencia con la mamografía (requiere proyecciones especiales; debo informar siempre que porto implantes).
5. Recibiré una TARJETA DE IMPLANTE con marca, modelo, número de serie, lote y UDI de cada dispositivo, que debo conservar y presentar en toda atención médica futura.
6. Conozco la garantía del fabricante aplicable a mis implantes y sus condiciones.
7. Se me informó el plan de seguimiento y la recomendación de vigilancia periódica de los implantes.
TXT;

    /**
     * Campos del formato de la clínica «Consentimiento informado para procedimientos invasivos
     * y/o intervenciones quirúrgicas» (p. 7). Se guardan en `details` y se imprimen debajo del
     * texto de la plantilla.
     */
    public const PROCEDURE_DETAIL_FIELDS = [
        'granted_by' => 'Yo (nombre de quien otorga el consentimiento)',
        'urgency' => 'Procedimiento o intervención quirúrgica',
        'previous_diagnosis' => 'Diagnóstico previo al procedimiento o intervención quirúrgica',
        'planned_procedure' => 'Procedimiento o intervención quirúrgica proyectada',
        'risks' => 'Riesgos más frecuentes inherentes al procedimiento y a las condiciones del paciente',
        'benefits' => 'Beneficios',
        'alternatives' => 'Alternativas',
    ];

    public const URGENCIES = ['electiva' => 'Electiva', 'urgente' => 'Urgente'];

    protected $fillable = [
        'patient_id', 'study_id', 'created_by', 'type', 'content', 'details', 'template_version_id',
        'signature_path', 'witness', 'witness2', 'signed_at',
    ];

    protected function casts(): array
    {
        return ['signed_at' => 'datetime', 'details' => 'array'];
    }

    /** Versión de la plantilla (Doc. Legales) que se copió al crear este consentimiento. */
    public function templateVersion(): BelongsTo
    {
        return $this->belongsTo(LegalDocumentVersion::class, 'template_version_id');
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }
}
