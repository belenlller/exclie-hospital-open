<script setup>
import { computed, ref, watch } from 'vue';
import { Input } from '@/Components/ui/input';
import { Search, X } from 'lucide-vue-next';

/**
 * BUSCADOR DE INSUMOS — sustituye al `<select>` plano de 402 renglones.
 *
 * ── POR QUÉ EXISTE ─────────────────────────────────────────────────────────
 * Con los seis insumos de demostración, una lista desplegable era perfectamente razonable y
 * nadie notó nada. Con el catálogo real de la clínica —402 renglones— dejó de ser usable, y el
 * lugar donde más duele no es Catálogos: es **Procedimientos**, buscando una sutura en quirófano
 * con los guantes puestos.
 *
 * Se busca por nombre, presentación y categoría a la vez, sin acentos y sin importar mayúsculas,
 * y por PALABRAS sueltas: escribir «gasa esteril» encuentra «Gasa estéril 10x10» aunque el orden
 * no coincida. Se muestran los primeros resultados y se dice cuántos quedan fuera, en vez de
 * pintar cuatrocientas filas que nadie va a recorrer.
 */
const props = defineProps({
  modelValue: { type: [Number, String, null], default: null },
  materials: { type: Array, default: () => [] },
  placeholder: { type: String, default: 'Buscar insumo por nombre, presentación o categoría…' },
  disabled: { type: Boolean, default: false },
  // Cuántos resultados se pintan antes de decir «y N más». Suficientes para elegir, pocos
  // para leer de un vistazo.
  limit: { type: Number, default: 12 },
});
const emit = defineEmits(['update:modelValue']);

const abierto = ref(false);
const consulta = ref('');
const cajaBusqueda = ref(null);

const normaliza = (t) => (t || '')
  .normalize('NFD').replace(/[\u0300-\u036f]/g, '')
  .toLowerCase();

const etiqueta = (m) => [m?.name, m?.presentation].filter(Boolean).join(' · ');

const seleccionado = computed(
  () => props.materials.find((m) => String(m.id) === String(props.modelValue)) || null,
);

const coincidencias = computed(() => {
  const palabras = normaliza(consulta.value).split(/\s+/).filter(Boolean);
  if (!palabras.length) return props.materials;
  return props.materials.filter((m) => {
    const heno = normaliza([m.name, m.presentation, m.category, m.subcategory].filter(Boolean).join(' '));
    return palabras.every((p) => heno.includes(p));
  });
});

const visibles = computed(() => coincidencias.value.slice(0, props.limit));
const ocultas = computed(() => Math.max(0, coincidencias.value.length - visibles.value.length));

function abrir() {
  if (props.disabled) return;
  consulta.value = '';
  abierto.value = true;
}
function elegir(m) {
  emit('update:modelValue', m.id);
  abierto.value = false;
}
function limpiar() {
  emit('update:modelValue', null);
  consulta.value = '';
}
function alTeclear(e) {
  // Enter con un solo resultado elige: en quirófano, cada clic de menos cuenta.
  if (e.key === 'Enter' && visibles.value.length) {
    e.preventDefault();
    elegir(visibles.value[0]);
  } else if (e.key === 'Escape') {
    abierto.value = false;
  }
}

// El cierre por `blur` se retrasa un instante: sin eso, el clic sobre un resultado dispara el
// blur del campo y la lista desaparece antes de que el clic llegue a su destino.
function cerrarConRetraso() {
  setTimeout(() => { abierto.value = false; }, 150);
}

watch(abierto, async (v) => {
  if (!v) return;
  await Promise.resolve();
  // `Input` es un componente de un solo nodo: el ref da su instancia, y el elemento real
  // cuelga de `$el`. Se prueban los dos para no depender de ese detalle.
  (cajaBusqueda.value?.$el ?? cajaBusqueda.value)?.focus?.();
});
</script>

<template>
  <div class="relative">
    <!-- Estado cerrado: lo elegido, o la invitación a buscar. -->
    <button
      v-if="!abierto"
      type="button"
      :disabled="disabled"
      class="flex w-full items-center gap-2 rounded-md border border-border bg-background px-3 py-2 text-left text-sm disabled:opacity-50"
      @click="abrir"
    >
      <Search class="h-4 w-4 shrink-0 text-muted-foreground" />
      <span v-if="seleccionado" class="flex-1 truncate text-foreground">{{ etiqueta(seleccionado) }}</span>
      <span v-else class="flex-1 truncate text-muted-foreground">{{ placeholder }}</span>
      <span
        v-if="seleccionado"
        class="shrink-0 rounded p-0.5 hover:bg-muted"
        title="Quitar"
        @click.stop="limpiar"
      ><X class="h-3.5 w-3.5 text-muted-foreground" /></span>
    </button>

    <!-- Estado abierto: texto + resultados. -->
    <div v-else class="space-y-1">
      <Input
        ref="cajaBusqueda"
        v-model="consulta"
        :placeholder="placeholder"
        @keydown="alTeclear"
        @blur="cerrarConRetraso"
      />
      <div class="absolute z-30 max-h-64 w-full overflow-y-auto rounded-md border border-border bg-background shadow-lg">
        <button
          v-for="m in visibles"
          :key="m.id"
          type="button"
          class="flex w-full items-start gap-2 px-3 py-2 text-left text-sm hover:bg-muted/60"
          @mousedown.prevent="elegir(m)"
        >
          <span class="flex-1">
            <span class="text-foreground">{{ m.name }}</span>
            <span v-if="m.presentation" class="text-muted-foreground"> · {{ m.presentation }}</span>
            <span v-if="m.category" class="block text-[11px] text-muted-foreground">{{ m.category }}</span>
          </span>
          <!-- La existencia se muestra donde el catálogo la trae: elegir un insumo agotado en
               quirófano es un descubrimiento caro. -->
          <span v-if="m.stock !== undefined && m.stock !== null"
                class="shrink-0 text-[11px] tabular-nums"
                :class="Number(m.stock) > 0 ? 'text-muted-foreground' : 'font-medium text-rose-600'">
            {{ Number(m.stock) > 0 ? `${m.stock} en existencia` : 'sin existencia' }}
          </span>
        </button>

        <p v-if="!visibles.length" class="px-3 py-4 text-center text-sm text-muted-foreground">
          Ningún insumo coincide con esa búsqueda.
        </p>
        <p v-else-if="ocultas" class="border-t border-border px-3 py-2 text-center text-[11px] text-muted-foreground">
          y {{ ocultas }} más — escribe para acotar
        </p>
      </div>
    </div>
  </div>
</template>
