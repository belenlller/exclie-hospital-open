<script setup>
/**
 * Recuperación post-anestésica (UCPA) — formatos de la clínica p.15-16 (NOM-006).
 *
 * Autocontenido (mismo patrón que LabOrdersPanel): recibe el estudio con `recovery_record`,
 * guarda en PUT /studies/{id}/recovery y emite `refresh`. El total de Aldrete que se ve aquí
 * es orientativo: el que vale lo recalcula el servidor.
 *
 * Egreso por debajo del mínimo: NO se bloquea (la decisión es del médico), se avisa en ámbar,
 * se pide el motivo y el servidor deja renglón propio en la bitácora.
 */
import { ref, computed, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { Input } from '@/Components/ui/input';
import { Textarea } from '@/Components/ui/textarea';
import { Select } from '@/Components/ui/select';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Lock, Plus, Save, Trash2, PenLine, LogOut } from 'lucide-vue-next';

const props = defineProps({
  study: { type: Object, required: true },
  catalog: { type: Object, default: () => ({}) },
});
const emit = defineEmits(['refresh']);

const isAdmin = computed(() => !!usePage().props.auth?.can?.es_admin);
const record = computed(() => props.study?.recovery_record ?? null);
const finalized = computed(() => !!record.value?.finalized_at);
const minScore = computed(() => Number(props.catalog.min_score ?? 8));

const blank = () => ({
  aldrete_version: 'clasico', room: '', arrival_time: '', foley: '', drain_type: '',
  venous_access: { site: '', gauge: '', installed_on: '' },
  intervals: [], nursing_note: '', anesthesia_note: '',
  discharge_authorized_name: '', discharge_override_reason: '',
});
const form = ref(blank());
const load = () => {
  const r = record.value;
  form.value = r ? {
    ...blank(),
    ...Object.fromEntries(Object.entries(r).filter(([k]) => k in blank())),
    venous_access: { ...blank().venous_access, ...(r.venous_access || {}) },
    intervals: (r.intervals || []).map((row) => ({ ...row })),
    nursing_note: r.nursing_note ?? '', anesthesia_note: r.anesthesia_note ?? '',
  } : blank();
};
// Clave primitiva: con un arreglo como fuente el watch se dispararía en cada refresco de la
// pantalla (arreglo nuevo cada vez) y borraría lo capturado sin guardar.
watch(() => `${props.study?.id}|${record.value?.updated_at ?? ''}`, load, { immediate: true });

const dims = computed(() => ['actividad', 'respiracion', 'circulacion', 'conciencia',
  form.value.aldrete_version === 'modificado' ? 'saturacion' : 'coloracion']);
const rowTotal = (row) => {
  const vals = dims.value.map((k) => row[k]).filter((v) => v !== null && v !== '' && v !== undefined);
  return vals.length ? vals.reduce((s, v) => s + Math.max(0, Math.min(2, Number(v))), 0) : null;
};
const exitScore = computed(() => {
  const scored = form.value.intervals.filter((r) => rowTotal(r) !== null);
  const salida = scored.find((r) => r.moment === 'salida');
  return salida ? rowTotal(salida) : (scored.length ? rowTotal(scored[scored.length - 1]) : null);
});
const belowMin = computed(() => exitScore.value !== null && exitScore.value < minScore.value);

const pad = (n) => String(n).padStart(2, '0');
const now = () => { const d = new Date(); return `${pad(d.getHours())}:${pad(d.getMinutes())}`; };
// El siguiente corte del formato que falta (entrada → 30 → … → salida); después, controles.
const nextMoment = () => ['entrada', '30', '60', '90', '120', 'salida']
  .find((m) => !form.value.intervals.some((r) => r.moment === m)) ?? 'control';
const addInterval = () => form.value.intervals.push({ moment: nextMoment(), t: now() });

const saving = ref(false);
const submit = (extra = {}) => {
  saving.value = true;
  router.put(`/studies/${props.study.id}/recovery`, { ...form.value, ...extra }, {
    preserveScroll: true,
    onSuccess: () => emit('refresh'),
    onFinish: () => { saving.value = false; },
  });
};
const authorize = () => {
  const msg = belowMin.value
    ? `El Aldrete de salida (${exitScore.value}) está por debajo del mínimo (${minScore.value}). ¿Autorizar el egreso por indicación médica? Quedará en bitácora y el registro se cerrará.`
    : 'Autorizar el egreso cierra y sella el registro de recuperación. ¿Continuar?';
  if (window.confirm(msg)) submit({ authorize_discharge: true });
};

const minDraft = ref(null);
watch(minScore, (v) => { minDraft.value = v; }, { immediate: true });
const saveMin = () => router.put('/recovery/aldrete-minimo', { aldrete_alta_minimo: minDraft.value }, { preserveScroll: true });

