<?php

namespace App\Models;

use App\Support\Clinical\NoteSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * PRE-REGISTRO que el paciente llena en el portal. No es expediente: Admisión lo revisa y lo
 * vincula (crea un `patients` o lo une a uno existente). Hasta entonces nada de esto aparece en
 * Pacientes ni en la agenda.
 *
 * El cuestionario clínico usa las MISMAS llaves que la historia clínica del médico
 * (`ProcedureClinicalController::NOTE_SCHEMAS['historia_clinica']`), para que la historia del
 * médico arranque precargada con lo que declaró el paciente (ClinicalHistoryController::prefill).
 * Lo declarado por el paciente es referencia: el médico lo revisa y lo asienta él.
 */
class PatientRegistration extends Model
{
    public const STATUSES = [
        'borrador' => 'Borrador',
        'enviado' => 'Por revisar',
        'vinculado' => 'En expediente',
        'rechazado' => 'Devuelto',
    ];

    /** Lo mínimo para que recepción pueda abrir un expediente (mismo mínimo que el alta del personal). */
    public const REQUIRED_TO_SUBMIT = [
        'first_name' => 'Nombre(s)',
        'paternal_last_name' => 'Apellido paterno',
        'birth_date' => 'Fecha de nacimiento',
        'gender' => 'Sexo',
        'phone_primary' => 'Teléfono',
        'state' => 'Estado',
        'municipality' => 'Municipio o ciudad',
    ];

    /**
     * Las partes de la historia clínica que el paciente sí puede contestar, con etiquetas en
     * lenguaje llano. Exploración, diagnóstico y pronóstico son del médico y no se preguntan.
     */
    public const QUESTIONNAIRE = [
        'padecimiento_actual' => ['label' => '¿Qué le gustaría tratarse o cuál es el motivo de su consulta?'],
        'heredofamiliares' => ['label' => 'Enfermedades en su familia (padres, hermanos, abuelos): diabetes, presión alta, cáncer, del corazón…'],
        'personales_patologicos' => ['label' => '¿Ha tenido alguna de estas? Marque Sí o No y, si es Sí, especifique'],
        'toxicomanias' => ['label' => 'Hábitos: alcohol, tabaco y drogas'],
        'gineco_obstetricos' => ['label' => 'Antecedentes gineco-obstétricos (si aplica)', 'items' => [
            'gestas' => 'Embarazos', 'partos' => 'Partos', 'abortos' => 'Abortos', 'cesareas' => 'Cesáreas',
            'menarca' => 'Edad de su primera menstruación', 'fum' => 'Fecha de su última menstruación',
            'ivsa' => 'Edad de inicio de vida sexual', 'ultimo_papanicolaou' => 'Fecha de su último Papanicolaou',
            'metodo_planificacion' => 'Método anticonceptivo', 'otros' => 'Otros',
        ]],
        'ciclo_menstrual' => ['label' => 'Ciclo menstrual (si aplica)', 'items' => [
            'ciclos_regulares' => '¿Sus ciclos son regulares?', 'polimenorrea' => '¿Menstrúa más de una vez al mes?',
            'hipermenorrea' => '¿Sangrado abundante?', 'dismenorrea' => '¿Menstruación dolorosa?',
        ]],
        'estudios_previos' => ['label' => 'Estudios o análisis que se haya hecho recientemente (puede subirlos más abajo)'],
    ];

    protected $fillable = [
        'patient_user_id', 'status',
        'first_name', 'paternal_last_name', 'maternal_last_name', 'birth_date', 'gender', 'curp',
        'civil_status', 'occupation', 'education', 'religion', 'blood_type',
        'phone_primary', 'phone_secondary', 'email', 'street', 'ext_number', 'int_number',
        'neighborhood', 'zip', 'municipality', 'state',
        'responsible_relationship', 'responsible_name', 'responsible_phone', 'responsible_address',
        'emergency_contact_name', 'emergency_contact_phone',
        'wants_invoice', 'tax_id', 'legal_name', 'tax_system', 'tax_zip', 'cfdi_use',
        'questionnaire', 'allergies', 'current_medications', 'weight_kg', 'height_cm',
        'privacy_notice_version', 'privacy_accepted_at', 'ip_address', 'user_agent',
        'submitted_at', 'patient_id', 'reviewed_by', 'reviewed_at', 'review_notes',
    ];

