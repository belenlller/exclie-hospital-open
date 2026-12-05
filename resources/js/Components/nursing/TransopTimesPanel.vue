<script setup>
// Encabezado del REGISTRO DE PROCEDIMIENTO TRANS-OPERATORIO tal como en el papel de la clínica:
// equipo a la izquierda, horas a la derecha. Las horas son las mismas de AgendaQX (`surgeries`):
// «Ahora» estampa la hora actual y «Guardar» asienta la que enfermería anotó (HH:MM). El servidor
// exige el orden (ingreso → anestesia → incisión → cierre → salida) y el Time Out para la incisión.
import { computed, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';

const props = defineProps({
  studyId: { type: Number, required: true },
  surgery: { type: Object, default: null },
  surgeons: { type: Array, default: () => [] },
  anesthesiologists: { type: Array, default: () => [] },
  nurses: { type: Array, default: () => [] },
  canEdit: { type: Boolean, default: true },
});
const emit = defineEmits(['saved']);

const MARKS = [
  { mark: 'entered_room', col: 'entered_room_at', label: 'Ingreso a sala' },
  { mark: 'exit', col: 'exit_at', label: 'Salida de sala' },
  { mark: 'anesthesia', col: 'anesthesia_start', label: 'Inicio anestesia' },
  { mark: 'anesthesia_end', col: 'anesthesia_end', label: 'Término de anestesia' },
  { mark: 'incision', col: 'incision_at', label: 'Inicio cirugía' },
  { mark: 'closure', col: 'closure_at', label: 'Término de cirugía' },
];

const hhmm = (v) => {
  if (!v) return '';
  const d = new Date(v);
  return Number.isNaN(d.getTime()) ? '' : `${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}`;
};
const draft = ref({});
watch(() => props.surgery, (s) => {
  draft.value = Object.fromEntries(MARKS.map((m) => [m.mark, hhmm(s?.[m.col])]));
}, { immediate: true });

// Programaciones anteriores guardaron la llave («general»); las nuevas guardan la etiqueta.
const LEGACY_ANESTHESIA = { general: 'General', regional: 'Regional', local: 'Local', sedacion: 'Sedación' };
const name = (list, id) => list.find((x) => x.id === id)?.name || '';
const team = computed(() => {
  const s = props.surgery || {};
  return [
    ['Médico', name(props.surgeons, s.surgeon_id)],
    ['Ayudantes', [name(props.surgeons, s.assistant_surgeon_id), name(props.surgeons, s.second_assistant_surgeon_id)].filter(Boolean).join(' · ')],
    ['Anestesiólogo', name(props.anesthesiologists, s.anesthesiologist_id)],
    ['Circulante', name(props.nurses, s.circulante_id)],
    ['Instrumentista', name(props.nurses, s.instrumentista_id)],
    ['Tipo de anestesia', LEGACY_ANESTHESIA[s.anesthesia_type] || s.anesthesia_type || ''],
  ];
});

const busy = ref('');
function send(mark, at = null) {
  busy.value = mark;
  router.post(`/studies/${props.studyId}/surgery-times`, at ? { mark, at } : { mark }, {
    preserveScroll: true,
    onSuccess: () => emit('saved'),
    onFinish: () => { busy.value = ''; },
  });
}
</script>

<template>
  <div class="rounded-md border border-border p-4">
    <h4 class="mb-3 text-sm font-semibold text-foreground">Registro trans-operatorio · equipo y horas</h4>
    <p v-if="!surgery" class="text-xs text-muted-foreground">Este procedimiento no viene de AgendaQX: no tiene horas quirúrgicas que registrar.</p>
    <div v-else class="space-y-4">
      <dl class="grid grid-cols-1 gap-x-6 gap-y-1.5 text-sm sm:grid-cols-2 xl:grid-cols-3">
        <div v-for="[k, v] in team" :key="k" class="min-w-0">
          <dt class="text-[11px] font-medium uppercase tracking-wide text-muted-foreground">{{ k }}</dt>
          <dd class="truncate text-foreground" :title="v">{{ v || '—' }}</dd>
        </div>
      </dl>
      <div class="grid grid-cols-1 gap-2 sm:grid-cols-2 xl:grid-cols-3">
        <div v-for="m in MARKS" :key="m.mark" class="rounded-md border border-border px-3 py-2">
          <p class="text-[11px] font-medium uppercase tracking-wide text-muted-foreground">{{ m.label }}</p>
          <div class="mt-1 flex flex-wrap items-center gap-1.5">
            <Input v-model="draft[m.mark]" type="time" class="h-8 w-36 font-mono tabular-nums" :disabled="!canEdit" />
            <template v-if="canEdit">
              <Button size="sm" variant="secondary"
                      :disabled="!!busy || !draft[m.mark] || draft[m.mark] === hhmm(surgery[m.col])"
                      @click="send(m.mark, draft[m.mark])">Guardar</Button>
              <Button size="sm" variant="ghost" :disabled="!!busy" @click="send(m.mark)">Ahora</Button>
            </template>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>
