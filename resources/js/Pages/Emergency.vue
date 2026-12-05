<template>
  <AppLayout>
    <Head title="Urgencias" />

    <div
      v-if="successMessage"
      class="mb-4 flex items-start gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700"
      role="status"
    >
      <CheckCircle2 class="mt-0.5 h-4 w-4 shrink-0" />
      <span>{{ successMessage }}</span>
    </div>

    <!-- KPIs del día -->
    <div class="mb-4 grid grid-cols-2 gap-3 md:grid-cols-4">
      <Card v-for="kpi in kpiCards" :key="kpi.label" class="p-4">
        <p class="text-xs font-medium text-muted-foreground">{{ kpi.label }}</p>
        <p class="mt-1 text-2xl font-semibold tabular-nums" :class="kpi.class">{{ kpi.value }}</p>
      </Card>
    </div>

    <Card>
      <CardHeader class="flex flex-row items-center justify-between border-b border-border pb-4">
        <div>
          <CardTitle class="flex items-center gap-2 text-base">
            <Siren class="h-[18px] w-[18px] text-primary" />
            Urgencias — tablero del día
          </CardTitle>
          <p class="mt-1 text-sm text-muted-foreground">
            Triage de 5 niveles; la fila se ordena por prioridad clínica.
          </p>
        </div>
        <Button @click="arrivalDialog = true">
          <Plus class="h-4 w-4" /> Registrar llegada
        </Button>
      </CardHeader>

      <CardContent class="pt-4">
        <p v-if="visits.length === 0" class="py-8 text-center text-sm text-muted-foreground">
          Sin pacientes en Urgencias por ahora.
        </p>

        <div v-else class="overflow-x-auto">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Llegada</TableHead>
                <TableHead>Paciente</TableHead>
                <TableHead>Motivo</TableHead>
                <TableHead>Triage</TableHead>
                <TableHead>Signos vitales</TableHead>
                <TableHead>Estado</TableHead>
                <TableHead class="text-center">Acciones</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              <TableRow v-for="v in visits" :key="v.id">
                <TableCell class="whitespace-nowrap">
                  <div class="font-medium tabular-nums">{{ hora(v.arrived_at) }}</div>
                  <div class="text-xs text-muted-foreground">{{ fecha(v.arrived_at) }}</div>
                </TableCell>
                <TableCell>
                  <div class="font-medium text-foreground">{{ nombre(v.patient) }}</div>
                  <div class="text-xs text-muted-foreground">
                    {{ v.patient?.gender === 'F' ? 'Femenino' : v.patient?.gender === 'M' ? 'Masculino' : '' }}
                  </div>
                </TableCell>
                <TableCell class="max-w-[220px]">
                  <p class="truncate text-sm" :title="v.chief_complaint">{{ v.chief_complaint }}</p>
                </TableCell>
                <TableCell>
                  <Badge v-if="v.triage_info" :tone="v.triage_info.color">
                    N{{ v.triage_info.level }} · {{ v.triage_info.label.split('·')[0].trim() }}
                  </Badge>
                  <button
                    v-else
                    type="button"
                    class="text-xs font-medium text-primary hover:underline"
                    @click="openTriage(v)"
                  >Asignar triage</button>
                  <div v-if="v.triage_info" class="mt-0.5 text-[11px] text-muted-foreground">{{ v.triage_info.target }}</div>
                </TableCell>
                <TableCell class="whitespace-nowrap text-xs text-muted-foreground tabular-nums">
                  <template v-if="v.vital_ta || v.vital_fc || v.vital_temp || v.vital_spo2">
                    <div v-if="v.vital_ta">TA {{ v.vital_ta }}</div>
                    <div>
                      <span v-if="v.vital_fc">FC {{ v.vital_fc }}</span>
                      <span v-if="v.vital_temp"> · {{ v.vital_temp }}°C</span>
                      <span v-if="v.vital_spo2"> · SpO₂ {{ v.vital_spo2 }}%</span>
                    </div>
                  </template>
                  <span v-else>—</span>
                </TableCell>
                <TableCell>
                  <Badge :tone="statusTone(v.status)">{{ v.status_label }}</Badge>
                  <div v-if="v.study_id" class="mt-0.5 text-[11px] text-muted-foreground">Proc. #{{ v.study_id }}</div>
                </TableCell>
                <TableCell>
                  <div class="flex items-center justify-center gap-1">
                    <Button v-if="!v.triage_info" size="sm" variant="secondary" @click="openTriage(v)">Triage</Button>
                    <Button
                      v-if="v.status === 'espera' && v.triage_info"
                      size="sm" variant="secondary"
                      @click="setStatus(v, 'atencion')"
                    >Atender</Button>
                    <template v-if="['atencion', 'observacion'].includes(v.status)">
                      <Button size="sm" variant="secondary" @click="openAdmit(v)">Ingresar</Button>
                      <Button size="sm" variant="ghost" @click="setStatus(v, 'alta')">Alta</Button>
                    </template>
                    <a
                      :href="`/urgencias/${v.id}/print`" target="_blank"
                      title="Imprimir Hoja de Urgencias"
                      class="flex h-8 w-8 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                    >
                      <Printer class="h-4 w-4" />
                    </a>
                  </div>
                </TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </div>
      </CardContent>
    </Card>

    <!-- DIALOG: registrar llegada (con dictado) -->
    <Dialog v-model:open="arrivalDialog" variant="modal" title="Registrar llegada" content-class="max-w-lg">
      <div class="flex flex-col">
        <div class="shrink-0 border-b border-border px-6 py-4">
          <h2 class="flex items-center gap-2 text-base font-semibold text-foreground">
            <Siren class="h-[18px] w-[18px] text-primary" /> Registrar llegada a Urgencias
          </h2>
        </div>
        <div class="space-y-3 px-6 py-5">
          <div>
            <Label class="mb-1 block text-xs">Paciente</Label>
            <select
              v-model="arrivalForm.patient_id"
              class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
            >
              <option :value="null" disabled>Selecciona al paciente…</option>
              <option v-for="p in patients" :key="p.id" :value="p.id">{{ p.name }}</option>
            </select>
          </div>
          <div>
            <div class="mb-1 flex items-center justify-between">
              <Label class="text-xs">Motivo de consulta</Label>
              <SmartDictateButton
                :fields="[
                  { key: 'chief_complaint', label: 'Motivo de consulta', type: 'textarea' },
                  { key: 'notes', label: 'Notas adicionales', type: 'textarea' },
                ]"
                context="Registro de llegada a Urgencias de un hospital"
                @apply="(vals) => { if (vals.chief_complaint) arrivalForm.chief_complaint = vals.chief_complaint; if (vals.notes) arrivalForm.notes = vals.notes; }"
              />
            </div>
            <textarea
              v-model="arrivalForm.chief_complaint"
              rows="3"
              placeholder="ej. Dolor torácico opresivo de 40 minutos de evolución…"
              class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
            ></textarea>
          </div>
          <div>
            <Label class="mb-1 block text-xs">Notas (opcional)</Label>
            <Input v-model="arrivalForm.notes" placeholder="Alergias, antecedente relevante…" />
          </div>
        </div>
        <div class="flex shrink-0 gap-3 border-t border-border bg-card p-4">
          <Button variant="secondary" class="flex-1" @click="arrivalDialog = false">Cancelar</Button>
          <Button
            class="flex-1"
            :disabled="!arrivalForm.patient_id || !arrivalForm.chief_complaint || saving"
            @click="submitArrival"
          >{{ saving ? 'Guardando…' : 'Registrar llegada' }}</Button>
        </div>
      </div>
    </Dialog>

    <!-- DIALOG: triage (nivel + vitales, con dictado) -->
    <Dialog v-model:open="triageDialog" variant="modal" title="Triage" content-class="max-w-lg">
      <div v-if="triageVisit" class="flex flex-col">
        <div class="shrink-0 border-b border-border px-6 py-4">
          <h2 class="flex items-center gap-2 text-base font-semibold text-foreground">
            <Activity class="h-[18px] w-[18px] text-primary" /> Triage — {{ nombre(triageVisit.patient) }}
          </h2>
          <p class="mt-0.5 text-xs text-muted-foreground">{{ triageVisit.chief_complaint }}</p>
        </div>
        <div class="space-y-4 px-6 py-5">
          <div>
            <Label class="mb-2 block text-xs">Nivel de urgencia</Label>
            <div class="grid grid-cols-1 gap-1.5 sm:grid-cols-2">
              <button
                v-for="(t, level) in triageCatalog"
                :key="level"
                type="button"
                class="flex items-center gap-2 rounded-md border px-3 py-2 text-left text-sm transition-colors"
                :class="Number(triageForm.triage_level) === Number(level)
                  ? 'border-primary bg-primary/10 font-medium'
                  : 'border-border hover:bg-muted'"
                @click="triageForm.triage_level = Number(level)"
              >
                <span class="h-3 w-3 shrink-0 rounded-full" :class="dotClass(t.color)"></span>
                <span>
                  <span class="block">N{{ level }} · {{ t.label.split('·')[1]?.trim() ?? t.label }}</span>
                  <span class="block text-[11px] text-muted-foreground">{{ t.target }}</span>
                </span>
              </button>
            </div>
          </div>
          <div>
            <div class="mb-1 flex items-center justify-between">
              <Label class="text-xs">Signos vitales</Label>
              <SmartDictateButton
                :fields="[
                  { key: 'vital_ta', label: 'Tensión arterial (ej. 120/80)' },
                  { key: 'vital_fc', label: 'Frecuencia cardiaca (lpm)', type: 'number' },
                  { key: 'vital_fr', label: 'Frecuencia respiratoria (rpm)', type: 'number' },
                  { key: 'vital_temp', label: 'Temperatura (°C)', type: 'number' },
                  { key: 'vital_spo2', label: 'Saturación de oxígeno (%)', type: 'number' },
                  { key: 'notes', label: 'Observaciones del triage', type: 'textarea' },
                ]"
                context="Toma de signos vitales en triage de Urgencias"
                @apply="applyTriageDictation"
              />
            </div>
            <div class="grid grid-cols-2 gap-2 sm:grid-cols-5">
              <div><Label class="mb-1 block text-[11px]">T/A</Label><Input v-model="triageForm.vital_ta" placeholder="120/80" /></div>
              <div><Label class="mb-1 block text-[11px]">FC</Label><Input v-model="triageForm.vital_fc" type="number" placeholder="80" /></div>
              <div><Label class="mb-1 block text-[11px]">FR</Label><Input v-model="triageForm.vital_fr" type="number" placeholder="16" /></div>
              <div><Label class="mb-1 block text-[11px]">Temp</Label><Input v-model="triageForm.vital_temp" type="number" step="0.1" placeholder="36.5" /></div>
              <div><Label class="mb-1 block text-[11px]">SpO₂</Label><Input v-model="triageForm.vital_spo2" type="number" placeholder="97" /></div>
            </div>
          </div>
          <div>
            <Label class="mb-1 block text-xs">Observaciones</Label>
            <Input v-model="triageForm.notes" placeholder="Observaciones del triage…" />
          </div>
        </div>
        <div class="flex shrink-0 gap-3 border-t border-border bg-card p-4">
          <Button variant="secondary" class="flex-1" @click="triageDialog = false">Cancelar</Button>
          <Button class="flex-1" :disabled="!triageForm.triage_level || saving" @click="submitTriage">
            {{ saving ? 'Guardando…' : 'Asignar triage' }}
          </Button>
        </div>
      </div>
    </Dialog>

    <!-- DIALOG: ingresar (hospitalización + cama) -->
    <Dialog v-model:open="admitDialog" variant="modal" title="Hospitalizar" content-class="max-w-md">
      <div v-if="admitVisit" class="flex flex-col">
        <div class="shrink-0 border-b border-border px-6 py-4">
          <h2 class="flex items-center gap-2 text-base font-semibold text-foreground">
            <BedDouble class="h-[18px] w-[18px] text-primary" /> Hospitalizar a {{ nombre(admitVisit.patient) }}
          </h2>
        </div>
        <div class="space-y-3 px-6 py-5">
          <p class="text-sm text-muted-foreground">
            Se creará el procedimiento en la Lista de Trabajo (Consulta de urgencias) y,
            si eliges cama o sillón, quedará ocupada a su nombre.
          </p>
          <div>
            <Label class="mb-1 block text-xs">Cama / sillón (opcional)</Label>
            <select
              v-model="admitForm.bed_id"
              class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
            >
              <option :value="null">Sin asignar cama por ahora</option>
              <option v-for="b in beds" :key="b.id" :value="b.id">{{ b.area }} — {{ b.name }}</option>
            </select>
          </div>
        </div>
        <div class="flex shrink-0 gap-3 border-t border-border bg-card p-4">
          <Button variant="secondary" class="flex-1" @click="admitDialog = false">Cancelar</Button>
          <Button class="flex-1" :disabled="saving" @click="submitAdmit">
            {{ saving ? 'Ingresando…' : 'Confirmar ingreso' }}
          </Button>
        </div>
      </div>
    </Dialog>
  </AppLayout>
