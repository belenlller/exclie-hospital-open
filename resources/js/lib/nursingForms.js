// Formas vacías de las secciones de la hoja de enfermería (F3c). Las llaves espejan
// App\Support\Clinical\NursingIntraop y NursingShortStay; el servidor normaliza al guardar.

/** Cuenta de materiales y textiles del trans-operatorio (p. 14), en el orden del papel. */
export const INTRAOP_MATERIALS = [
  ['gasas', 'Gasas'], ['compresas', 'Compresas'], ['hoja_bisturi', 'Hoja de bisturí'], ['agujas', 'Agujas'],
  ['tapon_nasal', 'Tapón nasal'], ['push', 'Push'], ['suturas', 'Suturas'], ['otras', 'Otras'],
];

export function emptyIntraop() {
  return {
    material_count: Object.fromEntries(INTRAOP_MATERIALS.map(([k]) => [k, { inicio: '', intermedio: '', final: '' }])),
    otras_label: '',
    instrument_count: { tiempo: '', cuenta: '', bulldogs: '' },
    sterilization_validation: '',
    medications: [],
    pathology: { v: '', especimen: '', patologo: '', medico_tratante: '' },
    transfer_service: '',
    incidents: { v: '', detail: '' },
  };
}

/** Enfermería en corta estancia + time-out (p. 18). */
export const SHORT_STAY_PHASES = [['pre', 'Preoperatorio'], ['trans', 'Transoperatorio'], ['post', 'Post-operatorio']];
export const SHORT_STAY_VITALS = [['sat', 'Sat.'], ['ta', 'T.A.'], ['pulso', 'Pulso'], ['temp', 'Temp.'], ['fr', 'FR'], ['dolor', 'Dolor']];
export const SHORT_STAY_TIMEOUT = [
  ['paciente', 'Paciente correcto'], ['procedimiento', 'Procedimiento correcto'], ['sitio', 'Sitio correcto'],
  ['alergias', 'Alergias'], ['riesgo_sangrado', 'Riesgo de sangrado'], ['equipo', 'Disponibilidad de equipo'],
  ['via_venosa', 'Vía venosa permeable'], ['esterilidad', 'Esterilidad de equipo'],
];
export const SHORT_STAY_ANTECEDENTS = [
  ['hipertension', 'Hipertensión'], ['diabetes', 'Diabetes'], ['enfermedad_renal', 'Enfermedad renal'], ['otra', 'Otra'],
  ['tabaquismo', 'Tabaquismo'], ['alcoholismo', 'Alcoholismo'],
];
export const FALL_RISK = [['leve', 'Leve'], ['moderado', 'Moderado'], ['alto', 'Alto']];

export function emptyShortStay() {
  return {
    antecedentes: {
      ...Object.fromEntries(SHORT_STAY_ANTECEDENTS.map(([k]) => [k, false])),
      especifique: '', drogas: '', cirugias_previas: { v: '', detail: '' },
    },
    peso: '', talla: '', barreras: '', ayuno_horas: '', ultima_comida: '', medicamentos_actuales: '', deglucion: '',
    riesgo_caida: '', protesis_dental: '', preparacion_previa: { v: '', detail: '' },
    vitals_phases: Object.fromEntries(SHORT_STAY_PHASES.map(([p]) => [p, Object.fromEntries(SHORT_STAY_VITALS.map(([v]) => [v, '']))])),
    timeout: Object.fromEntries(SHORT_STAY_TIMEOUT.map(([k]) => [k, ''])),
    documento_valida: { consentimiento: false, otro: false, cual: '' },
  };
}
