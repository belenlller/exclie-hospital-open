<template>
  <AppLayout>
    <Head title="Consulta Externa" />

    <div
      v-if="successMessage"
      class="mb-4 flex items-start gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700"
      role="status"
    >
      <CheckCircle2 class="mt-0.5 h-4 w-4 shrink-0" />
      <span>{{ successMessage }}</span>
    </div>
    <div
      v-if="errorText"
      class="mb-4 flex items-start gap-2 rounded-md border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700"
      role="alert"
    >
      <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" />
      <span>{{ errorText }}</span>
    </div>

    <!-- KPIs del día -->
    <div class="mb-4 grid grid-cols-2 gap-3 md:grid-cols-5">
      <Card><CardContent class="p-4">
        <p class="text-xs uppercase text-muted-foreground">Citas del día</p>
        <p class="mt-1 text-2xl font-semibold tabular-nums">{{ kpis.hoy }}</p>
      </CardContent></Card>
      <Card><CardContent class="p-4">
        <p class="text-xs uppercase text-muted-foreground">En espera</p>
        <p class="mt-1 text-2xl font-semibold tabular-nums" :class="kpis.espera ? 'text-amber-600' : ''">{{ kpis.espera }}</p>
      </CardContent></Card>
      <Card><CardContent class="p-4">
        <p class="text-xs uppercase text-muted-foreground">En consulta</p>
        <p class="mt-1 text-2xl font-semibold tabular-nums" :class="kpis.consulta ? 'text-sky-600' : ''">{{ kpis.consulta }}</p>
      </CardContent></Card>
      <Card><CardContent class="p-4">
        <p class="text-xs uppercase text-muted-foreground">Atendidas</p>
        <p class="mt-1 text-2xl font-semibold tabular-nums text-emerald-600">{{ kpis.atendidas }}</p>
      </CardContent></Card>
      <Card><CardContent class="p-4">
        <p class="text-xs uppercase text-muted-foreground">No acudió</p>
        <p class="mt-1 text-2xl font-semibold tabular-nums" :class="kpis.no_acudio ? 'text-rose-600' : ''">{{ kpis.no_acudio }}</p>
      </CardContent></Card>
    </div>

    <!-- Agenda del día -->
    <Card class="mb-4">
      <CardHeader class="flex flex-row flex-wrap items-center justify-between gap-3 border-b border-border pb-4">
        <div>
          <CardTitle class="flex items-center gap-2 text-base">
            <Stethoscope class="h-[18px] w-[18px] text-primary" />
            Consulta Externa — agenda del día
          </CardTitle>
          <p class="mt-1 text-sm text-muted-foreground">
            Llegada y espera se registran en recepción; «Pasar a consulta» crea el episodio en el expediente.
          </p>
        </div>
        <div class="flex items-center gap-2">
          <Button variant="ghost" size="icon" class="h-8 w-8" title="Día anterior" @click="goDay(-1)"><ChevronLeft class="h-4 w-4" /></Button>
          <Input type="date" :model-value="date" class="h-8 w-40" @update:model-value="goDate" />
          <Button variant="ghost" size="icon" class="h-8 w-8" title="Día siguiente" @click="goDay(1)"><ChevronRight class="h-4 w-4" /></Button>
          <Button variant="secondary" @click="openPrint(`/consulta-externa/dia/print?date=${date}`)">
            <Printer class="h-4 w-4" /> Hoja del día
          </Button>
          <Button @click="openNew()"><Plus class="h-4 w-4" /> Nueva cita</Button>
        </div>
      </CardHeader>
      <CardContent class="pt-4">
        <div class="overflow-x-auto">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Hora</TableHead>
                <TableHead>Consultorio</TableHead>
                <TableHead>Paciente</TableHead>
                <TableHead>Tipo</TableHead>
                <TableHead>Médico</TableHead>
                <TableHead>Convenio</TableHead>
                <TableHead>Estado</TableHead>
                <TableHead>Llegada</TableHead>
                <TableHead>Espera</TableHead>
                <TableHead class="text-right">Acciones</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              <TableRow v-for="a in appointments" :key="a.id">
                <TableCell class="font-mono text-xs font-semibold tabular-nums">{{ a.scheduled_at }}</TableCell>
                <TableCell>
                  {{ a.room }}
                  <div v-if="a.specialty" class="text-[11px] text-muted-foreground">{{ a.specialty }}</div>
                </TableCell>
                <TableCell>
                  {{ a.patient_name }}
                  <div v-if="a.study_id" class="text-[11px] text-muted-foreground">Proc. #{{ a.study_id }}</div>
                </TableCell>
                <TableCell class="text-muted-foreground">
                  {{ a.type }}
                  <div v-if="a.service" class="text-[11px] text-muted-foreground">{{ a.service }}</div>
                </TableCell>
                <TableCell class="text-muted-foreground">{{ a.doctor ?? '—' }}</TableCell>
                <TableCell class="text-muted-foreground">{{ a.payer ?? '—' }}</TableCell>
                <TableCell><Badge :class="statusClass(a.status)">{{ a.status_label }}</Badge></TableCell>
                <TableCell class="tabular-nums text-muted-foreground">{{ a.arrived_at ?? '—' }}</TableCell>
                <TableCell class="tabular-nums" :class="(a.wait_minutes ?? 0) >= 30 && a.status === 'espera' ? 'font-semibold text-amber-600' : 'text-muted-foreground'">
                  {{ a.wait_minutes !== null ? `${a.wait_minutes} min` : '—' }}
                </TableCell>
                <TableCell class="text-right">
                  <div class="flex justify-end gap-1">
                    <Button v-if="a.status === 'programada'" size="sm" variant="ghost" @click="act(a, 'confirmar')">Confirmar</Button>
                    <Button v-if="['programada', 'confirmada'].includes(a.status)" size="sm" variant="secondary" @click="act(a, 'llegada')">Llegada</Button>
                    <Button v-if="a.status === 'espera'" size="sm" @click="act(a, 'iniciar')">Pasar a consulta</Button>
                    <Button v-if="a.status === 'consulta'" size="sm" @click="act(a, 'terminar')">Terminar</Button>
                    <Button v-if="['programada', 'confirmada', 'espera'].includes(a.status)" size="sm" variant="ghost" class="text-muted-foreground" @click="act(a, 'no_acudio')">No acudió</Button>
                    <Button v-if="['programada', 'confirmada', 'espera'].includes(a.status)" size="sm" variant="ghost" class="text-destructive" @click="openCancel(a)">Cancelar</Button>
                    <Button size="sm" variant="ghost" title="Comprobante de cita" @click="openPrint(`/citas/${a.id}/print`)"><Printer class="h-4 w-4" /></Button>
                  </div>
                </TableCell>
              </TableRow>
              <TableRow v-if="!appointments.length">
                <TableCell colspan="10" class="py-8 text-center text-muted-foreground">Sin citas para este día.</TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </div>
      </CardContent>
    </Card>

    <!-- Catálogos: consultorios y tipos de cita -->
    <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
      <Card>
        <CardHeader class="flex flex-row items-center justify-between border-b border-border pb-4">
          <div>
            <CardTitle class="text-base">Consultorios</CardTitle>
            <p class="mt-1 text-sm text-muted-foreground">White label: cada hospital define los suyos.</p>
          </div>
          <Button v-if="puedeCatalogo" variant="secondary" size="sm" @click="openRoom(null)"><Plus class="h-4 w-4" /> Nuevo</Button>
        </CardHeader>
        <CardContent class="pt-4">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Consultorio</TableHead>
                <TableHead>Especialidad</TableHead>
                <TableHead>Activo</TableHead>
                <TableHead class="text-right">Acciones</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              <TableRow v-for="r in rooms" :key="r.id">
                <TableCell class="font-medium">{{ r.name }}</TableCell>
                <TableCell class="text-muted-foreground">{{ r.specialty ?? '—' }}</TableCell>
                <TableCell>
                  <Badge :class="r.active ? 'bg-emerald-500/10 text-emerald-700' : 'bg-slate-500/10 text-slate-600'">{{ r.active ? 'Sí' : 'No' }}</Badge>
                </TableCell>
                <TableCell class="text-right"><Button v-if="puedeEditarCatalogo" size="sm" variant="ghost" @click="openRoom(r)">Editar</Button></TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </CardContent>
      </Card>

      <Card>
        <CardHeader class="flex flex-row items-center justify-between border-b border-border pb-4">
          <div>
            <CardTitle class="text-base">Tipos de cita</CardTitle>
            <p class="mt-1 text-sm text-muted-foreground">Duración sugerida por tipo.</p>
          </div>
          <Button v-if="puedeCatalogo" variant="secondary" size="sm" @click="openType(null)"><Plus class="h-4 w-4" /> Nuevo</Button>
        </CardHeader>
        <CardContent class="pt-4">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Tipo</TableHead>
                <TableHead>Duración</TableHead>
                <TableHead>Activo</TableHead>
                <TableHead class="text-right">Acciones</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              <TableRow v-for="t in types" :key="t.id">
                <TableCell class="font-medium">{{ t.name }}</TableCell>
                <TableCell class="tabular-nums text-muted-foreground">{{ t.duration_min }} min</TableCell>
                <TableCell>
                  <Badge :class="t.active ? 'bg-emerald-500/10 text-emerald-700' : 'bg-slate-500/10 text-slate-600'">{{ t.active ? 'Sí' : 'No' }}</Badge>
                </TableCell>
                <TableCell class="text-right"><Button v-if="puedeEditarCatalogo" size="sm" variant="ghost" @click="openType(t)">Editar</Button></TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </CardContent>
      </Card>
    </div>

    <!-- Diálogo: nueva cita -->
    <Dialog v-model:open="newDialog" variant="modal" title="Nueva cita" content-class="max-w-lg">
      <div class="flex flex-col">
        <div class="shrink-0 border-b border-border px-6 py-4">
          <h2 class="flex items-center gap-2 text-base font-semibold text-foreground">
            <Stethoscope class="h-[18px] w-[18px] text-primary" /> Nueva cita de consulta externa
          </h2>
        </div>
        <div class="space-y-3 px-6 py-5">
          <!-- Paciente: componente compartido con AgendaQX (M1). Muestra los
               recientes AL ABRIR, sin teclear, y busca en todo el padrón desde
               el 2º carácter. Antes era un <select> con el padrón entero. -->
          <PatientPicker v-model="newForm.patient_id" :patients="patients" />

          <div>
            <Label class="mb-1 block text-xs">Servicio (consultorio)</Label>
            <select v-model="newForm.study_type_id" class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm">
              <option :value="null">— Se resuelve por el tipo de cita —</option>
              <option v-for="s in services" :key="s.id" :value="s.id">{{ s.name }}</option>
            </select>
            <p class="mt-1 text-[11px] text-muted-foreground">
              Solo servicios de <strong>consultorio</strong>. Lo quirúrgico se programa en
              <a href="/agenda-qx" class="underline">AgendaQX</a>: aquí el servidor lo rechaza.
            </p>
          </div>

          <div class="grid grid-cols-2 gap-2">
            <div>
              <Label class="mb-1 block text-xs">Consultorio</Label>
              <select v-model="newForm.consulting_room_id" class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm">
                <option :value="null" disabled>Selecciona…</option>
                <option v-for="r in activeRooms" :key="r.id" :value="r.id">{{ r.name }}{{ r.specialty ? ` — ${r.specialty}` : '' }}</option>
              </select>
            </div>
            <div>
              <Label class="mb-1 block text-xs">Tipo de cita</Label>
              <select v-model="newForm.appointment_type_id" class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm">
                <option :value="null" disabled>Selecciona…</option>
                <option v-for="t in activeTypes" :key="t.id" :value="t.id">{{ t.name }}</option>
              </select>
            </div>
          </div>
          <div class="grid grid-cols-2 gap-2">
            <div>
              <Label class="mb-1 block text-xs">Fecha y hora</Label>
              <Input v-model="newForm.scheduled_at" type="datetime-local" />
            </div>
            <div>
              <Label class="mb-1 block text-xs">Médico (opcional)</Label>
              <select v-model="newForm.attending_id" class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm">
                <option :value="null">Por asignar</option>
                <option v-for="d in doctors" :key="d.id" :value="d.id">{{ d.name }}</option>
              </select>
            </div>
          </div>
          <div>
            <Label class="mb-1 block text-xs">Convenio / dependencia (opcional)</Label>
            <select v-model="newForm.payer_id" class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm">
              <option :value="null">Particular</option>
              <option v-for="p in payers" :key="p.id" :value="p.id">{{ p.name }}</option>
            </select>
          </div>
          <div>
            <Label class="mb-1 block text-xs">Motivo de consulta</Label>
            <Input v-model="newForm.reason" placeholder="p. ej. dolor abdominal de 3 días" />
          </div>
          <div>
            <Label class="mb-1 block text-xs">Observaciones (opcional)</Label>
            <Input v-model="newForm.observations" placeholder="p. ej. trae estudios previos" />
          </div>
        </div>
        <div class="flex justify-end gap-2 border-t border-border px-6 py-4">
          <Button variant="secondary" :disabled="saving" @click="newDialog = false">Cancelar</Button>
          <Button :disabled="saving || !newForm.patient_id || !newForm.consulting_room_id || !newForm.appointment_type_id || !newForm.scheduled_at" @click="submitNew">
            Agendar
          </Button>
        </div>
      </div>
    </Dialog>

    <!-- Diálogo: cancelar cita -->
    <Dialog v-model:open="cancelDialog" variant="modal" title="Cancelar cita" content-class="max-w-md">
      <div class="flex flex-col">
        <div class="shrink-0 border-b border-border px-6 py-4">
          <h2 class="text-base font-semibold text-foreground">Cancelar {{ cancelTarget?.folio }}</h2>
        </div>
        <div class="space-y-3 px-6 py-5">
          <div>
            <Label class="mb-1 block text-xs">Motivo de cancelación</Label>
            <Input v-model="cancelReason" placeholder="p. ej. el paciente reagendó" />
          </div>
        </div>
        <div class="flex justify-end gap-2 border-t border-border px-6 py-4">
          <Button variant="secondary" :disabled="saving" @click="cancelDialog = false">Volver</Button>
          <Button variant="destructive" :disabled="saving" @click="submitCancel">Cancelar cita</Button>
        </div>
      </div>
    </Dialog>

    <!-- Diálogo: consultorio -->
    <Dialog v-model:open="roomDialog" variant="modal" title="Consultorio" content-class="max-w-md">
      <div class="flex flex-col">
        <div class="shrink-0 border-b border-border px-6 py-4">
          <h2 class="text-base font-semibold text-foreground">{{ roomForm.id ? 'Editar consultorio' : 'Nuevo consultorio' }}</h2>
        </div>
        <div class="space-y-3 px-6 py-5">
          <div>
            <Label class="mb-1 block text-xs">Nombre</Label>
            <Input v-model="roomForm.name" placeholder="p. ej. Consultorio 101" />
          </div>
          <div>
            <Label class="mb-1 block text-xs">Especialidad (opcional)</Label>
            <Input v-model="roomForm.specialty" placeholder="p. ej. Medicina Interna" />
          </div>
          <label class="flex items-center gap-2 text-sm">
            <input v-model="roomForm.active" type="checkbox" class="h-4 w-4 rounded border-input" /> Activo
          </label>
        </div>
        <div class="flex justify-end gap-2 border-t border-border px-6 py-4">
          <Button variant="secondary" :disabled="saving" @click="roomDialog = false">Cancelar</Button>
          <Button :disabled="saving || !roomForm.name" @click="submitRoom">Guardar</Button>
        </div>
      </div>
    </Dialog>

    <!-- Diálogo: tipo de cita -->
    <Dialog v-model:open="typeDialog" variant="modal" title="Tipo de cita" content-class="max-w-md">
      <div class="flex flex-col">
        <div class="shrink-0 border-b border-border px-6 py-4">
          <h2 class="text-base font-semibold text-foreground">{{ typeForm.id ? 'Editar tipo de cita' : 'Nuevo tipo de cita' }}</h2>
        </div>
        <div class="space-y-3 px-6 py-5">
          <div>
            <Label class="mb-1 block text-xs">Nombre</Label>
            <Input v-model="typeForm.name" placeholder="p. ej. Primera vez" />
          </div>
          <div>
            <Label class="mb-1 block text-xs">Duración sugerida (minutos)</Label>
            <Input v-model.number="typeForm.duration_min" type="number" min="5" max="240" />
          </div>
          <label class="flex items-center gap-2 text-sm">
            <input v-model="typeForm.active" type="checkbox" class="h-4 w-4 rounded border-input" /> Activo
          </label>
        </div>
        <div class="flex justify-end gap-2 border-t border-border px-6 py-4">
          <Button variant="secondary" :disabled="saving" @click="typeDialog = false">Cancelar</Button>
          <Button :disabled="saving || !typeForm.name" @click="submitType">Guardar</Button>
        </div>
      </div>
    </Dialog>
  </AppLayout>
