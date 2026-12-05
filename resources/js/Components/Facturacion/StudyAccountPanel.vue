<script setup>
import { ref, computed, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { ClipboardList, Plus, X } from 'lucide-vue-next';

/**
 * F2 · CUENTA DESGLOSADA del procedimiento, dentro del POS.
 *
 * Desde el 11-nov-2026 (decisiones de producto: «precio más insumos más IVA» y «precio + insumos,
 * sin plantilla») la cuenta desglosada cobra el PRECIO DE LISTA del servicio —que el POS pinta
 * arriba, en los servicios— MÁS lo que aquí se lista (insumos y medicamentos consumidos, adicionales
 * y cargos agregados a mano), cada renglón con su IVA. Con precio, la plantilla de cargos no se
 * carga (el precio ya incluye sala, anestesia, monitoreo y hospitalización: `precio_incluye_plantilla`);
 * sin precio de lista, sigue como antes.
 *
 * Todo viene del servidor (`GET /studies/{id}/cuenta`): renglones, tasas y totales. La pantalla
 * solo manda QUÉ cargo agregar y CUÁNTOS, o el motivo de una anulación: precio y tasa los pone
 * el catálogo. Cada respuesta trae la cuenta actualizada y se emite (`update`) para que el POS
 * recalcule su vista previa; el cobro real lo recalcula `PaymentController`.
 *
 * En modo PAQUETE no se pinta nada: la cuenta son los servicios de siempre.
 */
const props = defineProps({
  studyId: { type: Number, required: true },
  // Cambia cuando el POS se reabre (p. ej. tras capturar cafetería): fuerza recargar.
  version: { type: Number, default: 0 },
});
const emit = defineEmits(['update']);

const account = ref(null);
const loading = ref(false);
const busy = ref(false);
const error = ref('');
const notice = ref('');
const addForm = ref({ hospital_charge_id: null, quantity: 1 });
const verAnulados = ref(false);
// Mismo permiso que la ruta de anular (`can:cobrar` + `can:editar`): el Capturista solo agrega.
const puedeAnular = computed(() => !!usePage().props.auth?.can?.editar);

const money = (v) => '$' + (Number(v) || 0).toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const qty = (v) => String(Math.round((Number(v) || 0) * 100) / 100);

const desglosada = computed(() => account.value?.billing_mode === 'desglosada');
const vigentes = computed(() => (account.value?.charges || []).filter((c) => !c.voided));
const anulados = computed(() => (account.value?.charges || []).filter((c) => c.voided));
const ORDEN = ['insumo', 'medicamento', 'cargo_hospitalario', 'otro'];
const grupos = computed(() => ORDEN
  .map((kind) => {
    const rows = vigentes.value.filter((c) => c.kind === kind);
    return { kind, label: rows[0]?.kind_label, rows, subtotal: rows.reduce((s, c) => s + c.amount, 0) };
  })
  .filter((g) => g.rows.length));

const xsrf = () => decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || '');

