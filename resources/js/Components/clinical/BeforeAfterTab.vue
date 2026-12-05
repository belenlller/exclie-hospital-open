<script setup>
// Pestaña «Antes / Después»: el set fotográfico protocolizado del paciente.
//
// Comparar solo tiene sentido entre la MISMA vista: un frente contra un frente,
// un perfil derecho contra un perfil derecho. Por eso cada foto se clasifica al
// subirla y la pantalla se arma POR VISTA, no como una galería suelta.
//
// 🔴 Estas fotos NO salen impresas. Comparten modelo con «Fotografías clínicas»
// (`clinical_photos`) pero viven en el otro valor de `purpose`: el impreso filtra
// por `purpose = expediente` (ClinicalPhoto::scopeImprimibles), y este set es
// `comparativa`. Un set preoperatorio de mama o abdomen no se manda por correo.
//
// El eje Antes/Después se deriva de la `category` que ya existía en la clínica:
// `pre_qx` es el ANTES; `post_qx_inmediato` y `seguimiento` son el DESPUÉS. No se
// inventó un vocabulario paralelo para decir lo mismo.
import { ref, computed, watch } from 'vue';
import { ImageOff, Loader2, Trash2, Upload } from 'lucide-vue-next';
import { Button } from '@/Components/ui/button';
import { Select } from '@/Components/ui/select';
import { Label } from '@/Components/ui/label';

const props = defineProps({
  study: { type: Object, default: null },
  views: { type: Object, default: () => ({}) },
  bodyAreas: { type: Object, default: () => ({}) },
  canWrite: { type: Boolean, default: false },
  formatDate: { type: Function, required: true },
  csrfToken: { type: Function, required: true },
});

const photos = ref([]);
const loading = ref(false);
const uploading = ref(false);
const bodyArea = ref('');
const pendingView = ref('frente');
const fileInput = ref(null);
const pendingSide = ref('antes');

/** `category` → lado de la comparativa. El ANTES es el preoperatorio. */
const ANTES_CATEGORY = 'pre_qx';
const DESPUES_CATEGORY = 'post_qx_inmediato';
const esAntes = (p) => p.category === ANTES_CATEGORY;

const antes = computed(() => photos.value.filter(esAntes));
const despues = computed(() => photos.value.filter((p) => !esAntes(p)));

/** Vistas que tienen al menos una foto, en el orden del catálogo. */
const activeViews = computed(() => {
  const usadas = new Set(photos.value.map((p) => p.view || 'otra'));
  return Object.entries(props.views).filter(([key]) => usadas.has(key));
});

function porVista(lado, view) {
  const lista = lado === 'antes' ? antes.value : despues.value;
  return lista.filter((p) => (p.view || 'otra') === view);
}

async function load() {
  if (!props.study?.id) { photos.value = []; return; }
  loading.value = true;
  try {
    const r = await fetch(`/studies/${props.study.id}/photos?purpose=comparativa`, {
      headers: { Accept: 'application/json' },
      credentials: 'same-origin',
    });
    photos.value = r.ok ? ((await r.json()).photos || []) : [];
  } catch {
    photos.value = [];
  } finally {
    loading.value = false;
  }
}

function pickFiles(lado) {
  pendingSide.value = lado;
  fileInput.value?.click();
}

/**
 * Sube el set. Las fotos que entran juntas comparten `photo_set_uid`: son UNA
 * sesión fotográfica, y el día que se quiera compartir o borrar un avance
 * completo la unidad ya existe.
 */
async function upload(e) {
  const files = [...(e.target.files || [])];
  e.target.value = '';
  if (!files.length || !props.study?.id) return;

  // `randomUUID` solo existe en contexto seguro (https/localhost); el respaldo evita
  // que la subida muera en un despliegue servido por http plano.
  const setUid = (globalThis.crypto?.randomUUID?.() || `set-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`).slice(0, 36);
  const category = pendingSide.value === 'antes' ? ANTES_CATEGORY : DESPUES_CATEGORY;

  uploading.value = true;
  try {
    for (const f of files.slice(0, 12)) {
      const fd = new FormData();
      fd.append('file', f);
      fd.append('category', category);
      fd.append('purpose', 'comparativa');
      fd.append('photo_set_uid', setUid);
      fd.append('view', adivinarVista(f.name) || pendingView.value);
      if (bodyArea.value) fd.append('body_area', bodyArea.value);

      const r = await fetch(`/studies/${props.study.id}/photos`, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'X-XSRF-TOKEN': props.csrfToken(), Accept: 'application/json' },
        body: fd,
      });
      if (!r.ok && r.status !== 302) { alert('No se pudo subir el set fotográfico.'); break; }
    }
    await load();
  } finally {
    uploading.value = false;
  }
}

/** Heurística por nombre de archivo; el catálogo de vistas manda. */
function adivinarVista(nombre) {
  const n = (nombre || '').toLowerCase();
  if (n.includes('frente') || n.includes('front')) return 'frente';
  if (n.includes('perfil-der') || n.includes('perfil_der')) return 'perfil_der';
  if (n.includes('perfil-izq') || n.includes('perfil_izq')) return 'perfil_izq';
  if (n.includes('tres-cuartos-der') || n.includes('3-4-der')) return 'tres_cuartos_der';
  if (n.includes('tres-cuartos-izq') || n.includes('3-4-izq')) return 'tres_cuartos_izq';
  if (n.includes('posterior') || n.includes('espalda')) return 'posterior';
  return null;
}

