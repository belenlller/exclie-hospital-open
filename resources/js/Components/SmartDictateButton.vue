<script setup>
// Dictado inteligente reutilizable para CUALQUIER sección del sistema. El médico dicta libre; la IA
// (POST /ai/dictate-form) reparte el contenido entre los campos declarados y el usuario revisa antes
// de aplicar. El padre pasa `fields` (esquema) y recibe los valores por el evento `apply`.
//
// El backend solo devuelve campos cuya cita textual existe en la transcripción (anclaje a evidencia);
// por eso el preview muestra ARRIBA lo que realmente se oyó: es la referencia para revisar.
import { ref, computed, onBeforeUnmount } from 'vue';
import { Button } from '@/Components/ui/button';
import { Mic, Square, Loader2, Sparkles, CheckCircle2 } from 'lucide-vue-next';

const props = defineProps({
  // [{ key, label, type?: 'text'|'textarea'|'number'|'date'|'list', hint?, item_fields? }]
  // type 'list' = renglones repetibles (soluciones, medicamentos); item_fields declara las
  // columnas de cada renglón y el valor aplicado es un array de objetos.
  fields: { type: Array, required: true },
  // Contexto libre para orientar a la IA (ej. "Nota de ingreso de Juan Pérez, 45 años").
  context: { type: String, default: '' },
  label: { type: String, default: 'Dictar' },
  size: { type: String, default: 'sm' },
  variant: { type: String, default: 'secondary' },
  disabled: { type: Boolean, default: false },
});

const emit = defineEmits(['apply']);

const dictating = ref(false);
const processing = ref(false);
const seconds = ref(0);
const errorMsg = ref('');
const preview = ref(null); // { transcript, fields: {key: value}, dropped: number }

let mediaRecorder = null;
let audioChunks = [];
let stream = null;
let timer = null;

const fieldLabel = (key) => props.fields.find((f) => f.key === key)?.label ?? key;
const previewEntries = computed(() =>
  preview.value ? Object.entries(preview.value.fields || {}) : [],
);
// Renglón de lista → "Etiqueta: valor" por columna, en el orden declarado en item_fields.
const rowSummary = (fieldKey, row) => {
  const subs = props.fields.find((f) => f.key === fieldKey)?.item_fields ?? [];
  const known = subs.filter((s) => row[s.key] !== undefined && row[s.key] !== '')
    .map((s) => `${s.label}: ${row[s.key]}`);
  return known.length ? known : Object.entries(row).map(([k, v]) => `${k}: ${v}`);
};

function csrfToken() {
  return decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || '');
}

async function toggle() {
  if (props.disabled) return;
  if (dictating.value) {
    if (mediaRecorder && mediaRecorder.state !== 'inactive') mediaRecorder.stop();
    return;
  }
  errorMsg.value = '';
  try {
    stream = await navigator.mediaDevices.getUserMedia({ audio: true });
  } catch {
    errorMsg.value = 'No se pudo acceder al micrófono. Revisa los permisos del navegador.';
    return;
  }
  audioChunks = [];
  const mime = MediaRecorder.isTypeSupported('audio/webm') ? 'audio/webm' : '';
  mediaRecorder = new MediaRecorder(stream, mime ? { mimeType: mime } : undefined);
  mediaRecorder.ondataavailable = (e) => { if (e.data.size > 0) audioChunks.push(e.data); };
  mediaRecorder.onstop = async () => {
    clearInterval(timer);
    dictating.value = false;
    if (stream) { stream.getTracks().forEach((t) => t.stop()); stream = null; }
    const blob = new Blob(audioChunks, { type: mediaRecorder.mimeType || 'audio/webm' });
    if (blob.size < 1000) return; // grabación vacía
    await send(blob);
  };
  mediaRecorder.start();
  dictating.value = true;
  seconds.value = 0;
  timer = setInterval(() => { seconds.value += 1; }, 1000);
}

