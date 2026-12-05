<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Lista de verificación de cirugía segura (OMS/AESP): entrada, tiempo fuera, salida. */
class SurgicalChecklist extends Model
{
    // Ítems canónicos de cada momento (la UI los pinta; el JSON guarda answer/done/by/at).
    public const ITEMS = [
        'sign_in' => [
            'identidad' => 'Identidad, sitio, procedimiento y consentimiento confirmados',
            'sitio_marcado' => 'Sitio quirúrgico marcado',
            'anestesia_lista' => 'Chequeo de seguridad anestésica completo',
            'oximetro' => 'Oxímetro de pulso colocado y funcionando',
            'alergias' => 'Alergias conocidas revisadas',
            'via_aerea' => 'Riesgo de vía aérea difícil / aspiración evaluado',
            'profilaxis_antitrombotica' => 'Paciente requiere profilaxis antitrombótica / tromboembolia venosa',
        ],
        'time_out' => [
            'equipo_presentado' => 'Todo el equipo presentado por nombre y función',
            'confirmacion' => 'Paciente, sitio y procedimiento confirmados en voz alta',
            'antibiotico' => 'Profilaxis antibiótica administrada (últimos 60 min)',
            'imagenes' => 'Imágenes esenciales visibles',
            'pasos_criticos' => 'Pasos críticos y duración prevista revisados',
            'sangre_disponible' => 'Disponibilidad de hemoderivados revisada',
            'esterilizacion' => 'Enfermera confirma la correcta esterilización del equipo',
        ],
        'sign_out' => [
            'procedimiento_registrado' => 'Nombre del procedimiento registrado',
            'conteo' => 'Conteo de gasas, compresas e instrumental correcto',
            'etiquetado' => 'Piezas/muestras etiquetadas (paciente y origen)',
            'equipo_problemas' => 'Problemas de equipo identificados',
            'plan_recuperacion' => 'Plan de recuperación y manejo comunicado',
        ],
    ];

    /** Respuesta de 3 estados por ítem (formato Star Médica: Sí / No / N/A). */
    public const ANSWERS = ['si' => 'Sí', 'no' => 'No', 'na' => 'N/A'];

    protected $fillable = ['study_id', 'sign_in', 'time_out', 'sign_out', 'completed_at'];

    protected function casts(): array
    {
        return [
            'sign_in' => 'array',
            'time_out' => 'array',
            'sign_out' => 'array',
            'completed_at' => 'datetime',
        ];
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }
}
