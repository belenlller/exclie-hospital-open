<script setup>
import { ref, computed, watch, onMounted } from 'vue';
import { router } from '@inertiajs/vue3';
import {
  CalendarPlus, Plus, ChevronLeft, ChevronRight, CheckCircle2,
  MapPin, CalendarClock, Scissors, X, Activity, Lock, CalendarDays, DoorOpen, Star,
} from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';
import { useCaps } from '@/composables/useCaps';
import PatientPicker from '@/Components/PatientPicker.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Textarea } from '@/Components/ui/textarea';
import { Dialog } from '@/Components/ui/dialog';
import EventCalendar from '@/Components/Calendar/EventCalendar.vue';

// ── Props (ver AgendaQxController::index) ────────────────────────────────────
const props = defineProps({
  patients: { type: Array, default: () => [] },
  branches: { type: Array, default: () => [] },
  payers: { type: Array, default: () => [] },
  services: { type: Array, default: () => [] },
  surgeons: { type: Array, default: () => [] },
  anesthesiologists: { type: Array, default: () => [] },
  nurses: { type: Array, default: () => [] },
  rooms: { type: Array, default: () => [] }, // recursos = quirófanos
  statuses: { type: Array, default: () => [] },
  selectedBranchId: { type: Number, default: null },
  successMessage: { type: String, default: '' },
  // ── Agendas (19-oct): quirófanos + consultorios en renta ──
  agenda: { type: String, default: 'qx' },
  defaultAgenda: { type: String, default: null },
  consultingRooms: { type: Array, default: () => [] }, // [{id, name, code, color, branchId, doctors:[{id,name}]}]
  appointmentStatuses: { type: Array, default: () => [] },
  equipmentWarnings: { type: Array, default: () => [] }, // fuera de servicio que NO bloquean
});
// Quirófanos bloqueados por biomédica (equipo de primera necesidad fuera de servicio).
const blockedRooms = computed(() => props.rooms.filter((r) => r.blockedBy?.length));

const { can: vcan } = useCaps();

// ── Estado del calendario ────────────────────────────────────────────────────
const VIEWS = [
  { key: 'timeGridDay', label: 'Día' },
  { key: 'timeGridWeek', label: 'Semana' },
  { key: 'dayGridMonth', label: 'Mes' },
  { key: 'resourceTimeGridDay', label: 'Recurso' },
];
const view = ref('resourceTimeGridDay');
const viewDate = ref(new Date());
const colorMode = ref('room'); // 'room' | 'status'
const rawSurgeries = ref([]);
const rawCitas = ref([]);

// ── Qué agenda se ve ─────────────────────────────────────────────────────────
// 'qx' = quirófanos · 'consultorios' = todos los consultorios · 'consultorio:{id}' = uno ·
// 'todas' = quirófanos + consultorios. Cada usuario elige su predefinida.
const agenda = ref(props.agenda);
const agendaOptions = computed(() => {
  const o = [{ value: 'qx', label: 'Quirófanos' }];
  if (props.consultingRooms.length) {
    o.push({ value: 'consultorios', label: 'Todos los consultorios' });
    props.consultingRooms.forEach((c) => o.push({
      value: `consultorio:${c.id}`,
      label: c.doctors.length ? `${c.name} · ${c.doctors.map((d) => d.name).join(', ')}` : `${c.name} (sin médico)`,
    }));
    o.push({ value: 'todas', label: 'Todas las agendas' });
  }
  return o;
});
const showsQx = computed(() => agenda.value === 'qx' || agenda.value === 'todas');
const showsConsult = computed(() => agenda.value !== 'qx');
const selectedConsultId = computed(() => (agenda.value.startsWith('consultorio:') ? Number(agenda.value.split(':')[1]) : null));
const isDefaultAgenda = computed(() => (props.defaultAgenda || null) === agenda.value);
function setDefaultAgenda() {
  router.put('/agendas/predeterminada', { agenda: agenda.value }, { preserveScroll: true, preserveState: true });
}
watch(agenda, (v) => {
  // La URL recuerda la agenda (recargar o compartir el enlace abre la misma).
  router.get('/agendas', { agenda: v }, { preserveState: true, preserveScroll: true, replace: true, only: ['agenda'] });
  reloadVisibleRange();
});
const CONSULT_PALETTE = ['#7c3aed', '#0891b2', '#db2777', '#65a30d', '#d97706', '#0ea5e9', '#6366f1', '#0d9488', '#be123c', '#4d7c0f'];
const visibleConsults = computed(() => props.consultingRooms.filter((c) =>
  (branchFilter.value == null || c.branchId === branchFilter.value)
  && (selectedConsultId.value == null || c.id === selectedConsultId.value)));
const consultColor = (c, i) => c.color || CONSULT_PALETTE[i % CONSULT_PALETTE.length];
const doctorsOf = (roomId) => props.consultingRooms.find((c) => c.id === roomId)?.doctors ?? [];

const isResourceView = computed(() => view.value.startsWith('resource'));
const branchFilter = computed(() => props.selectedBranchId);

// Paleta de respaldo para quirófanos sin color asignado.
const ROOM_PALETTE = ['#0d9488', '#6366f1', '#0891b2', '#d97706', '#db2777', '#65a30d', '#7c3aed', '#0ea5e9'];
const STATUS_COLORS = {
  sky:     { bg: 'rgba(14,165,233,0.12)', border: '#0ea5e9', text: '#0369a1' },
  amber:   { bg: 'rgba(245,158,11,0.14)', border: '#f59e0b', text: '#b45309' },
  emerald: { bg: 'rgba(16,185,129,0.12)', border: '#10b981', text: '#047857' },
  rose:    { bg: 'rgba(244,63,94,0.12)',  border: '#f43f5e', text: '#be123c' },
  neutral: { bg: 'rgba(100,116,139,0.12)', border: '#64748b', text: '#334155' },
};

function hexToTone(hex) {
  return { bg: hex + '20', border: hex, text: hex };
}
const roomColorMap = computed(() => {
  const map = {};
  props.rooms.forEach((r, i) => { map[r.id] = r.color || ROOM_PALETTE[i % ROOM_PALETTE.length]; });
  props.consultingRooms.forEach((c, i) => { map[`c-${c.id}`] = consultColor(c, i); });
  return map;
});

function toneForStatus(raw) {
  const s = (raw || '').toLowerCase();
  if (s.includes('cancel') || s.includes('reprog')) return 'rose';
  if (s === 'finalizada') return 'emerald';
  if (s.includes('sala') || s.includes('curso') || s.includes('recuper')) return 'amber';
  return 'sky'; // por_confirmar / confirmada / programada
}

// Citas: programada/confirmada (azul) · llegó (verde) · no asistió/cancelada (rojo).
function toneForCita(raw) {
  if (raw === 'llego') return 'emerald';
  if (raw === 'no_asistio' || raw === 'cancelada') return 'rose';
  return 'sky';
}

function colorFor(ev) {
  if (ev.extendedProps?.kind === 'cita' && colorMode.value !== 'room') return STATUS_COLORS[toneForCita(ev.extendedProps?.statusRaw)];
  if (colorMode.value === 'room') {
    const roomId = ev.resourceIds?.[0];
    const hex = roomColorMap.value[roomId];
    return hex ? hexToTone(hex) : STATUS_COLORS.neutral;
  }
  return STATUS_COLORS[toneForStatus(ev.extendedProps?.statusRaw)];
}

// Columna para las cirugías que se programaron SIN quirófano.
//
// Ya no se pueden crear así (el quirófano es obligatorio desde), pero las que quedaron
// de antes existían y NO SE VEÍAN: la vista por recurso sólo pinta lo que tiene recurso, así
// que una cirugía cobrable en Lista de Trabajo era invisible en el tablero del quirófano.
// Esconder un problema no lo arregla: se muestran aparte, para poder reprogramarlas.
const SIN_QUIROFANO = 'sin-asignar';

