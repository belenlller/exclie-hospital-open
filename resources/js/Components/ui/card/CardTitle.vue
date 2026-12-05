<script setup>
import { cn } from '@/lib/utils';
const props = defineProps({ class: { type: null, default: '' } });
</script>

<template>
  <h3 :class="cn('font-display text-[15px] font-bold tracking-tight text-foreground', props.class)">
    <slot />
  </h3>
</template>
