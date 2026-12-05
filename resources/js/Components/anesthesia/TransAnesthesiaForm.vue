<script setup>
/**
 * Hoja de anestesia trans-operatoria estructurada — formato p.19 (NOM-006).
 * Edita en sitio `form.trans_setup`, `form.vitals` (rejilla de 5 min), `form.agents`
 * (fármacos, soluciones y hemocomponentes) y `form.balance`. La gráfica NO se dibuja aquí:
 * se imprime (print/partials/anesthesia-chart). Aquí lo que importa es capturar rápido.
 */
import { computed } from 'vue';
import { Input } from '@/Components/ui/input';
import { Select } from '@/Components/ui/select';
import { Button } from '@/Components/ui/button';
import { Plus, Trash2, Copy } from 'lucide-vue-next';
import YesNo from './YesNo.vue';

const props = defineProps({
  form: { type: Object, required: true },
  catalog: { type: Object, default: () => ({}) },
  disabled: { type: Boolean, default: false },
});
const ts = computed(() => props.form.trans_setup);

const pad = (n) => String(n).padStart(2, '0');
const toMin = (t) => { const [h, m] = `${t}`.split(':').map(Number); return h * 60 + m; };
const toClock = (m) => `${pad(Math.floor((m % 1440) / 60))}:${pad(m % 60)}`;
const nowRounded = () => { const d = new Date(); return toClock(d.getHours() * 60 + Math.floor(d.getMinutes() / 5) * 5); };

// Columnas de la rejilla: signos (catálogo) + ventilación. `vfr` = FR del ventilador.
const vitalCols = computed(() => [
  ...Object.entries(props.catalog.vitals ?? {}).map(([k, d]) => ({ key: k, label: d[0], unit: d[1] })),
  { key: 'vt', label: 'VT', unit: 'ml' }, { key: 'vfr', label: 'FR vent.', unit: '' },
  { key: 'paw', label: 'Paw', unit: '' }, { key: 'peep', label: 'PEEP', unit: '' },
]);
const shortLabel = { temp: 'Temp', ta_sys: 'TA sis', ta_dia: 'TA dia', pulso: 'Pulso', fr: 'FR', spo2: 'SpO₂', fio2: 'FiO₂', etco2: 'EtCO₂', bis: 'BIS' };

// Renglón nuevo = último + 5 min, copiando la ventilación (rara vez cambia entre tomas).
const addVital = (copy = false) => {
  const rows = props.form.vitals;
  const last = rows[rows.length - 1];
  const t = last?.t ? toClock(toMin(last.t) + 5) : nowRounded();
  const keep = copy && last ? { ...last } : (last ? { vt: last.vt, vfr: last.vfr, paw: last.paw, peep: last.peep, ie: last.ie, mode: last.mode, fio2: last.fio2 } : {});
  rows.push({ ...keep, t });
};
const addAgent = () => props.form.agents.push({ t: nowRounded(), kind: 'farmaco', name: '', dose: '', route: 'IV' });
</script>