async function send(blob) {
  processing.value = true;
  try {
    const fd = new FormData();
    fd.append('audio', blob, 'dictado.webm');
    if (props.context) fd.append('context', props.context);
    props.fields.forEach((f, i) => {
      fd.append(`fields[${i}][key]`, f.key);
      fd.append(`fields[${i}][label]`, f.label);
      if (f.type) fd.append(`fields[${i}][type]`, f.type);
      if (f.hint) fd.append(`fields[${i}][hint]`, f.hint);
      (f.item_fields ?? []).forEach((s, j) => {
        fd.append(`fields[${i}][item_fields][${j}][key]`, s.key);
        fd.append(`fields[${i}][item_fields][${j}][label]`, s.label);
        if (s.type) fd.append(`fields[${i}][item_fields][${j}][type]`, s.type);
      });
    });
    const res = await fetch('/ai/dictate-form', {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': csrfToken(), Accept: 'application/json' },
      credentials: 'same-origin',
      body: fd,
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
      errorMsg.value = data.error || 'No se pudo procesar el dictado.';
      return;
    }
    if (!data.fields || Object.keys(data.fields).length === 0) {
      // Distinguir "no se entendió" de "la IA propuso datos que no se dijeron y se filtraron".
      errorMsg.value = data.fields_dropped
        ? 'No se guardó nada: lo que la IA propuso no coincide con lo dictado. Vuelve a dictar indicando el dato y su campo.'
        : 'No se detectaron datos para los campos de esta sección. Intenta de nuevo.';
      return;
    }
    preview.value = {
      transcript: data.transcript || '',
      fields: data.fields,
      dropped: data.fields_dropped || 0,
    };
  } catch {
    errorMsg.value = 'Error de red al procesar el dictado.';
  } finally {
    processing.value = false;
  }
}

function applyPreview() {
  if (preview.value) emit('apply', { ...preview.value.fields });
  preview.value = null;
}

onBeforeUnmount(() => {
  clearInterval(timer);
  if (stream) stream.getTracks().forEach((t) => t.stop());
});
</script>

<template>
  <span class="inline-flex flex-col items-start gap-1">
    <Button
      type="button"
      :size="size"
      :variant="dictating ? 'destructive' : variant"
      :disabled="disabled || processing"
      :title="dictating ? 'Detener y procesar' : 'Dictar y llenar los campos con IA'"
      @click="toggle"
    >
      <Loader2 v-if="processing" class="h-3.5 w-3.5 animate-spin" />
      <Square v-else-if="dictating" class="h-3.5 w-3.5" />
      <Mic v-else class="h-3.5 w-3.5" />
      {{ processing ? 'Procesando…' : (dictating ? `Detener (${seconds}s)` : label) }}
    </Button>

    <span v-if="dictating" class="text-[11px] text-rose-600">
      Grabando… habla natural; la IA reparte lo que digas en los campos. ({{ seconds }}s)
    </span>
    <span v-if="errorMsg" class="text-[11px] text-rose-600">{{ errorMsg }}</span>

    <!-- Preview: el usuario revisa qué campos llenará antes de aplicar -->
    <Teleport to="body">
      <div v-if="preview" class="fixed inset-0 z-[60] flex items-center justify-center bg-black/40 p-4" @click.self="preview = null">
        <div class="w-full max-w-lg rounded-xl border border-border bg-card shadow-xl">
          <div class="flex items-center gap-2 border-b border-border px-4 py-3">
            <Sparkles class="h-4 w-4 text-primary" />
            <h3 class="text-sm font-semibold text-foreground">Dictado — revisa antes de aplicar</h3>
            <span class="ml-auto rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-medium text-amber-700">sugerido por IA</span>
          </div>
          <div class="max-h-[60vh] space-y-3 overflow-y-auto px-4 py-3">
            <!-- Lo que realmente se oyó va primero: es contra esto que se revisan los campos. -->
            <div v-if="preview.transcript">
              <p class="text-xs font-medium text-muted-foreground">Lo que se dictó</p>
              <p class="mt-0.5 whitespace-pre-wrap rounded-md border border-border bg-muted/10 px-3 py-2 text-xs text-foreground">{{ preview.transcript }}</p>
            </div>

            <p v-if="preview.dropped" class="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-[11px] text-amber-700">
              Se descartaron {{ preview.dropped }} campo(s) que la IA propuso sin respaldo en lo dictado.
            </p>

            <p class="border-t border-border pt-3 text-xs font-medium text-muted-foreground">
              Campos que se llenarán ({{ previewEntries.length }})
            </p>
            <div v-for="[key, value] in previewEntries" :key="key">
              <p class="text-xs font-medium text-muted-foreground">{{ fieldLabel(key) }}</p>
              <!-- Lista (soluciones/medicamentos): un recuadro por renglón dictado -->
              <div v-if="Array.isArray(value)" class="mt-0.5 space-y-1">
                <div v-for="(row, ri) in value" :key="ri" class="rounded-md border border-border bg-muted/20 px-3 py-2 text-sm text-foreground">
                  <p class="text-[10px] font-medium uppercase tracking-wide text-muted-foreground">Renglón {{ ri + 1 }}</p>
                  <p v-for="(line, li) in rowSummary(key, row)" :key="li">{{ line }}</p>
                </div>
              </div>
              <p v-else class="mt-0.5 whitespace-pre-wrap rounded-md border border-border bg-muted/20 px-3 py-2 text-sm text-foreground">{{ value }}</p>
            </div>
          </div>
          <div class="flex items-center justify-end gap-2 border-t border-border px-4 py-3">
            <Button type="button" variant="ghost" size="sm" @click="preview = null">Descartar</Button>
            <Button type="button" size="sm" @click="applyPreview">
              <CheckCircle2 class="h-4 w-4" /> Aplicar a los campos
            </Button>
          </div>
        </div>
      </div>
    </Teleport>
  </span>
</template>
