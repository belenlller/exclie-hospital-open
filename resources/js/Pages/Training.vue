<script setup>
import { ref, computed } from 'vue';
import { router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Badge } from '@/Components/ui/badge';
import { GraduationCap, Search, Download, BookOpen, Users, X, Loader2, FileWarning } from 'lucide-vue-next';

/**
 * ZONA «ENTRENAMIENTO» — índice de manuales.
 *
 * Quién la ve: quien tenga la capacidad `menu.entrenamiento`. QUÉ ve: los manuales de SU
 * perfil (no los ajenos), más las hojitas transversales que son de todo el mundo. El
 * administrador los ve todos. Nada de eso se decide aquí: el servidor manda ya filtrada la
 * lista (`ManualLibrary::visibleFor`), y esta pantalla solo la pinta.
 *
 * ── EL BUSCADOR ──────────────────────────────────────────────────────────────────────────
 * Está pensado para alguien con poco nivel de informática, y eso dicta tres cosas:
 *   1. Es una CAJA GRANDE Y EVIDENTE arriba de todo, con su lupa y su texto de ayuda. No un
 *      iconito que hay que descubrir.
 *   2. Cada resultado dice EN QUÉ CAPÍTULO está («Manual de Admisión · capítulo 1: …»), no
 *      solo en qué manual. Encontrar el manual no sirve de nada si luego hay que leerlo entero.
 *   3. Busca sin acentos y sin distinguir mayúsculas — lo resuelve el servidor.
 * Se busca al pulsar Enter o el botón «Buscar», no al teclear: en un celular, buscar en cada
 * tecla es una pantalla que parpadea sola.
 */
const props = defineProps({
  manuals: { type: Array, default: () => [] },
  profileName: { type: String, default: '' },
  isAdmin: { type: Boolean, default: false },
  searchUrl: { type: String, default: '/entrenamiento/buscar' },
});

const q = ref('');
const buscando = ref(false);
const buscado = ref(false);
const resultados = ref([]);

const transversales = computed(() => props.manuals.filter((m) => m.transversal));
const propios = computed(() => props.manuals.filter((m) => !m.transversal));

const buscar = async () => {
  const texto = q.value.trim();
  if (texto.length < 2) {
    resultados.value = [];
    buscado.value = false;
    return;
  }
  buscando.value = true;
  try {
    const res = await fetch(`${props.searchUrl}?q=${encodeURIComponent(texto)}`, {
      headers: { Accept: 'application/json' },
    });
    const data = res.ok ? await res.json() : { results: [] };
    resultados.value = data.results ?? [];
    buscado.value = true;
  } catch {
    resultados.value = [];
    buscado.value = true;
  } finally {
    buscando.value = false;
  }
};

const limpiar = () => {
  q.value = '';
  resultados.value = [];
  buscado.value = false;
};

const abrir = (manual) => router.get(manual.url_web);
const irAResultado = (r) => router.get(r.url);
</script>

