<script setup>
/**
 * Valoración pre-anestésica estructurada — formato de la clínica p.10 (NOM-006).
 * Edita en sitio `form.pre_eval` (el objeto reactivo del registro de anestesia); ASA y
 * Mallampati siguen en sus columnas de siempre y los captura la tarjeta de arriba.
 */
import { computed } from 'vue';
import { Input } from '@/Components/ui/input';
import { Textarea } from '@/Components/ui/textarea';
import { Select } from '@/Components/ui/select';
import { Button } from '@/Components/ui/button';
import { FlaskConical } from 'lucide-vue-next';
import YesNo from './YesNo.vue';
import { labPrefill } from './shapes';

const props = defineProps({
  form: { type: Object, required: true },
  catalog: { type: Object, default: () => ({}) },
  study: { type: Object, default: null },
  disabled: { type: Boolean, default: false },
});
const pre = computed(() => props.form.pre_eval);

const fromLab = computed(() => labPrefill(props.study?.lab_orders, props.catalog.labs));
const pendingLabs = computed(() => Object.keys(fromLab.value).filter((k) => !`${pre.value.labs[k] ?? ''}`.trim()));
// Solo llena lo vacío: lo que el anestesiólogo ya transcribió no se pisa.
const applyLabs = () => pendingLabs.value.forEach((k) => { pre.value.labs[k] = fromLab.value[k]; });
</script>

<template>
  <div class="space-y-4 text-sm">
    <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
      <div class="space-y-1">
        <label class="text-xs font-medium text-muted-foreground">Fecha</label>
        <Input v-model="pre.date" type="date" :disabled="disabled" />
      </div>
      <div class="space-y-1">
        <label class="text-xs font-medium text-muted-foreground">Hora</label>
        <Input v-model="pre.time" type="time" :disabled="disabled" class="font-mono tabular-nums" />
      </div>
      <div class="col-span-2 space-y-1">
        <label class="text-xs font-medium text-muted-foreground">Hora del último alimento o ingesta de líquidos</label>
        <Input v-model="pre.last_meal" :disabled="disabled" placeholder="ej. 15/10 22:00" />
      </div>
      <div class="col-span-2 space-y-1">
        <label class="text-xs font-medium text-muted-foreground">Diagnóstico preoperatorio</label>
        <Input v-model="pre.diagnosis" :disabled="disabled" placeholder="Si se deja vacío se imprimen los diagnósticos CIE" />
      </div>
      <div class="col-span-2 space-y-1">
        <label class="text-xs font-medium text-muted-foreground">Cirugía programada</label>
        <Input v-model="pre.surgery" :disabled="disabled" placeholder="Si se deja vacío se imprime el procedimiento" />
      </div>
    </div>

    <section>
      <h5 class="mb-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">I. Interrogatorio (datos positivos)</h5>
      <div class="grid grid-cols-1 gap-x-6 gap-y-1.5 md:grid-cols-2">
        <div v-for="(label, key) in catalog.history" :key="key" class="grid grid-cols-[9rem_auto_1fr] items-center gap-2">
          <span class="text-foreground">{{ label }}</span>
          <YesNo v-model="pre.history[key].on" :disabled="disabled" />
          <Input v-model="pre.history[key].detail" :disabled="disabled || pre.history[key].on !== 'si'" class="h-7 text-xs" placeholder="Detalle" />
        </div>
      </div>
    </section>

    <section>
      <h5 class="mb-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">II. Exploración física</h5>
      <div class="grid grid-cols-3 gap-2 sm:grid-cols-6">
        <div v-for="(def, key) in catalog.exam_vitals" :key="key" class="space-y-1">
          <label class="text-xs text-muted-foreground">{{ def[0] }} <span class="text-[10px]">{{ def[1] }}</span></label>
          <Input v-model="pre.exam[key]" :disabled="disabled" class="font-mono tabular-nums" :placeholder="key === 'ta' ? '120/80' : ''" />
        </div>
      </div>
      <div class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-3">
        <div v-for="(label, key) in catalog.exam_findings" :key="key" class="space-y-1">
          <label class="text-xs text-muted-foreground">{{ label }}</label>
          <Input v-model="pre.findings[key]" :disabled="disabled" />
        </div>
      </div>
    </section>

    <section>
      <div class="mb-2 flex items-center justify-between gap-2">
        <h5 class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">III. Laboratorio y gabinete</h5>
        <Button v-if="!disabled && pendingLabs.length" type="button" variant="secondary" size="sm" @click="applyLabs">
          <FlaskConical class="h-3.5 w-3.5" /> Precargar {{ pendingLabs.length }} del laboratorio
        </Button>
      </div>
      <div class="grid grid-cols-2 gap-2 sm:grid-cols-5">
        <div v-for="(def, key) in catalog.labs" :key="key" class="space-y-1">
          <label class="text-xs text-muted-foreground">{{ def[0] }} <span class="text-[10px]">{{ def[1] }}</span></label>
          <Input v-model="pre.labs[key]" :disabled="disabled" class="font-mono tabular-nums" :placeholder="fromLab[key] ? `lab: ${fromLab[key]}` : ''" />
        </div>
      </div>
      <div class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-3">
        <div v-for="(label, key) in catalog.gabinete" :key="key" class="space-y-1">
          <label class="text-xs text-muted-foreground">{{ label }}</label>
          <Input v-model="pre.gabinete[key]" :disabled="disabled" />
        </div>
      </div>
    </section>

    <section class="grid grid-cols-2 gap-3 sm:grid-cols-4">
      <div class="space-y-1">
        <label class="block text-xs text-muted-foreground">IV. Dificultad potencial de intubación</label>
        <YesNo v-model="pre.difficult_airway" :disabled="disabled" />
      </div>
      <div class="space-y-1">
        <label class="text-xs text-muted-foreground">Patil-Aldrete (DTM, cm)</label>
        <Input v-model.number="pre.patil_cm" type="number" step="0.1" min="0" :disabled="disabled" class="font-mono tabular-nums" />
      </div>
      <div class="space-y-1">
        <label class="block text-xs text-muted-foreground">ASA E/U (urgencia)</label>
        <YesNo v-model="pre.asa_emergency" :disabled="disabled" />
      </div>
      <div class="space-y-1">
        <label class="text-xs text-muted-foreground">Cardiológico · clase (Goldman)</label>
        <Select v-model="pre.goldman" :disabled="disabled">
          <option value="">—</option>
          <option v-for="g in catalog.goldman" :key="g" :value="g">{{ g }}</option>
        </Select>
      </div>
      <div class="col-span-2 space-y-1 sm:col-span-4">
        <label class="text-xs text-muted-foreground">R A Q</label>
        <Input v-model="pre.raq" :disabled="disabled" />
      </div>
    </section>

    <div class="space-y-1">
      <label class="text-xs font-medium text-muted-foreground">VI. Plan anestésico</label>
      <Textarea v-model="pre.plan" rows="2" :disabled="disabled" />
    </div>
  </div>
</template>
