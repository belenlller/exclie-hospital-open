<script setup>
// Registro Clínico de Enfermería (formato de la clínica p. 12): signos vitales por hora,
// control de líquidos por turno, sondas/catéter y soluciones parenterales/hemoderivados.
//
// Todo es de solo-anexar (NOM-004): un renglón equivocado se ANULA con motivo y se queda
// visible tachado; no hay editar ni borrar. El BALANCE de líquidos lo calcula el servidor
// (NursingChartService) — aquí solo se muestra lo que devuelve.
import { ref, computed, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import { Activity, Droplets, Printer, Plus, Syringe, Cable } from 'lucide-vue-next';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Select } from '@/Components/ui/select';
import { Badge } from '@/Components/ui/badge';

const props = defineProps({
  study: { type: Object, required: true },
  formatDate: { type: Function, required: true },
});

const data = ref({ vitals: [], fluids: [], devices: [], solutions: [], balance_today: null, balance_total: null, catalogs: {} });
const error = ref('');
const busy = ref(false);
const cat = computed(() => data.value.catalogs || {});

const nowLocal = () => {
  const d = new Date(); d.setSeconds(0, 0);
  return new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
};
const today = () => nowLocal().slice(0, 10);

const blankVitals = () => ({ taken_at: nowLocal(), fc: '', temp: '', ta_sys: '', ta_dia: '', fr: '', spo2: '', glucose: '', weight: '', height: '', pain: '', pain_area: '' });
const blankFluid = () => ({ recorded_at: nowLocal(), shift: '', direction: 'ingreso', category: 'via_oral', volume_ml: '', notes: '' });
const blankDevice = () => ({ kind: 'sonda', description: '', installed_on: today(), caliber: '', balloon: '', puncture_site: '' });
const blankSolution = () => ({ kind: 'solucion', prescription: '', dose: '', started_at: nowLocal(), ended_at: '', schedule: '' });
const vForm = ref(blankVitals());
const fForm = ref(blankFluid());
const dForm = ref(blankDevice());
const sForm = ref(blankSolution());