<template>
  <AppLayout>
    <div class="mx-auto max-w-[1100px] space-y-6">
      <!-- Encabezado: de quién son estos manuales -->
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 class="flex items-center gap-2 text-lg font-semibold text-foreground">
            <GraduationCap class="h-[20px] w-[20px] text-primary" /> Entrenamiento
          </h2>
          <p class="mt-1 text-sm text-muted-foreground">
            Los manuales de su puesto, para leer en pantalla o descargar en PDF.
          </p>
        </div>
        <Badge tone="teal" class="flex items-center gap-1.5">
          <Users class="h-3.5 w-3.5" />
          {{ isAdmin ? 'Administrador · ve todos los manuales' : profileName }}
        </Badge>
      </div>

      <!-- BUSCADOR: caja grande, evidente y con su explicación al lado. -->
      <Card>
        <CardContent class="py-5">
          <label for="buscador-manuales" class="mb-2 block text-sm font-semibold text-foreground">
            ¿Qué necesita hacer?
          </label>
          <div class="flex flex-col gap-2 sm:flex-row">
            <div class="relative flex-1">
              <Search class="pointer-events-none absolute left-3 top-1/2 h-5 w-5 -translate-y-1/2 text-muted-foreground" />
              <input
                id="buscador-manuales"
                v-model="q"
                type="text"
                inputmode="search"
                placeholder="Escriba una palabra: cobrar, agendar, receta, checar…"
                class="h-12 w-full rounded-lg border border-border bg-card pl-11 pr-10 text-base text-foreground placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                @keyup.enter="buscar"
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
            <button
              type="button"
              class="flex h-12 shrink-0 items-center justify-center gap-2 rounded-lg bg-primary px-6 text-base font-semibold text-white transition-opacity hover:opacity-90 disabled:opacity-50"
              :disabled="buscando"
              @click="buscar"
            >
              <Loader2 v-if="buscando" class="h-5 w-5 animate-spin" />
              <Search v-else class="h-5 w-5" />
              Buscar
            </button>
          </div>
          <p class="mt-2 text-xs text-muted-foreground">
            Busca dentro de todos sus manuales y le dice en qué capítulo está. No hace falta escribir acentos.
          </p>
        </CardContent>
      </Card>

      <!-- Resultados de la búsqueda -->
      <div v-if="buscado" class="space-y-2">
        <h3 class="text-sm font-semibold text-foreground">
          {{ resultados.length }} {{ resultados.length === 1 ? 'resultado' : 'resultados' }} para «{{ q }}»
        </h3>
        <p v-if="!resultados.length" class="rounded-md border border-border bg-muted/40 px-4 py-3 text-sm text-muted-foreground">
          No se encontró esa palabra en sus manuales. Pruebe con una palabra más corta, o pregunte al administrador
          si el manual de esa pantalla ya está escrito.
        </p>
        <button
          v-for="(r, i) in resultados"
          :key="r.manual_slug + r.capitulo_id + i"
          type="button"
          class="block w-full rounded-lg border border-border bg-card px-4 py-3 text-left transition-colors hover:border-primary hover:bg-teal-50/40"
          @click="irAResultado(r)"
        >
          <div class="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs font-semibold text-primary">
            <span>{{ r.manual_titulo }}</span>
            <span class="text-muted-foreground">·</span>
            <span class="text-foreground">Capítulo {{ r.capitulo_numero }}: {{ r.capitulo_titulo }}</span>
          </div>
          <p class="mt-1 text-sm text-muted-foreground">{{ r.fragmento }}</p>
        </button>
      </div>

      <!-- Hojitas que ve TODO el mundo -->
      <section v-if="transversales.length" class="space-y-2">
        <h3 class="text-sm font-semibold text-foreground">Para todo el personal</h3>
        <p class="text-xs text-muted-foreground">
          Estas hojitas no son de ningún puesto en particular: las lee todo el mundo, del almacén al médico.
        </p>
        <div class="grid gap-3 md:grid-cols-2">
          <Card v-for="m in transversales" :key="m.slug" class="transition-colors hover:border-primary">
            <CardContent class="space-y-3 py-4">
              <div class="flex items-start justify-between gap-2">
                <h4 class="text-sm font-semibold text-foreground">{{ m.titulo }}</h4>
                <Badge tone="sky" class="shrink-0">Todos</Badge>
              </div>
              <p v-if="m.subtitulo" class="text-xs text-muted-foreground">{{ m.subtitulo }}</p>
              <p v-if="m.resumen" class="text-sm text-muted-foreground">{{ m.resumen }}</p>
              <div class="flex flex-wrap items-center gap-2 pt-1">
                <button
                  type="button"
                  class="flex items-center gap-1.5 rounded-lg bg-primary px-3 py-2 text-sm font-semibold text-white transition-opacity hover:opacity-90"
                  @click="abrir(m)"
                >
                  <BookOpen class="h-4 w-4" /> Leer en pantalla
                </button>
                <a
                  v-if="m.pdf_disponible"
                  :href="m.url_pdf"
                  class="flex items-center gap-1.5 rounded-lg border border-border px-3 py-2 text-sm font-medium text-foreground transition-colors hover:bg-muted"
                >
                  <Download class="h-4 w-4" /> Descargar PDF
                </a>
                <span v-else class="flex items-center gap-1.5 text-xs text-muted-foreground">
                  <FileWarning class="h-4 w-4" /> PDF pendiente
                </span>
              </div>
            </CardContent>
          </Card>
        </div>
      </section>

      <!-- Cuadernillos del perfil -->
      <section class="space-y-2">
        <h3 class="text-sm font-semibold text-foreground">
          {{ isAdmin ? 'Todos los cuadernillos por puesto' : 'Su cuadernillo' }}
        </h3>
        <p v-if="!propios.length" class="rounded-md border border-amber-200 bg-amber-50/70 px-4 py-3 text-sm text-amber-800">
          Todavía no hay un manual escrito para su puesto. En cuanto el recorrido con capturas lo produzca,
          aparecerá aquí sin que usted tenga que hacer nada.
        </p>
        <div v-else class="grid gap-3 md:grid-cols-2">
          <Card v-for="m in propios" :key="m.slug" class="transition-colors hover:border-primary">
            <CardContent class="space-y-3 py-4">
              <div class="flex items-start justify-between gap-2">
                <h4 class="text-sm font-semibold text-foreground">{{ m.titulo }}</h4>
                <Badge v-if="m.ejemplo" tone="amber" class="shrink-0">
                  EJEMPLO
                </Badge>
              </div>
              <p v-if="m.subtitulo" class="text-xs text-muted-foreground">{{ m.subtitulo }}</p>
              <p v-if="m.resumen" class="text-sm text-muted-foreground">{{ m.resumen }}</p>
              <p class="text-xs text-muted-foreground">
                {{ m.capitulos_total }} {{ m.capitulos_total === 1 ? 'capítulo' : 'capítulos' }}
                <span v-if="m.version"> · contenido del {{ m.version }}</span>
              </p>
              <div class="flex flex-wrap items-center gap-2 pt-1">
                <button
                  type="button"
                  class="flex items-center gap-1.5 rounded-lg bg-primary px-3 py-2 text-sm font-semibold text-white transition-opacity hover:opacity-90"
                  @click="abrir(m)"
                >
                  <BookOpen class="h-4 w-4" /> Leer en pantalla
                </button>
                <a
                  v-if="m.pdf_disponible"
                  :href="m.url_pdf"
                  class="flex items-center gap-1.5 rounded-lg border border-border px-3 py-2 text-sm font-medium text-foreground transition-colors hover:bg-muted"
                >
                  <Download class="h-4 w-4" /> Descargar PDF
                </a>
                <span v-else class="flex items-center gap-1.5 text-xs text-muted-foreground">
                  <FileWarning class="h-4 w-4" /> PDF pendiente
                </span>
              </div>
            </CardContent>
          </Card>
        </div>
      </section>
    </div>
  </AppLayout>
</template>