</template>

<script setup>
import { Head, router } from '@inertiajs/vue3';
import { reactive, ref, computed } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import SmartDictateButton from '@/Components/SmartDictateButton.vue';
import { Card, CardHeader, CardTitle, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Dialog } from '@/Components/ui/dialog';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/ui/table';
import { Siren, Plus, CheckCircle2, Printer, Activity, BedDouble } from 'lucide-vue-next';

const props = defineProps({
  visits: { type: Array, default: () => [] },
  triageCatalog: { type: Object, default: () => ({}) },
  statusCatalog: { type: Object, default: () => ({}) },
  patients: { type: Array, default: () => [] },
  beds: { type: Array, default: () => [] },
  kpis: { type: Object, default: () => ({}) },
  successMessage: String,
});

const kpiCards = computed(() => [
  { label: 'En espera', value: props.kpis.espera ?? 0, class: 'text-amber-600' },
  { label: 'En atención', value: props.kpis.atencion ?? 0, class: 'text-sky-600' },
  { label: 'Críticos (N1–N2)', value: props.kpis.criticos ?? 0, class: 'text-rose-600' },
  { label: 'Llegadas hoy', value: props.kpis.hoy ?? 0, class: 'text-foreground' },
]);

const saving = ref(false);

// El tone del Badge lo decide el backend (triage_info.color, §6); el punto de color
// de los botones del selector usa el mismo token.
const DOT = {
  rose: 'bg-rose-500', orange: 'bg-orange-500', amber: 'bg-amber-500',
  emerald: 'bg-emerald-500', sky: 'bg-sky-500',
};
const dotClass = (color) => DOT[color] ?? 'bg-slate-400';

