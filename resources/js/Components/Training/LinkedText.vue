<script setup>
// Texto de manual con las direcciones http(s) convertidas en enlaces. Sin v-html: el texto se parte en trozos y
// solo los que son URL se pintan como <a>, así un «<» pegado en un paso nunca se interpreta.
import { computed } from 'vue';

const props = defineProps({ text: { type: String, default: '' } });
const URL_RE = /(https?:\/\/[^\s<>()«»"]+[^\s<>()«»".,;:])/g;
const parts = computed(() => (props.text || '').split(URL_RE).map((t, i) => ({ t, url: i % 2 === 1 })));
</script>

<template>
  <span><template v-for="(p, i) in parts" :key="i"><a v-if="p.url" :href="p.t" target="_blank" rel="noopener" class="break-all font-medium text-primary underline underline-offset-2">{{ p.t }}</a><template v-else>{{ p.t }}</template></template></span>
</template>
