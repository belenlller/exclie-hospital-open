<script setup>
import { router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PersonalTabs from '@/Components/Personal/PersonalTabs.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/ui/table';
import { AlertTriangle } from 'lucide-vue-next';

defineProps({
  fecha: { type: String, required: true },
  filas: { type: Array, default: () => [] },
  branches: { type: Array, default: () => [] },
  branchLocked: { type: Boolean, default: false },
});

const irAFecha = (f) => router.get('/personal/semana', { fecha: f }, { preserveState: true, replace: true });
const hhmm = (min) => (min ? `${Math.floor(min / 60)}:${String(min % 60).padStart(2, '0')}` : '—');
</script>

<template>
  <AppLayout>
    <div class="space-y-5 p-4 sm:p-6">
      <PersonalTabs actual="semana" />

      <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 class="text-xl font-semibold text-foreground">Horas de la semana</h1>
          <p class="text-sm text-muted-foreground">
            El tope semanal se lee POR AÑO del calendario de la reforma (LFT, DOF 3-mar-2026).
            El excedente de las 12 h extra no es solo más caro: es una infracción.
          </p>
        </div>
        <div class="space-y-1.5">
          <Label class="text-xs">Semana de</Label>
          <Input :model-value="fecha" type="date" @update:modelValue="irAFecha" />
        </div>
      </div>

      <Card>
        <CardContent class="p-0">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Empleado</TableHead>
                <TableHead class="text-center">Ordinarias</TableHead>
                <TableHead class="text-center">Extra</TableHead>
                <TableHead class="text-center">Al doble</TableHead>
                <TableHead class="text-center">Al triple</TableHead>
                <TableHead class="text-center">Tope del año</TableHead>
                <TableHead>Cumplimiento</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              <TableRow v-for="f in filas" :key="f.empleado.id">
                <TableCell>
                  <div class="font-medium text-foreground">{{ f.empleado.nombre }}</div>
                  <div class="text-[11px] text-muted-foreground">{{ f.empleado.puesto }}</div>
                </TableCell>
                <TableCell class="text-center font-mono tabular-nums">{{ hhmm(f.resumen.minutos_ordinarios) }}</TableCell>
                <TableCell class="text-center font-mono tabular-nums">{{ hhmm(f.resumen.minutos_extra) }}</TableCell>
                <TableCell class="text-center font-mono tabular-nums">{{ hhmm(f.resumen.extra_dobles_min) }}</TableCell>
                <TableCell class="text-center font-mono tabular-nums" :class="f.resumen.extra_triples_min ? 'font-semibold text-rose-600' : ''">
                  {{ hhmm(f.resumen.extra_triples_min) }}
                </TableCell>
                <TableCell class="text-center text-sm tabular-nums">{{ f.resumen.tope_semanal_horas }} h</TableCell>
                <TableCell>
                  <Badge :tone="f.resumen.cumple ? 'emerald' : 'rose'">
                    {{ f.resumen.cumple ? 'Dentro de la ley' : 'INFRACCIÓN' }}
                  </Badge>
                  <ul v-if="f.resumen.alertas.length" class="mt-1 space-y-0.5">
                    <li v-for="(a, i) in f.resumen.alertas" :key="i" class="flex items-start gap-1 text-[11px] text-rose-600">
                      <AlertTriangle class="mt-0.5 h-3 w-3 shrink-0" /> {{ a }}
                    </li>
                  </ul>
                </TableCell>
              </TableRow>
              <TableRow v-if="!filas.length">
                <TableCell colspan="7" class="py-10 text-center text-sm text-muted-foreground">
                  No hay personal vigente en esta unidad.
                </TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </CardContent>
      </Card>
    </div>
  </AppLayout>
</template>