const statusTone = (s) => ({
  espera: 'amber', atencion: 'sky', observacion: 'violet', ingreso: 'emerald', alta: 'neutral',
}[s] ?? 'neutral');

const nombre = (p) => p ? `${p.first_name} ${p.paternal_last_name} ${p.maternal_last_name ?? ''}`.trim() : '—';
const hora = (d) => new Date(d).toLocaleTimeString('es-MX', { hour: '2-digit', minute: '2-digit' });
const fecha = (d) => new Date(d).toLocaleDateString('es-MX', { day: '2-digit', month: 'short' });

// ── Llegada ──────────────────────────────────────────────────────────────
const arrivalDialog = ref(false);
const arrivalForm = reactive({ patient_id: null, chief_complaint: '', notes: '' });

function submitArrival() {
  saving.value = true;
  router.post('/urgencias', arrivalForm, {
    preserveScroll: true,
    onSuccess: () => {
      arrivalDialog.value = false;
      arrivalForm.patient_id = null; arrivalForm.chief_complaint = ''; arrivalForm.notes = '';
    },
    onFinish: () => { saving.value = false; },
  });
}

// ── Triage ───────────────────────────────────────────────────────────────
const triageDialog = ref(false);
const triageVisit = ref(null);
const triageForm = reactive({
  triage_level: null, vital_ta: '', vital_fc: '', vital_fr: '', vital_temp: '', vital_spo2: '', notes: '',
});

