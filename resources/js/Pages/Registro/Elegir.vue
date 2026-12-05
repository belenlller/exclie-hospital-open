<template>
  <Head title="Registro" />
  <div class="font-sans min-h-screen lg:grid lg:grid-cols-[1.1fr_1fr]">
    <AuthBrandPanel />
    <div class="flex items-center justify-center bg-[#f8fafc] px-4 py-12">
      <div class="w-full max-w-md cr-rise">
        <div class="mb-7">
          <h1 class="font-display text-3xl font-bold tracking-tight text-slate-900">Registro</h1>
          <p class="mt-1 text-sm text-slate-500">
            Para formar parte del equipo de {{ clinica }}. Tu solicitud la revisa administración
            antes de aparecer en el sistema.
          </p>
        </div>

        <div class="space-y-3">
          <Link v-for="p in puestos" :key="p.kind" :href="`/registro/${p.kind}`"
            class="flex items-center justify-between rounded-lg border border-slate-200 bg-white px-4 py-3 text-left transition-colors hover:border-teal-300 hover:bg-teal-50/40 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
            <span>
              <span class="block text-sm font-semibold text-slate-900">{{ p.label }}</span>
              <span class="block text-xs text-slate-500">{{ descripcion(p.kind) }}</span>
            </span>
            <ArrowRight class="h-4 w-4 text-slate-400" />
          </Link>
        </div>

        <p class="mt-6 text-xs text-slate-500">
          ¿Ya tienes cuenta?
          <Link href="/login" class="font-medium text-teal-700 hover:text-teal-800">Inicia sesión</Link>
        </p>
      </div>
    </div>
  </div>
</template>

<script setup>
import { Head, Link } from '@inertiajs/vue3';
import { ArrowRight } from 'lucide-vue-next';
import AuthBrandPanel from '@/Components/AuthBrandPanel.vue';

defineProps({
  clinica: { type: String, default: '' },
  puestos: { type: Array, default: () => [] },
});

const descripcion = (kind) => ({
  medico: 'Cirujanos y médicos especialistas o generales.',
  anestesiologo: 'Anestesiólogos: mismo expediente que un médico, clasificado en anestesia.',
  enfermeria: 'Enfermería quirúrgica, instrumentista, circulante o de recuperación.',
}[kind] || '');
</script>
