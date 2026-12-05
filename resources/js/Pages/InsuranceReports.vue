<template>
  <AppLayout>
    <div class="mb-4 flex items-center justify-between">
      <div>
        <h1 class="text-lg font-semibold text-foreground">Informes para Aseguradoras — Dictado</h1>
        <p class="text-sm text-muted-foreground">
          {{ patientName }} · Folio #{{ study.id }} · {{ study.payer?.name || 'Sin convenio' }}
        </p>
      </div>
      <Select v-model="selectedKey" class="w-64">
        <option value="" disabled>Selecciona aseguradora…</option>
        <option v-for="t in templates" :key="t.key" :value="t.key">
          {{ t.name }} ({{ t.fields_total }} campos)
        </option>
      </Select>
    </div>

    <div v-if="!selectedKey" class="rounded-md border border-dashed border-border p-10 text-center text-sm text-muted-foreground">
      Selecciona una aseguradora arriba para abrir el formulario y empezar a dictar.
    </div>

    <div v-else class="grid grid-cols-1 gap-4 lg:grid-cols-2">
      <!-- Izquierda: PDF oficial de la aseguradora -->
      <Card class="flex h-[75vh] flex-col">
        <CardHeader class="py-3">
          <CardTitle class="text-sm">Formulario — {{ selectedKey }}</CardTitle>
        </CardHeader>
        <CardContent class="flex-1 p-0">
          <embed
            :src="`/insurance-templates/${selectedKey}/pdf`"
            type="application/pdf"
            class="h-full w-full rounded-b-md"
          />
        </CardContent>
      </Card>

      <!-- Derecha: dictado + campos extraídos -->
      <Card class="flex h-[75vh] flex-col">
        <CardHeader class="py-3">
          <CardTitle class="text-sm">Dictado</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-1 flex-col gap-3 overflow-y-auto">
          <div class="flex items-center gap-2">
            <Button
              type="button"
              size="sm"
              :variant="dictating ? 'destructive' : 'secondary'"
              :disabled="processing"
              @click="toggleDictation"
            >
              <Square v-if="dictating" class="h-3.5 w-3.5" />
              <Mic v-else class="h-3.5 w-3.5" />
              {{ processing ? 'Procesando…' : (dictating ? `Detener (${seconds}s)` : 'Dictar') }}
            </Button>
            <span v-if="processing" class="text-xs text-muted-foreground">
              Extrayendo datos con IA… {{ processSeconds }}s
            </span>
          </div>

          <div v-if="dictating" class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">
            Grabando… dicta los datos que ves en el PDF (nombre, diagnóstico, procedimiento, fechas, etc.).
            Pulsa <strong>Detener</strong> al terminar. ({{ seconds }}s)
          </div>

          <div v-if="transcript" class="rounded-md border border-border bg-muted/20 px-3 py-2 text-xs text-muted-foreground">
            <strong class="text-foreground">Transcripción:</strong> {{ transcript }}
          </div>

          <div v-if="Object.keys(fields).length" class="flex-1 space-y-2">
            <div class="flex items-center justify-between">
              <p class="text-xs font-medium text-muted-foreground">
                {{ Object.keys(fields).length }} de {{ fieldsTotal }} campos llenados
                <Badge variant="secondary" class="ml-1">sugerido por IA</Badge>
              </p>
            </div>
            <div v-for="(value, name) in fields" :key="name" class="grid grid-cols-3 items-center gap-2">
              <Label class="col-span-1 truncate text-xs" :title="name">{{ name }}</Label>
              <Input class="col-span-2 h-8 text-xs" v-model="fields[name]" />
            </div>
          </div>

          <div v-if="errorMessage" class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">
            {{ errorMessage }}
          </div>

          <div class="mt-auto flex items-center justify-between border-t border-border pt-3">
            <span v-if="lastReport" class="text-xs text-emerald-700">
              PDF generado ({{ lastReport.fields_filled }}/{{ lastReport.fields_total }} campos).
            </span>
            <span v-else />
            <div class="flex gap-2">
              <a v-if="lastReport" :href="`/insurance-reports/${lastReport.id}/download`" target="_blank">
                <Button type="button" size="sm" variant="secondary">Descargar PDF</Button>
              </a>
              <Button type="button" size="sm" :disabled="!Object.keys(fields).length || generating" @click="generate">
                {{ generating ? 'Generando…' : 'Generar PDF' }}
              </Button>
            </div>
          </div>
        </CardContent>
      </Card>
    </div>
  </AppLayout>
