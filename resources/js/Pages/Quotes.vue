<script setup>
import { ref, computed, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Dialog } from '@/Components/ui/dialog';
import PatientPicker from '@/Components/PatientPicker.vue';
import { useCaps } from '@/composables/useCaps';
import {
  AlertTriangle, CalendarClock, CheckCircle2, FileSpreadsheet, Lock, Pencil, Plus, Printer, Save, Search, Trash2,
} from 'lucide-vue-next';

/**
 * Cotizaciones por conceptos: insumos, medicamentos y cargos hospitalarios (de la receta y la
 * plantilla del servicio, a precio al paciente, no editables) + honorarios médicos + honorarios
 * de anestesiología, IVA POR CONCEPTO al final. La suma de aquí es VISTA PREVIA: el servidor
 * recalcula todo al guardar. Las bases por tasa y las tasas llegan del servidor; aquí no hay un
 * 16 % propio.
 */
const props = defineProps({
  quotes: { type: Array, default: () => [] },
  services: { type: Array, default: () => [] },
  surgeries: { type: Array, default: () => [] },
  statuses: { type: Object, default: () => ({}) },
  // Tasas de los conceptos que se capturan aquí (comisión → insumos; honorarios).
  iva: { type: Object, default: () => ({ insumos: 0.16, honorarios: 0.16 }) },
  veComisiones: { type: Boolean, default: false },
  empleados: { type: Array, default: () => [] },
  filters: { type: Object, default: () => ({}) },
});

const page = usePage();
const { can } = useCaps();
const canCreate = computed(() => can('menu.cotizaciones', 'crear'));
const canEdit = computed(() => can('menu.cotizaciones', 'editar') && !!page.props.auth?.can?.editar);
const canDelete = computed(() => can('menu.cotizaciones', 'eliminar') && !!page.props.auth?.can?.eliminar);
const flashOk = computed(() => page.props.flash?.success);
const errores = computed(() => page.props.errors || {});

const pct = (r) => `${Math.round(Number(r) * 10000) / 100} %`;
const num = (v) => { const n = parseFloat(v); return Number.isFinite(n) ? n : 0; };
const round2 = (v) => Math.round((v + Number.EPSILON) * 100) / 100;
const money = (v) => '$' + num(v).toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
// Fechas date-only sin desfase de zona horaria: vienen YYYY-MM-DD.
const shortDate = (d) => { if (!d) return '—'; const [y, m, dd] = String(d).substring(0, 10).split('-'); return `${dd}/${m}/${y}`; };
const hoy = () => { const d = new Date(); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`; };
const enDias = (n) => { const d = new Date(); d.setDate(d.getDate() + n); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`; };

const statusTone = (s) => ({ borrador: 'neutral', enviada: 'sky', aceptada: 'emerald', rechazada: 'rose', vencida: 'amber' }[s] || 'neutral');
const sinAgendar = computed(() => props.quotes.filter((q) => q.pendiente_agendar));

// ── Búsqueda ──
const buscar = ref(props.filters?.q || '');
let t = null;
watch(buscar, (v) => {
  clearTimeout(t);
  t = setTimeout(() => router.get('/cotizaciones', v ? { q: v } : {}, { preserveState: true, preserveScroll: true, replace: true }), 300);
});

// ── Alta / corrección ──
const modal = ref(false);
const saving = ref(false);
const editId = ref(null);
const blankForm = () => ({
  client_name: '', patient_id: null, study_type_id: null, valid_until: enDias(30),
  doctor_fee: 0, anesthesia_fee: 0, notes: '', commission: 0, commission_user_id: null,
});
const form = ref(blankForm());