<template>
  <div class="space-y-5 text-sm">
    <!-- Valoración y monitoreo pre-inducción -->
    <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
      <section class="space-y-2">
        <h5 class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Valoración pre-inducción</h5>
        <div class="grid grid-cols-4 gap-2">
          <Input v-for="k in ['ta', 'pulso', 'fr', 'spo2']" :key="k" v-model="ts.pre_induction[k]" :disabled="disabled"
                 :placeholder="{ ta: 'T.A.', pulso: 'Pulso', fr: 'F.R.', spo2: 'SpO₂' }[k]" class="font-mono tabular-nums" />
        </div>
        <div class="grid grid-cols-[1fr_6rem_auto] items-center gap-2">
          <Input v-model="ts.pre_induction.venous_site" :disabled="disabled" placeholder="Punción venosa: sitio" />
          <Input v-model="ts.pre_induction.venous_gauge" :disabled="disabled" placeholder="Calibre" />
          <span class="flex items-center gap-1 text-xs text-muted-foreground">Permeable <YesNo v-model="ts.pre_induction.venous_patent" :disabled="disabled" /></span>
        </div>
        <div v-for="(label, key) in catalog.pre_induction_checks" :key="key" class="grid grid-cols-[10rem_auto_1fr] items-center gap-2">
          <span>{{ label }}</span>
          <YesNo v-model="ts.pre_induction.checks[key].on" :disabled="disabled" />
          <Input v-model="ts.pre_induction.checks[key].detail" :disabled="disabled" class="h-7 text-xs" placeholder="Detalle" />
        </div>
      </section>
      <section class="space-y-2">
        <h5 class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Monitoreo pre-inducción</h5>
        <div class="flex items-center justify-between gap-2">
          <span>Derivaciones EKG</span>
          <Select v-model="ts.monitoring.ekg_leads" class="w-24" :disabled="disabled">
            <option :value="null">—</option><option value="3">3</option><option value="5">5</option>
          </Select>
        </div>
        <div v-for="(label, key) in catalog.monitoring" v-show="key !== 'ekg'" :key="key" class="flex items-center justify-between gap-2">
          <span>{{ label }}</span>
          <YesNo v-model="ts.monitoring[key]" :disabled="disabled" />
        </div>
        <h5 class="pt-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Posición</h5>
        <div class="grid grid-cols-2 gap-2">
          <Input v-model="ts.position" :disabled="disabled" placeholder="Posición" />
          <Select v-model="ts.arms" :disabled="disabled">
            <option :value="null">Brazos —</option><option value="abducidos">Abducidos</option><option value="aducidos">Aducidos</option>
          </Select>
          <Input v-model="ts.tourniquet.site" :disabled="disabled" placeholder="Torniquete: sitio" />
          <div class="grid grid-cols-2 gap-2">
            <Input v-model.number="ts.tourniquet.pressure" type="number" min="0" :disabled="disabled" placeholder="mmHg" />
            <Input v-model="ts.tourniquet.duration" :disabled="disabled" placeholder="Duración" />
          </div>
        </div>
      </section>
    </div>

    <!-- Anestesia general / regional -->
    <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
      <section class="space-y-2">
        <h5 class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Anestesia general</h5>
        <div class="grid grid-cols-3 gap-2">
          <Select v-model="ts.general.induction" :disabled="disabled">
            <option :value="null">Inducción —</option><option value="iv">IV</option><option value="inhalada">Inhalada</option>
          </Select>
          <Input v-model="ts.general.tot_caliber" :disabled="disabled" placeholder="TOT calibre" />
          <Select v-model="ts.general.tot_route" :disabled="disabled">
            <option :value="null">Vía TOT —</option><option value="oral">Oral</option><option value="nasal">Nasal</option>
          </Select>
          <Select v-model="ts.general.cormack" :disabled="disabled">
            <option :value="null">Cormack —</option>
            <option v-for="c in ['I', 'II', 'III', 'IV']" :key="c" :value="c">{{ c }}</option>
          </Select>
          <Input v-model="ts.general.supraglottic" :disabled="disabled" placeholder="Disp. supraglótico" />
          <Input v-model.number="ts.general.attempts" type="number" min="0" :disabled="disabled" placeholder="Intentos" />
        </div>
        <div v-for="(label, key) in catalog.general_flags" :key="key" class="flex items-center justify-between gap-2">
          <span>{{ label }}</span><YesNo v-model="ts.general[key]" :disabled="disabled" />
        </div>
      </section>
      <section class="space-y-2">
        <h5 class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Anestesia regional</h5>
        <div class="grid grid-cols-3 gap-2">
          <Select v-model="ts.regional.neuraxial" :disabled="disabled">
            <option :value="null">Neuroaxial —</option><option value="epidural">Epidural</option>
            <option value="subaracnoideo">Subaracnoideo</option><option value="mixto">Mixto</option>
          </Select>
          <Input v-model="ts.regional.space" :disabled="disabled" placeholder="Esp. vertebral" />
          <Input v-model="ts.regional.needle" :disabled="disabled" placeholder="Calibre aguja" />
          <Input v-model="ts.regional.catheter" :disabled="disabled" placeholder="Catéter" />
          <Select v-model="ts.regional.access" :disabled="disabled">
            <option :value="null">Acceso —</option><option value="media">Línea media</option><option value="paramedia">Paramedia</option>
          </Select>
          <Input v-model="ts.regional.level" :disabled="disabled" placeholder="Nivel de bloqueo" />
        </div>
        <div v-for="(label, key) in catalog.regional_flags" :key="key" class="flex items-center justify-between gap-2">
          <span>{{ label }}</span><YesNo v-model="ts.regional[key]" :disabled="disabled" />
        </div>
        <div class="grid grid-cols-2 gap-2 pt-1">
          <Input v-model="ts.regional.plexus" :disabled="disabled" placeholder="Bloqueo de plexo" />
          <Input v-model="ts.regional.plexus_catheter" :disabled="disabled" placeholder="Catéter (plexo)" />
        </div>
        <div v-for="(label, key) in catalog.plexus_flags" :key="key" class="flex items-center justify-between gap-2">
          <span>Plexo · {{ label }}</span><YesNo v-model="ts.regional.plexus_flags[key]" :disabled="disabled" />
        </div>
        <Input v-model="ts.regional.local_anesthetics" :disabled="disabled" placeholder="Anestésicos locales" />
      </section>
    </div>

    <!-- Rejilla de 5 min -->
    <section class="space-y-2">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <h5 class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
          Signos y ventilación cada 5 min <span class="font-normal normal-case">· {{ form.vitals.length }} tomas — la gráfica sale en el impreso</span>
        </h5>
        <div v-if="!disabled" class="flex gap-2">
          <Button type="button" variant="secondary" size="sm" @click="addVital(false)"><Plus class="h-3.5 w-3.5" /> Toma +5 min</Button>
          <Button v-if="form.vitals.length" type="button" variant="secondary" size="sm" @click="addVital(true)"><Copy class="h-3.5 w-3.5" /> Repetir última</Button>
        </div>
      </div>
      <div v-if="form.vitals.length" class="overflow-x-auto rounded-md border border-border">
        <table class="w-full text-xs">
          <thead class="bg-muted/50 text-muted-foreground">
            <tr>
              <th class="px-1 py-1 text-left">Hora</th>
              <th v-for="c in vitalCols" :key="c.key" class="px-1 py-1 text-left font-medium">{{ shortLabel[c.key] ?? c.label }}</th>
              <th class="px-1 py-1 text-left">I:E</th><th class="px-1 py-1 text-left">Modo</th><th></th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="(row, i) in form.vitals" :key="i" class="border-t border-border/60">
              <td class="p-0.5"><Input v-model="row.t" type="time" step="300" :disabled="disabled" class="h-7 w-[6.5rem] px-1 font-mono text-xs" /></td>
              <td v-for="c in vitalCols" :key="c.key" class="p-0.5">
                <Input v-model.number="row[c.key]" type="number" step="any" :disabled="disabled" class="h-7 w-14 px-1 font-mono text-xs tabular-nums" />
              </td>
              <td class="p-0.5"><Input v-model="row.ie" :disabled="disabled" class="h-7 w-12 px-1 font-mono text-xs" placeholder="1:2" /></td>
              <td class="p-0.5">
                <Select v-model="row.mode" :disabled="disabled" class="h-7 w-24 text-xs">
                  <option :value="null">—</option>
                  <option v-for="(label, k) in catalog.vent_modes" :key="k" :value="k">{{ label }}</option>
                </Select>
              </td>
              <td class="p-0.5 text-right">
                <button v-if="!disabled" type="button" class="text-muted-foreground hover:text-rose-600" @click="form.vitals.splice(i, 1)"><Trash2 class="h-3.5 w-3.5" /></button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <p v-else class="text-xs text-muted-foreground">Sin tomas. «Toma +5 min» agrega un renglón a la hora actual (redondeada a 5 min) o 5 min después de la última.</p>
    </section>

    <!-- Fármacos, soluciones y hemocomponentes -->
    <section class="space-y-2">
      <div class="flex items-center justify-between gap-2">
        <h5 class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Fármacos, soluciones y hemocomponentes</h5>
        <Button v-if="!disabled" type="button" variant="secondary" size="sm" @click="addAgent"><Plus class="h-3.5 w-3.5" /> Agregar</Button>
      </div>
      <div v-for="(a, i) in form.agents" :key="i" class="grid grid-cols-[6.5rem_9rem_1fr_7rem_5rem_auto] items-center gap-1.5">
        <Input v-model="a.t" type="time" :disabled="disabled" class="h-8 font-mono text-xs" />
        <Select v-model="a.kind" :disabled="disabled" class="h-8 text-xs">
          <option v-for="(label, k) in catalog.agent_kinds" :key="k" :value="k">{{ label }}</option>
        </Select>
        <Input v-model="a.name" :disabled="disabled" class="h-8 text-xs" placeholder="Nombre" />
        <Input v-model="a.dose" :disabled="disabled" class="h-8 text-xs" placeholder="Dosis / vol." />
        <Input v-model="a.route" :disabled="disabled" class="h-8 text-xs" placeholder="Vía" />
        <button v-if="!disabled" type="button" class="text-muted-foreground hover:text-rose-600" @click="form.agents.splice(i, 1)"><Trash2 class="h-3.5 w-3.5" /></button>
      </div>
    </section>

    <!-- Balance (ingresos / sangrado / diuresis siguen en sus campos de la tarjeta superior) -->
    <section class="grid grid-cols-2 gap-2 sm:grid-cols-4">
      <div v-for="(label, key) in catalog.balance" :key="key" class="space-y-1">
        <label class="text-xs text-muted-foreground">{{ label }} (ml)</label>
        <Input v-model.number="form.balance[key]" type="number" min="0" :disabled="disabled" class="font-mono tabular-nums" />
      </div>
    </section>
  </div>
</template>
