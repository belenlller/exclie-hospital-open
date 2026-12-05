/**
 * Forma vacía de la captura estructurada de anestesia (NOM-006), armada desde el catálogo que
 * manda el backend (`AnesthesiaRecord::CATALOG`). El servidor vuelve a normalizar contra el
 * mismo catálogo (AnesthesiaCapture): aquí solo se asegura que cada v-model tenga su llave.
 */
const keysTo = (obj, make) => Object.fromEntries(Object.keys(obj ?? {}).map((k) => [k, make(k)]));

export const blankPreEval = (c = {}) => ({
  date: '', time: '', diagnosis: '', surgery: '', last_meal: '',
  history: keysTo(c.history, () => ({ on: null, detail: '' })),
  exam: keysTo(c.exam_vitals, () => ''),
  findings: keysTo(c.exam_findings, () => ''),
  labs: keysTo(c.labs, () => ''),
  gabinete: keysTo(c.gabinete, () => ''),
  difficult_airway: null, patil_cm: null, asa_emergency: null, goldman: '', raq: '', plan: '',
});

export const blankTransSetup = (c = {}) => ({
  pre_induction: {
    ta: '', pulso: '', fr: '', spo2: '', venous_site: '', venous_gauge: '', venous_patent: null,
    checks: keysTo(c.pre_induction_checks, () => ({ on: null, detail: '' })),
  },
  monitoring: { ekg_leads: null, ...keysTo(c.monitoring, () => null) },
  position: '', arms: null,
  tourniquet: { site: '', pressure: null, duration: '' },
  general: {
    induction: null, tot_caliber: '', tot_route: null, cormack: null, supraglottic: '', attempts: null,
    ...keysTo(c.general_flags, () => null),
  },
  regional: {
    neuraxial: null, space: '', needle: '', catheter: '', access: null, level: '',
    plexus: '', plexus_catheter: '', plexus_flags: keysTo(c.plexus_flags, () => null), local_anesthetics: '',
    ...keysTo(c.regional_flags, () => null),
  },
});

export const blankBalance = (c = {}) => keysTo(c.balance, () => null);

/** Mezcla profunda: lo guardado encima de la forma vacía (los registros viejos traen null). */
export const mergeDeep = (base, saved) => {
  if (!saved || typeof saved !== 'object' || Array.isArray(saved)) return base;
  const out = { ...base };
  for (const [k, v] of Object.entries(saved)) {
    out[k] = base[k] && typeof base[k] === 'object' && !Array.isArray(base[k]) ? mergeDeep(base[k], v) : (v ?? base[k] ?? null);
  }
  return out;
};

/**
 * Precarga de laboratorio: misma regla que `AnesthesiaRecord::labPrefill()` (PHP), con los
 * patrones que manda el catálogo — no se duplican aquí.
 */
export const labPrefill = (labOrders, labsCatalog) => {
  const out = {};
  const patterns = Object.entries(labsCatalog ?? {}).map(([key, [, , pattern]]) => {
    const m = /^\/(.*)\/([a-z]*)$/.exec(pattern ?? '');
    return [key, m ? new RegExp(m[1], m[2]) : null];
  });
  for (const order of labOrders ?? []) {
    for (const item of order.items ?? []) {
      if (!item.resulted_at) continue;
      for (const v of item.values ?? []) {
        const label = `${v.label ?? ''}`.trim();
        const value = `${v.value ?? ''}`.trim();
        if (!label || !value) continue;
        for (const [key, re] of patterns) {
          if (re && !(key in out) && re.test(label)) out[key] = value;
        }
      }
    }
  }
  return out;
};
