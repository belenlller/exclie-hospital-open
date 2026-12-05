<script setup>
import { computed, ref } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Textarea } from '@/Components/ui/textarea';
import { Dialog } from '@/Components/ui/dialog';
import InspectionFields from '@/Components/biomedica/InspectionFields.vue';
import { Table, TableHeader, TableBody, TableRow, TableHead, TableCell } from '@/Components/ui/table';
import {
  NotebookPen, Plus, Pencil, Trash2, Paperclip, Download, Settings2,
  CheckCircle2, AlertCircle, Search, Users, Printer, MessageSquarePlus, PenLine, ShieldCheck,
} from 'lucide-vue-next';

/**
 * BITÁCORAS POR ÁREA (especificación de la clínica, §3): «habrá una pestaña para cada una».
 *
 * Las pestañas se pintan DESDE EL CATÁLOGO (`areas`), no desde una lista en este archivo:
 * la clasificación definitiva la dan enfermería y biomédica y todavía no llega. Las que el
 * sistema supuso van etiquetadas como PROVISIONAL para que nadie las confunda con dato del
 * cliente.
 *
 * Lo que esta pantalla NO hace es autorizar: `writableAreaIds` solo evita ofrecer un botón
 * que el servidor va a rechazar. El candado del ámbito (y del «todas las áreas» de la jefa
 * de enfermería) vive en `LogBookController::authorizeArea`, y se comprueba en cada
 * escritura — porque una pestaña oculta se alcanza escribiendo la URL.
 *
 * REVISIÓN Y FIRMA (decisiones de producto, 2026-08-29). Tres cosas que esta pantalla NO hace,
 * y que no hacer es la decisión:
 *   · no recuerda, no reclama y no bloquea por bitácora faltante — la captura es a criterio
 *     de quien la lleva;
 *   · no deja «completar» encima del texto ajeno: complementar abre un cuadro APARTE que se
 *     agrega con autor y hora, y el renglón del capturista se queda como estaba;
 *   · no ofrece imprimir para firmar a mano: la firma es digital y ya viene dentro del papel.
 */
const props = defineProps({
  areas: { type: Array, default: () => [] },
  entries: { type: Object, default: () => ({ data: [], links: [] }) },
  filters: { type: Object, default: () => ({}) },
  writableAreaIds: { type: Array, default: () => [] },
  seesAllAreas: { type: Boolean, default: false },
  staff: { type: Array, default: () => [] },
  caps: { type: Object, default: () => ({}) },
  canManageAreas: { type: Boolean, default: false },
  esJefatura: { type: Boolean, default: false },
  puedeFirmarMedico: { type: Boolean, default: false },
  notice: { type: String, default: '' },
  equipment: { type: Array, default: () => [] },
  inspectionProtocol: { type: Object, default: () => ({ types: {}, results: {}, checkResults: {}, checks: [] }) },
});

// ── Biomédica (19-oct): formato de inspección por norma, solo en áreas de tipo biomédica ──
const blankInspection = () => ({
  type: null, result: null, next_due: '', provider: '', tecnovigilancia: false,
  checks: Object.fromEntries((props.inspectionProtocol.checks || []).map((c) => [c.key, { r: null, v: '' }])),
});
const withChecks = (insp) => {
  const base = blankInspection();
  if (!insp) return base;
  return { ...base, ...insp, checks: { ...base.checks, ...(insp.checks || {}) } };
};
const esBiomedica = (areaId) => props.areas.find((a) => a.id === Number(areaId))?.kind === 'biomedica';
const inspectionResultLabel = (r) => props.inspectionProtocol.results?.[r] || r;

const page = usePage();
const successMessage = computed(() => page.props.flash?.success);
const errorList = computed(() => Object.values(page.props.errors || {}));

const areaTab = ref(props.filters.area ?? null);
const desde = ref(props.filters.from || '');
const hasta = ref(props.filters.to || '');
const q = ref(props.filters.q || '');

const entryDialog = ref(false);
const areasDialog = ref(false);
const scopeDialog = ref(false);
const noteDialog = ref(false);
const noteEntry = ref(null);
const noteBody = ref('');
const areaForm = ref(null);
const scopeArea = ref(null);
const scopeUserIds = ref([]);
const adjuntando = ref(null);

const vacia = () => ({
  id: null,
  log_area_id: null,
  logged_at: '',
  shift: '',
  title: '',
  content: '',
  responsible_user_id: null,
  responsible_name: '',
  files: [],
  equipment_id: null,
  inspection: blankInspection(),
  // Solo para AVISAR en el cuadro de edición. No viaja al servidor como permiso de nada:
  // el candado de «una bitácora firmada no se toca en silencio» es el hash, no este flag.
  signed: false,
});
const form = ref(vacia());

/** Áreas vigentes: las retiradas siguen en el histórico pero no se ofrecen para capturar. */
const activeAreas = computed(() => props.areas.filter((a) => a.active && !a.retired));

