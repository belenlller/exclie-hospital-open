<template>
  <Head :title="titulo" />
  <div class="font-sans min-h-screen bg-[#f8fafc]">
    <div class="mx-auto max-w-3xl px-4 py-10">
      <!-- Logo del cliente solo fuera del demo Exclie (hideBranding); el nombre es dato. -->
      <BrandLogo v-if="!hideBranding" class="mb-6 h-12 w-auto object-contain" text-class="mb-6 block text-2xl text-foreground" />
      <p v-else class="text-lg font-semibold text-slate-900">{{ clinica || $page.props.brand?.product }}</p>
      <h1 class="font-display text-2xl font-bold tracking-tight text-slate-900">{{ titulo }}</h1>
      <p v-if="version" class="mt-1 text-xs text-slate-500">Versión {{ version }} · {{ clinica }}</p>
      <div class="mt-6 whitespace-pre-line rounded-lg border border-slate-200 bg-white p-5 text-sm leading-relaxed text-slate-700">
        {{ contenido || 'El aviso de privacidad está disponible en recepción.' }}
      </div>
    </div>
  </div>
</template>

<script setup>
import BrandLogo from '@/Components/BrandLogo.vue';
import { computed } from 'vue';
import { Head, usePage } from '@inertiajs/vue3';

// con el demo Exclie (DEMO_HIDE_BRANDING) no se sirve el logo del cliente.
const hideBranding = computed(() => usePage().props.settings?.demo_hide_branding === true);

defineProps({
  clinica: { type: String, default: '' },
  titulo: { type: String, default: 'Aviso de privacidad' },
  contenido: { type: String, default: '' },
  version: { type: [Number, String, null], default: null },
});
</script>
