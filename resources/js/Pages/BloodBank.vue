<template>
  <AppLayout>
    <Head title="Banco de Sangre" />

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

    <!-- Matriz de disponibilidad componente × grupo -->
    <Card class="mb-4">
      <CardHeader class="flex flex-row items-center justify-between border-b border-border pb-4">
        <div>
          <CardTitle class="flex items-center gap-2 text-base">
            <Droplets class="h-[18px] w-[18px] text-primary" />
            Banco de Sangre — inventario disponible
          </CardTitle>
          <p class="mt-1 text-sm text-muted-foreground">Unidades vigentes por hemocomponente y grupo.</p>
        </div>
        <div class="flex gap-2">
          <Button variant="secondary" @click="unitDialog = true"><Plus class="h-4 w-4" /> Registrar unidad</Button>
          <Button @click="requestDialog = true"><Plus class="h-4 w-4" /> Nueva solicitud</Button>
        </div>
      </CardHeader>
      <CardContent class="pt-4">
        <div class="overflow-x-auto">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Componente</TableHead>
                <TableHead v-for="bt in bloodTypes" :key="bt" class="text-center">{{ bt }}</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              <TableRow v-for="(label, comp) in componentCatalog" :key="comp">
                <TableCell class="font-medium">{{ label }}</TableCell>
                <TableCell v-for="bt in bloodTypes" :key="bt" class="text-center tabular-nums">
                  <span
                    :class="(matrix[comp]?.[bt] ?? 0) > 0 ? 'font-semibold text-foreground' : 'text-muted-foreground/50'"
                  >{{ matrix[comp]?.[bt] ?? 0 }}</span>
                </TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </div>
      </CardContent>
    </Card>

    <!-- Solicitudes -->
    <Card class="mb-4">
      <CardHeader class="border-b border-border pb-4">
        <CardTitle class="text-base">Solicitudes de transfusión</CardTitle>
      </CardHeader>
      <CardContent class="pt-4">
        <p v-if="requests.length === 0" class="py-6 text-center text-sm text-muted-foreground">Sin solicitudes.</p>
        <div v-else class="overflow-x-auto">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>#</TableHead>
                <TableHead>Paciente</TableHead>
                <TableHead>Componente</TableHead>
                <TableHead class="text-center">Grupo</TableHead>
                <TableHead class="text-center">Unid.</TableHead>
                <TableHead>Urgencia</TableHead>
                <TableHead>Estado</TableHead>
                <TableHead class="text-center">Acciones</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              <TableRow v-for="r in requests" :key="r.id">
                <TableCell class="tabular-nums">{{ r.id }}</TableCell>
                <TableCell class="font-medium">{{ nombre(r.patient) }}</TableCell>
                <TableCell>{{ r.component_label }}</TableCell>
                <TableCell class="text-center font-semibold">{{ r.blood_type }}</TableCell>
                <TableCell class="text-center tabular-nums">{{ r.units_requested }}</TableCell>
                <TableCell>
                  <Badge :tone="r.urgency === 'inmediata' ? 'rose' : r.urgency === 'urgente' ? 'amber' : 'neutral'">
                    {{ r.urgency_label }}
                  </Badge>
                </TableCell>
                <TableCell>
                  <Badge :tone="{ solicitada: 'amber', reservada: 'sky', transfundida: 'emerald', cancelada: 'neutral' }[r.status] ?? 'neutral'">
                    {{ r.status_label }}
                  </Badge>
                </TableCell>
                <TableCell>
                  <div class="flex items-center justify-center gap-1">
                    <Button v-if="r.status === 'solicitada'" size="sm" variant="secondary" @click="reserve(r)">Reservar</Button>
                    <template v-if="r.status === 'reservada'">
                      <Button size="sm" variant="secondary" @click="close(r, 'transfundida')">Transfundida</Button>
                    </template>
                    <Button
                      v-if="['solicitada', 'reservada'].includes(r.status)"
                      size="sm" variant="ghost" @click="close(r, 'cancelada')"
                    >Cancelar</Button>
                    <a
                      :href="`/banco-sangre/solicitudes/${r.id}/print`" target="_blank"
                      title="Imprimir solicitud de transfusión"
                      class="flex h-8 w-8 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                    ><Printer class="h-4 w-4" /></a>
                  </div>
                </TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </div>
      </CardContent>
    </Card>

    <!-- Unidades -->
    <Card>
      <CardHeader class="border-b border-border pb-4">
        <CardTitle class="text-base">Unidades en inventario</CardTitle>
      </CardHeader>
      <CardContent class="pt-4">
        <div class="overflow-x-auto">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>#</TableHead>
                <TableHead>Componente</TableHead>
                <TableHead class="text-center">Grupo</TableHead>
                <TableHead>Folio donación</TableHead>
                <TableHead>Caducidad</TableHead>
                <TableHead>Estado</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              <TableRow v-for="u in units" :key="u.id">
                <TableCell class="tabular-nums">{{ u.id }}</TableCell>
                <TableCell>{{ u.component_label }}</TableCell>
                <TableCell class="text-center font-semibold">{{ u.blood_type }}</TableCell>
                <TableCell class="tabular-nums">{{ u.donor_code ?? '—' }}</TableCell>
                <TableCell>
                  <span class="tabular-nums">{{ u.expires_at?.slice(0, 10) }}</span>
                  <span
                    v-if="u.days_to_expiry !== null && u.status === 'disponible'"
                    class="ml-1 text-[11px]"
                    :class="u.days_to_expiry <= 7 ? 'font-medium text-rose-600' : 'text-muted-foreground'"
                  >({{ u.days_to_expiry >= 0 ? u.days_to_expiry + ' días' : 'vencida' }})</span>
                </TableCell>
                <TableCell>
                  <Badge :tone="{ Disponible: 'teal', Reservada: 'sky', Transfundida: 'emerald', Caducada: 'rose' }[u.status_label] ?? 'neutral'">
                    {{ u.status_label }}
                  </Badge>
                </TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </div>
      </CardContent>
    </Card>

    <!-- DIALOG: registrar unidad -->
    <Dialog v-model:open="unitDialog" variant="modal" title="Registrar unidad" content-class="max-w-md">
      <div class="flex flex-col">
        <div class="shrink-0 border-b border-border px-6 py-4">
          <h2 class="flex items-center gap-2 text-base font-semibold text-foreground">
            <Droplets class="h-[18px] w-[18px] text-primary" /> Registrar unidad de hemocomponente
          </h2>
        </div>
        <div class="space-y-3 px-6 py-5">
          <div class="grid grid-cols-2 gap-2">
            <div>
              <Label class="mb-1 block text-xs">Componente</Label>
              <select v-model="unitForm.component" class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm">
                <option v-for="(label, c) in componentCatalog" :key="c" :value="c">{{ label }}</option>
              </select>
            </div>
            <div>
              <Label class="mb-1 block text-xs">Grupo y Rh</Label>
              <select v-model="unitForm.blood_type" class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm">
                <option v-for="bt in bloodTypes" :key="bt" :value="bt">{{ bt }}</option>
              </select>
            </div>
          </div>
          <div>
            <Label class="mb-1 block text-xs">Folio de donación</Label>
            <Input v-model="unitForm.donor_code" placeholder="ej. DON-2026-0157" />
          </div>
          <div class="grid grid-cols-2 gap-2">
            <div><Label class="mb-1 block text-xs">Extracción</Label><Input v-model="unitForm.collected_at" type="date" /></div>
            <div><Label class="mb-1 block text-xs">Caducidad</Label><Input v-model="unitForm.expires_at" type="date" /></div>
          </div>
        </div>
        <div class="flex shrink-0 gap-3 border-t border-border bg-card p-4">
          <Button variant="secondary" class="flex-1" @click="unitDialog = false">Cancelar</Button>
          <Button class="flex-1" :disabled="!unitForm.collected_at || !unitForm.expires_at || saving" @click="submitUnit">
            {{ saving ? 'Guardando…' : 'Registrar unidad' }}
          </Button>
        </div>
      </div>
    </Dialog>

    <!-- DIALOG: nueva solicitud (con dictado) -->
    <Dialog v-model:open="requestDialog" variant="modal" title="Solicitud de transfusión" content-class="max-w-lg">
      <div class="flex flex-col">
        <div class="shrink-0 border-b border-border px-6 py-4">
          <h2 class="flex items-center gap-2 text-base font-semibold text-foreground">
            <Droplets class="h-[18px] w-[18px] text-primary" /> Nueva solicitud de transfusión
          </h2>
        </div>
        <div class="space-y-3 px-6 py-5">
          <div>
            <Label class="mb-1 block text-xs">Paciente</Label>
            <select v-model="requestForm.patient_id" class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm">
              <option :value="null" disabled>Selecciona al paciente…</option>
              <option v-for="p in patients" :key="p.id" :value="p.id">{{ p.name }}</option>
            </select>
          </div>
          <div class="grid grid-cols-2 gap-2">
            <div>
              <Label class="mb-1 block text-xs">Componente</Label>
              <select v-model="requestForm.component" class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm">
                <option v-for="(label, c) in componentCatalog" :key="c" :value="c">{{ label }}</option>
              </select>
            </div>
            <div>
              <Label class="mb-1 block text-xs">Grupo y Rh</Label>
              <select v-model="requestForm.blood_type" class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm">
                <option v-for="bt in bloodTypes" :key="bt" :value="bt">{{ bt }}</option>
              </select>
            </div>
          </div>
          <div class="grid grid-cols-2 gap-2">
            <div>
              <Label class="mb-1 block text-xs">Unidades</Label>
              <Input v-model="requestForm.units_requested" type="number" min="1" max="10" />
            </div>
            <div>
              <Label class="mb-1 block text-xs">Urgencia</Label>
              <select v-model="requestForm.urgency" class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm">
                <option v-for="(label, u) in urgencyCatalog" :key="u" :value="u">{{ label }}</option>
              </select>
            </div>
          </div>
          <div>
            <div class="mb-1 flex items-center justify-between">
              <Label class="text-xs">Indicación clínica</Label>
              <SmartDictateButton
                :fields="[
                  { key: 'reason', label: 'Indicación clínica de la transfusión', type: 'textarea' },
                  { key: 'notes', label: 'Notas adicionales', type: 'textarea' },
                ]"
                context="Solicitud de transfusión de hemocomponentes en un hospital"
                @apply="(vals) => { if (vals.reason) requestForm.reason = vals.reason; if (vals.notes) requestForm.notes = vals.notes; }"
              />
            </div>
            <textarea
              v-model="requestForm.reason"
              rows="3"
              placeholder="ej. Anemia aguda posquirúrgica, Hb 6.8 g/dL sintomática…"
              class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
            ></textarea>
          </div>
        </div>
        <div class="flex shrink-0 gap-3 border-t border-border bg-card p-4">
          <Button variant="secondary" class="flex-1" @click="requestDialog = false">Cancelar</Button>
          <Button class="flex-1" :disabled="!requestForm.patient_id || !requestForm.reason || saving" @click="submitRequest">
            {{ saving ? 'Guardando…' : 'Registrar solicitud' }}
          </Button>
        </div>
      </div>
    </Dialog>
  </AppLayout>