const servicio = computed(() => props.services.find((s) => Number(s.id) === Number(form.value.study_type_id)) || null);
const suppliesOnly = computed(() => servicio.value?.supplies_total ?? 0);
// Lo que se muestra e imprime: material + comisión, un solo número.
const suppliesTotal = computed(() => round2(suppliesOnly.value + (props.veComisiones ? num(form.value.commission) : 0)));
const medicationsTotal = computed(() => servicio.value?.medications_total ?? 0);
const hospitalTotal = computed(() => servicio.value?.hospital_charges_total ?? 0);
const subtotal = computed(() => round2(suppliesTotal.value + medicationsTotal.value + hospitalTotal.value
  + num(form.value.doctor_fee) + num(form.value.anesthesia_fee)));
// IVA por tasa con la misma regla del servidor (App\Support\Iva::totales): una tasa →
// round(base × t); varias → un redondeo por tasa.
const ivaPorTasa = computed(() => {
  const bases = { ...(servicio.value?.bases || {}) };
  const add = (rate, monto) => { const k = Number(rate).toFixed(4); bases[k] = (bases[k] || 0) + monto; };
  if (props.veComisiones) add(props.iva.insumos, num(form.value.commission));
  add(props.iva.honorarios, num(form.value.doctor_fee) + num(form.value.anesthesia_fee));
  return Object.keys(bases).filter((k) => Math.abs(bases[k]) > 0.000001).sort()
    .map((k) => ({ rate: Number(k), base: bases[k], tax: round2(bases[k] * Number(k)) }));
});
const tax = computed(() => round2(ivaPorTasa.value.reduce((s, r) => s + r.tax, 0)));
const total = computed(() => round2(subtotal.value + tax.value));
const puedeGuardar = computed(() => (form.value.patient_id || form.value.client_name.trim()) && form.value.study_type_id);

const openModal = () => { editId.value = null; form.value = blankForm(); modal.value = true; };
const openEdit = (q) => {
  editId.value = q.id;
  form.value = {
    client_name: q.patient_id ? '' : q.client_name, patient_id: q.patient_id, study_type_id: q.study_type_id,
    valid_until: q.valid_until || '', doctor_fee: q.doctor_fee, anesthesia_fee: q.anesthesia_fee, notes: q.notes || '',
    commission: q.commission ?? 0, commission_user_id: q.commission_user_id ?? null,
  };
  modal.value = true;
};
// Al elegir procedimiento se traen los honorarios sugeridos; el médico los mueve.
const aplicarServicio = () => {
  const s = servicio.value;
  if (!s) return;
  form.value.doctor_fee = s.suggested_doctor_fee ?? 0;
  form.value.anesthesia_fee = s.suggested_anesthesia_fee ?? 0;
  // El sugerido solo llega si el usuario puede verlo; si no, la llave no existe.
  form.value.commission = s.suggested_commission ?? 0;
};
// Con paciente del padrón, el nombre lo pone el expediente (el servidor también lo impone).
const onPacienteElegido = (p) => { if (p) form.value.client_name = ''; };

const guardar = () => {
  if (!puedeGuardar.value) return;
  saving.value = true;
  const opts = {
    preserveScroll: true,
    onSuccess: () => { modal.value = false; form.value = blankForm(); },
    onFinish: () => { saving.value = false; },
  };
  if (editId.value) router.put(`/cotizaciones/${editId.value}`, form.value, opts);
  else router.post('/cotizaciones', form.value, opts);
};

const cambiarEstatus = (q, status) => router.post(`/cotizaciones/${q.id}/status`, { status }, { preserveScroll: true });
const del = (q) => { if (confirm(`¿Eliminar el borrador #${q.id}?`)) router.delete(`/cotizaciones/${q.id}`, { preserveScroll: true }); };
const imprimir = (q) => window.open(`/cotizaciones/${q.id}/print`, '_blank');

// ── Liga a AgendaQX ──
const linkModal = ref(false);
const linkForm = ref({ id: null, surgery_id: null, patient_id: null });
const cirugiasElegibles = computed(() => props.surgeries.filter((s) => !linkForm.value.patient_id || !s.patient_id || s.patient_id === linkForm.value.patient_id));
const openLink = (q) => { linkForm.value = { id: q.id, surgery_id: q.surgery_id, patient_id: q.patient_id }; linkModal.value = true; };
const guardarLiga = () => router.post(`/cotizaciones/${linkForm.value.id}/cirugia`, { surgery_id: linkForm.value.surgery_id }, {
  preserveScroll: true,
  onSuccess: () => { linkModal.value = false; },
});
</script>