const fmt = (d) => (d ? new Date(d).toLocaleString('es-MX', { dateStyle: 'short', timeStyle: 'short' }) : '');
const vitals = computed(() => Object.entries(props.catalog.vitals ?? {}));
const shortV = { spo2: 'SpO₂', fc: 'FC', ta_sys: 'TA sis', ta_dia: 'TA dia', fr: 'FR', temp: 'Temp', drain_ml: 'Drenaje ml' };
</script>

<template>
  <div class="space-y-4 text-sm">
    <div v-if="finalized" class="flex items-center gap-2 rounded-md border border-border bg-muted/40 px-3 py-2 text-xs text-muted-foreground">
      <Lock class="h-3.5 w-3.5" /> Egreso autorizado {{ fmt(record.discharge_authorized_at) }} por {{ record.discharge_authorized_name }}
      (Aldrete {{ record.discharge_score }} / mín. {{ record.discharge_min_score }}). Registro inmutable.
    </div>

    <div class="grid grid-cols-2 gap-2 sm:grid-cols-4">
      <div class="space-y-1">
        <label class="text-xs text-muted-foreground">Escala de Aldrete</label>
        <Select v-model="form.aldrete_version" :disabled="finalized">
          <option v-for="(label, k) in catalog.versions" :key="k" :value="k">{{ label }}</option>
        </Select>
      </div>
      <div class="space-y-1">
        <label class="text-xs text-muted-foreground">No. de habitación</label>
        <Input v-model="form.room" :disabled="finalized" />
      </div>
      <div class="space-y-1">
        <label class="text-xs text-muted-foreground">Hora de ingreso al área</label>
        <Input v-model="form.arrival_time" type="time" :disabled="finalized" class="font-mono" />
      </div>
      <div class="space-y-1">
        <label class="text-xs text-muted-foreground">Sonda Foley</label>
        <Input v-model="form.foley" :disabled="finalized" placeholder="No / Sí, calibre…" />
      </div>
      <div class="space-y-1">
        <label class="text-xs text-muted-foreground">Acceso venoso: sitio</label>
        <Input v-model="form.venous_access.site" :disabled="finalized" />
      </div>
      <div class="space-y-1">
        <label class="text-xs text-muted-foreground">Calibre</label>
        <Input v-model="form.venous_access.gauge" :disabled="finalized" placeholder="18G" />
      </div>
      <div class="space-y-1">
        <label class="text-xs text-muted-foreground">Fecha de instalación</label>
        <Input v-model="form.venous_access.installed_on" type="date" :disabled="finalized" />
      </div>
      <div class="space-y-1">
        <label class="text-xs text-muted-foreground">Tipo de drenaje</label>
        <Input v-model="form.drain_type" :disabled="finalized" />
      </div>
    </div>

    <!-- Serie por intervalo: Aldrete (5 rubros) + EVA + signos -->
    <div class="flex items-center justify-between gap-2">
      <h5 class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Aldrete, dolor (EVA 0-10) y signos por intervalo</h5>
      <Button v-if="!finalized" type="button" variant="secondary" size="sm" @click="addInterval"><Plus class="h-3.5 w-3.5" /> Intervalo</Button>
    </div>
    <div v-if="form.intervals.length" class="overflow-x-auto rounded-md border border-border">
      <table class="w-full text-xs">
        <thead class="bg-muted/50 text-muted-foreground">
          <tr>
            <th class="px-1 py-1 text-left">Momento</th><th class="px-1 py-1 text-left">Hora</th>
            <th v-for="k in dims" :key="k" class="px-1 py-1 text-left" :title="catalog.aldrete?.[k]?.[0]">{{ catalog.aldrete?.[k]?.[0]?.slice(0, 5) }}</th>
            <th class="px-1 py-1 text-left">Total</th><th class="px-1 py-1 text-left">EVA</th>
            <th v-for="[k] in vitals" :key="k" class="px-1 py-1 text-left">{{ shortV[k] ?? k }}</th><th></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="(row, i) in form.intervals" :key="i" class="border-t border-border/60">
            <td class="p-0.5">
              <Select v-model="row.moment" :disabled="finalized" class="h-7 w-24 text-xs">
                <option v-for="(label, k) in catalog.moments" :key="k" :value="k">{{ label }}</option>
              </Select>
            </td>
            <td class="p-0.5"><Input v-model="row.t" type="time" :disabled="finalized" class="h-7 w-[6.5rem] px-1 font-mono text-xs" /></td>
            <td v-for="k in dims" :key="k" class="p-0.5">
              <Select v-model.number="row[k]" :disabled="finalized" class="h-7 w-14 text-xs" :title="catalog.aldrete?.[k]?.[1]?.[row[k]]">
                <option :value="null">—</option>
                <option v-for="p in [2, 1, 0]" :key="p" :value="p">{{ p }}</option>
              </Select>
            </td>
            <td class="px-1 font-mono font-semibold tabular-nums" :class="rowTotal(row) !== null && rowTotal(row) < minScore ? 'text-amber-600' : 'text-emerald-600'">{{ rowTotal(row) ?? '—' }}</td>
            <td class="p-0.5"><Input v-model.number="row.eva" type="number" min="0" max="10" :disabled="finalized" class="h-7 w-12 px-1 font-mono text-xs" /></td>
            <td v-for="[k] in vitals" :key="k" class="p-0.5">
              <Input v-model.number="row[k]" type="number" step="any" :disabled="finalized" class="h-7 w-14 px-1 font-mono text-xs tabular-nums" />
            </td>
            <td class="p-0.5 text-right">
              <button v-if="!finalized" type="button" class="text-muted-foreground hover:text-rose-600" @click="form.intervals.splice(i, 1)"><Trash2 class="h-3.5 w-3.5" /></button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <p v-else class="text-xs text-muted-foreground">Sin intervalos. «Intervalo» agrega el siguiente corte del formato (entrada · 30 · 60 · 90 · 120 · salida).</p>
    <div class="flex flex-wrap items-center gap-2 text-xs">
      <span class="text-muted-foreground">Aldrete de salida:</span>
      <span class="font-mono text-lg font-semibold tabular-nums" :class="belowMin ? 'text-amber-600' : 'text-emerald-600'">{{ exitScore ?? '—' }}</span>
      <Badge v-if="exitScore !== null" :tone="belowMin ? 'amber' : 'emerald'">{{ belowMin ? `Debajo del mínimo (${minScore})` : 'Cumple el mínimo para egreso' }}</Badge>
      <span class="text-muted-foreground">Mínimo de la clínica: {{ minScore }}, salvo indicación del médico en el expediente.</span>
      <span v-if="isAdmin" class="ml-auto flex items-center gap-1">
        <Input v-model.number="minDraft" type="number" min="0" max="10" class="h-7 w-14 font-mono text-xs" />
        <Button type="button" variant="secondary" size="sm" :disabled="minDraft === minScore" @click="saveMin">Cambiar mínimo</Button>
      </span>
    </div>

    <!-- Notas con su firma -->
    <div class="grid grid-cols-1 gap-3 md:grid-cols-2">
      <div v-for="who in [{ k: 'nursing', label: 'Nota de enfermería' }, { k: 'anesthesia', label: 'Nota anestésica' }]" :key="who.k" class="space-y-1">
        <label class="text-xs font-medium text-muted-foreground">{{ who.label }}</label>
        <Textarea v-model="form[`${who.k}_note`]" rows="4" :disabled="finalized || !!record?.[`${who.k}_signed_at`]" />
        <div class="flex items-center justify-between text-xs">
          <span v-if="record?.[`${who.k}_signed_at`]" class="text-muted-foreground">
            <PenLine class="inline h-3 w-3" /> Firmada por {{ record[`${who.k === 'nursing' ? 'nursing_signer' : 'anesthesia_signer'}`]?.name }} · {{ fmt(record[`${who.k}_signed_at`]) }}
          </span>
          <Button v-else-if="!finalized" type="button" variant="secondary" size="sm" :disabled="saving || !form[`${who.k}_note`]?.trim()" @click="submit({ sign: who.k })">
            <PenLine class="h-3.5 w-3.5" /> Firmar nota
          </Button>
        </div>
      </div>
    </div>

    <!-- Autorización de egreso -->
    <div v-if="!finalized" class="space-y-2 rounded-md border p-3" :class="belowMin ? 'border-amber-300 bg-amber-50/60' : 'border-border'">
      <h5 class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Autorización de egreso de recuperación</h5>
      <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
        <Input v-model="form.discharge_authorized_name" placeholder="Nombre de quien autoriza (vacío = usuario actual)" />
        <Input v-if="belowMin" v-model="form.discharge_override_reason" placeholder="Indicación médica para egresar bajo el mínimo" />
      </div>
      <p v-if="belowMin" class="text-xs text-amber-700">
        Aldrete de salida {{ exitScore }} &lt; {{ minScore }}: se permite por indicación médica; quedará el aviso en el impreso y en la bitácora.
      </p>
    </div>

    <div v-if="!finalized" class="flex flex-wrap gap-3">
      <Button type="button" :disabled="saving" @click="submit()"><Save class="h-4 w-4" /> {{ saving ? 'Guardando…' : 'Guardar recuperación' }}</Button>
      <Button type="button" variant="secondary" :disabled="saving || exitScore === null" @click="authorize"><LogOut class="h-4 w-4" /> Autorizar egreso y finalizar</Button>
    </div>
  </div>
</template>