</template>

<script setup>
import { Head, router, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardHeader, CardTitle, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Dialog } from '@/Components/ui/dialog';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/ui/table';
import { Stethoscope, Plus, CheckCircle2, Printer, AlertTriangle, ChevronLeft, ChevronRight } from 'lucide-vue-next';
import PatientPicker from '@/Components/PatientPicker.vue';

const props = defineProps({
  date: String,
  appointments: { type: Array, default: () => [] },
  statusCatalog: { type: Object, default: () => ({}) },
  rooms: { type: Array, default: () => [] },
  types: { type: Array, default: () => [] },
  // M1: solo servicios de consultorio (study_types.is_qx = false).
  services: { type: Array, default: () => [] },
  payers: { type: Array, default: () => [] },
  doctors: { type: Array, default: () => [] },
  patients: { type: Array, default: () => [] },
  kpis: { type: Object, default: () => ({}) },
  successMessage: String,
});

const saving = ref(false);
const errorText = ref('');

const activeRooms = computed(() => props.rooms.filter((r) => r.active));
const activeTypes = computed(() => props.types.filter((t) => t.active));

const statusClass = (s) => ({
  programada: 'bg-slate-500/10 text-slate-600',
  confirmada: 'bg-sky-500/10 text-sky-700',
  espera: 'bg-amber-500/10 text-amber-700',
  consulta: 'bg-sky-500/10 text-sky-700',
  atendida: 'bg-emerald-500/10 text-emerald-700',
  no_acudio: 'bg-rose-500/10 text-rose-700',
  cancelada: 'bg-slate-500/10 text-slate-600',
}[s] ?? 'bg-slate-500/10 text-slate-600');

