<script setup>
// Hoja de Indicaciones médicas intrahospitalarias (formato de la clínica p. 25).
// Se monta en «Evoluciones» (el médico indica y suspende) y en «Kárdex» (enfermería se da por
// enterada y aplica). Una indicación registrada está firmada: no se edita ni se borra; se
// SUSPENDE con motivo y sigue en la hoja, tachada (NOM-004). Cada paso queda en audit_log.
import { ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import { ClipboardList, Printer, Plus, Check, CheckCheck, Ban } from 'lucide-vue-next';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Textarea } from '@/Components/ui/textarea';
import { Badge } from '@/Components/ui/badge';

const props = defineProps({
  study: { type: Object, required: true },
  canOrder: { type: Boolean, default: false },   // médico: escribir-nota-clinica
  canAttend: { type: Boolean, default: true },   // enfermería: enterado / aplicado
  formatDate: { type: Function, required: true },
});

const orders = ref([]);
const error = ref('');
const busy = ref(false);
const nowLocal = () => {
  const d = new Date(); d.setSeconds(0, 0);
  return new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
};
const draft = ref({ ordered_at: nowLocal(), body: '' });

async function load() {
  if (!props.study?.id) return;
  try {
    const r = await fetch(`/studies/${props.study.id}/medical-orders`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    if (r.ok) orders.value = (await r.json()).orders ?? [];
  } catch { /* se reintenta al siguiente guardado */ }
}
watch(() => props.study?.id, load, { immediate: true });

function post(url, payload, after) {
  error.value = '';
  busy.value = true;
  router.post(url, payload, {
    preserveScroll: true,
    onSuccess: () => { after?.(); load(); },
    onError: (e) => { error.value = Object.values(e)[0] || 'No se pudo guardar.'; },
    onFinish: () => { busy.value = false; },
  });
}
const add = () => post(`/studies/${props.study.id}/medical-orders`, draft.value, () => { draft.value = { ordered_at: nowLocal(), body: '' }; });
const ack = (o) => post(`/medical-orders/${o.id}/acknowledge`, {});
const apply = (o) => {
  const note = window.prompt('Nota de aplicación (opcional):', '');
  if (note === null) return;
  post(`/medical-orders/${o.id}/apply`, { note });
};
const suspend = (o) => {
  const reason = window.prompt('Motivo de la suspensión (queda en la hoja):', '');
  if (!reason) return;
  post(`/medical-orders/${o.id}/suspend`, { reason });
};
const print = () => window.open(`/studies/${props.study.id}/print/indicaciones`, '_blank');
</script>

<template>
  <div class="space-y-3 rounded-md border border-border p-3">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <h4 class="flex items-center gap-1.5 text-sm font-semibold text-foreground"><ClipboardList class="h-4 w-4 text-primary" /> Hoja de indicaciones médicas</h4>
      <Button type="button" variant="ghost" size="sm" @click="print"><Printer class="h-3.5 w-3.5" /> Imprimir</Button>
    </div>
    <p v-if="error" class="rounded-md border border-rose-200 bg-rose-50 px-3 py-1.5 text-xs text-rose-700">{{ error }}</p>

    <div v-if="canOrder" class="space-y-2 rounded-md bg-muted/20 p-2">
      <div class="flex flex-wrap gap-2">
        <Input v-model="draft.ordered_at" type="datetime-local" class="w-52 font-mono text-xs tabular-nums" />
      </div>
      <Textarea v-model="draft.body" rows="3" placeholder="Indicación (dieta, soluciones, medicamentos con dosis/vía/frecuencia, cuidados, estudios…)" />
      <Button type="button" size="sm" :disabled="busy || !draft.body.trim()" @click="add"><Plus class="h-3.5 w-3.5" /> Registrar indicación</Button>
      <p class="text-[11px] text-muted-foreground">Al registrarla queda firmada con tu nombre y cédula; no se edita. Para cambiarla, suspéndela y registra una nueva.</p>
    </div>

    <div class="space-y-1.5">
      <div v-for="o in orders" :key="o.id" class="rounded-md border border-border px-3 py-2 text-sm" :class="o.suspended_at ? 'bg-muted/30' : 'bg-card'">
        <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-muted-foreground">
          <span><span class="font-mono tabular-nums">{{ formatDate(o.ordered_at) }}</span> · {{ o.doctor_name }}<template v-if="o.doctor_license"> · Céd. {{ o.doctor_license }}</template></span>
          <span class="flex items-center gap-1.5">
            <Badge v-if="o.suspended_at" tone="rose">Suspendida</Badge>
            <Badge v-else-if="o.applied_at" tone="emerald">Aplicada</Badge>
            <Badge v-else-if="o.acknowledged_at" tone="sky">Enterada</Badge>
            <Badge v-else tone="amber">Pendiente</Badge>
          </span>
        </div>
        <p class="mt-1 whitespace-pre-wrap" :class="o.suspended_at ? 'text-muted-foreground line-through' : 'text-foreground'">{{ o.body }}</p>
        <p class="mt-1 text-[11px] text-muted-foreground">
          <template v-if="o.acknowledged_at">Enterado: {{ o.acknowledger?.name }} {{ formatDate(o.acknowledged_at) }}. </template>
          <template v-if="o.applied_at">Aplicado: {{ o.applier?.name }} {{ formatDate(o.applied_at) }}<template v-if="o.application_note"> ({{ o.application_note }})</template>. </template>
          <span v-if="o.suspended_at" class="text-rose-600">Suspendida por {{ o.suspender?.name }} {{ formatDate(o.suspended_at) }} — {{ o.suspension_reason }}</span>
        </p>
        <div v-if="!o.suspended_at" class="mt-1.5 flex flex-wrap gap-2">
          <Button v-if="canAttend && !o.acknowledged_at" type="button" size="sm" variant="secondary" :disabled="busy" @click="ack(o)"><Check class="h-3.5 w-3.5" /> Enterado</Button>
          <Button v-if="canAttend && !o.applied_at" type="button" size="sm" variant="secondary" :disabled="busy" @click="apply(o)"><CheckCheck class="h-3.5 w-3.5" /> Aplicada</Button>
          <Button v-if="canOrder" type="button" size="sm" variant="ghost" :disabled="busy" @click="suspend(o)"><Ban class="h-3.5 w-3.5" /> Suspender</Button>
        </div>
      </div>
      <p v-if="!orders.length" class="py-3 text-center text-xs text-muted-foreground">Sin indicaciones registradas.</p>
    </div>
  </div>
</template>
