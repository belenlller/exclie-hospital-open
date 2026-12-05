<template>
  <Head title="Mi espacio · Portal del paciente" />
  <!-- Acceso del paciente — misma estética sobria del tablero: marfil, serif,
       aire. Tres caminos: enlace/QR recibido, contraseña de cuenta, o solicitar
       un enlace nuevo al correo. C-1 cerrado: sin login por fecha de nacimiento. -->
  <div class="flex min-h-screen flex-col bg-stone-50 font-sans text-stone-800 antialiased">
    <main class="mx-auto flex w-full max-w-md flex-1 flex-col justify-center px-5 py-12">
      <!-- Marca -->
      <div class="mb-8 text-center">
        <!-- La marca sale de la identidad de la clínica (Configuración → Datos de la empresa),
             la MISMA fuente que el membrete de los impresos. Al portar esta página venía
             quemado el nombre del consultorio de origen y se publicó en una página pública:
             es el defecto de auditoría, y aquí habría sido peor por ser la cara al paciente. -->
        <p class="font-serif text-2xl tracking-tight text-stone-900">{{ clinic.name }}</p>
        <p v-if="clinic.tagline" class="mt-1 text-[11px] uppercase tracking-[0.2em] text-teal-700">{{ clinic.tagline }}</p>
        <h1 class="mt-6 font-serif text-xl text-stone-900">Mi espacio</h1>
        <p class="mt-1 text-sm text-stone-500">Su evolución, sus documentos y sus indicaciones, en privado.</p>
      </div>

      <!-- Avisos -->
      <div v-if="error || $page.props.errors.error"
        class="mb-4 rounded-md border border-rose-200 bg-rose-50 px-4 py-2.5 text-sm text-rose-800" role="alert">
        {{ error || $page.props.errors.error }}
      </div>
      <div v-if="success" class="mb-4 rounded-md border border-teal-200 bg-teal-50 px-4 py-2.5 text-sm text-teal-900" role="status">
        {{ success }}
      </div>
      <div v-if="status" class="mb-4 rounded-md border border-teal-200 bg-teal-50 px-4 py-2.5 text-sm text-teal-900" role="status">
        {{ status }}
      </div>

      <div class="rounded-lg border border-stone-200 bg-white p-6 shadow-sm">
        <!-- ÚNICO camino de acceso: enlace personal que caduca. No hay cuenta con contraseña
             —este sistema no lleva padrón de usuarios paciente— ni «entrar con expediente y
             fecha de nacimiento», que sobre identificadores enumerables no es una credencial.
             La fecha de nacimiento se pide DESPUÉS del enlace, como segunda comprobación. -->
        <div class="mb-5 flex items-center gap-3">
          <div class="h-px flex-1 bg-stone-200"></div>
          <span class="text-xs uppercase tracking-wide text-stone-400">acceso</span>
          <div class="h-px flex-1 bg-stone-200"></div>
        </div>

        <!-- Camino B: enlace o QR recibido -->
        <div class="flex items-start gap-3">
          <QrCode class="mt-0.5 h-4 w-4 shrink-0 text-teal-700" />
          <p class="text-sm leading-relaxed text-stone-500">
            <span class="font-medium text-stone-800">¿Tiene un enlace o código QR?</span>
            Abra el enlace personal que recibió por correo o WhatsApp, o escanee el QR impreso
            en su reporte: le lleva directo, sin contraseñas.
          </p>
        </div>

        <!-- Camino C: solicitar enlace nuevo -->
        <form class="mt-4 space-y-3" @submit.prevent="requestLink">
          <div class="flex items-start gap-3">
            <Mail class="mt-0.5 h-4 w-4 shrink-0 text-teal-700" />
            <p class="text-sm leading-relaxed text-stone-500">
              <span class="font-medium text-stone-800">¿Lo perdió?</span>
              Escriba el correo que registró en el consultorio y le enviamos uno nuevo,
              válido por 7 días.
            </p>
          </div>
          <div class="flex gap-2">
            <Input v-model="form.email" type="email" required autocomplete="email"
              placeholder="su@correo.com" class="border-stone-300 bg-white" />
            <Button type="submit" variant="secondary" :disabled="sending">
              {{ sending ? 'Enviando…' : 'Enviar' }}
            </Button>
          </div>
          <p v-if="$page.props.errors.email" class="text-sm text-rose-600">{{ $page.props.errors.email }}</p>
        </form>
      </div>

      <!-- Cumplimiento -->
      <p class="mt-6 flex items-center justify-center gap-1.5 text-xs text-stone-400">
        <ShieldCheck class="h-3.5 w-3.5 text-teal-700" />
        Acceso cifrado · cada consulta queda auditada (LFPDPPP · NOM-004-SSA3)
      </p>
    </main>
  </div>
</template>

<script setup>
import { ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import { Mail, QrCode, ShieldCheck } from 'lucide-vue-next';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';

defineProps({
  error: String,
  success: String,
  status: String, // respuesta neutra de la solicitud de enlace
  clinic: { type: Object, default: () => ({ name: '', tagline: '' }) },
});

const form = ref({ email: '' });
const sending = ref(false);

function requestLink() {
  sending.value = true;
  router.post('/resultados/solicitar-enlace', form.value, {
    onSuccess: () => { form.value.email = ''; },
    onFinish: () => { sending.value = false; },
  });
}

</script>