<template>
  <AppLayout>
    <div class="space-y-5 p-4 sm:p-6">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 class="flex items-center gap-2 text-xl font-semibold text-foreground"><FileSpreadsheet class="h-5 w-5 text-primary" /> Cotizaciones</h1>
          <p class="text-sm text-muted-foreground">Presupuestos para pacientes y prospectos: insumos, medicamentos, cargos hospitalarios y honorarios. IVA por concepto calculado en el servidor (medicamentos sin IVA).</p>
        </div>
        <Button v-if="canCreate" variant="primary" @click="openModal"><Plus class="h-4 w-4" /> Nueva cotización</Button>
      </div>

      <div v-if="flashOk" class="flex items-start gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700" role="status">
        <CheckCircle2 class="mt-0.5 h-4 w-4 shrink-0" /><span>{{ flashOk }}</span>
      </div>
      <div v-if="!modal && (errores.status || errores.surgery_id)" class="flex items-start gap-2 rounded-md border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700" role="alert">
        <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" /><span>{{ errores.status || errores.surgery_id }}</span>
      </div>

      <!-- Seguimiento: una cotización enviada o aceptada sin evento en agenda se pierde. -->
      <div v-if="sinAgendar.length" class="flex items-start gap-2 rounded-md border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
        <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" />
        <span><strong>{{ sinAgendar.length }}</strong> {{ sinAgendar.length === 1 ? 'cotización está' : 'cotizaciones están' }} enviada o aceptada sin evento en AgendaQX. Sin esa liga nadie les da seguimiento.</span>
      </div>

      <div class="relative max-w-sm">
        <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
        <Input v-model="buscar" class="pl-9" placeholder="Buscar por cliente o folio…" />
      </div>

      <Card>
        <CardContent class="overflow-x-auto p-0">
          <table class="w-full text-sm">
            <thead>
              <tr class="border-b border-border text-left text-xs uppercase tracking-wide text-muted-foreground">
                <th class="px-4 py-2">Folio</th><th class="px-4 py-2">Cliente</th><th class="px-4 py-2">Procedimiento</th>
                <th class="px-4 py-2">Fecha</th><th class="px-4 py-2">Vigencia</th><th class="px-4 py-2">AgendaQX</th>
                <th class="px-4 py-2 text-right">Total</th><th class="px-4 py-2">Estatus</th><th class="px-4 py-2 text-right">Acciones</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="q in quotes" :key="q.id" class="border-b border-border/60 hover:bg-muted/40">
                <td class="px-4 py-2 font-mono tabular-nums">#{{ q.id }}</td>
                <td class="px-4 py-2">
                  <div class="text-foreground">{{ q.client_name }}</div>
                  <div class="text-[11px] text-muted-foreground">
                    {{ q.patient_id ? 'Ligada al expediente' : 'Prospecto · sin expediente' }}<template v-if="q.creator"> · {{ q.creator }}</template>
                  </div>
                </td>
                <td class="px-4 py-2">
                  <span v-if="q.study_type">{{ q.study_type }}</span>
                  <span v-else class="text-xs text-muted-foreground">Formato anterior · {{ q.items_count }} concepto(s)</span>
                </td>
                <td class="px-4 py-2 font-mono text-xs tabular-nums text-muted-foreground">{{ shortDate(q.created_at) }}</td>
                <td class="px-4 py-2 font-mono text-xs tabular-nums text-muted-foreground">{{ q.valid_until ? shortDate(q.valid_until) : 'Sin vigencia' }}</td>
                <td class="px-4 py-2">
                  <span v-if="q.surgery_date" class="font-mono text-xs tabular-nums">{{ q.surgery_date }}</span>
                  <Badge v-else-if="q.pendiente_agendar" tone="amber">Pendiente de agendar</Badge>
                  <span v-else class="text-xs text-muted-foreground">—</span>
                </td>
                <td class="px-4 py-2 text-right font-medium tabular-nums">{{ money(q.total) }}</td>
                <td class="px-4 py-2">
                  <!-- El selector muestra el estatus GUARDADO y solo ofrece las transiciones válidas. -->
                  <select v-if="canEdit && q.transiciones.length" :value="q.status_guardado"
                    class="rounded-md border border-input bg-background px-2 py-1 text-xs" @change="cambiarEstatus(q, $event.target.value)">
                    <option :value="q.status_guardado">{{ statuses[q.status_guardado] }}</option>
                    <option v-for="s in q.transiciones" :key="s" :value="s">{{ statuses[s] }}</option>
                  </select>
                  <Badge v-else :tone="statusTone(q.status_guardado)">{{ statuses[q.status_guardado] }}</Badge>
                  <Badge v-if="q.vencida" tone="amber" class="ml-1">Vencida</Badge>
                </td>
                <td class="px-4 py-2">
                  <div class="flex items-center justify-end gap-1">
                    <Button v-if="canEdit && q.editable && !q.formato_anterior" variant="ghost" size="icon" class="h-8 w-8" title="Corregir borrador" @click="openEdit(q)"><Pencil class="h-4 w-4" /></Button>
                    <Button v-if="canEdit && !q.formato_anterior" variant="ghost" size="icon" class="h-8 w-8" title="Ligar a AgendaQX" @click="openLink(q)"><CalendarClock class="h-4 w-4" /></Button>
                    <Button variant="ghost" size="icon" class="h-8 w-8" title="Imprimir" @click="imprimir(q)"><Printer class="h-4 w-4" /></Button>
                    <Button v-if="canDelete && q.editable" variant="ghost" size="icon" class="h-8 w-8 text-destructive" title="Eliminar borrador" @click="del(q)"><Trash2 class="h-4 w-4" /></Button>
                  </div>
                </td>
              </tr>
              <tr v-if="!quotes.length"><td colspan="9" class="px-4 py-8 text-center text-sm text-muted-foreground">{{ buscar ? 'Sin resultados.' : 'Sin cotizaciones. Crea la primera.' }}</td></tr>
            </tbody>
          </table>
        </CardContent>
      </Card>
    </div>

    <!-- Alta / corrección -->
    <Dialog v-model:open="modal" variant="modal" :title="editId ? 'Corregir cotización' : 'Nueva cotización'" content-class="max-w-2xl">
      <div class="flex max-h-[90vh] flex-col">
        <div class="border-b border-border px-6 py-4">
          <h2 class="text-base font-semibold text-foreground">{{ editId ? `Corregir cotización #${editId}` : 'Nueva cotización' }}</h2>
          <p class="mt-1 text-sm text-muted-foreground">Insumos, medicamentos y cargos hospitalarios salen del procedimiento y no se editan. Los honorarios sí.</p>
        </div>
        <div class="flex-1 space-y-4 overflow-y-auto px-6 py-4">
          <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <!-- Se busca en el padrón; el texto libre se conserva para PROSPECTOS. -->
            <div class="space-y-1.5">
              <Label>Cliente / paciente *</Label>
              <PatientPicker v-model="form.patient_id" label="" :allow-create="false"
                             placeholder="Buscar en el padrón por nombre o teléfono…" @select="onPacienteElegido" />
              <Input v-if="!form.patient_id" v-model="form.client_name" placeholder="…o escribe el nombre si es un prospecto" />
              <p v-if="form.patient_id" class="text-[11px] text-emerald-700">Queda ligada al expediente; se imprime con el nombre del expediente.</p>
              <p v-if="errores.client_name" class="text-xs text-destructive">{{ errores.client_name }}</p>
            </div>
            <div class="space-y-1.5">
              <Label>Vigencia</Label>
              <Input v-model="form.valid_until" type="date" :min="hoy()" />
              <p v-if="errores.valid_until" class="text-xs text-destructive">{{ errores.valid_until }}</p>
            </div>
          </div>

          <div class="space-y-1.5">
            <Label>Procedimiento *</Label>
            <Select v-model="form.study_type_id" @update:model-value="aplicarServicio">
              <option :value="null">Selecciona un procedimiento…</option>
              <option v-for="s in services" :key="s.id" :value="s.id">{{ s.name }}</option>
            </Select>
            <p v-if="servicio" class="text-[11px] text-muted-foreground">
              {{ servicio.recipe_count }} insumo(s) en la receta<template v-if="servicio.list_price"> · precio de lista {{ money(servicio.list_price) }} s/IVA</template>
            </p>
            <p v-if="servicio && !servicio.recipe_count" class="text-[11px] text-amber-700">Este procedimiento no tiene receta de insumos: el renglón de insumos saldrá en $0. Captúrala en Catálogos → Servicios.</p>
            <p v-if="errores.study_type_id" class="text-xs text-destructive">{{ errores.study_type_id }}</p>
          </div>

          <!-- Los cinco conceptos. Siempre los cinco. -->
          <div class="rounded-md border border-border bg-muted/30 p-3">
            <h3 class="mb-3 text-sm font-semibold text-foreground">Conceptos</h3>
            <div class="mb-3 flex items-center justify-between gap-3 rounded-md border border-border bg-background px-3 py-2">
              <div>
                <div class="text-sm font-medium text-foreground">Insumos y material</div>
                <div class="text-[11px] text-muted-foreground">
                  De la receta del procedimiento, a precio al paciente. No editable.
                  <template v-if="veComisiones && num(form.commission) > 0">Incluye la comisión: {{ money(suppliesOnly) }} de material + {{ money(num(form.commission)) }}.</template>
                </div>
              </div>
              <span class="font-mono text-sm tabular-nums">{{ money(suppliesTotal) }}</span>
            </div>

            <div class="mb-3 flex items-center justify-between gap-3 rounded-md border border-border bg-background px-3 py-2">
              <div>
                <div class="text-sm font-medium text-foreground">Medicamentos <span class="text-[11px] font-normal text-muted-foreground">(sin IVA)</span></div>
                <div class="text-[11px] text-muted-foreground">Los medicamentos de la receta, a precio al paciente. No editable.</div>
              </div>
              <span class="font-mono text-sm tabular-nums">{{ money(medicationsTotal) }}</span>
            </div>
            <div class="mb-3 flex items-center justify-between gap-3 rounded-md border border-border bg-background px-3 py-2">
              <div>
                <div class="text-sm font-medium text-foreground">Cargos hospitalarios</div>
                <div class="text-[11px] text-muted-foreground">Uso de sala, equipo, monitoreo, recuperación… de la plantilla del servicio. No editable.</div>
              </div>
              <span class="font-mono text-sm tabular-nums">{{ money(hospitalTotal) }}</span>
            </div>

            <!-- 🔴 COMISIÓN — solo administración. Se guarda aparte y se SUMA al renglón de
                 insumos: la paciente y el médico nunca ven el monto, ni en pantalla ni impreso. -->
            <div v-if="veComisiones" class="mb-3 grid grid-cols-1 gap-3 rounded-md border border-dashed border-border bg-background p-3 sm:grid-cols-2">
              <div class="flex items-center gap-2 text-xs font-medium text-muted-foreground sm:col-span-2"><Lock class="h-3.5 w-3.5" /> Comisión — no aparece en la cotización impresa</div>
              <div class="space-y-1.5">
                <Label>Monto de la comisión</Label>
                <Input v-model="form.commission" type="number" step="0.01" min="0" class="font-mono tabular-nums" />
                <p v-if="errores.commission" class="text-xs text-destructive">{{ errores.commission }}</p>
              </div>
              <div class="space-y-1.5">
                <Label>¿A quién se le paga?</Label>
                <Select v-model="form.commission_user_id">
                  <option :value="null">Sin asignar</option>
                  <option v-for="e in empleados" :key="e.id" :value="e.id">{{ e.name }}</option>
                </Select>
              </div>
            </div>

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
              <div class="space-y-1.5">
                <Label>Honorarios médicos</Label>
                <Input v-model="form.doctor_fee" type="number" step="0.01" min="0" class="font-mono tabular-nums" />
                <p v-if="errores.doctor_fee" class="text-xs text-destructive">{{ errores.doctor_fee }}</p>
              </div>
              <div class="space-y-1.5">
                <Label>Honorarios de anestesiología</Label>
                <Input v-model="form.anesthesia_fee" type="number" step="0.01" min="0" class="font-mono tabular-nums" />
                <p class="text-[11px] text-muted-foreground">Déjalo en cero si no lo requiere: se imprime igual.</p>
                <p v-if="errores.anesthesia_fee" class="text-xs text-destructive">{{ errores.anesthesia_fee }}</p>
              </div>
            </div>

            <!-- Vista previa. El servidor recalcula al guardar. -->
            <div class="mt-4 space-y-1 border-t border-border pt-3 text-sm">
              <div class="flex justify-between text-muted-foreground"><span>Subtotal</span><span class="font-mono tabular-nums">{{ money(subtotal) }}</span></div>
              <div v-for="r in ivaPorTasa" :key="r.rate" class="flex justify-between text-muted-foreground">
                <span>IVA {{ pct(r.rate) }} <span class="text-[11px]">sobre {{ money(r.base) }}</span></span><span class="font-mono tabular-nums">{{ money(r.tax) }}</span>
              </div>
              <div class="flex justify-between border-t border-border pt-2 text-base font-semibold text-foreground"><span>Total</span><span class="font-mono tabular-nums text-primary">{{ money(total) }}</span></div>
            </div>
          </div>

          <div class="space-y-1.5">
            <Label>Notas (opcional)</Label>
            <Input v-model="form.notes" placeholder="Condiciones, indicaciones, lo que haga falta aclarar…" />
            <p v-if="errores.notes" class="text-xs text-destructive">{{ errores.notes }}</p>
          </div>
        </div>
        <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
          <Button variant="secondary" @click="modal = false">Cancelar</Button>
          <Button variant="primary" :disabled="!puedeGuardar || saving" @click="guardar"><Save class="h-4 w-4" /> {{ saving ? 'Guardando…' : 'Guardar cotización' }}</Button>
        </div>
      </div>
    </Dialog>

    <!-- Liga a AgendaQX -->
    <Dialog v-model:open="linkModal" variant="modal" title="Ligar a AgendaQX" content-class="max-w-lg">
      <div class="flex flex-col">
        <div class="border-b border-border px-6 py-4">
          <h2 class="text-base font-semibold text-foreground">Ligar a AgendaQX</h2>
          <p class="mt-1 text-sm text-muted-foreground">Amarra la cotización #{{ linkForm.id }} al evento quirúrgico para darle seguimiento.</p>
        </div>
        <div class="space-y-1.5 px-6 py-5">
          <Label>Evento quirúrgico</Label>
          <Select v-model="linkForm.surgery_id">
            <option :value="null">Sin evento (pendiente de agendar)</option>
            <option v-for="s in cirugiasElegibles" :key="s.id" :value="s.id">{{ s.label }}</option>
          </Select>
          <p v-if="errores.surgery_id" class="text-xs text-destructive">{{ errores.surgery_id }}</p>
        </div>
        <div class="flex justify-end gap-2 border-t border-border px-6 py-4">
          <Button variant="secondary" @click="linkModal = false">Cancelar</Button>
          <Button variant="primary" @click="guardarLiga"><Save class="h-4 w-4" /> Guardar</Button>
        </div>
      </div>
    </Dialog>
  </AppLayout>
</template>