async function load() {
  if (!props.study?.id) return;
  try {
    const r = await fetch(`/studies/${props.study.id}/nursing-chart`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    if (r.ok) data.value = await r.json();
  } catch { /* la pestaña sigue usable; el siguiente guardado recarga */ }
}
watch(() => props.study?.id, load, { immediate: true });

// Los números vacíos viajan como null (el servidor valida rangos).
const clean = (o) => Object.fromEntries(Object.entries(o).map(([k, v]) => [k, v === '' ? null : v]));

function post(url, payload, reset) {
  error.value = '';
  busy.value = true;
  router.post(url, clean(payload), {
    preserveScroll: true,
    onSuccess: () => { reset?.(); load(); },
    onError: (e) => { error.value = Object.values(e)[0] || 'No se pudo guardar.'; },
    onFinish: () => { busy.value = false; },
  });
}
const addVitals = () => post(`/studies/${props.study.id}/nursing-vitals`, vForm.value, () => { vForm.value = blankVitals(); });
const addFluid = () => post(`/studies/${props.study.id}/nursing-fluids`, fForm.value, () => { fForm.value = { ...blankFluid(), direction: fForm.value.direction, category: fForm.value.category }; });
const addDevice = () => post(`/studies/${props.study.id}/nursing-devices`, dForm.value, () => { dForm.value = blankDevice(); });
const addSolution = () => post(`/studies/${props.study.id}/nursing-solutions`, sForm.value, () => { sForm.value = blankSolution(); });

function voidRow(kind, row) {
  const reason = window.prompt('Motivo de la anulación (queda en el registro):', '');
  if (!reason) return;
  post(`/nursing-chart/${kind}/${row.id}/void`, { reason });
}
function removeDevice(d) {
  const when = window.prompt('Fecha de retiro (AAAA-MM-DD):', today());
  if (!when) return;
  post(`/nursing-devices/${d.id}/remove`, { removed_on: when });
}
function endSolution(s) {
  const when = window.prompt('Fecha y hora de término (AAAA-MM-DD HH:MM):', nowLocal().replace('T', ' '));
  if (!when) return;
  post(`/nursing-solutions/${s.id}/end`, { ended_at: when });
}

const fluidCats = computed(() => cat.value.categories?.[fForm.value.direction] ?? {});
watch(() => fForm.value.direction, () => {
  if (!(fForm.value.category in fluidCats.value)) fForm.value.category = Object.keys(fluidCats.value)[0] ?? '';
});
const catLabel = (f) => cat.value.categories?.[f.direction]?.[f.category] ?? f.category;
const fmtTime = (s) => (s ? props.formatDate(s) : '');
const signed = (n) => (n > 0 ? `+${n}` : `${n}`);
const print = () => window.open(`/studies/${props.study.id}/print/registro-enfermeria`, '_blank');
</script>

<template>
  <div class="space-y-4 rounded-md border border-border p-4">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <h4 class="text-sm font-semibold text-foreground">Registro clínico de enfermería</h4>
      <Button type="button" variant="ghost" size="sm" @click="print"><Printer class="h-3.5 w-3.5" /> Imprimir hoja</Button>
    </div>
    <p v-if="error" class="rounded-md border border-rose-200 bg-rose-50 px-3 py-1.5 text-xs text-rose-700">{{ error }}</p>

    <!-- Signos vitales horarios -->
    <section class="space-y-2">
      <p class="flex items-center gap-1.5 text-xs font-medium uppercase tracking-wide text-muted-foreground"><Activity class="h-3.5 w-3.5" /> Signos vitales (gráfica horaria)</p>
      <div class="grid grid-cols-2 gap-2 sm:grid-cols-6">
        <Input v-model="vForm.taken_at" type="datetime-local" class="col-span-2 font-mono text-xs tabular-nums" />
        <Input v-model="vForm.fc" type="number" placeholder="FC" class="font-mono tabular-nums" />
        <Input v-model="vForm.temp" type="number" step="0.1" placeholder="T °C" class="font-mono tabular-nums" />
        <div class="flex gap-1"><Input v-model="vForm.ta_sys" type="number" placeholder="TA sis" class="font-mono tabular-nums" /><Input v-model="vForm.ta_dia" type="number" placeholder="dia" class="font-mono tabular-nums" /></div>
        <Input v-model="vForm.fr" type="number" placeholder="FR" class="font-mono tabular-nums" />
        <Input v-model="vForm.spo2" type="number" placeholder="SatO₂" class="font-mono tabular-nums" />
        <Input v-model="vForm.glucose" type="number" placeholder="Glicemia" class="font-mono tabular-nums" />
        <Input v-model="vForm.weight" type="number" step="0.1" placeholder="Peso kg" class="font-mono tabular-nums" />
        <Input v-model="vForm.height" type="number" step="0.01" placeholder="Talla m" class="font-mono tabular-nums" />
        <Input v-model="vForm.pain" type="number" min="0" max="10" placeholder="Dolor 0-10" class="font-mono tabular-nums" />
        <Input v-model="vForm.pain_area" placeholder="Área de dolor" />
      </div>
      <Button type="button" size="sm" variant="secondary" :disabled="busy" @click="addVitals"><Plus class="h-3.5 w-3.5" /> Registrar toma</Button>
      <div v-if="data.vitals.length" class="max-h-48 overflow-y-auto rounded-md border border-border">
        <table class="w-full text-xs">
          <thead class="bg-muted/40 text-muted-foreground"><tr><th class="px-2 py-1 text-left font-medium">Hora</th><th>FC</th><th>T°</th><th>TA</th><th>FR</th><th>Sat</th><th>Glic</th><th>Dolor</th><th></th></tr></thead>
          <tbody>
            <tr v-for="v in data.vitals" :key="v.id" class="border-t border-border font-mono tabular-nums" :class="v.voided_at ? 'text-muted-foreground line-through' : ''" :title="v.voided_at ? `Anulado: ${v.void_reason}` : v.recorder?.name">
              <td class="px-2 py-1">{{ fmtTime(v.taken_at) }}</td><td class="text-center">{{ v.fc ?? '' }}</td><td class="text-center">{{ v.temp ?? '' }}</td>
              <td class="text-center">{{ v.ta_sys ? `${v.ta_sys}/${v.ta_dia ?? '—'}` : '' }}</td><td class="text-center">{{ v.fr ?? '' }}</td><td class="text-center">{{ v.spo2 ?? '' }}</td>
              <td class="text-center">{{ v.glucose ?? '' }}</td><td class="text-center">{{ v.pain ?? '' }}</td>
              <td class="px-1 text-right"><button v-if="!v.voided_at" type="button" class="font-sans text-[11px] text-muted-foreground hover:text-rose-600" @click="voidRow('vitals', v)">Anular</button></td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <!-- Control de líquidos -->
    <section class="space-y-2 border-t border-border pt-3">
      <p class="flex items-center gap-1.5 text-xs font-medium uppercase tracking-wide text-muted-foreground"><Droplets class="h-3.5 w-3.5" /> Control de líquidos (ml)</p>
      <div class="grid grid-cols-2 gap-2 sm:grid-cols-6">
        <Input v-model="fForm.recorded_at" type="datetime-local" class="col-span-2 font-mono text-xs tabular-nums" />
        <Select v-model="fForm.shift">
          <option value="">Turno (auto)</option>
          <option v-for="(l, k) in cat.shifts" :key="k" :value="k">{{ k }} · {{ l }}</option>
        </Select>
        <Select v-model="fForm.direction"><option value="ingreso">Ingreso</option><option value="egreso">Egreso</option></Select>
        <Select v-model="fForm.category"><option v-for="(l, k) in fluidCats" :key="k" :value="k">{{ l }}</option></Select>
        <Input v-model="fForm.volume_ml" type="number" min="1" placeholder="ml" class="font-mono tabular-nums" />
      </div>
      <Button type="button" size="sm" variant="secondary" :disabled="busy || !fForm.volume_ml" @click="addFluid"><Plus class="h-3.5 w-3.5" /> Registrar</Button>
      <div v-if="data.balance_today" class="overflow-x-auto rounded-md border border-border">
        <table class="w-full text-xs">
          <thead class="bg-muted/40 text-muted-foreground"><tr><th class="px-2 py-1 text-left font-medium">Día clínico en curso</th><th v-for="(l, k) in cat.shifts" :key="k">{{ k }}</th><th>Total</th></tr></thead>
          <tbody class="font-mono tabular-nums">
            <tr class="border-t border-border"><td class="px-2 py-1 font-sans">Ingresos</td><td v-for="(l, k) in cat.shifts" :key="k" class="text-center">{{ data.balance_today.shifts[k].ingresos }}</td><td class="text-center">{{ data.balance_today.ingresos }}</td></tr>
            <tr class="border-t border-border"><td class="px-2 py-1 font-sans">Egresos</td><td v-for="(l, k) in cat.shifts" :key="k" class="text-center">{{ data.balance_today.shifts[k].egresos }}</td><td class="text-center">{{ data.balance_today.egresos }}</td></tr>
            <tr class="border-t border-border font-semibold"><td class="px-2 py-1 font-sans">Balance</td><td v-for="(l, k) in cat.shifts" :key="k" class="text-center">{{ signed(data.balance_today.shifts[k].balance) }}</td><td class="text-center">{{ signed(data.balance_today.balance) }}</td></tr>
          </tbody>
        </table>
        <p class="px-2 py-1 text-[11px] text-muted-foreground">Balance acumulado del procedimiento: <span class="font-mono tabular-nums">{{ signed(data.balance_total?.balance ?? 0) }} ml</span></p>
      </div>
      <div v-if="data.fluids.length" class="max-h-40 overflow-y-auto rounded-md border border-border text-xs">
        <div v-for="f in data.fluids" :key="f.id" class="flex items-center justify-between gap-2 border-t border-border px-2 py-1 first:border-t-0" :class="f.voided_at ? 'text-muted-foreground line-through' : ''" :title="f.voided_at ? `Anulado: ${f.void_reason}` : f.recorder?.name">
          <span><Badge :tone="f.direction === 'ingreso' ? 'sky' : 'amber'">{{ f.shift }}</Badge> {{ catLabel(f) }} · <span class="font-mono tabular-nums">{{ f.volume_ml }} ml</span> · <span class="font-mono tabular-nums text-muted-foreground">{{ fmtTime(f.recorded_at) }}</span></span>
          <button v-if="!f.voided_at" type="button" class="text-[11px] text-muted-foreground hover:text-rose-600" @click="voidRow('fluids', f)">Anular</button>
        </div>
      </div>
    </section>

    <!-- Sondas y catéter -->
    <section class="space-y-2 border-t border-border pt-3">
      <p class="flex items-center gap-1.5 text-xs font-medium uppercase tracking-wide text-muted-foreground"><Cable class="h-3.5 w-3.5" /> Sondas y catéter</p>
      <div class="grid grid-cols-2 gap-2 sm:grid-cols-6">
        <Select v-model="dForm.kind"><option v-for="(l, k) in cat.device_kinds" :key="k" :value="k">{{ l }}</option></Select>
        <Input v-model="dForm.description" placeholder="Tipo (Foley, periférico…)" />
        <Input v-model="dForm.installed_on" type="date" class="font-mono text-xs tabular-nums" />
        <Input v-model="dForm.caliber" placeholder="Calibre" />
        <Input v-if="dForm.kind === 'sonda'" v-model="dForm.balloon" placeholder="Globo (ml)" />
        <Input v-else v-model="dForm.puncture_site" placeholder="Sitio de punción" />
        <Button type="button" size="sm" variant="secondary" :disabled="busy || !dForm.installed_on" @click="addDevice"><Plus class="h-3.5 w-3.5" /> Instalar</Button>
      </div>
      <div v-for="d in data.devices" :key="d.id" class="flex items-center justify-between gap-2 rounded-md border border-border px-2 py-1 text-xs" :class="d.voided_at ? 'text-muted-foreground line-through' : ''">
        <span>{{ cat.device_kinds?.[d.kind] }} {{ d.description }} · cal. {{ d.caliber || '—' }} · {{ d.kind === 'sonda' ? `globo ${d.balloon || '—'}` : `sitio ${d.puncture_site || '—'}` }} ·
          instalación <span class="font-mono tabular-nums">{{ d.installed_on?.slice(0, 10) }}</span>
          <template v-if="d.removed_on"> · retiro <span class="font-mono tabular-nums">{{ d.removed_on.slice(0, 10) }}</span></template></span>
        <span v-if="!d.voided_at" class="flex gap-2">
          <button v-if="!d.removed_on" type="button" class="text-[11px] font-medium text-primary hover:underline" @click="removeDevice(d)">Retirar</button>
          <button type="button" class="text-[11px] text-muted-foreground hover:text-rose-600" @click="voidRow('devices', d)">Anular</button>
        </span>
      </div>
    </section>

    <!-- Soluciones parenterales y hemoderivados -->
    <section class="space-y-2 border-t border-border pt-3">
      <p class="flex items-center gap-1.5 text-xs font-medium uppercase tracking-wide text-muted-foreground"><Syringe class="h-3.5 w-3.5" /> Soluciones parenterales y hemoderivados</p>
      <div class="grid grid-cols-2 gap-2 sm:grid-cols-6">
        <Select v-model="sForm.kind"><option v-for="(l, k) in cat.solution_kinds" :key="k" :value="k">{{ l }}</option></Select>
        <Input v-model="sForm.prescription" placeholder="Prescripción *" class="sm:col-span-2" />
        <Input v-model="sForm.dose" placeholder="Dosis" />
        <Input v-model="sForm.schedule" placeholder="Horario" />
        <Input v-model="sForm.started_at" type="datetime-local" class="font-mono text-xs tabular-nums" title="Hora de inicio" />
      </div>
      <Button type="button" size="sm" variant="secondary" :disabled="busy || !sForm.prescription" @click="addSolution"><Plus class="h-3.5 w-3.5" /> Registrar solución</Button>
      <div v-for="s in data.solutions" :key="s.id" class="flex items-center justify-between gap-2 rounded-md border border-border px-2 py-1 text-xs" :class="s.voided_at ? 'text-muted-foreground line-through' : ''">
        <span>{{ s.prescription }} {{ s.dose }} <span v-if="s.kind === 'hemoderivado'" class="text-rose-600">(hemoderivado)</span> ·
          <span class="font-mono tabular-nums">{{ fmtTime(s.started_at) || '—' }} → {{ fmtTime(s.ended_at) || 'en curso' }}</span></span>
        <span v-if="!s.voided_at" class="flex gap-2">
          <button v-if="!s.ended_at" type="button" class="text-[11px] font-medium text-primary hover:underline" @click="endSolution(s)">Terminar</button>
          <button type="button" class="text-[11px] text-muted-foreground hover:text-rose-600" @click="voidRow('solutions', s)">Anular</button>
        </span>
      </div>
    </section>
    <p class="text-[11px] text-muted-foreground">Cada renglón queda con su autor y hora. Un dato equivocado se <strong>anula con motivo</strong> (queda tachado en la hoja), no se edita.</p>
  </div>
</template>