</template>

<script setup>
import { ref, computed, onBeforeUnmount } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardHeader, CardTitle, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Mic, Square } from 'lucide-vue-next';

const props = defineProps({
  study: { type: Object, required: true },
  templates: { type: Array, default: () => [] },
  reports: { type: Array, default: () => [] },
});

const patientName = computed(() => {
  const p = props.study.patient;
  if (!p) return '';
  return [p.first_name, p.paternal_last_name, p.maternal_last_name].filter(Boolean).join(' ');
});

const selectedKey = ref(props.templates[0]?.key || '');
const fields = ref({});
const fieldsTotal = ref(0);
const transcript = ref('');
const errorMessage = ref('');
const lastReport = ref(props.reports?.[0] || null);
const generating = ref(false);

const dictating = ref(false);
const processing = ref(false);
const seconds = ref(0);
const processSeconds = ref(0);
let mediaRecorder = null;
let audioChunks = [];
let stream = null;
let timer = null;
let processTimer = null;

function csrfToken() {
  return decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || '');
}

async function toggleDictation() {
  if (dictating.value) {
    if (mediaRecorder && mediaRecorder.state !== 'inactive') mediaRecorder.stop();
    return;
  }
  if (!selectedKey.value) {
    errorMessage.value = 'Selecciona una aseguradora primero.';
    return;
  }
  try {
    stream = await navigator.mediaDevices.getUserMedia({ audio: true });
  } catch {
    errorMessage.value = 'No se pudo acceder al micrófono. Revisa los permisos del navegador.';
    return;
  }
  errorMessage.value = '';
  audioChunks = [];
  const mime = MediaRecorder.isTypeSupported('audio/webm') ? 'audio/webm' : '';
  mediaRecorder = new MediaRecorder(stream, mime ? { mimeType: mime } : undefined);
  mediaRecorder.ondataavailable = (e) => { if (e.data.size > 0) audioChunks.push(e.data); };
  mediaRecorder.onstop = async () => {
    clearInterval(timer);
    dictating.value = false;
    if (stream) { stream.getTracks().forEach((t) => t.stop()); stream = null; }
    const blob = new Blob(audioChunks, { type: mediaRecorder.mimeType || 'audio/webm' });
    if (blob.size < 1000) return;
    await sendDictation(blob);
  };
  mediaRecorder.start();
  dictating.value = true;
  seconds.value = 0;
  timer = setInterval(() => { seconds.value += 1; }, 1000);
}

async function sendDictation(blob) {
  processing.value = true;
  processSeconds.value = 0;
  processTimer = setInterval(() => { processSeconds.value += 1; }, 1000);
  try {
    const fd = new FormData();
    fd.append('audio', blob, 'dictado.webm');
    fd.append('aseguradora_key', selectedKey.value);
    const res = await fetch(`/interpretations/${props.study.id}/aseguradoras/dictate`, {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': csrfToken(), Accept: 'application/json' },
      credentials: 'same-origin',
      body: fd,
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
      errorMessage.value = data.error || 'No se pudo procesar el dictado.';
      return;
    }
    transcript.value = data.transcript || '';
    fields.value = { ...fields.value, ...(data.fields || {}) };
    fieldsTotal.value = data.fields_total || fieldsTotal.value;
    lastAiMeta.value = { ai_model: data.ai_model, input_tokens: data.input_tokens, output_tokens: data.output_tokens };
  } catch {
    errorMessage.value = 'Error de red al procesar el dictado.';
  } finally {
    processing.value = false;
    clearInterval(processTimer);
  }
}

const lastAiMeta = ref({});

async function generate() {
  generating.value = true;
  errorMessage.value = '';
  try {
    const res = await fetch(`/interpretations/${props.study.id}/aseguradoras/generate`, {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': csrfToken(), Accept: 'application/json', 'Content-Type': 'application/json' },
      credentials: 'same-origin',
      body: JSON.stringify({
        aseguradora_key: selectedKey.value,
        fields: fields.value,
        fields_total: fieldsTotal.value,
        ...lastAiMeta.value,
      }),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
      errorMessage.value = data.error || 'No se pudo generar el PDF.';
      return;
    }
    lastReport.value = data.report;
  } catch {
    errorMessage.value = 'Error de red al generar el PDF.';
  } finally {
    generating.value = false;
  }
}

onBeforeUnmount(() => {
  clearInterval(timer);
  clearInterval(processTimer);
  if (stream) stream.getTracks().forEach((t) => t.stop());
});
</script>
