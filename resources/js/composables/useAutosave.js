// Autoguardado transversal de formularios (healthcare: nunca perder captura).
// Doble respaldo: servidor (form_drafts, sobrevive logout/cambio de equipo) +
// localStorage (sobrevive pérdida de red). Uso:
//
//   const draft = useAutosave('agenda.cita', formRef);
//   draft.start()                  → vigila el form y guarda con debounce
//   draft.restoreAvailable         → ref(bool): hay borrador para ofrecer
//   draft.restore() / discard()    → aplicar o descartar el borrador
//   draft.clear()                  → tras envío exitoso (borra server + local)
import { ref, watch, onBeforeUnmount } from 'vue';
import { usePage } from '@inertiajs/vue3';

const DEBOUNCE_MS = 1500;

// ── Respaldo LOCAL por usuario (revisión de seguridad 2026-11-25) ─────────────────────
// Los borradores llevan PHI (diagnóstico, nota clínica, nota quirúrgica). La copia en
// localStorage sobrevivía al cierre de sesión y se guardaba con una llave SIN usuario: en un
// equipo compartido del hospital, quien entraba después recibía «hay un borrador» con el texto
// clínico del anterior (el servidor no tenía el suyo y se caía al respaldo local). Ahora la
// llave lleva el usuario, al salir se borran todos, y al entrar se tiran los de otras personas.
const PREFIJO = 'his.draft.';

function prefijoDe(userId) {
  return `${PREFIJO}u${userId ?? 'anon'}.`;
}

/** Borra los respaldos locales de borradores; con `conservarUserId`, deja solo los de esa persona. */
export function limpiarBorradoresLocales(conservarUserId = null) {
  try {
    const propio = conservarUserId != null ? prefijoDe(conservarUserId) : null;
    const llaves = [];
    for (let i = 0; i < localStorage.length; i += 1) {
      const k = localStorage.key(i);
      if (k && k.startsWith(PREFIJO) && !(propio && k.startsWith(propio))) llaves.push(k);
    }
    llaves.forEach((k) => localStorage.removeItem(k));
  } catch { /* almacenamiento bloqueado o privado: no hay nada que limpiar */ }
}

function xsrfToken() {
  const m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
  return m ? decodeURIComponent(m[1]) : '';
}

function jsonHeaders() {
  return {
    'Content-Type': 'application/json',
    'Accept': 'application/json',
    'X-XSRF-TOKEN': xsrfToken(),
    'X-Requested-With': 'XMLHttpRequest',
  };
}

export function useAutosave(formKey, formRef) {
  const localKey = `${prefijoDe(usePage().props.auth?.user?.id)}${formKey}`;
  const restoreAvailable = ref(false);
  const lastSavedAt = ref(null);
  let pendingDraft = null;
  let timer = null;
  let watching = false;
  let stopWatch = null;

  // Guarda en ambos respaldos. localStorage es síncrono (sobrevive beforeunload);
  // el server es fire-and-forget (keepalive para que sobreviva al cierre de pestaña).
  // `fetch` no falla con 302/401/419/422/500. Sin sesión, las rutas web redirigen al
  // login aunque se pida JSON (bootstrap/app.php solo responde JSON en api/*); `fetch` sigue la
  // redirección y recibe el 200 de /login, así que `res.ok` llega en true. Por eso se pregunta
  // PRIMERO por la sesión perdida y solo después por `res.ok`. «Autoguardado HH:MM» cambia
  // únicamente cuando el servidor guardó; con otro error queda la hora del último guardado real
  // y el respaldo local.
  function persist(payload) {
    try { localStorage.setItem(localKey, JSON.stringify(payload)); } catch { /* lleno/privado */ }
    fetch(`/drafts/${encodeURIComponent(formKey)}`, {
      method: 'PUT',
      headers: jsonHeaders(),
      body: JSON.stringify({ payload }),
      keepalive: true,
    }).then(() => { lastSavedAt.value = new Date(); }).catch(() => { /* queda el respaldo local */ });
  }

  function scheduleSave(payload) {
    clearTimeout(timer);
    timer = setTimeout(() => persist(payload), DEBOUNCE_MS);
  }

  // Busca borrador previo: el servidor manda; localStorage es fallback.
  // `validate(payload)` opcional: solo se ofrece restaurar si devuelve true
  // (p. ej. que el borrador pertenezca al mismo estudio seleccionado).
  async function check(validate = null) {
    restoreAvailable.value = false;
    pendingDraft = null;
    let serverPayload = null;
    try {
      const res = await fetch(`/drafts/${encodeURIComponent(formKey)}`, { headers: jsonHeaders() });
      if (res.ok) serverPayload = (await res.json()).payload;
    } catch { /* sin red: probamos local */ }
    if (!serverPayload) {
      try {
        const raw = localStorage.getItem(localKey);
        if (raw) serverPayload = JSON.parse(raw);
      } catch { /* corrupto */ }
    }
    if (serverPayload && typeof serverPayload === 'object' && (!validate || validate(serverPayload))) {
      pendingDraft = serverPayload;
      restoreAvailable.value = true;
    }
    return restoreAvailable.value;
  }

  function restore() {
    if (pendingDraft && formRef?.value && typeof formRef.value === 'object') {
      Object.assign(formRef.value, pendingDraft);
    }
    restoreAvailable.value = false;
  }

  function discard() {
    pendingDraft = null;
    restoreAvailable.value = false;
    clear();
  }

  // Vigilancia del form (deep) con debounce.
  function start() {
    if (watching || !formRef) return;
    watching = true;
    stopWatch = watch(formRef, (val) => scheduleSave({ ...val }), { deep: true });
  }

  function stop() {
    clearTimeout(timer);
    if (stopWatch) { stopWatch(); stopWatch = null; }
    watching = false;
  }

  // Tras envío exitoso: borrar ambos respaldos.
  function clear() {
    stop();
    try { localStorage.removeItem(localKey); } catch { /* noop */ }
    fetch(`/drafts/${encodeURIComponent(formKey)}`, {
      method: 'DELETE',
      headers: jsonHeaders(),
      keepalive: true,
    }).catch(() => {});
  }

  // Último flush si el usuario cierra la pestaña con cambios sin guardar.
  function flushNow() {
    clearTimeout(timer);
    if (watching && formRef?.value) persist({ ...formRef.value });
  }
  window.addEventListener('beforeunload', flushNow);
  onBeforeUnmount(() => {
    window.removeEventListener('beforeunload', flushNow);
    stop();
  });

  return { check, restore, discard, start, stop, clear, restoreAvailable, lastSavedAt };
}