const visibleEvents = computed(() => [
  ...(showsQx.value ? rawSurgeries.value : []),
  ...(showsConsult.value ? rawCitas.value.filter((e) => selectedConsultId.value == null || e.extendedProps?.consultingRoomId === selectedConsultId.value) : []),
].filter((e) => branchFilter.value == null || e.extendedProps?.branchId === branchFilter.value));

const haySinQuirofano = computed(() => visibleEvents.value.some((e) => !e.resourceIds?.length));

const resources = computed(() => {
  const out = [];
  if (showsQx.value) {
    out.push(...props.rooms.filter((r) => branchFilter.value == null || r.branchId === branchFilter.value)
      .map((r) => (r.blockedBy?.length ? { ...r, title: `${r.title} · BLOQUEADO` } : r)));
    if (haySinQuirofano.value) out.push({ id: SIN_QUIROFANO, name: 'Sin asignar', color: '#94a3b8' });
  }
  if (showsConsult.value) {
    visibleConsults.value.forEach((c) => {
      const i = props.consultingRooms.indexOf(c);
      out.push({ id: `c-${c.id}`, title: c.code || c.name, name: c.name, color: consultColor(c, i) });
    });
  }
  return out;
});

const calendarEvents = computed(() =>
  visibleEvents.value.map((e) => {
    const c = colorFor(e);
    const resourceIds = e.resourceIds?.length ? e.resourceIds : [SIN_QUIROFANO];

    return { ...e, resourceIds, backgroundColor: c.bg, borderColor: c.border, textColor: c.text };
  }),
);

const legend = computed(() => {
  if (colorMode.value === 'room') {
    return resources.value.map((r, i) => ({ key: r.id, label: r.name, color: r.color || ROOM_PALETTE[i % ROOM_PALETTE.length] }));
  }
  if (!showsQx.value) {
    return [
      { key: 'sky', label: 'Programada / Confirmada', color: STATUS_COLORS.sky.border },
      { key: 'emerald', label: 'Llegó', color: STATUS_COLORS.emerald.border },
      { key: 'rose', label: 'No asistió / Cancelada', color: STATUS_COLORS.rose.border },
    ];
  }
  return [
    { key: 'sky', label: 'Por confirmar / Programada', color: STATUS_COLORS.sky.border },
    { key: 'amber', label: 'En sala / En curso / Recuperación', color: STATUS_COLORS.amber.border },
    { key: 'emerald', label: 'Finalizada', color: STATUS_COLORS.emerald.border },
    { key: 'rose', label: 'Cancelada / Reprogramada', color: STATUS_COLORS.rose.border },
  ];
});