async function call(url, method = 'GET', body = null) {
  error.value = '';
  notice.value = '';
  const res = await fetch(url, {
    method,
    credentials: 'same-origin',
    headers: {
      Accept: 'application/json',
      'X-Requested-With': 'XMLHttpRequest',
      ...(body ? { 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf() } : (method !== 'GET' ? { 'X-XSRF-TOKEN': xsrf() } : {})),
    },
    body: body ? JSON.stringify(body) : null,
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) {
    error.value = data.message || 'No se pudo actualizar la cuenta.';
    return null;
  }
  return data;
}

function aplicar(data) {
  account.value = data;
  emit('update', data);
}

async function cargar() {
  loading.value = true;
  try {
    const data = await call(`/studies/${props.studyId}/cuenta`);
    if (data) aplicar(data);
  } finally {
    loading.value = false;
  }
}

async function accion(url, body) {
  busy.value = true;
  try {
    const data = await call(url, 'POST', body || {});
    if (data) {
      notice.value = data.message || '';
      aplicar(data.account);
    }
  } finally {
    busy.value = false;
  }
}

const cargarPlantilla = () => accion(`/studies/${props.studyId}/cuenta/plantilla`);
const agregar = async () => {
  if (!addForm.value.hospital_charge_id) return;
  await accion(`/studies/${props.studyId}/cuenta/cargos`, { ...addForm.value });
  if (!error.value) addForm.value = { hospital_charge_id: null, quantity: 1 };
};
const anular = (c) => {
  const reason = window.prompt(`Motivo para anular «${c.description}» (un cargo no se borra):`);
  if (reason && reason.trim().length >= 3) accion(`/cuenta/cargos/${c.id}/anular`, { reason: reason.trim() });
};

watch(() => [props.studyId, props.version], cargar, { immediate: true });
</script>

<template>
  <div v-if="desglosada" class="mt-3 space-y-3 rounded-md border border-border bg-card p-3">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <span class="flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
        <ClipboardList class="h-3.5 w-3.5" /> Cuenta desglosada
      </span>
      <Button
        v-if="account.editable && account.has_template" type="button" variant="secondary" size="sm" :disabled="busy"
        @click="cargarPlantilla"
      >
        Cargar cargos de la cirugía
      </Button>
    </div>
    <p class="text-[11px] text-muted-foreground">
      Insumos y medicamentos llegan del consumo registrado en el procedimiento; los cargos hospitalarios, de la plantilla de la cirugía.
      Los honorarios los cobra el médico aparte. Precios s/IVA.
    </p>
    <p v-if="account.paid" class="rounded-md border border-border bg-muted/40 px-2 py-1 text-[11px] text-muted-foreground">Procedimiento cobrado: la cuenta ya no se modifica.</p>

    <div v-for="g in grupos" :key="g.kind" class="space-y-1">
      <div class="flex items-center justify-between text-xs font-semibold text-foreground">
        <span>{{ g.label }}<span v-if="g.kind === 'medicamento'" class="font-normal text-muted-foreground"> (sin IVA)</span></span>
        <span class="font-mono tabular-nums">{{ money(g.subtotal) }}</span>
      </div>
      <div v-for="c in g.rows" :key="c.id" class="flex items-center justify-between gap-2 text-sm">
        <span class="min-w-0 flex-1 truncate text-foreground" :title="c.description">{{ c.description }}</span>
        <span class="shrink-0 font-mono text-xs tabular-nums text-muted-foreground">{{ qty(c.quantity) }} × {{ money(c.unit_price) }}</span>
        <Badge tone="neutral" class="shrink-0">IVA {{ c.iva_label }}</Badge>
        <span class="w-24 shrink-0 text-right font-mono tabular-nums">{{ money(c.amount) }}</span>
        <button
          v-if="account.editable && puedeAnular" type="button" class="shrink-0 rounded p-1 text-muted-foreground hover:bg-muted hover:text-rose-600"
          title="Anular cargo" :disabled="busy" @click="anular(c)"
        >
          <X class="h-3.5 w-3.5" />
        </button>
      </div>
    </div>
    <p v-if="!grupos.length && !loading" class="text-xs text-muted-foreground">Sin cargos todavía.</p>

    <!-- Agregar un cargo del catálogo: solo cuál y cuántos; el precio lo pone el servidor. -->
    <div v-if="account.editable && account.catalog.length" class="flex flex-wrap items-end gap-2 border-t border-border pt-2">
      <div class="min-w-[12rem] flex-1">
        <Label for="acc-charge" class="mb-1 block text-xs">Agregar cargo hospitalario</Label>
        <Select id="acc-charge" v-model="addForm.hospital_charge_id">
          <option :value="null">Selecciona…</option>
          <option v-for="h in account.catalog" :key="h.id" :value="h.id">{{ h.name }} — {{ money(h.price) }} (IVA {{ h.iva_label }})</option>
        </Select>
      </div>
      <div class="w-20">
        <Label for="acc-qty" class="mb-1 block text-xs">Cant.</Label>
        <Input id="acc-qty" v-model.number="addForm.quantity" type="number" min="0.01" step="1" class="font-mono tabular-nums" />
      </div>
      <Button type="button" variant="secondary" size="sm" :disabled="busy || !addForm.hospital_charge_id" @click="agregar">
        <Plus class="h-3.5 w-3.5" /> Agregar
      </Button>
    </div>

    <p v-if="notice" class="text-xs text-emerald-700">{{ notice }}</p>
    <p v-if="error" class="text-xs text-destructive">{{ error }}</p>

    <div v-if="anulados.length" class="border-t border-border pt-2">
      <button type="button" class="text-[11px] font-medium text-primary hover:underline" @click="verAnulados = !verAnulados">
        {{ verAnulados ? 'Ocultar' : 'Ver' }} {{ anulados.length }} cargo(s) anulado(s)
      </button>
      <div v-if="verAnulados" class="mt-1 space-y-0.5">
        <div v-for="c in anulados" :key="c.id" class="flex justify-between gap-2 text-[11px] text-muted-foreground line-through decoration-muted-foreground/50">
          <span class="truncate">{{ c.description }} · {{ qty(c.quantity) }} × {{ money(c.unit_price) }}</span>
          <span class="shrink-0 no-underline">{{ c.void_reason }}</span>
        </div>
      </div>
    </div>
  </div>
</template>
