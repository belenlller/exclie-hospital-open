<?php

namespace App\Models;

use App\Models\Concerns\Sealable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Registro de anestesia (NOM-006): pre / trans / post + Aldrete. Uno por estudio. */
class AnesthesiaRecord extends Model implements Sealable
{
    /** Técnicas anestésicas (catálogo del select, NOM-006). */
    public const TECHNIQUES = [
        'general_balanceada' => 'General balanceada',
        'general_endovenosa' => 'General endovenosa (TIVA)',
        'regional_bloqueo' => 'Regional (bloqueo)',
        'sedacion' => 'Sedación + anestesia local',
        'local' => 'Local',
    ];

    protected $fillable = [
        'study_id', 'anesthesiologist_id', 'asa', 'mallampati', 'caprini_score', 'fasting_hours',
        'pre_assessment', 'technique', 'premedication', 'trans_events',
        'fluids_ml', 'blood_loss_ml', 'urine_ml', 'aldrete', 'aldrete_total', 'padss', 'padss_total',
        'discharge_fit', 'post_notes', 'complications', 'finalized_at', 'approved_by',
        // Captura estructurada del formato de la clínica (F3b, 2026-10-16). Ver CATALOG.
        'pre_eval', 'trans_setup', 'vitals', 'agents', 'balance',
    ];

    /**
     * Columnas del registro que entran al sello (DocumentSealService) al finalizar. Fuente
     * ÚNICA: la usan el controlador al sellar y cualquier verificación posterior, para que un
     * campo nuevo no quede fuera del hash por olvido.
     */
    public const SEALED_FIELDS = [
        'study_id', 'asa', 'mallampati', 'fasting_hours', 'pre_assessment',
        'technique', 'premedication', 'trans_events', 'fluids_ml', 'blood_loss_ml',
        'urine_ml', 'aldrete', 'aldrete_total', 'padss', 'padss_total', 'caprini_score', 'post_notes',
        'complications', 'approved_by',
        'pre_eval', 'trans_setup', 'vitals', 'agents', 'balance',
    ];

    /**
     * Payload del sello. Los campos estructurados vacíos se OMITEN: así un registro sellado
     * antes de que existieran (2026-10-16) produce exactamente el mismo hash que entonces y
     * `DocumentSealService::verify()` sigue cuadrando.
     */
    public function sealPayload(): array
    {
        return collect($this->only(self::SEALED_FIELDS))
            ->reject(fn ($v, $k) => in_array($k, ['pre_eval', 'trans_setup', 'vitals', 'agents', 'balance'], true)
                && ($v === null || $v === []))
            ->all();
    }

