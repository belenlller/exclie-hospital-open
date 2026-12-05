<script setup>
import { router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { ClipboardList, ExternalLink } from 'lucide-vue-next';

const props = defineProps({
  registros: { type: Array, default: () => [] },
  status: { type: String, default: 'enviado' },
  estados: { type: Array, default: () => [] },
});

const filtrar = (s) => router.get('/pre-registros', { status: s }, { preserveState: true });
const abrir = (id) => router.get(`/pre-registros/${id}`);
const enlacePortal = `${window.location.origin}/portal/registro`;
</script>

<template>
  <AppLayout>
    <div class="space-y-5 p-4 sm:p-6">
      <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 class="flex items-center gap-2 text-xl font-semibold text-foreground">
            <ClipboardList class="h-5 w-5 text-primary" /> Pre-registros de pacientes
          </h1>
          <p class="text-sm text-muted-foreground">
            Lo que los pacientes llenan solos en el portal. Revísalo y ábrele expediente, o únelo al que ya tenga.
          </p>
        </div>
        <div class="flex flex-wrap gap-2">
          <Button variant="secondary" @click="router.get('/patients')">Pacientes</Button>
          <Button as="a" :href="enlacePortal" target="_blank" rel="noopener" variant="ghost">
            <ExternalLink class="h-4 w-4" /> Portal del paciente
          </Button>
        </div>
      </div>

      <p class="rounded-md border border-border bg-muted/30 px-3 py-2 text-xs text-muted-foreground">
        Enlace para mandar al paciente (WhatsApp, correo o un QR en recepción):
        <span class="font-mono text-foreground">{{ enlacePortal }}</span>
      </p>

      <div class="flex flex-wrap gap-2">
        <button v-for="e in estados" :key="e.value" type="button"
                class="rounded-md border px-3 py-1.5 text-xs font-medium transition"
                :class="status === e.value ? 'border-primary bg-primary/10 text-primary' : 'border-border text-muted-foreground hover:bg-muted'"
                @click="filtrar(e.value)">
          {{ e.label }} <span class="ml-1 rounded-full bg-muted px-1.5">{{ e.count }}</span>
        </button>
      </div>

      <Card>
        <CardContent class="p-0">
          <div class="overflow-x-auto">
            <table class="w-full text-sm">
              <thead class="bg-muted/40 text-left text-xs text-muted-foreground">
                <tr>
                  <th class="px-4 py-2 font-medium">Paciente</th>
                  <th class="px-4 py-2 font-medium">Nacimiento</th>
                  <th class="px-4 py-2 font-medium">Teléfono</th>
                  <th class="px-4 py-2 font-medium">Estudios</th>
                  <th class="px-4 py-2 font-medium">{{ status === 'borrador' ? 'Última edición' : 'Enviado' }}</th>
                  <th class="px-4 py-2 font-medium">Expediente</th>
                </tr>
              </thead>
              <tbody>
                <tr v-if="!registros.length">
                  <td colspan="6" class="px-4 py-8 text-center text-muted-foreground">No hay pre-registros en este estado.</td>
                </tr>
                <tr v-for="r in registros" :key="r.id" class="cursor-pointer border-t border-border hover:bg-muted/30" @click="abrir(r.id)">
                  <td class="px-4 py-2.5">
                    <p class="font-medium text-foreground">{{ r.nombre }}</p>
                    <p class="text-xs text-muted-foreground">{{ r.correo }}</p>
                  </td>
                  <td class="px-4 py-2.5">{{ r.nacimiento || '—' }}</td>
                  <td class="px-4 py-2.5">{{ r.telefono || '—' }}</td>
                  <td class="px-4 py-2.5">{{ r.archivos }}</td>
                  <td class="px-4 py-2.5">{{ status === 'borrador' ? r.actualizado : (r.enviado || '—') }}</td>
                  <td class="px-4 py-2.5">{{ r.expediente ? `#${r.expediente}` : '—' }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </CardContent>
      </Card>
    </div>
  </AppLayout>
</template>