</template>

<script setup>
import { Head, router } from '@inertiajs/vue3';
import { reactive, ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import SmartDictateButton from '@/Components/SmartDictateButton.vue';
import { Card, CardHeader, CardTitle, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Dialog } from '@/Components/ui/dialog';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/ui/table';
import { Droplets, Plus, CheckCircle2, Printer, AlertTriangle } from 'lucide-vue-next';

const props = defineProps({
  units: { type: Array, default: () => [] },
  requests: { type: Array, default: () => [] },
  matrix: { type: Object, default: () => ({}) },
  componentCatalog: { type: Object, default: () => ({}) },
  urgencyCatalog: { type: Object, default: () => ({}) },
  bloodTypes: { type: Array, default: () => [] },
  patients: { type: Array, default: () => [] },
  successMessage: String,
});

const saving = ref(false);
const errorText = ref('');
const nombre = (p) => p ? `${p.first_name} ${p.paternal_last_name} ${p.maternal_last_name ?? ''}`.trim() : '—';

// ── Unidad ──
const unitDialog = ref(false);
const unitForm = reactive({
  component: 'eritrocitos', blood_type: 'O+', donor_code: '', collected_at: '', expires_at: '',
});

function submitUnit() {
  saving.value = true;
  errorText.value = '';
  router.post('/banco-sangre/unidades', unitForm, {
    preserveScroll: true,
    onSuccess: () => { unitDialog.value = false; unitForm.donor_code = ''; },
    onError: (bag) => { errorText.value = Object.values(bag)[0] ?? 'No se pudo registrar la unidad.'; },
    onFinish: () => { saving.value = false; },
  });
}

// ── Solicitud ──
const requestDialog = ref(false);
const requestForm = reactive({
  patient_id: null, component: 'eritrocitos', blood_type: 'O+',
  units_requested: 1, urgency: 'programada', reason: '', notes: '',
});

function submitRequest() {
  saving.value = true;
  errorText.value = '';
  router.post('/banco-sangre/solicitudes', requestForm, {
    preserveScroll: true,
    onSuccess: () => { requestDialog.value = false; requestForm.reason = ''; requestForm.notes = ''; },
    onError: (bag) => { errorText.value = Object.values(bag)[0] ?? 'No se pudo registrar la solicitud.'; },
    onFinish: () => { saving.value = false; },
  });
}

function reserve(r) {
  errorText.value = '';
  router.post(`/banco-sangre/solicitudes/${r.id}/reservar`, {}, {
    preserveScroll: true,
    onError: (bag) => { errorText.value = Object.values(bag)[0] ?? 'No se pudo reservar.'; },
  });
}

function close(r, status) {
  errorText.value = '';
  router.post(`/banco-sangre/solicitudes/${r.id}/cerrar`, { status }, { preserveScroll: true });
}
</script>
