<script setup>
import { router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/ui/table';
import { ClipboardCheck } from 'lucide-vue-next';

const props = defineProps({
  solicitudes: { type: Array, default: () => [] },
  estado: { type: String, default: 'pendiente' },
  estados: { type: Array, default: () => [] },
  conteos: { type: Object, default: () => ({}) },
});

const cambiarEstado = (e) => router.get('/medicos/solicitudes', { estado: e }, { preserveState: true });
const tono = (s) => ({ pendiente: 'amber', aprobada: 'emerald', rechazada: 'rose' }[s] || 'neutral');
</script>

<template>
  <AppLayout>
    <div class="space-y-5 p-4 sm:p-6">
      <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 class="flex items-center gap-2 text-xl font-semibold text-foreground">
            <ClipboardCheck class="h-5 w-5" /> Solicitudes de credencialización
          </h1>
          <p class="text-sm text-muted-foreground">
            Lo que entra por el botón «Registro» del inicio. Nada aparece en el catálogo hasta
            que alguien de administración lo apruebe aquí.
          </p>
        </div>
        <Button variant="ghost" @click="router.get('/medicos')">← Médicos</Button>
      </div>

      <div class="flex flex-wrap gap-2">
        <button v-for="e in estados" :key="e.value" type="button"
          class="rounded-md border px-3 py-1.5 text-sm transition-colors"
          :class="estado === e.value ? 'border-primary bg-primary/10 font-medium text-foreground' : 'border-border text-muted-foreground hover:bg-muted/40'"
          @click="cambiarEstado(e.value)">
          {{ e.label }} · {{ conteos[e.value] ?? 0 }}
        </button>
      </div>

      <Card>
        <CardContent class="p-0">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Folio</TableHead>
                <TableHead>Nombre</TableHead>
                <TableHead>Puesto</TableHead>
                <TableHead>Especialidad</TableHead>
                <TableHead>Cédula federal</TableHead>
                <TableHead class="text-center">Docs</TableHead>
                <TableHead>Recibida</TableHead>
                <TableHead></TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              <TableRow v-for="s in solicitudes" :key="s.id" class="cursor-pointer" @click="router.get(`/medicos/solicitudes/${s.id}`)">
                <TableCell class="font-mono text-xs tabular-nums">#{{ s.id }}</TableCell>
                <TableCell class="font-medium text-foreground">{{ s.name }}<span class="block text-xs text-muted-foreground">{{ s.email }}</span></TableCell>
                <TableCell><Badge tone="neutral">{{ s.kind_label }}</Badge></TableCell>
                <TableCell class="text-sm">{{ s.specialty || '—' }}</TableCell>
                <TableCell class="font-mono text-xs">{{ s.cedula_federal || '—' }}</TableCell>
                <TableCell class="text-center text-sm tabular-nums">{{ s.documents_count }}</TableCell>
                <TableCell class="text-xs text-muted-foreground">{{ s.submitted_at }}</TableCell>
                <TableCell><Badge :tone="tono(s.status)">{{ s.status_label }}</Badge></TableCell>
              </TableRow>
              <TableRow v-if="!solicitudes.length">
                <TableCell colspan="8" class="py-10 text-center text-sm text-muted-foreground">
                  No hay solicitudes en este estado.
                </TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </CardContent>
      </Card>
    </div>
  </AppLayout>
</template>
