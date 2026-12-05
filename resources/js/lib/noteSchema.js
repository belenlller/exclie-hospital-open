// Formularios de notas guiados por esquema (ProcedureClinicalController::NOTE_SCHEMAS).
// Espejo en el navegador de la forma de valor de cada tipo de campo
// (App\Support\Clinical\NoteSchema); el servidor sanea al guardar.

/** Valor vacío de un campo según su tipo. */
export function emptyValue(field) {
  switch (field.type) {
    case 'vitals':
    case 'checks':
    case 'fields':
      return {};
    case 'yesno':
      return { v: '', detail: '' };
    case 'yesno_table':
      return Object.fromEntries(Object.keys(field.items || {}).map((k) => [k, { v: '' }]));
    default:
      return '';
  }
}

export function emptyStructured(fields = []) {
  return Object.fromEntries(fields.map((f) => [f.key, emptyValue(f)]));
}

/**
 * Vacío + lo guardado. Una nota vieja puede traer texto donde hoy hay un objeto
 * (p. ej. `estudios_transoperatorios`): se conserva como «detalle» para no perderlo.
 */
export function mergeStructured(fields = [], saved = {}) {
  const out = emptyStructured(fields);
  fields.forEach((f) => {
    const v = saved?.[f.key];
    if (v === undefined || v === null) return;
    const empty = out[f.key];
    if (empty && typeof empty === 'object') {
      if (v && typeof v === 'object') {
        out[f.key] = f.type === 'yesno_table'
          ? Object.fromEntries(Object.keys(empty).map((k) => [k, { ...empty[k], ...(v[k] || {}) }]))
          : { ...empty, ...v };
      } else if (f.type === 'yesno' && `${v}`.trim()) {
        out[f.key] = { v: '', detail: `${v}` };
      }
    } else if (typeof v !== 'object') {
      out[f.key] = v;
    }
  });
  return out;
}

/** ¿Hay algo capturado? (recursivo: objetos de Sí/No vacíos no cuentan). */
export function hasContent(v) {
  if (v && typeof v === 'object') return Object.values(v).some(hasContent);
  if (v === true) return true;
  if (v === false || v === null || v === undefined) return false;
  return `${v}`.trim() !== '';
}