/** ¿Puede escribir en esta área? Se usa para habilitar botones, nunca para autorizar. */
const puedeEscribir = (areaId) => props.writableAreaIds.includes(Number(areaId));

/** Las áreas que se ofrecen en el formulario: solo aquellas donde sí puede escribir. */
const areasCapturables = computed(() => activeAreas.value.filter((a) => puedeEscribir(a.id)));

const areaActual = computed(() => props.areas.find((a) => a.id === areaTab.value) || null);

const puedeCrear = computed(() => props.caps.crear === true && areasCapturables.value.length > 0);
const puedeEditar = computed(() => props.caps.editar === true);
const puedeEliminar = computed(() => props.caps.eliminar === true);

/** Fecha-hora local en el formato que espera `datetime-local` (el servidor la reinterpreta). */
const ahoraLocal = () => {
  const d = new Date();
  const p = (n) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}T${p(d.getHours())}:${p(d.getMinutes())}`;
};

const consultar = (extra = {}) => {
  const params = {};
  const area = extra.area !== undefined ? extra.area : areaTab.value;
  if (area) params.area = area;
  if (desde.value) params.from = desde.value;
  if (hasta.value) params.to = hasta.value;
  if (q.value) params.q = q.value;
  router.get('/bitacoras', params, { preserveState: true, preserveScroll: true });
};

const elegirArea = (areaId) => {
  areaTab.value = areaId;
  consultar({ area: areaId });
};

const limpiar = () => {
  desde.value = '';
  hasta.value = '';
  q.value = '';
  consultar();
};

const abrirNueva = () => {
  form.value = vacia();
  form.value.logged_at = ahoraLocal();
  form.value.log_area_id = puedeEscribir(areaTab.value)
    ? areaTab.value
    : (areasCapturables.value[0]?.id ?? null);
  entryDialog.value = true;
};

const abrirEdicion = (e) => {
  form.value = {
    id: e.id,
    log_area_id: e.log_area_id,
    logged_at: e.logged_at,
    shift: e.shift,
    title: e.title,
    content: e.content,
    responsible_user_id: e.responsible_user_id,
    responsible_name: e.responsible_name,
    files: [],
    equipment_id: e.equipment_id ?? null,
    inspection: withChecks(e.inspection),
    signed: e.signed,
  };
  entryDialog.value = true;
};

const onFiles = (event) => { form.value.files = Array.from(event.target.files || []); };

const guardar = () => {
  const payload = { ...form.value };
  // `signed` es solo para el aviso de esta pantalla; no es un campo del recurso.
  delete payload.signed;
  // Fuera de biomédica no viaja formato; dentro, solo si se llenó algo (el servidor lo sanea).
  if (!esBiomedica(payload.log_area_id)) { payload.equipment_id = null; payload.inspection = null; }
  if (form.value.id) {
    delete payload.files;
    router.put(`/bitacoras/${form.value.id}`, payload, {
      preserveScroll: true,
      onSuccess: () => { entryDialog.value = false; },
    });
    return;
  }
  // `forceFormData` porque van archivos: sin él Inertia manda JSON y los adjuntos se pierden.
  router.post('/bitacoras', payload, {
    forceFormData: true,
    preserveScroll: true,
    onSuccess: () => { entryDialog.value = false; },
  });
};

const eliminar = (e) => {
  if (!window.confirm('¿Eliminar esta bitácora y sus adjuntos?')) return;
  router.delete(`/bitacoras/${e.id}`, { preserveScroll: true });
};

const subirAdjuntos = (event, e) => {
  const files = Array.from(event.target.files || []);
  if (!files.length) return;
  adjuntando.value = e.id;
  router.post(`/bitacoras/${e.id}/adjuntos`, { files }, {
    forceFormData: true,
    preserveScroll: true,
    onFinish: () => { adjuntando.value = null; event.target.value = ''; },
  });
};

const borrarAdjunto = (a) => {
  if (!window.confirm(`¿Eliminar el adjunto «${a.name}»?`)) return;
  router.delete(`/bitacoras/adjuntos/${a.id}`, { preserveScroll: true });
};

// ── Revisión y complementos de la jefatura ───────────────────────────────────────
//
// Complementar NO es editar: se abre un cuadro aparte y lo escrito se AGREGA con su autor y
// su hora. El texto del capturista no se toca nunca — por eso no hay un «editar» que cargue
// el contenido ajeno dentro de un textarea de la jefatura.

const abrirComplemento = (e) => {
  noteEntry.value = e;
  noteBody.value = '';
  noteDialog.value = true;
};

const guardarComplemento = () => {
  router.post(`/bitacoras/${noteEntry.value.id}/complemento`, { body: noteBody.value }, {
    preserveScroll: true,
    onSuccess: () => { noteDialog.value = false; noteBody.value = ''; },
  });
};

/** Revisada / sin revisar. Es un estado, no un candado: la bitácora sirve igual sin revisar. */
const alternarRevision = (e) => {
  router.put(`/bitacoras/${e.id}/revision`, { reviewed: !e.reviewed }, { preserveScroll: true });
};

// ── Firma digital (médico + jefatura) ────────────────────────────────────────────

/** La firma vigente de ese rol, si existe. Se usa para NO ofrecer firmar dos veces lo mismo. */
const firmaVigente = (e, rol) => (e.signatures || []).find((s) => s.role === rol && s.current) || null;

/** ¿Este usuario puede firmar con ese rol? El servidor lo vuelve a comprobar de todos modos. */
const puedeFirmar = (rol) => (rol === 'jefatura' ? props.esJefatura : props.puedeFirmarMedico);

const firmar = (e, rol) => {
  const etiqueta = rol === 'jefatura' ? 'jefatura de enfermería' : 'médico';
  if (!window.confirm(
    `Va a firmar esta bitácora como ${etiqueta}. La firma queda ligada al texto actual: `
    + 'si después alguien lo modifica, la firma se marcará como NO VIGENTE. Las firmas no se borran.',
  )) return;
  router.post(`/bitacoras/${e.id}/firma`, { role: rol }, { preserveScroll: true });
};

// ── Impreso por área y periodo ───────────────────────────────────────────────────

/** Se abre con los MISMOS filtros que se están viendo: el papel dice lo que la pantalla dice. */
const urlImpreso = computed(() => {
  const p = new URLSearchParams();
  if (areaTab.value) p.set('area', areaTab.value);
  if (desde.value) p.set('from', desde.value);
  if (hasta.value) p.set('to', hasta.value);
  return `/bitacoras/impreso?${p.toString()}`;
});

const imprimir = () => { window.open(urlImpreso.value, '_blank'); };

// ── Catálogo de áreas: lo que evita tocar código cuando llegue la clasificación ──
const abrirAreas = () => { areaForm.value = null; areasDialog.value = true; };
const nuevaArea = () => { areaForm.value = { id: null, name: '', description: '', sort: null, active: true, provisional: false }; };
const editarArea = (a) => { areaForm.value = { ...a }; };

const guardarArea = () => {
  const a = areaForm.value;
  const payload = { name: a.name, description: a.description, sort: a.sort };
  if (a.id) {
    router.put(`/bitacoras/areas/${a.id}`, { ...payload, active: a.active, provisional: a.provisional }, {
      preserveScroll: true,
      onSuccess: () => { areaForm.value = null; },
    });
    return;
  }
  router.post('/bitacoras/areas', payload, {
    preserveScroll: true,
    onSuccess: () => { areaForm.value = null; },
  });
};

const eliminarArea = (a) => {
  if (!window.confirm(`¿Eliminar el área «${a.name}»? Si tiene bitácoras se retirará en vez de borrarse.`)) return;
  router.delete(`/bitacoras/areas/${a.id}`, { preserveScroll: true });
};

const abrirAmbito = (a) => {
  scopeArea.value = a;
  scopeUserIds.value = [...(a.user_ids || [])];
  scopeDialog.value = true;
};

const alternarAmbito = (userId) => {
  const i = scopeUserIds.value.indexOf(userId);
  if (i >= 0) scopeUserIds.value.splice(i, 1);
  else scopeUserIds.value.push(userId);
};

const guardarAmbito = () => {
  router.put(`/bitacoras/areas/${scopeArea.value.id}/ambito`, { user_ids: scopeUserIds.value }, {
    preserveScroll: true,
    onSuccess: () => { scopeDialog.value = false; },
  });
};
</script>

<template>
  <AppLayout>
    <div class="mx-auto max-w-[1200px] space-y-5">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <h2 class="flex items-center gap-2 text-lg font-semibold text-foreground">
          <NotebookPen class="h-[18px] w-[18px] text-primary" /> Bitácoras por área
        </h2>
        <div class="flex items-center gap-2">
          <!-- El impreso sale con los MISMOS filtros que se están viendo (área + periodo). -->
          <Button variant="ghost" size="sm" title="Imprimir la bitácora del área y el periodo filtrados" @click="imprimir">
            <Printer class="h-4 w-4" /> Imprimir
          </Button>
          <Button v-if="canManageAreas" variant="secondary" size="sm" @click="abrirAreas">
            <Settings2 class="h-4 w-4" /> Áreas
          </Button>
          <Button v-if="puedeCrear" size="sm" @click="abrirNueva">
            <Plus class="h-4 w-4" /> Nueva bitácora
          </Button>
        </div>
      </div>

      <div v-if="successMessage" class="flex items-center gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">
        <CheckCircle2 class="h-4 w-4 shrink-0" /> {{ successMessage }}
      </div>
      <div v-if="errorList.length" class="space-y-1 rounded-md border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700">
        <div v-for="(err, i) in errorList" :key="i" class="flex items-start gap-2">
          <AlertCircle class="mt-0.5 h-4 w-4 shrink-0" /> <span>{{ err }}</span>
        </div>
      </div>

      <p class="rounded-md border border-amber-200 bg-amber-50/70 px-3 py-2 text-[12px] text-amber-800">
        {{ notice }}
      </p>

      <!-- UNA PESTAÑA POR ÁREA (SPEC §3). Se pintan desde el catálogo, no desde código. -->
      <div class="flex flex-wrap items-center gap-1 border-b border-border pb-2">
        <button
          type="button"
          class="inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-sm transition-colors"
          :class="areaTab === null ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:bg-muted'"
          @click="elegirArea(null)"
        >Todas</button>
        <button
          v-for="a in activeAreas" :key="a.id" type="button"
          class="inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-sm transition-colors"
          :class="areaTab === a.id ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:bg-muted'"
          :title="a.description"
          @click="elegirArea(a.id)"
        >
          {{ a.name }}
          <span class="font-mono text-[11px] tabular-nums opacity-70">{{ a.entries_count }}</span>
          <Badge v-if="a.provisional" tone="amber">provisional</Badge>
        </button>
        <span v-if="!activeAreas.length" class="px-2 py-1 text-sm text-muted-foreground">
          Todavía no hay áreas capturadas. Se dan de alta en «Áreas».
        </span>
      </div>

      <!--
        POR QUÉ EXISTE CADA ÁREA, a la vista. La descripción sale del catálogo (la clínica la
        edita), no de este archivo: quien abre una pestaña tiene que saber qué se anota ahí sin
        preguntarle a nadie. Con un área elegida se lee la suya; en «Todas», la lista completa.
      -->
      <p v-if="areaActual?.description" class="text-[12px] text-muted-foreground">
        <span class="font-medium text-foreground">{{ areaActual.name }}:</span> {{ areaActual.description }}
      </p>
      <details v-else class="text-[12px] text-muted-foreground">
        <summary class="cursor-pointer select-none hover:text-foreground">¿Qué se anota en cada área?</summary>
        <ul class="mt-2 space-y-1 pl-1">
          <li v-for="a in activeAreas" :key="a.id">
            <span class="font-medium text-foreground">{{ a.name }}:</span> {{ a.description || 'Sin descripción capturada.' }}
          </li>
        </ul>
      </details>

      <p v-if="areaActual?.provisional" class="rounded-md border border-amber-200 bg-amber-50/70 px-3 py-2 text-[12px] text-amber-800">
        «{{ areaActual.name }}» es un área PROVISIONAL: la supuso el sistema. Enfermería y biomédica
        confirman o corrigen la clasificación desde «Áreas».
      </p>

      <form class="flex flex-wrap items-end gap-2" @submit.prevent="consultar()">
        <div>
          <Label for="f-desde" class="mb-1 block text-xs">Desde</Label>
          <Input id="f-desde" v-model="desde" type="date" class="w-[150px]" />
        </div>
        <div>
          <Label for="f-hasta" class="mb-1 block text-xs">Hasta</Label>
          <Input id="f-hasta" v-model="hasta" type="date" class="w-[150px]" />
        </div>
        <div class="min-w-[200px] flex-1">
          <Label for="f-q" class="mb-1 block text-xs">Buscar en título, contenido o responsable</Label>
          <Input id="f-q" v-model="q" placeholder="ej. autoclave, fuga, faltante…" />
        </div>
        <Button type="submit" variant="secondary"><Search class="h-4 w-4" /> Filtrar</Button>
        <Button type="button" variant="ghost" @click="limpiar">Limpiar</Button>
      </form>

      <Card>
        <CardContent class="p-0">
          <div class="overflow-x-auto">
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead class="w-[130px]">Fecha</TableHead>
                  <TableHead>Área</TableHead>
                  <TableHead>Bitácora</TableHead>
                  <TableHead>Responsable</TableHead>
                  <TableHead>Adjuntos</TableHead>
                  <TableHead class="text-right">Acciones</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                <TableRow v-for="e in entries.data" :key="e.id">
                  <TableCell class="font-mono text-xs tabular-nums">
                    {{ e.date }}<br /><span class="text-muted-foreground">{{ e.time }}</span>
                    <div v-if="e.shift" class="mt-1 text-[11px] uppercase text-muted-foreground">{{ e.shift }}</div>
                  </TableCell>
                  <TableCell class="text-sm">{{ e.area }}</TableCell>
                  <TableCell>
                    <div v-if="e.title" class="font-medium text-foreground">{{ e.title }}</div>
                    <div v-if="e.equipment || e.inspection?.result" class="mb-1 flex flex-wrap items-center gap-1.5 text-xs">
                      <Badge v-if="e.equipment" tone="teal">{{ e.equipment }}</Badge>
                      <Badge v-if="e.inspection?.type" tone="neutral">{{ inspectionProtocol.types?.[e.inspection.type] || e.inspection.type }}</Badge>
                      <Badge v-if="e.inspection?.result" :tone="e.inspection.result === 'fuera_servicio' ? 'rose' : (e.inspection.result === 'apto_obs' ? 'amber' : 'emerald')">{{ inspectionResultLabel(e.inspection.result) }}</Badge>
                      <span v-if="e.inspection?.checks && Object.values(e.inspection.checks).some(c => c.r === 'no_pasa')" class="text-rose-700">
                        No pasa: {{ Object.entries(e.inspection.checks).filter(([, c]) => c.r === 'no_pasa').map(([k]) => (inspectionProtocol.checks.find(x => x.key === k)?.label || k).split(' (')[0]).join(', ') }}
                      </span>
                      <span v-if="e.inspection?.next_due" class="text-muted-foreground">· próximo: {{ e.inspection.next_due.split('-').reverse().join('/') }}</span>
                    </div>
                    <div class="whitespace-pre-line text-sm text-muted-foreground">{{ e.content }}</div>
                    <div class="mt-1 text-[11px] text-muted-foreground">Capturó: {{ e.author }}</div>

                    <!--
                      COMPLEMENTOS. Van SEPARADOS del texto del capturista y con su autor y su
                      hora: se tiene que poder leer qué escribió el turno y qué agregó la
                      jefatura. Los posteriores a la firma se distinguen — son la corrección
                      que no reescribe lo firmado.
                    -->
                    <div
                      v-for="n in e.notes" :key="n.id"
                      class="mt-2 border-l-2 pl-2 text-sm"
                      :class="n.kind === 'aclaracion' ? 'border-amber-300' : 'border-teal-300'"
                    >
                      <div class="text-[11px] uppercase tracking-wide text-muted-foreground">
                        {{ n.kind === 'aclaracion' ? 'Nota posterior a la firma' : 'Complemento de la jefatura' }}
                        · {{ n.author }} · {{ n.at }}
                      </div>
                      <div class="whitespace-pre-line text-muted-foreground">{{ n.body }}</div>
                    </div>

                    <div class="mt-2 flex flex-wrap items-center gap-1">
                      <Badge v-if="e.reviewed" tone="teal">
                        Revisada por {{ e.reviewer }} · {{ e.reviewed_at }}
                      </Badge>
                      <!-- La firma dice la verdad sobre sí misma: vigente o no. -->
                      <Badge
                        v-for="s in e.signatures" :key="s.id"
                        :tone="s.current ? 'emerald' : 'rose'"
                        :title="`Huella ${s.hash}`"
                      >
                        {{ s.role_label }}: {{ s.signer }} · {{ s.at }}
                        <span v-if="!s.current"> · NO VIGENTE (se modificó después)</span>
                      </Badge>
                    </div>
                  </TableCell>
                  <TableCell class="text-sm">{{ e.responsible }}</TableCell>
                  <TableCell>
                    <div class="flex flex-col gap-1">
                      <span v-for="a in e.attachments" :key="a.id" class="flex items-center gap-1">
                        <a :href="`/bitacoras/adjuntos/${a.id}`" class="inline-flex items-center gap-1 text-xs text-primary hover:underline">
                          <Download class="h-3.5 w-3.5" /> {{ a.name }}
                          <span class="text-muted-foreground">({{ a.size_kb }} KB)</span>
                        </a>
                        <button v-if="puedeEliminar && puedeEscribir(e.log_area_id) && !e.signed" type="button" class="text-muted-foreground hover:text-rose-600" title="Eliminar adjunto" @click="borrarAdjunto(a)">
                          <Trash2 class="h-3.5 w-3.5" />
                        </button>
                      </span>
                      <label v-if="caps.crear && puedeEscribir(e.log_area_id)" class="inline-flex cursor-pointer items-center gap-1 text-xs text-muted-foreground hover:text-foreground">
                        <Paperclip class="h-3.5 w-3.5" />
                        <span>{{ adjuntando === e.id ? 'Subiendo…' : 'Adjuntar' }}</span>
                        <input type="file" multiple class="hidden" @change="(ev) => subirAdjuntos(ev, e)" />
                      </label>
                      <span v-if="!e.attachments.length && !(caps.crear && puedeEscribir(e.log_area_id))" class="text-xs text-muted-foreground">—</span>
                    </div>
                  </TableCell>
                  <TableCell class="text-right">
                    <div class="flex flex-wrap justify-end gap-1">
                      <!-- JEFATURA: complementa (agrega, no reescribe) y marca revisada. -->
                      <Button v-if="esJefatura" variant="ghost" size="sm" title="Complementar (agrega sin borrar lo capturado)" @click="abrirComplemento(e)">
                        <MessageSquarePlus class="h-4 w-4" />
                      </Button>
                      <Button
                        v-if="esJefatura" variant="ghost" size="sm"
                        :title="e.reviewed ? 'Quitar la marca de revisada' : 'Marcar como revisada'"
                        @click="alternarRevision(e)"
                      >
                        <ShieldCheck class="h-4 w-4" :class="e.reviewed ? 'text-teal-600' : ''" />
                      </Button>

                      <!-- FIRMA DIGITAL. No se ofrece si ya hay firma VIGENTE de ese rol. -->
                      <Button
                        v-if="puedeFirmar('medico') && !firmaVigente(e, 'medico')"
                        variant="ghost" size="sm" title="Firmar como médico" @click="firmar(e, 'medico')"
                      >
                        <PenLine class="h-4 w-4" /> <span class="text-xs">Médico</span>
                      </Button>
                      <Button
                        v-if="puedeFirmar('jefatura') && !firmaVigente(e, 'jefatura')"
                        variant="ghost" size="sm" title="Firmar como jefatura de enfermería" @click="firmar(e, 'jefatura')"
                      >
                        <PenLine class="h-4 w-4" /> <span class="text-xs">Jefatura</span>
                      </Button>

                      <Button v-if="puedeEditar && puedeEscribir(e.log_area_id)" variant="ghost" size="sm" :title="e.signed ? 'Editar (está FIRMADA: las firmas quedarán no vigentes)' : 'Editar'" @click="abrirEdicion(e)">
                        <Pencil class="h-4 w-4" :class="e.signed ? 'text-amber-600' : ''" />
                      </Button>
                      <!-- Una bitácora firmada no se borra: el servidor lo impide igualmente. -->
                      <Button v-if="puedeEliminar && puedeEscribir(e.log_area_id) && !e.signed" variant="ghost" size="sm" title="Eliminar" @click="eliminar(e)">
                        <Trash2 class="h-4 w-4" />
                      </Button>
                    </div>
                  </TableCell>
                </TableRow>
                <TableRow v-if="!entries.data.length">
                  <TableCell colspan="6" class="py-10 text-center text-sm text-muted-foreground">
                    Sin bitácoras con estos filtros.
                  </TableCell>
                </TableRow>
              </TableBody>
            </Table>
          </div>
        </CardContent>
      </Card>

      <div v-if="entries.links?.length > 3" class="flex flex-wrap items-center gap-1">
        <button
          v-for="(link, idx) in entries.links" :key="idx" type="button" :disabled="!link.url"
          class="inline-flex h-8 min-w-8 items-center justify-center rounded-md px-2 text-sm transition-colors disabled:opacity-40"
          :class="link.active ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:bg-muted'"
          @click="link.url && router.get(link.url, {}, { preserveState: true })"
          v-html="link.label"
        ></button>
      </div>

      <p v-if="!seesAllAreas" class="text-[12px] text-muted-foreground">
        Puede escribir en {{ writableAreaIds.length }} área(s) de su ámbito. Las demás las consulta,
        pero no las captura: la jefatura de enfermería es quien sube bitácoras de todas las áreas.
      </p>
    </div>

    <!-- ALTA / EDICIÓN DE BITÁCORA -->
    <Dialog v-model:open="entryDialog" variant="modal" title="Bitácora" content-class="max-w-2xl">
      <div class="flex flex-col">
        <div class="shrink-0 border-b border-border px-6 py-4">
          <h2 class="text-base font-semibold text-foreground">{{ form.id ? 'Editar bitácora' : 'Nueva bitácora' }}</h2>
        </div>
        <div class="space-y-3 px-6 py-5">
          <!--
            Editar una bitácora firmada SE PUEDE, pero no en silencio: el aviso lo dice antes,
            y el hash lo delata después marcando las firmas como no vigentes.
          -->
          <p v-if="form.signed" class="rounded-md border border-amber-200 bg-amber-50/70 px-3 py-2 text-[12px] text-amber-800">
            Esta bitácora está FIRMADA. Si cambia el texto, las firmas quedarán marcadas como
            NO VIGENTES y así saldrán en el impreso — las firmas no se borran. Si solo quiere
            aclarar algo, cierre esto y use «Complementar».
          </p>
          <div class="grid gap-3 sm:grid-cols-3">
            <div>
              <Label for="b-area" class="mb-1 block text-xs">Área *</Label>
              <Select id="b-area" v-model.number="form.log_area_id">
                <option :value="null">— Elegir —</option>
                <option v-for="a in areasCapturables" :key="a.id" :value="a.id">{{ a.name }}</option>
              </Select>
            </div>
            <div>
              <Label for="b-fecha" class="mb-1 block text-xs">Fecha y hora *</Label>
              <Input id="b-fecha" v-model="form.logged_at" type="datetime-local" />
            </div>
            <div>
              <Label for="b-turno" class="mb-1 block text-xs">Turno</Label>
              <Select id="b-turno" v-model="form.shift">
                <option value="">—</option>
                <option value="Matutino">Matutino</option>
                <option value="Vespertino">Vespertino</option>
                <option value="Nocturno">Nocturno</option>
                <option value="Jornada acumulada">Jornada acumulada</option>
              </Select>
            </div>
          </div>
          <div>
            <Label for="b-titulo" class="mb-1 block text-xs">Título</Label>
            <Input id="b-titulo" v-model="form.title" maxlength="160" placeholder="ej. Mantenimiento preventivo de autoclave" />
          </div>
          <InspectionFields v-if="esBiomedica(form.log_area_id)" :form="form" :equipment="equipment" :protocol="inspectionProtocol" />
          <div>
            <Label for="b-contenido" class="mb-1 block text-xs">Contenido / observaciones *</Label>
            <Textarea id="b-contenido" v-model="form.content" rows="6" class="min-h-[140px]" placeholder="Lo ocurrido en el turno…" />
          </div>
          <div class="grid gap-3 sm:grid-cols-2">
            <div>
              <Label for="b-resp" class="mb-1 block text-xs">Responsable (personal del sistema)</Label>
              <Select id="b-resp" v-model.number="form.responsible_user_id">
                <option :value="null">— Yo mismo —</option>
                <option v-for="u in staff" :key="u.id" :value="u.id">{{ u.name }}</option>
              </Select>
            </div>
            <div>
              <Label for="b-resp-ext" class="mb-1 block text-xs">…o responsable externo</Label>
              <Input id="b-resp-ext" v-model="form.responsible_name" maxlength="120" placeholder="ej. técnico de biomédica externo" />
            </div>
          </div>
          <div v-if="!form.id">
            <Label for="b-files" class="mb-1 block text-xs">Adjuntos (PDF o imagen, hasta 10 MB c/u)</Label>
            <input id="b-files" type="file" multiple class="block w-full text-sm text-muted-foreground" @change="onFiles" />
          </div>
        </div>
        <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
          <Button variant="secondary" @click="entryDialog = false">Cancelar</Button>
          <Button :disabled="!form.log_area_id || !form.logged_at || !form.content" @click="guardar">Guardar</Button>
        </div>
      </div>
    </Dialog>

    <!--
      COMPLEMENTAR: la jefatura AGREGA. El contenido del capturista ni siquiera se carga en
      este cuadro — no hay forma de sobrescribirlo desde aquí, que es justo la idea.
    -->
    <Dialog v-model:open="noteDialog" variant="modal" title="Complementar bitácora" content-class="max-w-xl">
      <div class="flex flex-col">
        <div class="shrink-0 border-b border-border px-6 py-4">
          <h2 class="text-base font-semibold text-foreground">
            {{ noteEntry?.signed ? 'Nota posterior a la firma' : 'Complementar la bitácora' }}
          </h2>
          <p class="mt-1 text-[12px] text-muted-foreground">
            <template v-if="noteEntry?.signed">
              Esta bitácora ya está firmada: lo firmado no se toca. Lo que escriba aquí se agrega
              como nota posterior, con su nombre y su hora.
            </template>
            <template v-else>
              Lo que escriba se AGREGA con su nombre y su hora. El texto de quien capturó la
              bitácora se conserva completo.
            </template>
          </p>
        </div>
        <div class="space-y-3 px-6 py-5">
          <div v-if="noteEntry" class="rounded-md border border-border bg-muted/40 px-3 py-2 text-[12px] text-muted-foreground">
            <div class="font-medium text-foreground">{{ noteEntry.area }} · {{ noteEntry.date }} {{ noteEntry.time }}</div>
            <div class="mt-1 whitespace-pre-line">{{ noteEntry.content }}</div>
          </div>
          <div>
            <Label for="n-body" class="mb-1 block text-xs">Lo que agrega *</Label>
            <Textarea id="n-body" v-model="noteBody" rows="5" class="min-h-[120px]" placeholder="Lo que falta decir del turno…" />
          </div>
        </div>
        <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
          <Button variant="secondary" @click="noteDialog = false">Cancelar</Button>
          <Button :disabled="!noteBody" @click="guardarComplemento">Agregar</Button>
        </div>
      </div>
    </Dialog>

    <!-- CATÁLOGO DE ÁREAS: capturable, para no tener que programar la clasificación -->
    <Dialog v-model:open="areasDialog" variant="modal" title="Áreas de bitácora" content-class="max-w-3xl">
      <div class="flex flex-col">
        <div class="shrink-0 border-b border-border px-6 py-4">
          <h2 class="text-base font-semibold text-foreground">Áreas de bitácora</h2>
          <p class="mt-1 text-[12px] text-muted-foreground">
            La clasificación definitiva la dan enfermería y biomédica (SPEC §3). Aquí se captura
            sin tocar código: agregue, renombre y quite la marca «provisional» conforme la confirmen.
          </p>
        </div>
        <div class="space-y-3 px-6 py-5">
          <div class="flex justify-end">
            <Button size="sm" variant="secondary" @click="nuevaArea"><Plus class="h-4 w-4" /> Agregar área</Button>
          </div>

          <div v-if="areaForm" class="space-y-3 rounded-md border border-border p-3">
            <div class="grid gap-3 sm:grid-cols-3">
              <div>
                <Label for="a-nombre" class="mb-1 block text-xs">Nombre *</Label>
                <Input id="a-nombre" v-model="areaForm.name" maxlength="80" />
              </div>
              <div class="sm:col-span-2">
                <Label for="a-desc" class="mb-1 block text-xs">Descripción</Label>
                <Input id="a-desc" v-model="areaForm.description" maxlength="255" />
              </div>
            </div>
            <div class="flex flex-wrap items-center gap-4">
              <div class="w-[110px]">
                <Label for="a-orden" class="mb-1 block text-xs">Orden</Label>
                <Input id="a-orden" v-model.number="areaForm.sort" type="number" min="0" />
              </div>
              <label v-if="areaForm.id" class="flex items-center gap-2 text-sm">
                <input v-model="areaForm.active" type="checkbox" class="h-4 w-4" /> Activa
              </label>
              <label v-if="areaForm.id" class="flex items-center gap-2 text-sm">
                <input v-model="areaForm.provisional" type="checkbox" class="h-4 w-4" />
                Provisional (sin confirmar por enfermería/biomédica)
              </label>
              <div class="ml-auto flex gap-2">
                <Button variant="secondary" size="sm" @click="areaForm = null">Cancelar</Button>
                <Button size="sm" :disabled="!areaForm.name" @click="guardarArea">Guardar área</Button>
              </div>
            </div>
          </div>

          <div class="overflow-x-auto">
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Área</TableHead>
                  <TableHead class="text-center">Bitácoras</TableHead>
                  <TableHead class="text-center">Ámbito</TableHead>
                  <TableHead class="text-center">Estado</TableHead>
                  <TableHead class="text-right">Acciones</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                <TableRow v-for="a in areas" :key="a.id">
                  <TableCell>
                    <div class="font-medium text-foreground">{{ a.name }}</div>
                    <div class="text-[11px] text-muted-foreground">{{ a.description }}</div>
                  </TableCell>
                  <TableCell class="text-center font-mono tabular-nums">{{ a.entries_count }}</TableCell>
                  <TableCell class="text-center font-mono tabular-nums">{{ a.user_ids.length }}</TableCell>
                  <TableCell class="text-center">
                    <Badge v-if="a.retired" tone="neutral">retirada</Badge>
                    <Badge v-else-if="!a.active" tone="neutral">inactiva</Badge>
                    <Badge v-else-if="a.provisional" tone="amber">provisional</Badge>
                    <Badge v-else tone="emerald">confirmada</Badge>
                  </TableCell>
                  <TableCell class="text-right">
                    <div class="flex justify-end gap-1">
                      <Button variant="ghost" size="sm" title="Ámbito (quién escribe aquí)" @click="abrirAmbito(a)"><Users class="h-4 w-4" /></Button>
                      <Button variant="ghost" size="sm" title="Editar" @click="editarArea(a)"><Pencil class="h-4 w-4" /></Button>
                      <Button variant="ghost" size="sm" title="Eliminar o retirar" @click="eliminarArea(a)"><Trash2 class="h-4 w-4" /></Button>
                    </div>
                  </TableCell>
                </TableRow>
                <TableRow v-if="!areas.length">
                  <TableCell colspan="5" class="py-8 text-center text-sm text-muted-foreground">
                    Sin áreas capturadas.
                  </TableCell>
                </TableRow>
              </TableBody>
            </Table>
          </div>
        </div>
        <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
          <Button variant="secondary" @click="areasDialog = false">Cerrar</Button>
        </div>
      </div>
    </Dialog>

    <!-- ÁMBITO: quién puede ESCRIBIR en esta área («las demás enfermeras, las de su ámbito») -->
    <Dialog v-model:open="scopeDialog" variant="modal" title="Ámbito del área" content-class="max-w-lg">
      <div class="flex flex-col">
        <div class="shrink-0 border-b border-border px-6 py-4">
          <h2 class="text-base font-semibold text-foreground">Ámbito · {{ scopeArea?.name }}</h2>
          <p class="mt-1 text-[12px] text-muted-foreground">
            Quien esté marcado aquí puede SUBIR bitácoras de esta área. La jefatura de enfermería
            no necesita marcarse: su permiso «Bitácoras de todas las áreas» la cubre completa.
          </p>
        </div>
        <div class="max-h-[50vh] space-y-1 overflow-y-auto px-6 py-5">
          <label v-for="u in staff" :key="u.id" class="flex items-center gap-2 rounded-md px-2 py-1.5 text-sm hover:bg-muted">
            <input type="checkbox" class="h-4 w-4" :checked="scopeUserIds.includes(u.id)" @change="alternarAmbito(u.id)" />
            {{ u.name }}
          </label>
        </div>
        <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
          <Button variant="secondary" @click="scopeDialog = false">Cancelar</Button>
          <Button @click="guardarAmbito">Guardar ámbito</Button>
        </div>
      </div>
    </Dialog>
  </AppLayout>
</template>