    /**
     * Catálogo de la captura estructurada (formatos de la clínica: Valoración pre-anestésica
     * p.10 y Hoja de anestesia trans-operatoria p.19). Lo consumen la pantalla (prop
     * `anesthesiaCatalog`), la validación y los impresos: una sola definición de rubros.
     *
     * Por qué JSON en el propio registro y no tablas hijas: la serie de 5 min de una cirugía
     * ambulatoria es acotada (≈12 renglones por hora), siempre se lee y escribe COMPLETA con su
     * registro y se sella como una unidad (NOM-004: el hash cubre el documento entero). No hay
     * consultas cruzadas entre registros que justifiquen normalizarla.
     */
    public const CATALOG = [
        // I. Interrogatorio (datos positivos): casilla + detalle.
        'history' => [
            'alergicos' => 'Alérgicos', 'quirurgicos' => 'Quirúrgicos', 'transfusionales' => 'Transfusionales',
            'alcoholismo' => 'Alcoholismo', 'tabaquismo' => 'Tabaquismo', 'hta' => 'Hipertensión arterial',
            'cronico_degenerativas' => 'Enf. crónico-degenerativas', 'diabetes' => 'Diabetes mellitus',
            'asma' => 'Asma', 'hepatitis' => 'Hepatitis', 'cardiopatias' => 'Cardiopatías',
            'nefropatias' => 'Nefropatías', 'tiroides' => 'Enf. tiroides', 'otros' => 'Otros',
        ],
        // II. Exploración física: signos (numéricos) y hallazgos (texto).
        'exam_vitals' => [
            'peso' => ['Peso', 'kg'], 'talla' => ['Talla', 'cm'], 'temp' => ['Temp.', '°C'],
            'ta' => ['T.A.', 'mmHg'], 'fc' => ['FC', 'x min'], 'fr' => ['FR', 'x min'],
        ],
        'exam_findings' => [
            'estado_fisico' => 'Estado físico', 'conciencia' => 'Edo. de conciencia', 'coloracion' => 'Coloración',
            'orofaringe' => 'Orofaringe', 'lengua' => 'Lengua', 'dientes' => 'Dientes',
            'apertura_bucal' => 'Apertura bucal', 'cuello' => 'Cuello', 'otros' => 'Otros',
            'cardiopulmonar' => 'Cardiopulmonar', 'abdomen' => 'Abdomen',
            'columna' => 'Columna vertebral', 'extremidades' => 'Extremidades',
        ],
        // III. Laboratorio y gabinete. `match` = patrón para precargar desde los resultados
        // capturados en Laboratorios (las etiquetas allí son texto libre).
        'labs' => [
            'hb' => ['Hb', 'g/dl', '/^(hb|hgb|hemoglobina)\b/i'],
            'hto' => ['Hto', '%', '/^(hto|hct|hematocrito)\b/i'],
            'leucocitos' => ['Leucocitos', '/mm³', '/^(leu|leucocitos|wbc)/i'],
            'plaquetas' => ['Plaquetas', '/mm³', '/^(plt|plaquetas)/i'],
            'glicemia' => ['Glicemia', 'mg/dl', '/^(gluc|glic)/i'],
            'urea' => ['Urea', 'mg/dl', '/^(urea|bun)\b/i'],
            'creatinina' => ['Creatinina', 'mg/dl', '/^creat/i'],
            'tp' => ['TP', 'seg', '/^(tp|tiempo de protrombina)\b/i'],
            'tpt' => ['TPT', 'seg', '/^(tpt|ttp|ttpa|tiempo de tromboplastina)/i'],
            'hiv' => ['HIV', '', '/^(hiv|vih)/i'],
        ],
        'gabinete' => ['rx_torax' => 'Rx de tórax', 'ecg' => 'E.C.G.', 'otros_examenes' => 'Otros exámenes'],
        // V. Estado físico.
        'asa' => ['I', 'II', 'III', 'IV', 'V', 'VI'],
        'goldman' => ['I', 'II', 'III', 'IV'],

        // Hoja trans-operatoria. Monitoreo pre-inducción (Sí/No).
        'monitoring' => [
            'ekg' => 'Derivaciones EKG', 'maquina' => 'Máquina funcionando', 'oximetria' => 'Oximetría',
            'capnografia' => 'Capnografía', 'monitor' => 'Monitor', 'neuroestimulador' => 'Neuroestimulador',
            'bis' => 'BIS',
        ],
        // Valoración pre-inducción (Sí/No + detalle).
        'pre_induction_checks' => [
            'alergias' => 'Alergias conocidas', 'cardiopatias' => 'Cardiopatías', 'neumopatias' => 'Neumopatías',
            'via_aerea_dificil' => 'Vía aérea difícil', 'profilaxis' => 'Profilaxis antibiótica',
            'consentimiento' => 'Consentimiento informado',
        ],
        'general_flags' => [
            'globo' => 'Globo', 'traumatica' => 'Traumática', 'dificultades' => 'Dificultades técnicas',
            'via_aerea_dificil' => 'Vía aérea difícil', 'dispositivo_visual' => 'Uso de dispositivo visual',
        ],
        'regional_flags' => [
            'dificultad' => 'Dificultad técnica', 'p_hematica' => 'P. hemática',
            'puncion_dura' => 'Punción de duramadre', 'parestesias' => 'Parestesias',
        ],
        'plexus_flags' => [
            'dificultad' => 'Dificultad técnica', 'puncion_venosa' => 'Punción venosa', 'puncion_arterial' => 'Punción arterial',
        ],
        // Gráfica cada 5 min. [etiqueta, unidad, min, max] — los rangos validan la captura.
        'vitals' => [
            'temp' => ['Temperatura', '°C', 25, 45], 'ta_sys' => ['TA sistólica', 'mmHg', 0, 300],
            'ta_dia' => ['TA diastólica', 'mmHg', 0, 200], 'pulso' => ['Pulso', 'x min', 0, 300],
            'fr' => ['Frec. respiratoria', 'x min', 0, 80], 'spo2' => ['SpO₂', '%', 0, 100],
            'fio2' => ['FiO₂', '%', 21, 100], 'etco2' => ['EtCO₂', 'mmHg', 0, 120], 'bis' => ['BIS', '', 0, 100],
        ],
        'ventilation' => [
            'vt' => ['VT', 'ml'], 'fr' => ['FR', 'x min'], 'paw' => ['Paw', 'cmH₂O'],
            'peep' => ['PEEP', 'cmH₂O'], 'ie' => ['Rel. I:E', ''],
        ],
        'vent_modes' => ['VC' => 'VC', 'PC' => 'PC', 'SIMV' => 'SIMV', 'ESP' => 'Espontánea'],
        'agent_kinds' => ['farmaco' => 'Fármaco', 'solucion' => 'Solución', 'hemocomponente' => 'Hemocomponente'],
        'balance' => [
            'cristaloides' => 'Cristaloides', 'coloides' => 'Coloides', 'hemocomponentes' => 'Hemocomponentes',
            'egresos' => 'Otros egresos',
        ],
    ];

    /**
     * Precarga de laboratorio para la valoración pre-anestésica: busca, por cada rubro de
     * CATALOG['labs'], el primer valor capturado en Laboratorios cuya etiqueta coincida.
     *
     * @param  iterable<\App\Models\LabOrderItem>  $labItems
     * @return array<string,string>  [rubro => "valor unidad"]
     */
    public static function labPrefill(iterable $labItems): array
    {
        $out = [];
        foreach ($labItems as $item) {
            foreach ((array) $item->values as $v) {
                $label = trim((string) ($v['label'] ?? ''));
                $value = trim((string) ($v['value'] ?? ''));
                if ($label === '' || $value === '') {
                    continue;
                }
                foreach (self::CATALOG['labs'] as $key => [, , $pattern]) {
                    if (! isset($out[$key]) && preg_match($pattern, $label)) {
                        $out[$key] = $value;
                    }
                }
            }
        }

        return $out;
    }

    protected function casts(): array
    {
        return [
            'trans_events' => 'array',
            'aldrete' => 'array',
            'padss' => 'array',
            'discharge_fit' => 'boolean',
            'finalized_at' => 'datetime',
            'pre_eval' => 'array',
            'trans_setup' => 'array',
            'vitals' => 'array',
            'agents' => 'array',
            'balance' => 'array',
        ];
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function anesthesiologist(): BelongsTo
    {
        return $this->belongsTo(User::class, 'anesthesiologist_id');
    }

    /** Usuario que APROBÓ/validó (puede diferir del autor). */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