async function remove(photo) {
  if (!confirm('¿Eliminar esta fotografía del expediente?')) return;
  const r = await fetch(`/photos/${photo.id}`, {
    method: 'DELETE',
    credentials: 'same-origin',
    headers: { 'X-XSRF-TOKEN': props.csrfToken(), Accept: 'application/json' },
  });
  if (r.ok || r.status === 302) await load();
}

watch(() => props.study?.id, load, { immediate: true });
defineExpose({ load });
</script>

<template>
  <div class="space-y-4">
    <div class="flex items-start gap-2.5 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2.5 text-xs text-amber-800">
      <span>
        El set comparativo es <strong>dato personal sensible</strong> y <strong>no se imprime</strong>:
        la Hoja de Fotografías Clínicas lleva únicamente las fotografías documentales del expediente.
      </span>
    </div>

    <!-- Barra: área, vista y subida del set -->
    <div class="flex flex-wrap items-end justify-between gap-3 rounded-lg border border-border bg-muted/20 p-3">
      <div class="flex flex-wrap items-end gap-3">
        <div>
          <Label class="mb-1 block text-xs">Área anatómica</Label>
          <Select v-model="bodyArea" class="h-8 w-44 text-sm">
            <option value="">Sin especificar</option>
            <option v-for="(label, key) in bodyAreas" :key="key" :value="key">{{ label }}</option>
          </Select>
        </div>
        <div>
          <Label class="mb-1 block text-xs">Vista (si el archivo no la dice)</Label>
          <Select v-model="pendingView" class="h-8 w-44 text-sm">
            <option v-for="(label, key) in views" :key="key" :value="key">{{ label }}</option>
          </Select>
        </div>
      </div>

      <div v-if="canWrite" class="flex items-center gap-2">
        <input ref="fileInput" type="file" accept="image/jpeg,image/png,image/webp" multiple class="hidden" @change="upload" />
        <Button type="button" size="sm" variant="secondary" :disabled="uploading || !study" @click="pickFiles('antes')">
          <Loader2 v-if="uploading" class="h-3.5 w-3.5 animate-spin" />
          <Upload v-else class="h-3.5 w-3.5" />
          Subir set ANTES
        </Button>
        <Button type="button" size="sm" variant="secondary" :disabled="uploading || !study" @click="pickFiles('despues')">
          <Loader2 v-if="uploading" class="h-3.5 w-3.5 animate-spin" />
          <Upload v-else class="h-3.5 w-3.5" />
          Subir set DESPUÉS
        </Button>
      </div>
    </div>

    <p class="text-xs text-muted-foreground">
      El set protocolizado son cuatro vistas —frente, perfil derecho, perfil izquierdo y tres cuartos—
      tomadas a la misma distancia, con el mismo fondo y la misma exposición. Comparar dos fotografías
      que no coinciden en encuadre no dice nada clínicamente.
    </p>

    <!-- Vacío -->
    <div v-if="!loading && !photos.length" class="rounded-lg border border-dashed border-border px-4 py-10 text-center">
      <ImageOff class="mx-auto h-6 w-6 text-muted-foreground" />
      <p class="mt-2 text-sm text-muted-foreground">Este procedimiento no tiene set fotográfico comparativo.</p>
      <p class="text-xs text-muted-foreground">Suba primero el set de ANTES; el de DESPUÉS se compara contra él.</p>
    </div>

    <div v-else-if="loading" class="py-10 text-center text-sm text-muted-foreground">
      <Loader2 class="mx-auto h-5 w-5 animate-spin" />
    </div>

    <!-- Comparativa por vista -->
    <div v-else class="space-y-3">
      <div class="grid grid-cols-2 gap-3 px-1">
        <span class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Antes ({{ antes.length }})</span>
        <span class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Después ({{ despues.length }})</span>
      </div>

      <div v-for="[key, label] in activeViews" :key="key" class="rounded-lg border border-border">
        <div class="border-b border-border bg-muted/20 px-3 py-1.5 text-xs font-semibold text-foreground">{{ label }}</div>
        <div class="grid grid-cols-2 gap-3 p-3">
          <div v-for="lado in ['antes', 'despues']" :key="lado" class="space-y-2">
            <div v-if="!porVista(lado, key).length"
              class="flex h-32 items-center justify-center rounded border border-dashed border-border text-xs text-muted-foreground">
              Sin fotografía
            </div>
            <div v-for="ph in porVista(lado, key)" :key="ph.id"
              class="group relative overflow-hidden rounded border border-border bg-black">
              <img :src="ph.url" class="h-40 w-full object-cover" loading="lazy" draggable="false" alt="" />
              <span class="absolute bottom-1 left-1 rounded bg-black/60 px-1.5 py-0.5 text-[10px] text-white">
                {{ ph.captured_at || formatDate(ph.created_at) }}
              </span>
              <button v-if="canWrite" type="button" title="Eliminar"
                class="absolute right-1 top-1 hidden rounded bg-black/60 p-1 text-white group-hover:block"
                @click="remove(ph)">
                <Trash2 class="h-3.5 w-3.5" />
              </button>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>