function openTriage(v) {
  triageVisit.value = v;
  Object.assign(triageForm, {
    triage_level: v.triage_level ?? null,
    vital_ta: v.vital_ta ?? '', vital_fc: v.vital_fc ?? '', vital_fr: v.vital_fr ?? '',
    vital_temp: v.vital_temp ?? '', vital_spo2: v.vital_spo2 ?? '', notes: v.notes ?? '',
  });
  triageDialog.value = true;
}

function applyTriageDictation(vals) {
  ['vital_ta', 'vital_fc', 'vital_fr', 'vital_temp', 'vital_spo2', 'notes'].forEach((k) => {
    if (vals[k] !== undefined && vals[k] !== null && vals[k] !== '') triageForm[k] = vals[k];
  });
}

function submitTriage() {
  saving.value = true;
  const payload = Object.fromEntries(
    Object.entries(triageForm).map(([k, v]) => [k, v === '' ? null : v]),
  );
  router.post(`/urgencias/${triageVisit.value.id}/triage`, payload, {
    preserveScroll: true,
    onSuccess: () => { triageDialog.value = false; },
    onFinish: () => { saving.value = false; },
  });
}

// ── Estado / ingreso ─────────────────────────────────────────────────────
function setStatus(v, status) {
  router.post(`/urgencias/${v.id}/estado`, { status }, { preserveScroll: true });
}

const admitDialog = ref(false);
const admitVisit = ref(null);
const admitForm = reactive({ bed_id: null });

function openAdmit(v) {
  admitVisit.value = v;
  admitForm.bed_id = null;
  admitDialog.value = true;
}

function submitAdmit() {
  saving.value = true;
  router.post(`/urgencias/${admitVisit.value.id}/ingresar`, admitForm, {
    preserveScroll: true,
    onSuccess: () => { admitDialog.value = false; },
    onFinish: () => { saving.value = false; },
  });
}
</script>
