<script setup>
import { cn } from '@/lib/utils';
import { ChevronDown } from 'lucide-vue-next';

// Select nativo estilizado (DESIGN-SYSTEM §7). Nativo = 100% operable con teclado
// (flechas, escritura, Enter), sin dependencias extra. Foco con ring teal.
const props = defineProps({
  modelValue: { type: [String, Number, Boolean, null], default: null },
  class: { type: null, default: '' },
});
const emit = defineEmits(['update:modelValue']);

/**
 * Emite el valor CON SU TIPO, no la cadena del DOM.
 *
 * `event.target.value` de un `<select>` nativo es SIEMPRE una cadena, aunque la opción se haya
 * escrito `<option :value="c.id">` con un número. Quien recibía el evento comparaba
 * `find(c => c.id === id)` —estricto— y `"1" === 1` es falso: el selector se veía elegido y la
 * pantalla se comportaba como si nadie hubiera elegido nada. Así se perdía la clasificación de
 * insumos (sin subcategoría no hay fracción COFEPRIS, sin fracción no hay libro de
 * controlados ni receta controlada).
 *
 * Vue guarda el valor original en `_value` de la opción cuando no es una cadena; de ahí se lee.
 * Si no existe (opción con value literal de texto), se cae a la cadena, que es lo correcto.
 */
const onChange = (event) => {
  const option = event.target.selectedOptions?.[0];
  emit('update:modelValue', option && '_value' in option ? option._value : event.target.value);
};
</script>

<template>
  <div class="relative">
    <select
      :value="modelValue"
      @change="onChange"
      :class="cn(
        'h-9 w-full appearance-none rounded-md border border-input bg-card pl-3 pr-9 text-sm text-foreground',
        'transition-colors duration-150 ease-out focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
        'disabled:cursor-not-allowed disabled:opacity-50',
        props.class,
      )"
    >
      <slot />
    </select>
    <ChevronDown class="pointer-events-none absolute right-2.5 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
  </div>
</template>
