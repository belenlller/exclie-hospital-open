<script setup>
/**
 * Archivos del expediente del paciente (PDF/imagen/DICOM).
 *
 * Extraído de Interpretations.vue para usarlo también en la Lista de Trabajo: recepción es
 * quien recibe los estudios impresos del paciente y debe poder anexarlos ANTES de que el
 * caso llegue a Procedimientos.
 *
 * Carga y sube por fetch (no Inertia) porque la tabla es del paciente completo, no del
 * estudio, y se refresca sola sin recargar la pantalla.
 */
import { ref, watch, onMounted } from 'vue';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { ExternalLink, FileText, Trash2, Upload } from 'lucide-vue-next';

const props = defineProps({
  study: { type: Object, required: true },
  // Id único del <input type=file> para poder limpiarlo (evita choques si hay dos paneles).
  inputId: { type: String, default: 'clinical-file-input' },
});

const files = ref([]);
const kind = ref('laboratorio');
const title = ref('');
const file = ref(null);
const uploading = ref(false);

const xsrfToken = () =>
  decodeURIComponent((document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN=')) || '=').split('=')[1] || '');
const formatDate = (d) => (d ? new Date(d).toLocaleDateString('es-MX', { day: '2-digit', month: 'short', year: 'numeric' }) : '');
const fileSize = (bytes) => {
  if (bytes == null) return '—';
  const kb = bytes / 1024;
  return kb >= 1024 ? `${(kb / 1024).toFixed(1)} MB` : `${Math.max(1, Math.round(kb))} KB`;
};

const onPick = (e) => {
  file.value = e.target.files?.[0] || null;
  // Prellena el título con el nombre del archivo (editable) para agilizar la captura.
  if (file.value && !title.value.trim()) title.value = file.value.name.replace(/\.[^.]+$/, '');
};

const load = async () => {
  if (!props.study?.id) { files.value = []; return; }
  try {
    const r = await fetch(`/studies/${props.study.id}/files`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    files.value = (await r.json()).files || [];
  } catch { files.value = []; }
};

const upload = async () => {
  if (!file.value || !title.value.trim() || !props.study?.id) return;
  uploading.value = true;
  try {
    const fd = new FormData();
    fd.append('kind', kind.value);
    fd.append('title', title.value.trim());
    fd.append('file', file.value);
    const r = await fetch(`/studies/${props.study.id}/files`, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'X-XSRF-TOKEN': xsrfToken(), Accept: 'application/json' }, body: fd,
    });
    if (!r.ok) { alert('No se pudo anexar el archivo.'); return; }
    file.value = null; title.value = '';
    const inp = document.getElementById(props.inputId); if (inp) inp.value = '';
    await load();
  } finally { uploading.value = false; }
};

const remove = async (f) => {
  if (!confirm(`¿Eliminar "${f.title}" del expediente? El borrado queda en la bitácora.`)) return;
  await fetch(`/clinical-files/${f.id}`, {
    method: 'DELETE', credentials: 'same-origin',
    headers: { 'X-XSRF-TOKEN': xsrfToken(), Accept: 'application/json' },
  });
  await load();
};

onMounted(load);
watch(() => props.study?.id, load);
defineExpose({ reload: load });
</script>

<template>
  <div class="space-y-5">
    <div class="rounded-lg border border-border bg-card p-4">
      <div class="mb-3 text-sm font-semibold text-foreground">Anexar archivo al expediente</div>
      <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
        <div>
          <Label class="mb-1 block text-xs">Tipo</Label>
          <Select v-model="kind">
            <option value="laboratorio">Laboratorio</option>
            <option value="imagen">Imagen</option>
            <option value="otro">Otro documento</option>
          </Select>
        </div>
        <div>
          <Label class="mb-1 block text-xs">Título *</Label>
          <Input v-model="title" placeholder="Ej. Biometría hemática 14/07/2026" />
        </div>
      </div>
      <div class="mt-3">
        <Label class="mb-1 block text-xs">Archivo (PDF, JPG/PNG/WebP o DICOM; máx. {{ $page.props.subidas?.maxTexto || '1 GB' }})</Label>
        <input
          :id="inputId" type="file" accept="application/pdf,image/jpeg,image/png,image/webp,.dcm,.dicom"
          class="block w-full text-sm text-muted-foreground file:mr-3 file:rounded-md file:border-0 file:bg-primary file:px-3 file:py-2 file:text-sm file:font-medium file:text-white hover:file:opacity-90"
          @change="onPick"
        />
      </div>
      <div class="mt-3 flex justify-end">
        <Button variant="primary" size="sm" :disabled="!file || !title.trim() || uploading" @click="upload">
          <Upload class="h-4 w-4" /> {{ uploading ? 'Subiendo…' : 'Anexar archivo' }}
        </Button>
      </div>
    </div>

    <div>
      <div class="mb-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Archivos del paciente (todo el expediente)</div>
      <table v-if="files.length" class="w-full text-sm">
        <thead>
          <tr class="border-b border-border text-left text-xs text-muted-foreground">
            <th class="py-1.5 pr-2 font-medium">Título</th>
            <th class="py-1.5 pr-2 font-medium">Tipo</th>
            <th class="py-1.5 pr-2 font-medium">Folio</th>
            <th class="py-1.5 pr-2 font-medium">Subió</th>
            <th class="py-1.5 pr-2 font-medium">Fecha</th>
            <th class="py-1.5 pr-2 font-medium">Tamaño</th>
            <th class="py-1.5 text-right font-medium">Acciones</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="f in files" :key="f.id" class="border-b border-border/60">
            <td class="py-1.5 pr-2 text-foreground"><span class="inline-flex items-center gap-1.5"><FileText class="h-3.5 w-3.5 shrink-0 text-muted-foreground" /> {{ f.title }}</span></td>
            <td class="py-1.5 pr-2">{{ f.kind_label }}</td>
            <td class="py-1.5 pr-2 font-mono text-xs tabular-nums">{{ f.study_id ? `#${f.study_id}` : '—' }}</td>
            <td class="py-1.5 pr-2 text-muted-foreground">{{ f.uploaded_by || '—' }}</td>
            <td class="py-1.5 pr-2 font-mono text-xs tabular-nums">{{ formatDate(f.created_at) }}</td>
            <td class="py-1.5 pr-2 font-mono text-xs tabular-nums">{{ fileSize(f.size) }}</td>
            <td class="py-1.5 text-right">
              <a :href="`/clinical-files/${f.id}/view`" target="_blank" title="Ver / descargar" class="inline-flex h-7 w-7 items-center justify-center rounded-md text-muted-foreground hover:bg-muted hover:text-foreground">
                <ExternalLink class="h-4 w-4" />
              </a>
              <button type="button" title="Eliminar" class="inline-flex h-7 w-7 items-center justify-center rounded-md text-muted-foreground hover:bg-muted hover:text-rose-600" @click="remove(f)">
                <Trash2 class="h-4 w-4" />
              </button>
            </td>
          </tr>
        </tbody>
      </table>
      <p v-else class="py-4 text-center text-xs text-muted-foreground">Sin archivos anexados en el expediente de este paciente.</p>
    </div>
  </div>
</template>
