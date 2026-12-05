<script setup>
import { ref, computed } from 'vue';
import { router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Badge } from '@/Components/ui/badge';
import LinkedText from '@/Components/Training/LinkedText.vue';
import {
  ArrowLeft, Download, Search, X, BookOpen, AlertTriangle, MapPin, ArrowRightLeft, FileWarning,
} from 'lucide-vue-next';

/**
 * VERSIÓN WEB del manual, con buscador.
 *
 * Es la MISMA fuente que el PDF (`resources/manuales/<slug>/manual.json`): no son dos textos
 * que puedan desincronizarse, es un texto con dos salidas.
 *
 * ── DECISIONES DE PANTALLA (público con poco nivel de informática) ───────────────────────
 *  · El buscador filtra los CAPÍTULOS y dice cuántas coincidencias hay en cada uno. Encontrar
 *    la palabra sin saber en qué capítulo está no le sirve a nadie.
 *  · Filtra en el navegador y no en el servidor: el manual entero ya está en la página, así
 *    que responde mientras se teclea, sin esperar a la red. El buscador que SÍ va al servidor
 *    es el de la portada, que busca a través de TODOS los manuales.
 *  · El índice es una lista de botones grandes, y en celular queda arriba del texto en vez de
 *    a un lado (`lg:` en la rejilla). Nada de menús que se despliegan al pasar el ratón: en
 *    un teléfono no hay ratón.
 *  · Cada capítulo cierra con «Si algo sale mal», que es lo que la gente busca cuando abre un
 *    manual (plan del 29-ago §0.8).
 */
const props = defineProps({
  manual: { type: Object, required: true },
  pdfAvailable: { type: Boolean, default: false },
});

const q = ref('');

/** Sin acentos y en minúsculas: el mismo criterio que aplica el servidor en el otro buscador. */
const normaliza = (t) => (t || '')
  .toString()
  .toLowerCase()
  .normalize('NFD')
  .replace(/[\u0300-\u036f]/g, '');

/** Todo el texto de un capítulo, aplanado, para contar coincidencias. */
const textoDe = (cap) => [
  cap.titulo, cap.ruta, cap.descripcion,
  ...(cap.pasos || []),
  ...(cap.si_algo_sale_mal || []).map((f) => `${f.problema || ''} ${f.solucion || ''}`),
].filter(Boolean).join(' · ');

const consulta = computed(() => normaliza(q.value.trim()));
const buscando = computed(() => consulta.value.length >= 2);

/** Capítulos con su número de coincidencias; el número de capítulo NUNCA se recalcula. */
const capitulos = computed(() => (props.manual.capitulos || []).map((cap) => {
  if (!buscando.value) return { ...cap, coincidencias: 0 };
  const texto = normaliza(textoDe(cap));
  const coincidencias = texto.split(consulta.value).length - 1;
  return { ...cap, coincidencias };
}));

const visibles = computed(() => (buscando.value
  ? capitulos.value.filter((c) => c.coincidencias > 0)
  : capitulos.value));

const totalCoincidencias = computed(() => capitulos.value.reduce((s, c) => s + c.coincidencias, 0));

const limpiar = () => { q.value = ''; };

const irACapitulo = (cap) => {
  const el = document.getElementById(cap.id);
  if (el) el.scrollIntoView({ behavior: 'smooth', block: 'start' });
};

const volver = () => router.get('/entrenamiento');
</script>