const openPrint = (url) => window.open(url, '_blank');

// ── Navegación de día ──
const goDate = (d) => { if (d) router.get('/consulta-externa', { date: d }, { preserveState: false }); };
const goDay = (delta) => {
  const d = new Date(`${props.date}T00:00:00`);
  d.setDate(d.getDate() + delta);
  goDate(d.toISOString().slice(0, 10));
};

// ── Nueva cita ──
const newDialog = ref(false);
const blankNew = () => ({
  patient_id: null, consulting_room_id: null, appointment_type_id: null,
  study_type_id: null,
  attending_id: null, payer_id: null, scheduled_at: '', reason: '', observations: '',
});
const newForm = reactive(blankNew());

function openNew() {
  Object.assign(newForm, blankNew(), { scheduled_at: `${props.date}T09:00` });
  newDialog.value = true;
}

function submitNew() {
  saving.value = true;
  errorText.value = '';
  router.post('/citas', newForm, {
    preserveScroll: true,
    onSuccess: () => { newDialog.value = false; },
    onError: (bag) => { errorText.value = Object.values(bag)[0] ?? 'No se pudo agendar la cita.'; },
    onFinish: () => { saving.value = false; },
  });
}

// ── Transiciones ──
function act(a, action, reason = '') {
  saving.value = true;
  errorText.value = '';
  router.post(`/citas/${a.id}/accion`, { action, reason }, {
    preserveScroll: true,
    onError: (bag) => { errorText.value = Object.values(bag)[0] ?? 'No se pudo aplicar la acción.'; },
    onFinish: () => { saving.value = false; },
  });
}

