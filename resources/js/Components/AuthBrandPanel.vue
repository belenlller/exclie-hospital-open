<template>
  <!-- Panel de marca de la institución (izquierda, solo desktop):
       navy con el logo en blanco y promesa del HIS. -->
  <div class="relative hidden lg:flex flex-col justify-between overflow-hidden bg-gradient-to-br from-nav to-nav-2 p-14 text-white">
    <div class="pointer-events-none absolute -right-32 -top-32 h-96 w-96 rounded-full bg-white/[0.05] blur-3xl"></div>
    <div class="pointer-events-none absolute -bottom-24 -left-24 h-80 w-80 rounded-full bg-teal-300/[0.10] blur-3xl"></div>

    <!-- Logo grande (oculto en modo demo sin marca) -->
    <div v-if="!hideBranding" class="relative">
      <BrandLogo variant="logo_dark" class="h-32 w-auto object-contain" text-class="text-4xl text-white" />
    </div>
    <div v-else class="relative h-32"></div>

    <!-- Promesa de marca -->
    <div class="relative max-w-md">
      <h2 class="font-display text-[2.4rem] font-bold leading-[1.12] tracking-tight">
        El sistema hospitalario integral.
      </h2>
      <p class="mt-5 text-[15px] leading-relaxed text-white/75">
        <template v-if="institutionName">HIS para {{ institutionName }}: agenda quirúrgica, expediente clínico,
        enfermería, cobro y facturación — en un solo lugar, rápido y ordenado.</template>
        <template v-else>Agenda quirúrgica, expediente clínico, enfermería, cobro y facturación — en un solo lugar, rápido y ordenado.</template>
      </p>
      <ul class="mt-9 space-y-3.5 text-[15px] font-medium">
        <li class="flex items-center gap-3">
          <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-white/15">
            <Check class="h-3.5 w-3.5 text-teal-300" />
          </span>
          AgendaQX y ocupación de quirófano
        </li>
        <li class="flex items-center gap-3">
          <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-white/15">
            <Check class="h-3.5 w-3.5 text-teal-300" />
          </span>
          Expediente, enfermería y notas Qx (NOM-004)
        </li>
        <li class="flex items-center gap-3">
          <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-white/15">
            <Check class="h-3.5 w-3.5 text-teal-300" />
          </span>
          Cobro, caja y facturación CFDI
        </li>
      </ul>
    </div>

    <p v-if="institutionName" class="relative text-xs font-medium text-white/60">© {{ institutionName }}</p>
  </div>
</template>

<script setup>
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { Check } from 'lucide-vue-next';
import BrandLogo from '@/Components/BrandLogo.vue';

const page = usePage();
const hideBranding = computed(() => page.props.settings?.demo_hide_branding === true);
const institutionName = computed(() => page.props.settings?.institution_name || null);
</script>