// ── Título del periodo ───────────────────────────────────────────────────────
const periodTitle = computed(() => {
  const d = viewDate.value;
  if (view.value === 'dayGridMonth') return d.toLocaleDateString('es-MX', { month: 'long', year: 'numeric' });
  if (view.value === 'timeGridWeek') {
    const start = new Date(d); start.setDate(d.getDate() - d.getDay());
    const end = new Date(start); end.setDate(start.getDate() + 6);
    const fmt = (x) => x.toLocaleDateString('es-MX', { day: 'numeric', month: 'short' });
    return `${fmt(start)} – ${fmt(end)} ${end.getFullYear()}`;
  }
  return d.toLocaleDateString('es-MX', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
});

function shift(dir) {
  const d = new Date(viewDate.value);
  if (view.value === 'timeGridWeek') d.setDate(d.getDate() + 7 * dir);
  else if (view.value === 'dayGridMonth') d.setMonth(d.getMonth() + dir);
  else d.setDate(d.getDate() + dir);
  viewDate.value = d;
}
function goToday() { viewDate.value = new Date(); }
function setView(key) { view.value = key; }

function esc(s) {
  return String(s ?? '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
}
function eventContent(info) {
  const ep = info.event.extendedProps || {};
  const time = (info.event.start || new Date()).toLocaleTimeString('es-MX', { hour: '2-digit', minute: '2-digit', hour12: false });
  const patient = esc(ep.patient || info.event.title);
  const proc = esc(ep.kind === 'cita' ? [ep.procedure, ep.doctor].filter(Boolean).join(' · ') : (ep.procedure || ''));
  const isMonth = (info.view?.type || view.value) === 'dayGridMonth';
  if (isMonth) {
    return { html: `<div class="cr-ev cr-ev--month"><span class="cr-ev__time">${time}</span><span class="cr-ev__patient">${patient}</span></div>` };
  }
  return { html: `<div class="cr-ev"><span class="cr-ev__time">${time}</span><span class="cr-ev__patient">${patient}</span><span class="cr-ev__study">${proc}</span></div>` };
}

const calendarOptions = computed(() => ({ slotDuration: '00:15:00', slotHeight: 28, eventContent }));

function ymd(d) {
  const x = new Date(d);
  return new Date(x.getTime() - x.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
}
// RANGO VISIBLE del calendario. Antes, al guardar o al marcar un tiempo, se
// recargaba con {start: viewDate, end: viewDate} —un solo día—: en vista de
// semana o mes el calendario se VACIABA, y lo programado para otro día ni
// entraba en la ventana recargada. Parecía que no se había guardado.
const visibleRange = ref(null);

function onDatesSet(info) {
  visibleRange.value = { start: info.start, end: info.end };
  const q = `start=${ymd(info.start)}&end=${ymd(info.end)}${branchFilter.value != null ? `&branch_id=${branchFilter.value}` : ''}`;
  if (showsQx.value) {
    fetch(`/agenda-qx/events?${q}`)
      .then((res) => res.json())
      .then((data) => { rawSurgeries.value = data; })
      .catch((e) => console.error('Error cargando cirugías', e));
  }
  if (showsConsult.value) {
    fetch(`/agendas/citas?${q}`, { headers: { Accept: 'application/json' } })
      .then((res) => res.json())
      .then((data) => { rawCitas.value = Array.isArray(data) ? data : []; })
      .catch((e) => console.error('Error cargando citas', e));
  }
}

/** Recarga el rango que el usuario está viendo, no el día del cursor. */
function reloadVisibleRange() {
  onDatesSet(visibleRange.value ?? { start: viewDate.value, end: viewDate.value });
}

// ── Hover + detalle ──────────────────────────────────────────────────────────
const hover = ref(null);
function onEventEnter(info) {
  const ep = info.event.extendedProps || {};
  const je = info.jsEvent;
  hover.value = {
    patient: ep.patient || info.event.title,
    procedure: ep.procedure || '', surgeon: ep.surgeon || ep.doctor || '', room: ep.room || '',
    branch: ep.branch || '', status: ep.status || '',
    time: (info.event.start || new Date()).toLocaleString('es-MX', { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }),
    x: je ? je.clientX : 0, y: je ? je.clientY : 0,
  };
}
function onEventLeave() { hover.value = null; }

const eventDetailModal = ref(false);
const selectedEvent = ref(null);
function onEventClick(ev) {
  if (ev.extendedProps?.kind === 'cita') { hover.value = null; openCita(ev); return; }
  selectedEvent.value = { id: ev.id, title: ev.title, start: ev.start, extendedProps: ev.extendedProps || {} };
  hover.value = null;
  eventDetailModal.value = true;
}

// ── Control transoperatorio (confirmación, tiempos, estatus) ─────────────────
function refreshAfterAction() {
  eventDetailModal.value = false;
  reloadVisibleRange();
}
// El pase de ingreso ya no se marca solo.
//
// Antes esta función mandaba las tres verificaciones fijas en `true`. Un clic dejaba escrito en
// el expediente que la paciente estaba en ayuno, que había llegado y que lo financiero estaba en
// orden — esto último siendo falso cuando había saldo. El ayuno es un ítem de seguridad
// anestésica: que se marque solo no lo hace cierto.
const passModal = ref(false);
const pase = ref({ fasting_confirmed: false, patient_arrived: false, financial_ok: false, financial_exception_reason: '' });
const paseSaldo = computed(() => Number(selectedEvent.value?.extendedProps?.saldo || 0));
const paseNecesitaMotivo = computed(() => pase.value.financial_ok && paseSaldo.value > 0);
const pasePuedeGuardar = computed(() =>
  pase.value.fasting_confirmed && pase.value.patient_arrived
  && (!paseNecesitaMotivo.value || pase.value.financial_exception_reason.trim().length > 2));

function confirmSurgery() {
  pase.value = { fasting_confirmed: false, patient_arrived: false, financial_ok: false, financial_exception_reason: '' };
  passModal.value = true;
}
function guardarPase() {
  router.post(`/agenda-qx/surgeries/${selectedEvent.value.id}/confirm`, pase.value, {
    preserveScroll: true,
    onSuccess: () => { passModal.value = false; refreshAfterAction(); },
  });
}
const TIME_MARKS = [
  { mark: 'entered_room', label: 'Ingreso a sala' },
  { mark: 'anesthesia', label: 'Inicio anestesia' },
  { mark: 'incision', label: 'Incisión' },
  { mark: 'closure', label: 'Cierre' },
  { mark: 'anesthesia_end', label: 'Término anestesia' },
  { mark: 'exit', label: 'Salida de sala' },
];
// Mismo orden y llaves que Surgery::ANESTHESIA_TYPES (se guardan como «General + Local»).
const ANESTHESIA_TYPES = { general: 'General', regional: 'Regional', local: 'Local', sedacion: 'Sedación' };
function markTime(mark) {
  router.post(`/agenda-qx/surgeries/${selectedEvent.value.id}/times`, { mark }, { preserveScroll: true, onSuccess: refreshAfterAction });
}
// El motivo de cancelación se capturaba con `window.prompt()`.
//
// Ese cuadro nativo no tiene las tres categorías que su propio texto sugería, no lleva el estilo
// de la aplicación, y si la usuaria lo cerraba el motivo quedaba `null` y **la cancelación seguía
// adelante igual**. En una tablet de quirófano es especialmente hostil. Y ese motivo alimenta el
// reporte de cancelaciones y la bitácora: sin él, el reporte no dice nada.
const CATEGORIAS_CANCELACION = [
  { value: 'paciente', label: 'Paciente (no llegó, desistió, no cumplió ayuno…)' },
  { value: 'administrativo', label: 'Administrativo (pago, convenio, documentación…)' },
  { value: 'medico', label: 'Médico (condición clínica, disponibilidad del equipo…)' },
];
const cancelModal = ref(false);
const cancelacion = ref({ status: 'cancelada', categoria: '', detalle: '' });
const cancelacionPuedeGuardar = computed(() => !!cancelacion.value.categoria && cancelacion.value.detalle.trim().length > 2);

function setStatus(status) {
  if (status === 'cancelada' || status === 'reprogramada') {
    cancelacion.value = { status, categoria: '', detalle: '' };
    cancelModal.value = true;
    return;
  }
  router.post(`/agenda-qx/surgeries/${selectedEvent.value.id}/status`, { status, cancellation_reason: null }, { preserveScroll: true, onSuccess: refreshAfterAction });
}
function guardarCancelacion() {
  const { status, categoria, detalle } = cancelacion.value;
  router.post(`/agenda-qx/surgeries/${selectedEvent.value.id}/status`,
    { status, cancellation_reason: `${categoria}: ${detalle.trim()}` },
    { preserveScroll: true, onSuccess: () => { cancelModal.value = false; refreshAfterAction(); } });
}
function formatDateTime(value) {
  if (!value) return '';
  return new Date(value).toLocaleString('es-MX', { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
}

// ── Programar cirugía ────────────────────────────────────────────────────────
const scheduleModal = ref(false);
const successVisible = ref(!!props.successMessage);

// Errores del servidor (entre ellos el rechazo M1: «este servicio es de consultorio,
// se registra en Lista de Trabajo»). Sin esto el modal se quedaba mudo y el usuario
// creía que el guardado se había perdido.
const formErrors = ref({});

const form = ref({
  patient_id: null, branch_id: null, operating_room_id: null,
  study_type_id: null,
  surgeon_id: null, assistant_surgeon_id: null, second_assistant_surgeon_id: null, anesthesiologist_id: null, instrumentista_id: null, circulante_id: null,
  payer_id: null,
  scheduled_start: '', scheduled_end: '', estimated_minutes: 60,
  priority: 'electiva', asa: '', diagnosis_pre: '', procedure_planned: '',
  laterality: '', anesthesia_types: [], notes: '',
});

const formBranchRooms = computed(() => props.rooms.filter((r) => r.branchId === form.value.branch_id));

// El buscador de paciente (recientes al abrir + autocomplete desde el 2º carácter
// + alta rápida) vive ahora en PatientPicker, compartido con la Lista de Trabajo (M1).

function toLocalInput(date) {
  return new Date(date.getTime() - date.getTimezoneOffset() * 60000).toISOString().substring(0, 16);
}
/**
 * La dependencia decide el PRECIO, así que no puede salir de la posición en la lista.
 *
 * Antes: `props.payers[0]?.id`, o sea el primero por orden alfabético, que hoy es «Medico
 * Tratante». Un clic de más y la cirugía se cotizaba a $35,000 en vez de $38,000, y nadie lo
 * notaba hasta el cobro. Con un convenio nuevo dado de alta, mañana podía ser cualquier otro.
 *
 * Ahora se busca «Público en General» por nombre normalizado. Si no está en el catálogo, se deja
 * VACÍO a propósito: obligar a elegir es mejor que acertar por accidente.
 */
function dependenciaPorDefecto() {
  const normaliza = (t) => (t || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim();
  const publico = props.payers.find((p) => normaliza(p.name) === 'publico en general');
  return publico?.id ?? null;
}

function resetForm(startDate = new Date(), roomId = null) {
  const end = new Date(startDate.getTime() + 60 * 60000); // default +60 min
  const branchId = branchFilter.value ?? props.branches[0]?.id ?? null;
  // Si la unidad tiene UN solo quirófano, va preseleccionado. El quirófano es obligatorio
  // y hacer que se elija a mano lo único que hay sólo produce olvidos.
  const roomsDeLaUnidad = props.rooms.filter((r) => r.branchId === branchId);
  form.value = {
    patient_id: null,
    branch_id: branchId,
    operating_room_id: roomId ?? (roomsDeLaUnidad.length === 1 ? roomsDeLaUnidad[0].id : null),
    study_type_id: null,
    surgeon_id: null, assistant_surgeon_id: null, second_assistant_surgeon_id: null, anesthesiologist_id: null, instrumentista_id: null, circulante_id: null,
    payer_id: dependenciaPorDefecto(),
    scheduled_start: toLocalInput(startDate),
    scheduled_end: toLocalInput(end),
    estimated_minutes: 60,
    priority: 'electiva', asa: '', diagnosis_pre: '', procedure_planned: '',
    laterality: '', anesthesia_types: [], notes: '',
  };
  // patient_id vuelve a null: PatientPicker observa el v-model y se limpia solo.
  formErrors.value = {};
}
function openScheduleModal() { resetForm(); scheduleModal.value = true; }
function onDateClick(info) {
  // El clic en un horario del calendario abre EL MISMO formulario que el botón, así que
  // exige LA MISMA capacidad. Sin esta comprobación, un puesto sin permiso para programar
  // veía el botón oculto —correcto— pero llenaba trece campos por el calendario y recibía
  // un 403 en blanco al guardar, con el formulario perdido.
  if (!vcan('menu.agenda_qx', 'crear')) return;

  // Clic en la columna de un consultorio (o en una agenda solo de consultorios) → cita.
  const resId = info.resource ? String(info.resource.id) : '';
  if (resId.startsWith('c-') || (!resId && showsConsult.value && !showsQx.value) || (!resId && agenda.value === 'todas')) {
    if (props.consultingRooms.length) { openNewCita(info.date, resId.startsWith('c-') ? Number(resId.slice(2)) : null); return; }
  }

  const roomId = info.resource ? Number(info.resource.id) : null;
  resetForm(info.date, roomId);
  scheduleModal.value = true;
}

const durationError = computed(() => {
  const { scheduled_start, scheduled_end } = form.value;
  if (!scheduled_start || !scheduled_end) return '';
  const diff = (new Date(scheduled_end) - new Date(scheduled_start)) / 60000;
  return diff < 15 ? 'La duración mínima de una cirugía es de 15 minutos.' : '';
});

function saveSurgery() {
  if (durationError.value) return;
  formErrors.value = {};
  router.post('/agenda-qx/surgeries', form.value, {
    // El servidor manda cada error como lista; aquí se muestra el primero de cada campo.
    onError: (bag) => {
      formErrors.value = Object.fromEntries(Object.entries(bag).map(([k, v]) => [k, Array.isArray(v) ? v[0] : v]));
    },
    onSuccess: () => {
      scheduleModal.value = false;
      reloadVisibleRange();
    },
  });
}

// ── Citas de consultorio (solo apartan horario) ───────────────────────────────
const citaModal = ref(false);
const citaErrors = ref({});
const citaSaving = ref(false);
const blankCita = (start = new Date(), roomId = null) => {
  const room = roomId ?? selectedConsultId.value ?? visibleConsults.value.find((c) => c.doctors.length)?.id ?? null;
  const docs = doctorsOf(room);
  return {
    id: null, status: 'programada', consulting_room_id: room, doctor_id: docs.length === 1 ? docs[0].id : null,
    patient_id: null, contact_name: '', contact_phone: '', reason: '', notes: '',
    starts_at: toLocalInput(start), duration: 30, cancellation_reason: '',
  };
};
const citaForm = ref(blankCita());
const citaDoctors = computed(() => doctorsOf(citaForm.value.consulting_room_id));
watch(() => citaForm.value.consulting_room_id, (room) => {
  const docs = doctorsOf(room);
  if (!docs.some((d) => d.id === citaForm.value.doctor_id)) citaForm.value.doctor_id = docs.length === 1 ? docs[0].id : null;
});
const citaPuedeGuardar = computed(() => citaForm.value.consulting_room_id && citaForm.value.doctor_id && citaForm.value.starts_at
  && (citaForm.value.patient_id || citaForm.value.contact_name.trim()));
const citaEditable = computed(() => !citaForm.value.id || vcan('menu.agenda_qx', 'editar'));
const bag = (b) => Object.fromEntries(Object.entries(b).map(([k, v]) => [k, Array.isArray(v) ? v[0] : v]));

function openNewCita(start = new Date(), roomId = null) {
  citaForm.value = blankCita(start, roomId);
  citaErrors.value = {};
  citaModal.value = true;
}
function openCita(ev) {
  const ep = ev.extendedProps || {};
  const start = new Date(ev.start);
  const end = ev.end ? new Date(ev.end) : new Date(start.getTime() + 30 * 60000);
  citaForm.value = {
    id: ep.appointmentId, status: ep.statusRaw, consulting_room_id: ep.consultingRoomId, doctor_id: ep.doctorId,
    patient_id: ep.patientId ?? null, contact_name: ep.contactName || '', contact_phone: ep.patientId ? '' : (ep.phone || ''),
    reason: ep.reason || '', notes: ep.notes || '', starts_at: toLocalInput(start),
    duration: Math.max(5, Math.round((end - start) / 60000)), cancellation_reason: '',
    patientLabel: ep.patientId ? ep.patient : '',
  };
  citaErrors.value = {};
  citaModal.value = true;
}
function saveCita() {
  citaSaving.value = true;
  citaErrors.value = {};
  const opts = {
    preserveScroll: true, preserveState: true,
    onError: (b) => { citaErrors.value = bag(b); },
    onSuccess: () => { citaModal.value = false; reloadVisibleRange(); },
    onFinish: () => { citaSaving.value = false; },
  };
  if (citaForm.value.id) router.put(`/agendas/citas/${citaForm.value.id}`, citaForm.value, opts);
  else router.post('/agendas/citas', citaForm.value, opts);
}
function setCitaStatus(status) {
  if (status === 'cancelada' && !citaForm.value.cancellation_reason.trim()) {
    citaErrors.value = { cancellation_reason: 'Escribe el motivo de la cancelación.' };
    return;
  }
  router.post(`/agendas/citas/${citaForm.value.id}/estatus`, { status, cancellation_reason: citaForm.value.cancellation_reason }, {
    preserveScroll: true, preserveState: true,
    onError: (b) => { citaErrors.value = bag(b); },
    onSuccess: () => { citaModal.value = false; reloadVisibleRange(); },
  });
}

onMounted(() => {
  form.value.branch_id = branchFilter.value ?? props.branches[0]?.id ?? null;
});
</script>

<template>
  <AppLayout>
    <div v-if="successVisible && successMessage" class="mb-4 flex items-center justify-between gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">
      <span class="flex items-center gap-2"><CheckCircle2 class="h-4 w-4" /> {{ successMessage }}</span>
      <button @click="successVisible = false"><X class="h-4 w-4" /></button>
    </div>

    <div class="grid grid-cols-1 gap-4 lg:grid-cols-[280px_1fr]">
      <!-- Panel -->
      <Card class="cr-rise h-fit">
        <CardContent class="space-y-4 p-4">
          <div class="flex items-center gap-2">
            <component :is="agenda === 'qx' ? Scissors : (agenda === 'todas' ? CalendarDays : DoorOpen)" class="h-[18px] w-[18px] text-primary" />
            <h2 class="text-sm font-semibold text-foreground">
              {{ agenda === 'qx' ? 'Programación quirúrgica' : (agenda === 'todas' ? 'Todas las agendas' : 'Agenda de consultorio') }}
            </h2>
          </div>
          <p class="text-xs text-muted-foreground">
            {{ agenda === 'qx' ? 'Elija vista y quirófano arriba, o registre una cirugía con el botón.'
              : 'Elija la agenda arriba. La cita solo aparta el horario del médico en su consultorio.' }}
          </p>
          <Button v-if="showsQx && vcan('menu.agenda_qx', 'crear')" variant="primary" class="w-full" @click="openScheduleModal">
            <Plus class="h-4 w-4" /> Programar Cirugía
          </Button>
          <Button v-if="showsConsult && vcan('menu.agenda_qx', 'crear') && visibleConsults.some(c => c.doctors.length)"
                  :variant="showsQx ? 'secondary' : 'primary'" class="w-full" @click="openNewCita()">
            <Plus class="h-4 w-4" /> Nueva cita
          </Button>
          <p v-if="showsConsult && !visibleConsults.some(c => c.doctors.length)" class="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
            {{ consultingRooms.length ? 'Ningún médico tiene asignado este consultorio. Asígnalo en Menú → Médicos.' : 'Aún no hay consultorios: dalos de alta en Catálogos → Consultorios.' }}
          </p>
          <Button v-if="showsQx" variant="secondary" size="sm" class="w-full" @click="router.get('/agenda-qx/reportes')">
            <Activity class="h-4 w-4" /> Reportes quirúrgicos
          </Button>

          <!-- Biomédica: bloqueos y avisos de equipo fuera de servicio. -->
          <div v-if="showsQx && blockedRooms.length" class="space-y-1 rounded-md border border-rose-300 bg-rose-50 px-3 py-2 text-xs text-rose-800">
            <p v-for="r in blockedRooms" :key="r.id"><Lock class="mr-1 inline h-3 w-3" /><strong>{{ r.name }} bloqueado:</strong> {{ r.blockedBy.join(', ') }} fuera de servicio.</p>
          </div>
          <div v-if="showsQx && equipmentWarnings.length" class="space-y-1 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-800">
            <p v-for="e in equipmentWarnings" :key="e.id">Aviso: {{ e.name }}{{ e.room ? ` (${e.room})` : '' }} fuera de servicio. No bloquea el quirófano.</p>
          </div>

          <!-- Agenda predefinida: cada usuario abre «Agendas» en la suya. -->
          <div class="rounded-md border border-border px-3 py-2 text-xs">
            <p v-if="isDefaultAgenda" class="flex items-center gap-1.5 text-foreground"><Star class="h-3.5 w-3.5 fill-amber-400 text-amber-500" /> Es tu agenda predefinida</p>
            <button v-else type="button" class="flex items-center gap-1.5 font-medium text-primary hover:underline" @click="setDefaultAgenda">
              <Star class="h-3.5 w-3.5" /> Hacer esta mi agenda predefinida
            </button>
          </div>

          <div class="space-y-2">
            <Label class="text-xs">Color por</Label>
            <div class="flex rounded-md border border-border p-0.5 text-xs">
              <button class="flex-1 rounded px-2 py-1 transition-colors" :class="colorMode === 'room' ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:text-foreground'" @click="colorMode = 'room'">{{ agenda === 'qx' ? 'Quirófano' : (showsQx ? 'Sala' : 'Consultorio') }}</button>
              <button class="flex-1 rounded px-2 py-1 transition-colors" :class="colorMode === 'status' ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:text-foreground'" @click="colorMode = 'status'">Estatus</button>
            </div>
          </div>

          <div class="space-y-1.5">
            <div class="text-[11px] font-medium uppercase tracking-wide text-muted-foreground">{{ colorMode === 'room' ? (agenda === 'qx' ? 'Quirófanos' : (showsQx ? 'Salas' : 'Consultorios')) : 'Estatus' }}</div>
            <div v-for="l in legend" :key="l.key" class="flex items-center gap-2 text-xs text-foreground">
              <span class="inline-block h-2.5 w-2.5 rounded-full" :style="{ background: l.color }"></span>{{ l.label }}
            </div>
          </div>
        </CardContent>
      </Card>

      <!-- Calendario -->
      <Card class="cr-rise overflow-hidden">
        <CardContent class="space-y-3 p-3">
          <div class="flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between">
            <div class="flex flex-wrap items-center gap-2">
            <!-- Lista desplegable de AGENDAS (19-oct): quirófanos, cada consultorio, todas. -->
            <Select v-model="agenda" class="h-8 w-64 text-xs" aria-label="Agenda">
              <option v-for="o in agendaOptions" :key="o.value" :value="o.value">{{ o.label }}</option>
            </Select>
            <div class="flex rounded-md border border-border p-0.5 text-xs">
              <button v-for="v in VIEWS" :key="v.key" class="rounded px-3 py-1.5 transition-colors" :class="view === v.key ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:text-foreground'" @click="setView(v.key)">{{ v.label }}</button>
            </div>
            </div>
            <div class="flex items-center gap-2">
              <Button variant="secondary" size="sm" @click="shift(-1)"><ChevronLeft class="h-4 w-4" /></Button>
              <Button variant="secondary" size="sm" @click="goToday">Hoy</Button>
              <Button variant="secondary" size="sm" @click="shift(1)"><ChevronRight class="h-4 w-4" /></Button>
              <span class="ml-1 text-sm font-medium capitalize text-foreground">{{ periodTitle }}</span>
            </div>
          </div>

          <div :class="['cr-agenda h-[calc(100vh-13rem)] min-h-[640px] overflow-hidden rounded-lg border border-border', isResourceView ? 'cr-agenda--resource' : '']">
            <EventCalendar
              :view="view" :date="viewDate" :events="calendarEvents" :resources="resources" :options="calendarOptions"
              @dates-set="onDatesSet" @event-click="onEventClick" @event-mouse-enter="onEventEnter" @event-mouse-leave="onEventLeave" @date-click="onDateClick"
            />
          </div>
          <p v-if="isResourceView && !resources.length" class="text-xs text-muted-foreground">
            Esta unidad no tiene {{ showsQx ? 'quirófanos' : 'consultorios' }} registrados. Agréguelos en <strong>Catálogos → {{ showsQx ? 'Quirófanos' : 'Consultorios' }}</strong> para usar la vista por recurso.
          </p>
        </CardContent>
      </Card>
    </div>

    <!-- Popover hover -->
    <div v-if="hover" class="pointer-events-none fixed z-50 w-64 rounded-lg border border-border bg-popover p-3 text-xs shadow-lg" :style="{ left: hover.x + 12 + 'px', top: hover.y + 12 + 'px' }">
      <div class="mb-1 font-semibold text-foreground">{{ hover.patient }}</div>
      <div v-if="hover.procedure" class="text-muted-foreground">{{ hover.procedure }}</div>
      <div class="mt-1 flex items-center gap-1 text-muted-foreground"><CalendarClock class="h-3.5 w-3.5" /> {{ hover.time }}</div>
      <div v-if="hover.room" class="flex items-center gap-1 text-muted-foreground"><MapPin class="h-3.5 w-3.5" /> {{ hover.room }}</div>
      <div v-if="hover.surgeon" class="text-muted-foreground">Cirujano: {{ hover.surgeon }}</div>
      <div v-if="hover.status" class="mt-1"><Badge variant="secondary">{{ hover.status }}</Badge></div>
    </div>

    <!-- Modal: Programar cirugía -->
    <Dialog v-model:open="scheduleModal" variant="modal" title="Programar Cirugía" content-class="max-w-2xl">
      <template #default="{ close }">
        <div class="flex max-h-[85vh] flex-col">
          <div class="flex shrink-0 items-center gap-2 border-b border-border px-6 py-4">
            <Scissors class="h-[18px] w-[18px] text-primary" />
            <h2 class="text-base font-semibold text-foreground">Programar Cirugía</h2>
          </div>

          <div class="flex-1 space-y-4 overflow-y-auto px-6 py-5">
            <!-- Paciente: componente compartido con la Lista de Trabajo (M1) -->
            <PatientPicker v-model="form.patient_id" :patients="patients" />
            <p v-if="formErrors.patient_id" class="text-xs text-rose-600">{{ formErrors.patient_id }}</p>

            <!-- Servicio (study_type): liga la cirugía al procedimiento para cobro + insumos + diagnóstico -->
            <div class="space-y-1.5">
              <Label>Servicio quirúrgico <span class="text-rose-600">*</span></Label>
              <Select v-model="form.study_type_id">
                <option :value="null">— Selecciona el servicio del catálogo —</option>
                <option v-for="s in services" :key="s.id" :value="s.id">{{ s.name }}</option>
              </Select>
              <p v-if="formErrors.study_type_id" class="text-xs text-rose-600">{{ formErrors.study_type_id }}</p>
              <p class="text-[11px] text-muted-foreground">
                Solo aparecen los servicios marcados como <strong>«Es QX»</strong> en Catálogos.
                Define el precio (cobro), los insumos (BOM) y el diagnóstico; la cirugía aparecerá en Lista de Trabajo.
              </p>
            </div>

            <!-- Quirófano / Cirujano / Dependencia -->
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
              <div class="space-y-1.5">
                <Label>Unidad</Label>
                <Select v-model="form.branch_id"><option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option></Select>
              </div>
              <div class="space-y-1.5">
                <Label>Quirófano</Label>
                <Select v-model="form.operating_room_id"><option :value="null">— Selecciona —</option><option v-for="r in formBranchRooms" :key="r.id" :value="r.id">{{ r.name }}</option></Select>
                <p v-if="formErrors.operating_room_id" class="text-xs text-rose-600">{{ formErrors.operating_room_id }}</p>
              </div>
              <div class="space-y-1.5">
                <Label>Dependencia <span class="text-rose-600">*</span></Label>
                <Select v-model="form.payer_id"><option :value="null">—</option><option v-for="p in payers" :key="p.id" :value="p.id">{{ p.name }}</option></Select>
                <p v-if="formErrors.payer_id" class="text-xs text-rose-600">{{ formErrors.payer_id }}</p>
              </div>
            </div>

            <!-- Equipo quirúrgico (catálogos separados) -->
            <div class="rounded-md border border-border bg-muted/20 p-3">
              <div class="mb-2 text-[11px] font-medium uppercase tracking-wide text-muted-foreground">Equipo quirúrgico</div>
              <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <div class="space-y-1.5">
                  <Label>Cirujano principal</Label>
                  <Select v-model="form.surgeon_id"><option :value="null">—</option><option v-for="s in surgeons" :key="s.id" :value="s.id">{{ s.name }}<template v-if="s.professional_id"> · Céd. {{ s.professional_id }}</template></option></Select>
                  <p v-if="formErrors.surgeon_id" class="text-xs text-rose-600">{{ formErrors.surgeon_id }}</p>
                </div>
                <div class="grid grid-cols-2 gap-3">
                  <div class="space-y-1.5">
                    <Label>1er ayudante</Label>
                    <Select v-model="form.assistant_surgeon_id"><option :value="null">—</option><option v-for="s in surgeons" :key="s.id" :value="s.id">{{ s.name }}</option></Select>
                  </div>
                  <div class="space-y-1.5">
                    <Label>2º ayudante</Label>
                    <Select v-model="form.second_assistant_surgeon_id"><option :value="null">—</option><option v-for="s in surgeons" :key="s.id" :value="s.id" :disabled="s.id === form.assistant_surgeon_id">{{ s.name }}</option></Select>
                    <p v-if="formErrors.second_assistant_surgeon_id" class="text-xs text-rose-600">{{ formErrors.second_assistant_surgeon_id }}</p>
                  </div>
                </div>
                <div class="space-y-1.5">
                  <Label>Anestesiólogo</Label>
                  <Select v-model="form.anesthesiologist_id"><option :value="null">—</option><option v-for="s in anesthesiologists" :key="s.id" :value="s.id">{{ s.name }}</option></Select>
                  <p v-if="formErrors.anesthesiologist_id" class="text-xs text-rose-600">{{ formErrors.anesthesiologist_id }}</p>
                </div>
                <div class="grid grid-cols-2 gap-3">
                  <div class="space-y-1.5">
                    <Label>Instrumentista</Label>
                    <Select v-model="form.instrumentista_id"><option :value="null">—</option><option v-for="n in nurses" :key="n.id" :value="n.id">{{ n.name }}</option></Select>
                  </div>
                  <div class="space-y-1.5">
                    <Label>Circulante</Label>
                    <Select v-model="form.circulante_id"><option :value="null">—</option><option v-for="n in nurses" :key="n.id" :value="n.id">{{ n.name }}</option></Select>
                  </div>
                </div>
              </div>
            </div>

            <div class="grid grid-cols-2 gap-3 sm:max-w-xs">
              <div class="space-y-1.5">
                <Label>Prioridad</Label>
                <Select v-model="form.priority"><option value="electiva">Electiva</option><option value="urgente">Urgente</option></Select>
              </div>
              <div class="space-y-1.5">
                <Label>ASA</Label>
                <Select v-model="form.asa"><option value="">—</option><option v-for="a in ['I','II','III','IV','V','VI','I-E','II-E','III-E']" :key="a" :value="a">{{ a }}</option></Select>
              </div>
            </div>

            <!-- Horario -->
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
              <div class="space-y-1.5"><Label>Inicio</Label><Input v-model="form.scheduled_start" type="datetime-local" /></div>
              <div class="space-y-1.5"><Label>Fin</Label><Input v-model="form.scheduled_end" type="datetime-local" /></div>
              <div class="space-y-1.5"><Label>Duración estimada (min)</Label><Input v-model.number="form.estimated_minutes" type="number" min="5" /></div>
            </div>
            <p v-if="durationError" class="text-xs text-rose-600">{{ durationError }}</p>
            <p v-if="formErrors.scheduled_end" class="text-xs text-rose-600">{{ formErrors.scheduled_end }}</p>

            <!-- Clínico -->
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
              <div class="space-y-1.5"><Label>Diagnóstico preoperatorio</Label><Input v-model="form.diagnosis_pre" placeholder="ej. Hipomastia bilateral" /></div>
              <div class="space-y-1.5"><Label>Procedimiento planeado</Label><Input v-model="form.procedure_planned" placeholder="ej. Mamoplastia de aumento con implantes" /></div>
              <div class="space-y-1.5">
                <Label>Lateralidad</Label>
                <Select v-model="form.laterality"><option value="">— N/A —</option><option value="izquierda">Izquierda</option><option value="derecha">Derecha</option><option value="bilateral">Bilateral</option></Select>
              </div>
              <div class="space-y-1.5">
                <Label>Tipo de anestesia <span class="font-normal text-muted-foreground">(puede ser más de uno)</span></Label>
                <div class="flex flex-wrap gap-x-4 gap-y-1.5 pt-1">
                  <label v-for="(label, key) in ANESTHESIA_TYPES" :key="key" class="flex items-center gap-1.5 text-sm text-foreground">
                    <input v-model="form.anesthesia_types" type="checkbox" :value="key" class="h-4 w-4" /> {{ label }}
                  </label>
                </div>
              </div>
            </div>
            <div class="space-y-1.5"><Label>Notas / requerimientos especiales</Label><Textarea v-model="form.notes" rows="2" placeholder="ej. Implantes de 300 cc, hemoderivados, equipo específico…" /></div>
          </div>

          <!-- El pie siempre está a la vista; el cuerpo hace scroll. Si el servidor rechaza la
               cirugía (choque de quirófano/cirujano/anestesiólogo, campo faltante), el motivo
               se repite aquí: antes el botón «Programar» parecía no hacer nada. -->
          <div v-if="Object.keys(formErrors).length" class="shrink-0 border-t border-rose-200 bg-rose-50 px-6 py-2 text-xs text-rose-700" role="alert">
            <p class="font-medium">No se programó la cirugía:</p>
            <ul class="list-disc pl-4">
              <li v-for="(msg, campo) in formErrors" :key="campo">{{ msg }}</li>
            </ul>
          </div>
          <div class="flex shrink-0 items-center justify-between gap-2 border-t border-border px-6 py-4">
            <span class="text-xs text-muted-foreground">Estado inicial: <strong>Por confirmar</strong></span>
            <div class="flex gap-2">
              <Button variant="secondary" @click="close">Cancelar</Button>
              <Button variant="primary" :disabled="!form.patient_id || !form.study_type_id || !form.payer_id || !!durationError" @click="saveSurgery">
                <Scissors class="h-4 w-4" /> Programar
              </Button>
            </div>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- Modal: detalle de cirugía -->
    <Dialog v-model:open="eventDetailModal" variant="modal" title="Detalle de cirugía" content-class="max-w-md">
      <template #default="{ close }">
        <div class="flex flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4"><h2 class="text-base font-semibold text-foreground">Detalle de cirugía</h2></div>
          <div v-if="selectedEvent" class="flex-1 space-y-2 overflow-y-auto px-6 py-5 text-sm">
            <div><span class="text-muted-foreground">Paciente:</span> <span class="font-medium text-foreground">{{ selectedEvent.extendedProps.patient }}</span></div>
            <div><span class="text-muted-foreground">Procedimiento:</span> {{ selectedEvent.extendedProps.procedure || '—' }}</div>
            <div class="flex items-center gap-1"><CalendarClock class="h-3.5 w-3.5 text-muted-foreground" /> {{ formatDateTime(selectedEvent.start) }}</div>
            <div v-if="selectedEvent.extendedProps.room"><span class="text-muted-foreground">Quirófano:</span> {{ selectedEvent.extendedProps.room }}</div>
            <div v-if="selectedEvent.extendedProps.surgeon"><span class="text-muted-foreground">Cirujano:</span> {{ selectedEvent.extendedProps.surgeon }}</div>
            <div v-if="selectedEvent.extendedProps.anesthesiologist"><span class="text-muted-foreground">Anestesiólogo:</span> {{ selectedEvent.extendedProps.anesthesiologist }}</div>
            <div><span class="text-muted-foreground">Unidad:</span> {{ selectedEvent.extendedProps.branch }}</div>
            <div class="flex flex-wrap items-center gap-2">
              <Badge variant="secondary">{{ selectedEvent.extendedProps.status }}</Badge>
              <Badge v-if="selectedEvent.extendedProps.priority === 'urgente'" variant="destructive">Urgente</Badge>
              <Badge v-if="selectedEvent.extendedProps.confirmed" variant="success">Confirmada</Badge>
            </div>

            <!-- Control transoperatorio. M1: solo para el equipo de la cirugía o quien gestiona la
                 agenda (`canManage` lo calcula el servidor con la misma regla que lo exige). -->
            <p v-if="!selectedEvent.extendedProps.canManage" class="mt-3 rounded-md border border-border bg-muted/20 p-3 text-xs text-muted-foreground">
              Solo el equipo de esta cirugía o quien gestiona la agenda de quirófanos confirma, marca tiempos o cambia su estatus.
            </p>
            <div v-else class="mt-3 rounded-md border border-border bg-muted/20 p-3">
              <div class="mb-2 text-[11px] font-medium uppercase tracking-wide text-muted-foreground">Control transoperatorio</div>
              <Button v-if="!selectedEvent.extendedProps.confirmed" variant="secondary" size="sm" class="mb-2 w-full" @click="confirmSurgery">
                <CheckCircle2 class="h-3.5 w-3.5" /> Confirmar paciente (ayuno + financiero)
              </Button>
              <div class="grid grid-cols-2 gap-1.5">
                <Button
                  v-for="t in TIME_MARKS" :key="t.mark" variant="secondary" size="sm"
                  :disabled="t.mark === 'incision' && !selectedEvent.extendedProps.timeOutReady"
                  :title="t.mark === 'incision' && !selectedEvent.extendedProps.timeOutReady ? 'Bloqueado: valida la pausa quirúrgica (Time Out) en el checklist de cirugía segura' : ''"
                  @click="markTime(t.mark)"
                >{{ t.label }}</Button>
              </div>
              <p v-if="!selectedEvent.extendedProps.timeOutReady" class="mt-1 flex items-center gap-1 text-[11px] text-amber-600">
                <Lock class="h-3 w-3" /> Incisión bloqueada hasta validar el Time Out (checklist de cirugía segura).
              </p>
              <div class="mt-2 flex gap-1.5">
                <Button variant="primary" size="sm" class="flex-1" @click="setStatus('finalizada')">Finalizar</Button>
                <Button variant="destructive" size="sm" class="flex-1" @click="setStatus('cancelada')">Cancelar</Button>
              </div>
            </div>
          </div>
          <div class="flex shrink-0 justify-end border-t border-border px-6 py-4"><Button variant="secondary" @click="close">Cerrar</Button></div>
        </div>
      </template>
    </Dialog>

    <!-- Pase de ingreso. Las tres casillas nacen DESMARCADAS: quien confirma, confirma. -->
    <Dialog v-model:open="passModal" variant="modal" title="Confirmar paciente" content-class="max-w-md">
      <div class="space-y-4 p-5">
        <h2 class="text-base font-semibold text-foreground">Pase de ingreso</h2>
        <p class="text-sm text-muted-foreground">
          Lo que marques aquí queda en el expediente con tu nombre y la hora.
        </p>

        <label class="flex items-start gap-3 rounded-md border border-border p-3">
          <input v-model="pase.fasting_confirmed" type="checkbox" class="mt-0.5 h-4 w-4" />
          <span class="text-sm">
            <span class="font-medium text-foreground">Ayuno confirmado</span>
            <span class="block text-muted-foreground">Verificado con la paciente. Es un ítem de seguridad anestésica.</span>
          </span>
        </label>

        <label class="flex items-start gap-3 rounded-md border border-border p-3">
          <input v-model="pase.patient_arrived" type="checkbox" class="mt-0.5 h-4 w-4" />
          <span class="text-sm">
            <span class="font-medium text-foreground">La paciente llegó</span>
            <span class="block text-muted-foreground">Está en la clínica. Con esto el procedimiento entra a la bandeja médica.</span>
          </span>
        </label>

        <label class="flex items-start gap-3 rounded-md border p-3"
               :class="paseSaldo > 0 ? 'border-amber-300 bg-amber-50/60' : 'border-border'">
          <input v-model="pase.financial_ok" type="checkbox" class="mt-0.5 h-4 w-4" />
          <span class="text-sm">
            <span class="font-medium text-foreground">Financiero en orden</span>
            <span v-if="paseSaldo > 0" class="block text-amber-800">
              Esta cirugía tiene un saldo de
              <strong>${{ paseSaldo.toLocaleString('es-MX', { minimumFractionDigits: 2 }) }}</strong>.
              Se puede dejar pasar, pero hay que decir por qué.
            </span>
            <span v-else class="block text-muted-foreground">Sin saldo pendiente.</span>
          </span>
        </label>

        <div v-if="paseNecesitaMotivo" class="space-y-1.5">
          <Label>Motivo de la excepción</Label>
          <Input v-model="pase.financial_exception_reason" maxlength="200"
                 placeholder="Paga al egreso / convenio / cortesía autorizada por…" />
        </div>

        <div class="flex justify-end gap-2">
          <Button variant="ghost" @click="passModal = false">Cancelar</Button>
          <Button :disabled="!pasePuedeGuardar" @click="guardarPase">Confirmar</Button>
        </div>
      </div>
    </Dialog>

    <!-- Cancelar/reprogramar. Sustituye al window.prompt: categoría y motivo obligatorios. -->
    <Dialog v-model:open="cancelModal" variant="modal" title="Motivo" content-class="max-w-md">
      <div class="space-y-4 p-5">
        <h2 class="text-base font-semibold text-foreground">
          {{ cancelacion.status === 'cancelada' ? 'Cancelar cirugía' : 'Reprogramar cirugía' }}
        </h2>
        <p class="text-sm text-muted-foreground">
          El motivo alimenta el reporte de cancelaciones y la bitácora de quirófano. Sin él, el
          reporte no dice nada.
        </p>

        <div class="space-y-1.5">
          <Label>Categoría</Label>
          <div class="space-y-2">
            <label v-for="c in CATEGORIAS_CANCELACION" :key="c.value"
                   class="flex items-start gap-3 rounded-md border border-border p-3">
              <input v-model="cancelacion.categoria" type="radio" :value="c.value" class="mt-0.5 h-4 w-4" />
              <span class="text-sm text-foreground">{{ c.label }}</span>
            </label>
          </div>
        </div>

        <div class="space-y-1.5">
          <Label>Detalle</Label>
          <Textarea v-model="cancelacion.detalle" rows="2" maxlength="200"
                    placeholder="Qué pasó, en una línea." />
        </div>

        <div class="flex justify-end gap-2">
          <Button variant="ghost" @click="cancelModal = false">Volver</Button>
          <Button variant="destructive" :disabled="!cancelacionPuedeGuardar" @click="guardarCancelacion">
            {{ cancelacion.status === 'cancelada' ? 'Cancelar cirugía' : 'Reprogramar' }}
          </Button>
        </div>
      </div>
    </Dialog>

    <!-- CITA DE CONSULTORIO (19-oct): solo aparta el horario; no abre estudio ni cobra. -->
    <Dialog v-model:open="citaModal" variant="modal" title="Cita de consultorio" content-class="max-w-lg">
      <div class="space-y-4 overflow-y-auto p-5">
        <div class="flex items-center justify-between gap-2 pr-8">
          <h2 class="text-base font-semibold text-foreground">{{ citaForm.id ? 'Cita de consultorio' : 'Nueva cita de consultorio' }}</h2>
          <Badge v-if="citaForm.id" tone="sky">{{ appointmentStatuses.find(s => s.value === citaForm.status)?.label || citaForm.status }}</Badge>
        </div>
        <fieldset :disabled="!citaEditable" class="space-y-4">
          <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <div class="space-y-1.5">
              <Label>Consultorio</Label>
              <Select v-model="citaForm.consulting_room_id">
                <option :value="null">—</option>
                <option v-for="c in consultingRooms" :key="c.id" :value="c.id" :disabled="!c.doctors.length">{{ c.name }}{{ c.doctors.length ? '' : ' (sin médico)' }}</option>
              </Select>
              <p v-if="citaErrors.consulting_room_id" class="text-xs text-rose-600">{{ citaErrors.consulting_room_id }}</p>
            </div>
            <div class="space-y-1.5">
              <Label>Médico</Label>
              <Select v-model="citaForm.doctor_id">
                <option :value="null">—</option>
                <option v-for="d in citaDoctors" :key="d.id" :value="d.id">{{ d.name }}</option>
              </Select>
              <p v-if="citaErrors.doctor_id" class="text-xs text-rose-600">{{ citaErrors.doctor_id }}</p>
            </div>
          </div>
          <div class="space-y-1.5">
            <PatientPicker v-model="citaForm.patient_id" :patients="patients" label="Paciente (si ya tiene expediente)" />
            <div v-if="!citaForm.patient_id" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
              <div class="space-y-1.5">
                <Label>…o nombre de contacto</Label>
                <Input v-model="citaForm.contact_name" maxlength="160" placeholder="Nombre de quien viene" />
              </div>
              <div class="space-y-1.5">
                <Label>Teléfono</Label>
                <Input v-model="citaForm.contact_phone" type="tel" maxlength="30" />
              </div>
            </div>
            <p v-if="citaErrors.contact_name" class="text-xs text-rose-600">{{ citaErrors.contact_name }}</p>
          </div>
          <div class="grid grid-cols-1 gap-3 sm:grid-cols-[1fr_9rem]">
            <div class="space-y-1.5"><Label>Fecha y hora</Label><Input v-model="citaForm.starts_at" type="datetime-local" /></div>
            <div class="space-y-1.5">
              <Label>Duración</Label>
              <Select v-model.number="citaForm.duration">
                <option v-for="m in [15, 20, 30, 45, 60, 90, 120]" :key="m" :value="m">{{ m }} min</option>
                <option v-if="![15, 20, 30, 45, 60, 90, 120].includes(citaForm.duration)" :value="citaForm.duration">{{ citaForm.duration }} min</option>
              </Select>
            </div>
          </div>
          <div class="space-y-1.5"><Label>Motivo</Label><Input v-model="citaForm.reason" maxlength="255" placeholder="Valoración, seguimiento, revisión…" /></div>
          <div class="space-y-1.5"><Label>Notas</Label><Textarea v-model="citaForm.notes" rows="2" /></div>
        </fieldset>

        <!-- Seguimiento de la cita existente -->
        <div v-if="citaForm.id && citaEditable" class="space-y-2 rounded-md border border-border bg-muted/20 p-3">
          <p class="text-[11px] font-medium uppercase tracking-wide text-muted-foreground">Estatus</p>
          <div class="flex flex-wrap gap-1.5">
            <Button size="sm" variant="secondary" :disabled="citaForm.status === 'confirmada'" @click="setCitaStatus('confirmada')">Confirmada</Button>
            <Button size="sm" variant="secondary" :disabled="citaForm.status === 'llego'" @click="setCitaStatus('llego')">Llegó</Button>
            <Button size="sm" variant="secondary" :disabled="citaForm.status === 'no_asistio'" @click="setCitaStatus('no_asistio')">No asistió</Button>
            <Button v-if="['cancelada', 'no_asistio'].includes(citaForm.status)" size="sm" variant="ghost" @click="setCitaStatus('programada')">Reactivar</Button>
          </div>
          <div v-if="citaForm.status !== 'cancelada'" class="flex flex-wrap items-end gap-2">
            <Input v-model="citaForm.cancellation_reason" class="min-w-0 flex-1" maxlength="255" placeholder="Motivo para cancelar" />
            <Button size="sm" variant="destructive" @click="setCitaStatus('cancelada')">Cancelar cita</Button>
          </div>
          <p v-if="citaErrors.cancellation_reason" class="text-xs text-rose-600">{{ citaErrors.cancellation_reason }}</p>
        </div>
        <p v-if="citaErrors.status" class="text-xs text-rose-600">{{ citaErrors.status }}</p>

        <div class="flex justify-end gap-2">
          <Button variant="ghost" @click="citaModal = false">Cerrar</Button>
          <Button v-if="citaEditable" :disabled="!citaPuedeGuardar || citaSaving" @click="saveCita">
            {{ citaSaving ? 'Guardando…' : (citaForm.id ? 'Guardar cambios' : 'Agendar cita') }}
          </Button>
        </div>
      </div>
    </Dialog>

  </AppLayout>
</template>

<style>
/* Contenido de cada evento del calendario (eventContent arma este HTML). Sin estas reglas la
   hora, el paciente y el procedimiento salían pegados en una sola línea. Sin `scoped`: el HTML
   lo inserta el calendario, fuera del árbol del componente. */
.cr-ev { display: flex; flex-direction: column; gap: 1px; padding: 2px 4px; line-height: 1.2; overflow: hidden; }
.cr-ev__time { font-size: 11px; font-weight: 600; font-variant-numeric: tabular-nums; }
.cr-ev__patient { font-size: 12px; font-weight: 600; }
.cr-ev__study { font-size: 11px; opacity: 0.85; }
.cr-ev--month { flex-direction: row; align-items: baseline; gap: 4px; white-space: nowrap; }
.cr-ev--month .cr-ev__patient { overflow: hidden; text-overflow: ellipsis; }
</style>
