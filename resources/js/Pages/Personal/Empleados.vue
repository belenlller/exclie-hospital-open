<script setup>
import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PersonalTabs from '@/Components/Personal/PersonalTabs.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Textarea } from '@/Components/ui/textarea';
import { Dialog } from '@/Components/ui/dialog';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/ui/table';
import { Fingerprint, Plus, Save, UserMinus, CalendarRange } from 'lucide-vue-next';

const props = defineProps({
  empleados: { type: Array, default: () => [] },
  branches: { type: Array, default: () => [] },
  usuarios: { type: Array, default: () => [] },
  plantillas: { type: Array, default: () => [] },
  branchLocked: { type: Boolean, default: false },
});

const modal = ref(false);
const modalBaja = ref(false);
const modalHorario = ref(false);
const guardando = ref(false);
const editando = ref(null);

// El PIN NO llega del servidor (Employee::$hidden): la pantalla solo sabe si existe.
// Por eso el campo arranca vacío también al editar, y vacío significa "no lo toques".
const vacio = () => ({
  branch_id: props.branches[0]?.id ?? null,
  user_id: '', nombre: '', puesto: '', pin: '', pin_quitar: false,
  nss: '', curp: '', rfc: '',
  fecha_ingreso: new Date().toISOString().slice(0, 10),
  fecha_nacimiento: '', notas: '',
});
const form = ref(vacio());
const baja = ref({ fecha_baja: new Date().toISOString().slice(0, 10), motivo_baja: '' });
const horario = ref({ template_id: '', vigente_desde: new Date().toISOString().slice(0, 10) });

const vigentes = computed(() => props.empleados.filter((e) => e.activo && !e.fecha_baja).length);

const abrirAlta = () => { editando.value = null; form.value = vacio(); modal.value = true; };
const abrirEdicion = (e) => {
  editando.value = e;
  form.value = {
    branch_id: e.branch_id, user_id: e.user_id ?? '', nombre: e.nombre, puesto: e.puesto,
    pin: '', pin_quitar: false,
    nss: e.nss ?? '', curp: e.curp ?? '', rfc: e.rfc ?? '',
    fecha_ingreso: (e.fecha_ingreso ?? '').slice(0, 10),
    fecha_nacimiento: (e.fecha_nacimiento ?? '').slice(0, 10),
    notas: e.notas ?? '',
  };
  modal.value = true;
};

const guardar = () => {
  guardando.value = true;
  const payload = { ...form.value, user_id: form.value.user_id || null, pin: form.value.pin || null };
  const done = { preserveScroll: true, onSuccess: () => { modal.value = false; }, onFinish: () => { guardando.value = false; } };
  if (editando.value) router.put(`/personal/empleados/${editando.value.id}`, payload, done);
  else router.post('/personal/empleados', payload, done);
};

const abrirBaja = (e) => { editando.value = e; baja.value.motivo_baja = ''; modalBaja.value = true; };
const confirmarBaja = () => {
  guardando.value = true;
  router.post(`/personal/empleados/${editando.value.id}/baja`, baja.value, {
    preserveScroll: true,
    onSuccess: () => { modalBaja.value = false; },
    onFinish: () => { guardando.value = false; },
  });
};

const abrirHorario = (e) => { editando.value = e; modalHorario.value = true; };
const asignarHorario = () => {
  guardando.value = true;
  router.post(`/personal/empleados/${editando.value.id}/horario`, horario.value, {
    preserveScroll: true,
    onSuccess: () => { modalHorario.value = false; },
    onFinish: () => { guardando.value = false; },
  });
};
</script>

