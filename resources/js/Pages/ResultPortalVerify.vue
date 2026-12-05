<script setup>
import { ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import { ShieldCheck, Stethoscope } from 'lucide-vue-next';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';

defineProps({
  clinic: { type: Object, default: () => ({ name: '' }) }, error: String });

const birthDate = ref('');
const submitting = ref(false);

function submit() {
  if (!birthDate.value) return;
  submitting.value = true;
  router.post('/resultados/verificar', { birth_date: birthDate.value }, {
    onFinish: () => { submitting.value = false; },
  });
}
</script>

<template>
  <Head title="Verifica tu identidad">
    <meta name="robots" content="noindex, nofollow" />
  </Head>

  <div class="font-sans flex min-h-screen flex-col items-center justify-center bg-background px-4 text-foreground">
    <div class="w-full max-w-md">
      <div class="mb-6 flex items-center gap-3">
        <div class="flex h-10 w-10 items-center justify-center rounded-md bg-teal-600/10">
          <Stethoscope class="h-5 w-5 text-teal-600" />
        </div>
        <div class="leading-tight">
          <!-- Marca desde `ClinicIdentity`, la misma fuente que el membrete de los impresos.
             Al portar esta pantalla venía quemado el nombre del consultorio de origen. -->
          <p class="text-sm font-semibold">{{ clinic.name }}</p>
          <p class="text-xs text-muted-foreground">Portal de pacientes</p>
        </div>
      </div>

      <div class="rounded-xl border border-border bg-card p-6 shadow-sm">
        <div class="mb-4 flex items-center gap-2">
          <ShieldCheck class="h-5 w-5 text-teal-600" />
          <h1 class="text-base font-semibold">Verifica tu identidad</h1>
        </div>
        <p class="mb-5 text-sm text-muted-foreground">
          Por tu seguridad, confirma tu <strong>fecha de nacimiento</strong> para ver tu expediente.
        </p>

        <form class="space-y-4" @submit.prevent="submit">
          <div class="space-y-1.5">
            <Label>Fecha de nacimiento</Label>
            <Input v-model="birthDate" type="date" required />
          </div>

          <p v-if="error" class="text-sm text-rose-600">{{ error }}</p>

          <Button type="submit" class="w-full" :disabled="!birthDate || submitting">
            <ShieldCheck class="mr-1.5 h-4 w-4" />
            {{ submitting ? 'Verificando…' : 'Continuar' }}
          </Button>
        </form>
      </div>

      <p class="mt-4 text-center text-xs text-muted-foreground">
        ¿Problemas para entrar? Solicita un enlace nuevo desde el
        <a href="/resultados" class="font-medium text-teal-600 hover:underline">portal de resultados</a>.
      </p>
    </div>
  </div>
</template>