    protected $casts = [
        'birth_date' => 'date',
        'wants_invoice' => 'boolean',
        'questionnaire' => 'array',
        'allergies' => 'array',
        'weight_kg' => 'float',
        'privacy_accepted_at' => 'datetime',
        'submitted_at' => 'datetime',
        'reviewed_at' => 'datetime',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(PatientUser::class, 'patient_user_id');
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function files(): HasMany
    {
        return $this->hasMany(PatientRegistrationFile::class)->latest('id');
    }

    /** Campos del esquema de la historia clínica que contesta el paciente, con sus etiquetas. */
    public static function questionnaireFields(): array
    {
        return collect(NoteSchema::fields('historia_clinica'))
            ->filter(fn ($f) => array_key_exists($f['key'], self::QUESTIONNAIRE))
            ->map(fn ($f) => array_merge($f, self::QUESTIONNAIRE[$f['key']]))
            ->values()->all();
    }

    /** Sanea el cuestionario con las reglas de la historia clínica y deja solo lo del paciente. */
    public static function sanitizeQuestionnaire(?array $input): array
    {
        return array_intersect_key(
            NoteSchema::sanitize('historia_clinica', $input ?? []),
            self::QUESTIONNAIRE,
        );
    }

    public function editable(): bool
    {
        return in_array($this->status, ['borrador', 'enviado', 'rechazado'], true);
    }

    /** Qué falta para poder enviarlo a recepción (etiquetas legibles). */
    public function missingToSubmit(): array
    {
        return collect(self::REQUIRED_TO_SUBMIT)
            ->filter(fn ($label, $key) => blank($this->{$key}))
            ->values()->all();
    }

    public function fullName(): string
    {
        return trim(implode(' ', array_filter([$this->first_name, $this->paternal_last_name, $this->maternal_last_name])));
    }

    /** El domicilio en una línea, como lo guarda `patients.address`. */
    public function composedAddress(): ?string
    {
        $calle = trim(implode(' ', array_filter([
            $this->street, $this->ext_number, $this->int_number ? "int. {$this->int_number}" : null,
        ])));
        $partes = array_filter([
            $calle ?: null,
            $this->neighborhood ? "Col. {$this->neighborhood}" : null,
            $this->zip ? "C.P. {$this->zip}" : null,
        ]);

        return $partes ? implode(', ', $partes) : null;
    }

    /** Atributos para `patients` (alta nueva o completar vacíos de uno existente). */
    public function toPatientAttributes(): array
    {
        return [
            'first_name' => $this->first_name,
            'paternal_last_name' => $this->paternal_last_name,
            'maternal_last_name' => $this->maternal_last_name,
            'gender' => $this->gender,
            'curp' => $this->curp ? strtoupper($this->curp) : null,
            'birth_date' => $this->birth_date?->toDateString(),
            'state' => $this->state,
            'municipality' => $this->municipality,
            'address' => $this->composedAddress(),
            'phone_primary' => $this->phone_primary,
            'phone_secondary' => $this->phone_secondary,
            'occupation' => $this->occupation,
            'civil_status' => $this->civil_status,
            'blood_type' => $this->blood_type,
            'email' => $this->email,
        ];
    }

    /** Datos editables, tal como los usa el formulario del portal. */
    public function formData(): array
    {
        $data = collect($this->only(array_diff($this->fillable, [
            'patient_user_id', 'status', 'privacy_notice_version', 'privacy_accepted_at', 'ip_address',
            'user_agent', 'submitted_at', 'patient_id', 'reviewed_by', 'reviewed_at', 'review_notes',
        ])))->map(fn ($v) => $v ?? '')->all();

        $data['birth_date'] = $this->birth_date?->toDateString() ?? '';
        $data['wants_invoice'] = (bool) $this->wants_invoice;
        $data['questionnaire'] = self::sanitizeQuestionnaire($this->questionnaire);
        $data['allergies'] = array_values($this->allergies ?? []);

        return $data;
    }
}