<template>
  <AppLayout>
    <div class="mx-auto max-w-[1100px] space-y-5">
      <!-- Barra de acciones: volver + descargar el mismo manual en PDF -->
      <div class="flex flex-wrap items-center justify-between gap-3">
        <button
          type="button"
          class="flex items-center gap-1.5 rounded-lg border border-border px-3 py-2 text-sm font-medium text-foreground transition-colors hover:bg-muted"
          @click="volver"
        >
          <ArrowLeft class="h-4 w-4" /> Todos los manuales
        </button>
        <a
          v-if="pdfAvailable"
          :href="manual.url_pdf"
          class="flex items-center gap-1.5 rounded-lg bg-primary px-4 py-2 text-sm font-semibold text-white transition-opacity hover:opacity-90"
        >
          <Download class="h-4 w-4" /> Descargar en PDF
        </a>
        <span v-else class="flex items-center gap-1.5 text-xs text-muted-foreground">
          <FileWarning class="h-4 w-4" /> El PDF de este manual todavía no se ha generado
        </span>
      </div>

      <!-- Portada -->
      <Card>
        <CardContent class="space-y-3 py-5">
          <div class="flex flex-wrap items-start justify-between gap-2">
            <h2 class="flex items-center gap-2 text-lg font-semibold text-foreground">
              <BookOpen class="h-[20px] w-[20px] text-primary" /> {{ manual.titulo }}
            </h2>
            <div class="flex shrink-0 gap-2">
              <Badge v-if="manual.transversal" tone="sky">Para todo el personal</Badge>
              <Badge v-if="manual.ejemplo" tone="amber">EJEMPLO</Badge>
            </div>
          </div>
          <p v-if="manual.subtitulo" class="text-xs text-muted-foreground">{{ manual.subtitulo }}</p>
          <p v-if="manual.resumen" class="text-sm text-muted-foreground">{{ manual.resumen }}</p>

          <div v-if="manual.flujo && (manual.flujo.recibe_de || manual.flujo.entrega_a)"
            class="space-y-1 rounded-md border border-teal-200 bg-teal-50/60 px-4 py-3 text-sm text-teal-900">
            <p class="flex items-center gap-1.5 font-semibold">
              <ArrowRightLeft class="h-4 w-4" /> Su lugar en el flujo
            </p>
            <p v-if="manual.flujo.recibe_de"><b>Recibe de:</b> {{ manual.flujo.recibe_de }}</p>
            <p v-if="manual.flujo.entrega_a"><b>Entrega a:</b> {{ manual.flujo.entrega_a }}</p>
          </div>

          <p v-if="manual.version" class="text-xs text-muted-foreground">
            Contenido del {{ manual.version }} · {{ manual.capitulos_total }}
            {{ manual.capitulos_total === 1 ? 'capítulo' : 'capítulos' }}
          </p>
        </CardContent>
      </Card>

      <!-- BUSCADOR dentro del manual -->
      <Card>
        <CardContent class="py-4">
          <label for="buscador-manual" class="mb-2 block text-sm font-semibold text-foreground">
            Buscar dentro de este manual
          </label>
          <div class="relative">
            <Search class="pointer-events-none absolute left-3 top-1/2 h-5 w-5 -translate-y-1/2 text-muted-foreground" />
            <input
              id="buscador-manual"
              v-model="q"
              type="text"
              inputmode="search"
              placeholder="Escriba una palabra…"
              class="h-12 w-full rounded-lg border border-border bg-card pl-11 pr-10 text-base text-foreground placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
            />
            <button
              v-if="q"
              type="button"
              title="Limpiar la búsqueda"
              class="absolute right-2 top-1/2 flex h-7 w-7 -translate-y-1/2 items-center justify-center rounded-full text-muted-foreground hover:bg-muted"
              @click="limpiar"
            >
              <X class="h-4 w-4" />
            </button>
          </div>
          <p v-if="buscando" class="mt-2 text-sm font-medium text-foreground">
            {{ totalCoincidencias }} {{ totalCoincidencias === 1 ? 'coincidencia' : 'coincidencias' }}
            en {{ visibles.length }} {{ visibles.length === 1 ? 'capítulo' : 'capítulos' }}.
          </p>
          <p v-else class="mt-2 text-xs text-muted-foreground">
            Se filtran los capítulos conforme escribe. No hace falta escribir acentos.
          </p>
        </CardContent>
      </Card>

      <div class="grid gap-5 lg:grid-cols-[260px_minmax(0,1fr)]">
        <!-- Índice: en celular queda arriba; en pantalla grande, a la izquierda -->
        <nav class="space-y-1 lg:sticky lg:top-4 lg:self-start">
          <p class="px-1 pb-1 text-[10px] font-bold uppercase tracking-wider text-muted-foreground">Contenido</p>
          <button
            v-for="cap in visibles"
            :key="'idx-' + cap.id"
            type="button"
            class="flex w-full items-start gap-2 rounded-lg px-3 py-2 text-left text-sm text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
            @click="irACapitulo(cap)"
          >
            <span class="mt-0.5 shrink-0 text-xs font-bold text-primary">{{ cap.numero }}</span>
            <span class="min-w-0 flex-1">
              {{ cap.titulo }}
              <span v-if="cap.coincidencias" class="ml-1 rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-semibold text-amber-800">
                {{ cap.coincidencias }}
              </span>
            </span>
          </button>
          <p v-if="!visibles.length" class="px-3 py-2 text-xs text-muted-foreground">Ningún capítulo coincide.</p>
        </nav>

        <!-- Capítulos -->
        <div class="min-w-0 space-y-5">
          <p v-if="buscando && !visibles.length"
            class="rounded-md border border-border bg-muted/40 px-4 py-3 text-sm text-muted-foreground">
            No se encontró «{{ q }}» en este manual. Pruebe con una palabra más corta, o búsquela en
            todos los manuales desde la pantalla de Entrenamiento.
          </p>

          <Card v-for="cap in visibles" :id="cap.id" :key="cap.id" class="scroll-mt-4">
            <CardContent class="space-y-3 py-5">
              <h3 class="text-base font-semibold text-foreground">
                {{ cap.numero }}. {{ cap.titulo }}
              </h3>
              <p v-if="cap.ruta" class="flex items-center gap-1.5 text-xs text-muted-foreground">
                <MapPin class="h-3.5 w-3.5 shrink-0 text-primary" /> {{ cap.ruta }}
              </p>
              <p v-if="cap.descripcion" class="text-sm text-foreground"><LinkedText :text="cap.descripcion" /></p>

              <ol v-if="cap.pasos.length" class="ml-5 list-decimal space-y-1.5 text-sm text-foreground">
                <li v-for="(paso, i) in cap.pasos" :key="i"><LinkedText :text="paso" /></li>
              </ol>

              <div v-if="cap.tabla" class="overflow-x-auto rounded-lg border border-border">
                <table class="w-full text-sm">
                  <thead class="bg-muted/60 text-left text-xs uppercase tracking-wide text-muted-foreground">
                    <tr><th v-for="(col, i) in cap.tabla.columnas" :key="i" class="px-3 py-2 font-semibold">{{ col }}</th></tr>
                  </thead>
                  <tbody>
                    <tr v-for="(fila, i) in cap.tabla.filas" :key="i" class="border-t border-border align-top">
                      <td v-for="(celda, j) in fila" :key="j" class="px-3 py-2" :class="j === 0 ? 'font-medium text-foreground' : 'text-foreground'">{{ celda }}</td>
                    </tr>
                  </tbody>
                </table>
              </div>

              <div v-if="cap.enlaces?.length" class="grid gap-3 sm:grid-cols-2">
                <a v-for="(enl, i) in cap.enlaces" :key="i" :href="enl.url" target="_blank" rel="noopener"
                  class="flex items-center gap-3 rounded-lg border border-border bg-card p-3 transition-colors hover:bg-muted">
                  <img v-if="enl.qr" :src="enl.qr" :alt="'Código QR: ' + enl.titulo" loading="lazy" class="h-24 w-24 shrink-0 rounded border border-border bg-white p-1" />
                  <span class="min-w-0 text-sm">
                    <span class="block font-semibold text-foreground">{{ enl.titulo }}</span>
                    <span class="block break-all text-xs text-primary underline underline-offset-2">{{ enl.url }}</span>
                    <span v-if="enl.nota" class="mt-1 block text-xs text-muted-foreground">{{ enl.nota }}</span>
                  </span>
                </a>
              </div>

              <figure v-if="cap.captura" class="space-y-1.5">
                <img
                  :src="cap.captura"
                  :alt="'Captura del capítulo ' + cap.numero + ': ' + cap.titulo"
                  loading="lazy"
                  class="w-full max-w-full rounded-lg border border-border"
                />
                <figcaption v-if="cap.captura_pie" class="text-xs italic text-muted-foreground">
                  {{ cap.captura_pie }}
                </figcaption>
              </figure>

              <div v-if="cap.si_algo_sale_mal.length"
                class="space-y-2 rounded-md border border-amber-200 bg-amber-50/70 px-4 py-3">
                <p class="flex items-center gap-1.5 text-sm font-semibold text-amber-900">
                  <AlertTriangle class="h-4 w-4" /> Si algo sale mal
                </p>
                <div v-for="(f, i) in cap.si_algo_sale_mal" :key="i" class="text-sm text-amber-900">
                  <p class="font-medium">{{ f.problema }}</p>
                  <p class="text-amber-800">{{ f.solucion }}</p>
                </div>
              </div>
            </CardContent>
          </Card>
        </div>
      </div>
    </div>
  </AppLayout>
</template>
