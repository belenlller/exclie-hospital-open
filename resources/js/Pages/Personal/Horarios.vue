<script setup>
import AppLayout from '@/Layouts/AppLayout.vue';
import PersonalTabs from '@/Components/Personal/PersonalTabs.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Badge } from '@/Components/ui/badge';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/ui/table';

defineProps({
  plantillas: { type: Array, default: () => [] },
  dias: { type: Array, default: () => [] },
});

const hhmm = (t) => String(t ?? '').slice(0, 5);
// Turno que cruza medianoche: la salida "menor" que la entrada es del día siguiente.
const cruzaMedianoche = (d) => hhmm(d.salida) <= hhmm(d.entrada);
</script>

<template>
  <AppLayout>
    <div class="space-y-5 p-4 sm:p-6">
      <PersonalTabs actual="horarios" />

      <div>
        <h1 class="text-xl font-semibold text-foreground">Horarios</h1>
        <p class="text-sm text-muted-foreground">
          Plantillas semanales. Se asignan al empleado CON VIGENCIA desde su expediente:
          cambiar de horario abre un registro nuevo y conserva el anterior, para que
          recalcular un mes pasado use el horario que realmente regía entonces.
        </p>
      </div>

      <Card v-for="p in plantillas" :key="p.id">
        <CardContent class="p-0">
          <div class="flex items-center justify-between border-b border-border px-4 py-3">
            <div class="font-medium text-foreground">{{ p.nombre }}</div>
            <Badge :tone="p.activo ? 'emerald' : 'neutral'">{{ p.activo ? 'Activa' : 'Inactiva' }}</Badge>
          </div>
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Día</TableHead>
                <TableHead class="text-center">Entrada</TableHead>
                <TableHead class="text-center">Salida</TableHead>
                <TableHead class="text-center">Descanso</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              <TableRow v-for="d in p.days" :key="d.id">
                <TableCell class="text-sm">{{ dias[d.weekday] ?? d.weekday }}</TableCell>
                <TableCell class="text-center font-mono tabular-nums">{{ hhmm(d.entrada) }}</TableCell>
                <TableCell class="text-center font-mono tabular-nums">
                  {{ hhmm(d.salida) }}
                  <span v-if="cruzaMedianoche(d)" class="ml-1 text-[10px] text-sky-600">(+1 día)</span>
                </TableCell>
                <TableCell class="text-center text-sm">{{ d.descanso_min }} min</TableCell>
              </TableRow>
              <TableRow v-if="!p.days?.length">
                <TableCell colspan="4" class="py-6 text-center text-sm text-muted-foreground">
                  Plantilla sin días definidos.
                </TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </CardContent>
      </Card>

      <Card v-if="!plantillas.length">
        <CardContent class="py-10 text-center text-sm text-muted-foreground">
          No hay plantillas de horario capturadas.
        </CardContent>
      </Card>
    </div>
  </AppLayout>
</template>