const cancelDialog = ref(false);
const cancelTarget = ref(null);
const cancelReason = ref('');

function openCancel(a) {
  cancelTarget.value = a;
  cancelReason.value = '';
  cancelDialog.value = true;
}

function submitCancel() {
  act(cancelTarget.value, 'cancelar', cancelReason.value);
  cancelDialog.value = false;
}

// Consultorios y tipos de cita son catálogo (revisión 2026-11-25): los da de alta quien gestiona
// catálogos, no cualquiera con acceso a Consulta Externa. El servidor lo exige; esto solo esconde.
const puedeCatalogo = computed(() => Boolean(usePage().props.auth?.can?.catalogos));
const puedeEditarCatalogo = computed(() => puedeCatalogo.value && Boolean(usePage().props.auth?.can?.editar));

// ── Catálogo: consultorios ──
const roomDialog = ref(false);
const roomForm = reactive({ id: null, name: '', specialty: '', active: true });

function openRoom(r) {
  Object.assign(roomForm, { id: r?.id ?? null, name: r?.name ?? '', specialty: r?.specialty ?? '', active: r?.active ?? true });
  roomDialog.value = true;
}

function submitRoom() {
  saving.value = true;
  errorText.value = '';
  const opts = {
    preserveScroll: true,
    onSuccess: () => { roomDialog.value = false; },
    onError: (bag) => { errorText.value = Object.values(bag)[0] ?? 'No se pudo guardar el consultorio.'; },
    onFinish: () => { saving.value = false; },
  };
  if (roomForm.id) router.put(`/consulta-externa/consultorios/${roomForm.id}`, roomForm, opts);
  else router.post('/consulta-externa/consultorios', roomForm, opts);
}

// ── Catálogo: tipos de cita ──
const typeDialog = ref(false);
const typeForm = reactive({ id: null, name: '', duration_min: 30, active: true });

function openType(t) {
  Object.assign(typeForm, { id: t?.id ?? null, name: t?.name ?? '', duration_min: t?.duration_min ?? 30, active: t?.active ?? true });
  typeDialog.value = true;
}

function submitType() {
  saving.value = true;
  errorText.value = '';
  const opts = {
    preserveScroll: true,
    onSuccess: () => { typeDialog.value = false; },
    onError: (bag) => { errorText.value = Object.values(bag)[0] ?? 'No se pudo guardar el tipo de cita.'; },
    onFinish: () => { saving.value = false; },
  };
  if (typeForm.id) router.put(`/consulta-externa/tipos/${typeForm.id}`, typeForm, opts);
  else router.post('/consulta-externa/tipos', typeForm, opts);
}
</script>
