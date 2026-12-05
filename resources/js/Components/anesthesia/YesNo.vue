<script setup>
// Casilla Sí/No del formato en papel. Tres estados: sin marcar (null), «si», «no».
// Volver a pulsar la opción marcada la desmarca.
const props = defineProps({
  modelValue: { type: String, default: null },
  disabled: { type: Boolean, default: false },
});
const emit = defineEmits(['update:modelValue']);
const pick = (v) => emit('update:modelValue', props.modelValue === v ? null : v);
</script>

<template>
  <span class="inline-flex overflow-hidden rounded-md border border-border text-xs">
    <button
      v-for="opt in [['si', 'Sí'], ['no', 'No']]"
      :key="opt[0]"
      type="button"
      :disabled="disabled"
      class="px-2 py-0.5 transition-colors disabled:cursor-not-allowed"
      :class="modelValue === opt[0]
        ? (opt[0] === 'si' ? 'bg-teal-600 text-white' : 'bg-slate-600 text-white')
        : 'bg-background text-muted-foreground hover:bg-muted'"
      @click="pick(opt[0])"
    >{{ opt[1] }}</button>
  </span>
</template>
