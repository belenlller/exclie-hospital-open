<template>
  <Head title="Solicitud recibida" />
  <div class="font-sans min-h-screen lg:grid lg:grid-cols-[1.1fr_1fr]">
    <AuthBrandPanel />
    <div class="flex items-center justify-center bg-[#f8fafc] px-4 py-12">
      <div class="w-full max-w-md cr-rise">
        <div class="mb-5 flex h-12 w-12 items-center justify-center rounded-full bg-emerald-100">
          <CheckCircle2 class="h-6 w-6 text-emerald-700" />
        </div>
        <h1 class="font-display text-2xl font-bold tracking-tight text-slate-900">Recibimos tu solicitud</h1>
        <p class="mt-2 text-sm text-slate-600">
          Tu folio es <span class="font-mono font-semibold text-slate-900">#{{ folio }}</span>. Anótalo.
        </p>
        <p class="mt-3 text-sm text-slate-600">
          Administración de {{ clinica }} va a revisar tus documentos. Cuando la solicitud se
          apruebe quedarás en el catálogo del sistema; el acceso con usuario y contraseña se
          entrega aparte, directamente de la clínica.
        </p>
        <p class="mt-6 text-xs text-slate-500">
          <Link href="/login" class="font-medium text-teal-700 hover:text-teal-800">Volver al inicio</Link>
        </p>
      </div>
    </div>
  </div>
</template>

<script setup>
import { Head, Link } from '@inertiajs/vue3';
import { CheckCircle2 } from 'lucide-vue-next';
import AuthBrandPanel from '@/Components/AuthBrandPanel.vue';

defineProps({
  clinica: { type: String, default: '' },
  folio: { type: [Number, String], default: 0 },
});
</script>
