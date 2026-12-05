<script setup>
import { computed, ref } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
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
import { Plus, Trash2 } from 'lucide-vue-next';

defineProps({
  empleados: { type: Array, default: () => [] },
  tipos: { type: Array, default: () => [] },
  incidencias: { type: Array, default: () => [] },
  branches: { type: Array, default: () => [] },
  branchLocked: { type: Boolean, default: false },
});

const page = usePage();
// Quién puede deshacer. El candado de verdad es `cap:menu.personal,eliminar` en la ruta;
// esto sólo evita ofrecer un botón que el servidor va a rechazar.
const puedeBorrar = computed(() => page.props.auth?.caps?.['menu.personal']?.eliminar === true);

const modal = ref(false);
const guardando = ref(false);
// Confirmación DENTRO de la app, no un `confirm()` del navegador: borrar una incidencia
// reescribe la asistencia de esos días y el aviso tiene que decir eso, no «¿Está seguro?».
const porBorrar = ref(null);
const borrando = ref(false);
const hoy = new Date().toISOString().slice(0, 10);
const vacio = () => ({ employee_id: '', type_id: '', desde: hoy, hasta: hoy, folio: '', notas: '' });
const form = ref(vacio());

const abrir = () => { form.value = vacio(); modal.value = true; };
const guardar = () => {
  guardando.value = true;
  router.post('/personal/incidencias', form.value, {
    preserveScroll: true,
    onSuccess: () => { modal.value = false; },
    onFinish: () => { guardando.value = false; },
  });
};

const borrar = () => {
  if (!porBorrar.value) return;
  borrando.value = true;
  router.delete(`/personal/incidencias/${porBorrar.value.id}`, {
    preserveScroll: true,
    onSuccess: () => { porBorrar.value = null; },
    onFinish: () => { borrando.value = false; },
  });
};
</script>

<template>
  <AppLayout>
    <div class="space-y-5 p-4 sm:p-6">
      <PersonalTabs actual="incidencias" />

      <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 class="text-xl font-semibold text-foreground">Incidencias</h1>
          <p class="text-sm text-muted-foreground">
            Vacaciones, incapacidades y permisos. La incidencia MANDA sobre la falta: los días
            del rango se recalculan al guardarla.
          </p>
        </div>
        <Button :disabled="!tipos.length" @click="abrir"><Plus class="h-4 w-4" /> Registrar</Button>
      </div>

      <Card>
        <CardContent class="p-0">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Empleado</TableHead>
                <TableHead>Tipo</TableHead>
                <TableHead class="text-center">Desde</TableHead>
                <TableHead class="text-center">Hasta</TableHead>
                <TableHead class="text-center">Folio</TableHead>
                <TableHead>Notas</TableHead>
                <TableHead v-if="puedeBorrar" class="text-center">Acciones</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              <TableRow v-for="i in incidencias" :key="i.id">
                <TableCell class="font-medium text-foreground">{{ i.employee?.nombre }}</TableCell>
                <TableCell>
                  <Badge :tone="i.type?.pagada ? 'emerald' : 'neutral'">{{ i.type?.nombre }}</Badge>
                </TableCell>
                <TableCell class="text-center text-sm tabular-nums">{{ (i.desde ?? '').slice(0, 10) }}</TableCell>
                <TableCell class="text-center text-sm tabular-nums">{{ (i.hasta ?? '').slice(0, 10) }}</TableCell>
                <TableCell class="text-center text-sm">{{ i.folio || '—' }}</TableCell>
                <TableCell class="text-sm text-muted-foreground">{{ i.notas || '—' }}</TableCell>
                <TableCell v-if="puedeBorrar" class="text-center">
                  <Button variant="ghost" size="sm" :title="`Borrar la incidencia de ${i.employee?.nombre}`" @click="porBorrar = i">
                    <Trash2 class="h-4 w-4 text-destructive" />
                  </Button>
                </TableCell>
              </TableRow>
              <TableRow v-if="!incidencias.length">
                <TableCell :colspan="puedeBorrar ? 7 : 6" class="py-10 text-center text-sm text-muted-foreground">
                  Sin incidencias registradas.
                </TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </CardContent>
      </Card>
    </div>

    <Dialog :open="!!porBorrar" title="Borrar incidencia" @update:open="v => { if (!v) porBorrar = null; }">
      <div class="space-y-4 p-5">
        <h2 class="text-base font-semibold text-foreground">¿Borrar esta incidencia?</h2>
        <p class="text-sm text-muted-foreground">
          <span class="font-medium text-foreground">{{ porBorrar?.employee?.nombre }}</span> —
          {{ porBorrar?.type?.nombre }}, del {{ (porBorrar?.desde ?? '').slice(0, 10) }}
          al {{ (porBorrar?.hasta ?? '').slice(0, 10) }}.
        </p>
        <p class="text-sm text-muted-foreground">
          Esos días dejan de contar como ausencia justificada y se vuelven a calcular con las
          marcas del checador, así que algunos pueden quedar como falta. La incidencia queda
          escrita completa en la bitácora antes de borrarse.
        </p>
        <div class="flex justify-end gap-2">
          <Button variant="ghost" @click="porBorrar = null">Cancelar</Button>
          <Button variant="destructive" :disabled="borrando" @click="borrar">Borrar</Button>
        </div>
      </div>
    </Dialog>

    <Dialog v-model:open="modal" title="Registrar incidencia">
      <div class="space-y-4 p-5">
        <h2 class="text-base font-semibold text-foreground">Nueva incidencia</h2>
        <div class="space-y-1.5">
          <Label>Empleado</Label>
          <Select v-model="form.employee_id">
            <option value="">Seleccione…</option>
            <option v-for="e in empleados" :key="e.id" :value="e.id">{{ e.nombre }} — {{ e.puesto }}</option>
          </Select>
        </div>
        <div class="space-y-1.5">
          <Label>Tipo</Label>
          <Select v-model="form.type_id">
            <option value="">Seleccione…</option>
            <option v-for="t in tipos" :key="t.id" :value="t.id">{{ t.nombre }}</option>
          </Select>
        </div>
        <div class="grid grid-cols-2 gap-3">
          <div class="space-y-1.5"><Label>Desde</Label><Input v-model="form.desde" type="date" /></div>
          <div class="space-y-1.5"><Label>Hasta</Label><Input v-model="form.hasta" type="date" /></div>
        </div>
        <div class="space-y-1.5">
          <Label>Folio (p. ej. incapacidad IMSS)</Label>
          <Input v-model="form.folio" maxlength="40" />
        </div>
        <div class="space-y-1.5">
          <Label>Notas</Label>
          <Input v-model="form.notas" maxlength="200" />
        </div>
        <div class="flex justify-end gap-2">
          <Button variant="ghost" @click="modal = false">Cancelar</Button>
          <Button :disabled="guardando || !form.employee_id || !form.type_id" @click="guardar">Guardar</Button>
        </div>
      </div>
    </Dialog>
  </AppLayout>
</template>
