<script setup>
import { ref } from 'vue';
import { router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PersonalTabs from '@/Components/Personal/PersonalTabs.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Dialog } from '@/Components/ui/dialog';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/ui/table';
import { Tablet, Printer } from 'lucide-vue-next';

const props = defineProps({
  fecha: { type: String, required: true },
  filas: { type: Array, default: () => [] },
  branches: { type: Array, default: () => [] },
  branchLocked: { type: Boolean, default: false },
  tolerancia_min: { type: Number, default: 10 },
});

const modal = ref(false);
const guardando = ref(false);
const empleado = ref(null);
const correccion = ref({ occurred_at: '', direction: 'in', motivo: '' });

const irAFecha = (f) => router.get('/personal/asistencia', { fecha: f }, { preserveState: true, replace: true });

const conteo = (status) => props.filas.filter((f) => f.dia?.status === status).length;

const ETIQUETAS = {
  ok: 'Completa', retardo: 'Retardo', falta: 'Falta',
  incompleto: 'Sin salida', incidencia: 'Incidencia', descanso: 'Descanso',
  // Estados de un día que TODAVÍA NO TERMINA: antes se marcaban «Falta» desde la mañana,
  // incluso en fechas futuras. Una falta se declara al cerrar el turno.
  pendiente: 'Sin checar aún', presente: 'En turno',
};
// Tonos del Badge de la casa (no hay `violet` en este repo: la incidencia va en teal).
const TONOS = {
  ok: 'emerald', retardo: 'amber', falta: 'rose',
  incompleto: 'sky', incidencia: 'teal', descanso: 'neutral',
  pendiente: 'neutral', presente: 'sky',
};
const etiqueta = (dia) => ETIQUETAS[dia?.status] ?? 'Sin datos';
const tono = (status) => TONOS[status] ?? 'neutral';

const hhmm = (min) => (min ? `${Math.floor(min / 60)}:${String(min % 60).padStart(2, '0')}` : '—');

const abrirCorreccion = (e) => {
  empleado.value = e;
  correccion.value = { occurred_at: `${props.fecha}T09:00`, direction: 'in', motivo: '' };
  modal.value = true;
};

const guardarCorreccion = () => {
  guardando.value = true;
  router.post(`/personal/empleados/${empleado.value.id}/checada`, {
    ...correccion.value,
    occurred_at: correccion.value.occurred_at.replace('T', ' '),
  }, {
    preserveScroll: true,
    onSuccess: () => { modal.value = false; },
    onFinish: () => { guardando.value = false; },
  });
};

// El registro del art. 132 arranca precargado con el mes corriente.
const inicioDeMes = props.fecha.slice(0, 8) + '01';
</script>

<template>
  <AppLayout>
    <div class="space-y-5 p-4 sm:p-6">
      <PersonalTabs actual="asistencia" />

      <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 class="text-xl font-semibold text-foreground">Asistencia del día</h1>
          <p class="text-sm text-muted-foreground">
            Tolerancia de retardo: {{ tolerancia_min }} min. El día se recalcula desde las
            checadas al abrir esta pantalla.
          </p>
        </div>
        <div class="flex flex-wrap items-end gap-2">
          <div class="space-y-1.5">
            <Label class="text-xs">Fecha</Label>
            <Input :model-value="fecha" type="date" @update:modelValue="irAFecha" />
          </div>
          <a :href="`/personal/registro-jornada?desde=${inicioDeMes}&hasta=${fecha}`" target="_blank">
            <Button variant="secondary"><Printer class="h-4 w-4" /> Registro art. 132</Button>
          </a>
          <!-- El kiosco vive en OTRA computadora (la tablet del mostrador): se abre aparte. -->
          <a href="/checador" target="_blank">
            <Button variant="secondary"><Tablet class="h-4 w-4" /> Abrir checador</Button>
          </a>
        </div>
      </div>

      <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
        <Card><CardContent class="p-4">
          <p class="text-[11px] uppercase tracking-wide text-muted-foreground">Presentes</p>
          <p class="mt-1 text-2xl font-semibold text-emerald-600">{{ conteo('ok') + conteo('retardo') + conteo('incompleto') + conteo('presente') }}</p>
        </CardContent></Card>
        <Card><CardContent class="p-4">
          <p class="text-[11px] uppercase tracking-wide text-muted-foreground">Retardos</p>
          <p class="mt-1 text-2xl font-semibold text-amber-600">{{ conteo('retardo') }}</p>
        </CardContent></Card>
        <Card><CardContent class="p-4">
          <p class="text-[11px] uppercase tracking-wide text-muted-foreground">Faltas</p>
          <p class="mt-1 text-2xl font-semibold text-rose-600">{{ conteo('falta') }}</p>
        </CardContent></Card>
        <Card><CardContent class="p-4">
          <p class="text-[11px] uppercase tracking-wide text-muted-foreground">Sin salida</p>
          <p class="mt-1 text-2xl font-semibold text-sky-600">{{ conteo('incompleto') }}</p>
        </CardContent></Card>
      </div>

      <Card>
        <CardContent class="p-0">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Empleado</TableHead>
                <TableHead class="text-center">Entrada</TableHead>
                <TableHead class="text-center">Salida</TableHead>
                <TableHead class="text-center">Trabajado</TableHead>
                <TableHead class="text-center">Extra</TableHead>
                <TableHead class="text-center">Estado</TableHead>
                <TableHead class="text-right">Acciones</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              <TableRow v-for="f in filas" :key="f.empleado.id">
                <TableCell>
                  <div class="font-medium text-foreground">{{ f.empleado.nombre }}</div>
                  <div class="text-[11px] text-muted-foreground">{{ f.empleado.puesto }}</div>
                </TableCell>
                <!-- Horas ya formateadas en el SERVIDOR (H:i en la zona de la app). -->
                <TableCell class="text-center font-mono tabular-nums">{{ f.entrada_hora ?? '—' }}</TableCell>
                <TableCell class="text-center font-mono tabular-nums">{{ f.salida_hora ?? '—' }}</TableCell>
                <TableCell class="text-center font-mono tabular-nums">{{ hhmm(f.dia?.minutos_trabajados) }}</TableCell>
                <TableCell class="text-center font-mono tabular-nums" :class="f.dia?.minutos_extra ? 'text-amber-600' : ''">
                  {{ f.dia?.minutos_extra ? hhmm(f.dia.minutos_extra) : '—' }}
                </TableCell>
                <TableCell class="text-center">
                  <Badge :tone="tono(f.dia?.status)">{{ etiqueta(f.dia) }}</Badge>
                  <div v-if="f.dia?.retardo_min" class="mt-1 text-[11px] text-amber-600">+{{ f.dia.retardo_min }} min</div>
                </TableCell>
                <TableCell class="text-right">
                  <Button variant="ghost" size="sm" @click="abrirCorreccion(f.empleado)">Corregir</Button>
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

    <Dialog v-model:open="modal" title="Corregir checada">
      <div class="space-y-4 p-5">
        <h2 class="text-base font-semibold text-foreground">Checada de {{ empleado?.nombre }}</h2>
        <p class="text-sm text-muted-foreground">
          La corrección NO edita la checada original: agrega un evento manual con su motivo y
          queda en bitácora. Eso es lo que la hace defendible ante una inspección.
        </p>
        <div class="space-y-1.5">
          <Label>Momento</Label>
          <Input v-model="correccion.occurred_at" type="datetime-local" />
        </div>
        <div class="space-y-1.5">
          <Label>Dirección</Label>
          <Select v-model="correccion.direction">
            <option value="in">Entrada</option>
            <option value="out">Salida</option>
          </Select>
        </div>
        <div class="space-y-1.5">
          <Label>Motivo (obligatorio)</Label>
          <Input v-model="correccion.motivo" maxlength="160" placeholder="p. ej. Olvidó checar la salida" />
        </div>
        <div class="flex justify-end gap-2">
          <Button variant="ghost" @click="modal = false">Cancelar</Button>
          <Button :disabled="guardando || !correccion.motivo" @click="guardarCorreccion">Registrar</Button>
        </div>
      </div>
    </Dialog>
  </AppLayout>
</template>