<template>
  <AppLayout>
    <div class="space-y-5 p-4 sm:p-6">
      <PersonalTabs actual="empleados" />

      <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 class="flex items-center gap-2 text-xl font-semibold text-foreground">
            <Fingerprint class="h-5 w-5 text-primary" /> Personal
          </h1>
          <p class="text-sm text-muted-foreground">
            Expediente laboral · {{ vigentes }} vigente(s) de {{ empleados.length }}.
            La baja conserva el expediente: es prueba de jornada.
          </p>
        </div>
        <Button @click="abrirAlta"><Plus class="h-4 w-4" /> Dar de alta</Button>
      </div>

      <Card>
        <CardContent class="p-0">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Empleado</TableHead>
                <TableHead>Puesto</TableHead>
                <TableHead>Unidad</TableHead>
                <TableHead class="text-center">PIN kiosco</TableHead>
                <TableHead class="text-center">Ingreso</TableHead>
                <TableHead class="text-center">Estado</TableHead>
                <TableHead class="text-right">Acciones</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              <TableRow v-for="e in empleados" :key="e.id">
                <TableCell>
                  <div class="font-medium text-foreground">{{ e.nombre }}</div>
                  <div v-if="e.user" class="text-[11px] text-muted-foreground">Cuenta: {{ e.user.name }}</div>
                </TableCell>
                <TableCell class="text-sm">{{ e.puesto }}</TableCell>
                <TableCell class="text-sm text-muted-foreground">{{ e.branch?.name }}</TableCell>
                <!-- El PIN no viaja al navegador; solo se dice si está asignado. -->
                <TableCell class="text-center text-sm">
                  <Badge :tone="e.tiene_pin ? 'teal' : 'neutral'">{{ e.tiene_pin ? 'Asignado' : 'Sin PIN' }}</Badge>
                </TableCell>
                <TableCell class="text-center text-sm tabular-nums">{{ (e.fecha_ingreso ?? '').slice(0, 10) }}</TableCell>
                <TableCell class="text-center">
                  <Badge :tone="e.activo && !e.fecha_baja ? 'emerald' : 'neutral'">
                    {{ e.activo && !e.fecha_baja ? 'Vigente' : 'Baja' }}
                  </Badge>
                </TableCell>
                <TableCell class="text-right">
                  <Button variant="ghost" size="sm" @click="abrirEdicion(e)">Editar</Button>
                  <Button variant="ghost" size="sm" @click="abrirHorario(e)">
                    <CalendarRange class="h-4 w-4" /> Horario
                  </Button>
                  <Button v-if="e.activo && !e.fecha_baja" variant="ghost" size="sm" @click="abrirBaja(e)">
                    <UserMinus class="h-4 w-4" /> Baja
                  </Button>
                </TableCell>
              </TableRow>
              <TableRow v-if="!empleados.length">
                <TableCell colspan="7" class="py-10 text-center text-sm text-muted-foreground">
                  No hay personal capturado en esta unidad.
                </TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </CardContent>
      </Card>
    </div>

    <!-- Alta / edición -->
    <Dialog v-model:open="modal" variant="drawer" title="Expediente laboral">
      <div class="flex-1 space-y-4 overflow-y-auto p-5">
        <h2 class="text-base font-semibold text-foreground">
          {{ editando ? 'Editar expediente' : 'Alta de empleado' }}
        </h2>

        <div class="space-y-1.5">
          <Label>Unidad</Label>
          <Select v-model="form.branch_id" :disabled="branchLocked && !!editando">
            <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
          </Select>
        </div>

        <div class="grid grid-cols-2 gap-3">
          <div class="space-y-1.5 col-span-2">
            <Label>Nombre completo</Label>
            <Input v-model="form.nombre" />
          </div>
          <div class="space-y-1.5">
            <Label>Puesto</Label>
            <Input v-model="form.puesto" />
          </div>
          <div class="space-y-1.5">
            <Label>PIN de kiosco (4 dígitos)</Label>
            <Input
              v-model="form.pin" maxlength="4" inputmode="numeric"
              :disabled="form.pin_quitar"
              :placeholder="editando ? (editando.tiene_pin ? 'Asignado · escriba uno nuevo para cambiarlo' : 'Sin PIN') : ''"
            />
            <label v-if="editando && editando.tiene_pin" class="flex items-center gap-2 text-[11px] text-muted-foreground">
              <input v-model="form.pin_quitar" type="checkbox" class="h-3.5 w-3.5 rounded border-border" />
              Quitar el PIN (dejará de poder checar en el kiosco)
            </label>
            <p v-else-if="editando" class="text-[11px] text-muted-foreground">
              El PIN no se muestra: es la credencial con la que se registra su jornada.
            </p>
          </div>
        </div>

        <div class="space-y-1.5">
          <Label>Cuenta del sistema (opcional)</Label>
          <Select v-model="form.user_id">
            <option value="">Sin cuenta (no usa el sistema)</option>
            <option v-for="u in usuarios" :key="u.id" :value="u.id">{{ u.name }}</option>
          </Select>
          <p class="text-[11px] text-muted-foreground">
            Hay empleados sin login (intendencia, camillería) y usuarios sin relación laboral.
          </p>
        </div>

        <div class="grid grid-cols-2 gap-3">
          <div class="space-y-1.5">
            <Label>Fecha de ingreso</Label>
            <Input v-model="form.fecha_ingreso" type="date" />
          </div>
          <div class="space-y-1.5">
            <Label>Fecha de nacimiento</Label>
            <Input v-model="form.fecha_nacimiento" type="date" />
            <p class="text-[11px] text-muted-foreground">Necesaria para bloquear horas extra a menores (art. 175 LFT).</p>
          </div>
        </div>

        <div class="rounded-md border border-amber-200 bg-amber-50 p-3">
          <p class="mb-2 text-[11px] font-medium text-amber-800">
            Datos personales: mismo trato que la información clínica. No se muestran en listas ni en bitácora.
          </p>
          <div class="grid grid-cols-3 gap-3">
            <div class="space-y-1.5"><Label>NSS</Label><Input v-model="form.nss" maxlength="11" /></div>
            <div class="space-y-1.5"><Label>CURP</Label><Input v-model="form.curp" maxlength="18" /></div>
            <div class="space-y-1.5"><Label>RFC</Label><Input v-model="form.rfc" maxlength="13" /></div>
          </div>
        </div>

        <div class="space-y-1.5">
          <Label>Notas</Label>
          <Textarea v-model="form.notas" rows="2" />
        </div>
      </div>
      <div class="flex justify-end gap-2 border-t border-border p-4">
        <Button variant="ghost" @click="modal = false">Cancelar</Button>
        <Button :disabled="guardando" @click="guardar"><Save class="h-4 w-4" /> Guardar</Button>
      </div>
    </Dialog>

    <!-- Baja lógica -->
    <Dialog v-model:open="modalBaja" title="Baja de empleado">
      <div class="space-y-4 p-5">
        <h2 class="text-base font-semibold text-foreground">Baja de {{ editando?.nombre }}</h2>
        <p class="text-sm text-muted-foreground">
          El expediente NO se borra: su historial de checadas es prueba de jornada y debe
          sobrevivir a la salida de la persona. Lo que sí se retira es su PIN del kiosco.
        </p>
        <div class="space-y-1.5">
          <Label>Fecha de baja</Label>
          <Input v-model="baja.fecha_baja" type="date" />
        </div>
        <div class="space-y-1.5">
          <Label>Motivo</Label>
          <Input v-model="baja.motivo_baja" maxlength="160" />
        </div>
        <div class="flex justify-end gap-2">
          <Button variant="ghost" @click="modalBaja = false">Cancelar</Button>
          <Button :disabled="guardando || !baja.motivo_baja" @click="confirmarBaja">Registrar baja</Button>
        </div>
      </div>
    </Dialog>

    <!-- Asignación de horario con vigencia -->
    <Dialog v-model:open="modalHorario" title="Asignar horario">
      <div class="space-y-4 p-5">
        <h2 class="text-base font-semibold text-foreground">Horario de {{ editando?.nombre }}</h2>
        <p class="text-sm text-muted-foreground">
          Cambiar de horario ABRE un registro nuevo: el anterior se cierra el día previo y se
          conserva. Sin ese historial, recalcular un mes pasado usaría el horario de hoy.
        </p>
        <div class="space-y-1.5">
          <Label>Plantilla</Label>
          <Select v-model="horario.template_id">
            <option value="">Seleccione…</option>
            <option v-for="p in plantillas" :key="p.id" :value="p.id">{{ p.nombre }}</option>
          </Select>
        </div>
        <div class="space-y-1.5">
          <Label>Vigente desde</Label>
          <Input v-model="horario.vigente_desde" type="date" />
        </div>
        <div class="flex justify-end gap-2">
          <Button variant="ghost" @click="modalHorario = false">Cancelar</Button>
          <Button :disabled="guardando || !horario.template_id" @click="asignarHorario">Asignar</Button>
        </div>
      </div>
    </Dialog>
  </AppLayout>
</template>
