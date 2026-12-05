<script setup>
// Historia clínica estructurada (formato de la clínica p. 8-9). Vive en la pestaña «Nota de
// ingreso»: la historia abre el expediente del internamiento y el médico la llena junto con
// la nota de ingreso. Guarda por el mismo camino que las demás notas del procedimiento
// (POST /studies/{id}/clinical-note, tipo historia_clinica): borrador editable; finalizada =
// inmutable y corregirla crea una NUEVA versión (NOM-004).
//
// Una historia nueva arranca PRECARGADA (GET /studies/{id}/clinical-history/prefill): la
// historia anterior del paciente o, si no hay, sus antecedentes, alergias y grupo sanguíneo.
import { ref, computed, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import { Lock, Printer, Save, ShieldCheck, ChevronDown, ChevronRight } from 'lucide-vue-next';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import NoteSchemaField from '@/Components/clinical/NoteSchemaField.vue';
import { emptyStructured, mergeStructured, hasContent } from '@/lib/noteSchema';

const props = defineProps({
  study: { type: Object, required: true },
  fields: { type: Array, default: () => [] },
  vitalsFields: { type: Object, default: () => ({}) },
  canWrite: { type: Boolean, default: false },
});
const emit = defineEmits(['saved']);

const open = ref(true);
const saving = ref(false);
const prefillSource = ref(null);
const form = ref({ structured: emptyStructured(props.fields), note_id: null, finalized_at: null, version: 1 });

const current = computed(() => (props.study?.clinical_notes ?? []).find((n) => n.type === 'historia_clinica'));
const filled = computed(() => hasContent(form.value.structured));

async function load() {
  const n = current.value;
  prefillSource.value = null;
  if (n) {
    form.value = { structured: mergeStructured(props.fields, n.structured ?? {}), note_id: n.id, finalized_at: n.finalized_at, version: n.version };
    // Historia vieja de texto libre: se muestra para que el médico la pase al formato.
    if (!n.structured && n.content) prefillSource.value = 'texto libre previo (se conserva en la versión anterior)';
    return;
  }
  form.value = { structured: emptyStructured(props.fields), note_id: null, finalized_at: null, version: 1 };
  if (!props.study?.id) return;
  try {
    const r = await fetch(`/studies/${props.study.id}/clinical-history/prefill`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    if (!r.ok) return;
    const data = await r.json();
    form.value.structured = mergeStructured(props.fields, data.structured ?? {});
    prefillSource.value = data.source;
  } catch { /* sin precarga: formulario vacío */ }
}
watch(() => [props.study?.id, current.value?.id], load, { immediate: true });

function save() {
  if (!filled.value) return;
  saving.value = true;
  router.post(`/studies/${props.study.id}/clinical-note`, {
    type: 'historia_clinica', structured: form.value.structured, note_id: form.value.note_id,
  }, { preserveScroll: true, onSuccess: () => emit('saved'), onFinish: () => { saving.value = false; } });
}
function finalize() {
  if (!form.value.note_id) return;
  router.post(`/clinical-notes/${form.value.note_id}/finalize`, {}, { preserveScroll: true, onSuccess: () => emit('saved') });
}
const print = () => window.open(`/studies/${props.study.id}/print/historia-clinica`, '_blank');
</script>

<template>
  <div class="rounded-md border border-border">
    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-border bg-muted/30 px-3 py-2">
      <button type="button" class="flex items-center gap-1.5 text-sm font-semibold text-foreground" @click="open = !open">
        <component :is="open ? ChevronDown : ChevronRight" class="h-4 w-4" /> Historia clínica
      </button>
      <div class="flex items-center gap-2">
        <Badge v-if="form.finalized_at" tone="emerald"><Lock class="h-3 w-3" /> Finalizada · v{{ form.version }}</Badge>
        <Badge v-else-if="form.note_id" tone="amber">Borrador · v{{ form.version }}</Badge>
        <Button type="button" variant="ghost" size="sm" @click="print"><Printer class="h-3.5 w-3.5" /> Imprimir</Button>
      </div>
    </div>
    <div v-show="open" class="space-y-3 p-3">
      <p v-if="prefillSource && !form.note_id" class="rounded-md border border-sky-200 bg-sky-50/60 px-3 py-1.5 text-[11px] text-sky-900">
        Precargada desde {{ prefillSource }}. Revísala antes de guardar.
      </p>
      <template v-for="field in fields" :key="field.key">
        <NoteSchemaField :field="field" :model="form.structured" :vitals-fields="vitalsFields" :disabled="!canWrite" />
      </template>
      <div class="flex flex-wrap items-center gap-2 border-t border-border pt-3">
        <Button type="button" :disabled="!canWrite || !filled || saving" @click="save">
          <Save class="h-4 w-4" /> {{ saving ? 'Guardando…' : 'Guardar historia' }}
        </Button>
        <Button v-if="canWrite && form.note_id && !form.finalized_at" type="button" variant="primary" @click="finalize">
          <ShieldCheck class="h-4 w-4" /> Finalizar (inmutable)
        </Button>
        <span v-if="form.finalized_at" class="text-xs text-muted-foreground">Historia finalizada (NOM-004): al guardar se crea una nueva versión.</span>
        <span v-else-if="!canWrite" class="text-xs text-muted-foreground">Solo lectura (sin permiso para escribir notas).</span>
      </div>
    </div>
  </div>
</template>
