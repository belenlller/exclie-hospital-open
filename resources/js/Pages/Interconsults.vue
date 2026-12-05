<template>
  <AppLayout>
    <Head title="Interconsultas" />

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

    <!-- KPIs -->
    <div class="mb-4 grid grid-cols-2 gap-3 md:grid-cols-4">
      <Card><CardContent class="p-4">
        <p class="text-xs uppercase text-muted-foreground">Abiertas</p>
        <p class="mt-1 text-2xl font-semibold tabular-nums">{{ kpis.abiertas }}</p>
      </CardContent></Card>
      <Card><CardContent class="p-4">
        <p class="text-xs uppercase text-muted-foreground">Urgentes abiertas</p>
        <p class="mt-1 text-2xl font-semibold tabular-nums" :class="kpis.urgentes ? 'text-rose-600' : ''">{{ kpis.urgentes }}</p>
      </CardContent></Card>
      <Card><CardContent class="p-4">
        <p class="text-xs uppercase text-muted-foreground">En atención</p>
        <p class="mt-1 text-2xl font-semibold tabular-nums" :class="kpis.en_atencion ? 'text-sky-600' : ''">{{ kpis.en_atencion }}</p>
      </CardContent></Card>
      <Card><CardContent class="p-4">
        <p class="text-xs uppercase text-muted-foreground">Respondidas hoy</p>
        <p class="mt-1 text-2xl font-semibold tabular-nums text-emerald-600">{{ kpis.respondidas_hoy }}</p>
      </CardContent></Card>
    </div>

    <!-- Bandeja -->
    <Card>
      <CardHeader class="flex flex-row flex-wrap items-center justify-between gap-3 border-b border-border pb-4">
        <div>
          <CardTitle class="flex items-center gap-2 text-base">
            <ArrowLeftRight class="h-[18px] w-[18px] text-primary" />
            Interconsultas — bandeja transversal
          </CardTitle>
          <p class="mt-1 text-sm text-muted-foreground">
            Una sola bandeja para urgencias, hospitalización y consulta: todas cuelgan del episodio.
            La respuesta se sella como nota de interconsulta NOM-004.
          </p>
        </div>
        <div class="flex items-center gap-2">
          <select :value="filter" class="h-9 rounded-md border border-input bg-background px-3 text-sm" @change="goFilter($event.target.value)">
            <option value="abiertas">Abiertas</option>
            <option value="respondidas">Respondidas</option>
            <option value="canceladas">Canceladas</option>
            <option value="todas">Todas</option>
          </select>
          <Button @click="openNew()"><Plus class="h-4 w-4" /> Solicitar interconsulta</Button>
        </div>
      </CardHeader>
      <CardContent class="pt-4">
        <div class="overflow-x-auto">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Folio</TableHead>
                <TableHead>Paciente</TableHead>
                <TableHead>Especialidad</TableHead>
                <TableHead>Prioridad</TableHead>
                <TableHead>Estado</TableHead>
                <TableHead>Solicitó</TableHead>
                <TableHead>Atiende</TableHead>
                <TableHead>Solicitada</TableHead>
                <TableHead>Transcurrido</TableHead>
                <TableHead class="text-right">Acciones</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              <TableRow v-for="ic in items" :key="ic.id" :class="ic.priority === 'urgente' && ['solicitada', 'en_atencion'].includes(ic.status) ? 'bg-rose-50/40' : ''">
                <TableCell class="font-mono text-xs font-semibold tabular-nums">{{ ic.folio }}</TableCell>
                <TableCell>
                  {{ ic.patient_name }}
                  <div class="text-[11px] text-muted-foreground">Proc. #{{ ic.study_id }}</div>
                </TableCell>
                <TableCell class="font-medium">{{ ic.specialty }}</TableCell>
                <TableCell>
                  <Badge :class="ic.priority === 'urgente' ? 'bg-rose-500/10 text-rose-700' : 'bg-slate-500/10 text-slate-600'">{{ ic.priority_label }}</Badge>
                </TableCell>
                <TableCell><Badge :class="statusClass(ic.status)">{{ ic.status_label }}</Badge></TableCell>
                <TableCell class="text-muted-foreground">{{ ic.requested_by ?? '—' }}</TableCell>
                <TableCell class="text-muted-foreground">{{ ic.assigned_to ?? '—' }}</TableCell>
                <TableCell class="tabular-nums text-muted-foreground">{{ ic.requested_at }}</TableCell>
                <TableCell class="tabular-nums" :class="ic.elapsed_hours >= 24 && ['solicitada', 'en_atencion'].includes(ic.status) ? 'font-semibold text-amber-600' : 'text-muted-foreground'">
                  {{ ic.elapsed_hours }} h
                </TableCell>
                <TableCell class="text-right">
                  <div class="flex justify-end gap-1">
                    <!-- M8: `can_take`/`can_cancel` los calcula el servidor; el médico no atiende ni responde la que ya atiende otro, ni cancela la que no pidió. -->
                    <Button v-if="ic.status === 'solicitada' && ic.can_take !== false" size="sm" variant="secondary" @click="attend(ic)">Atender</Button>
                    <Button v-if="['solicitada', 'en_atencion'].includes(ic.status) && ic.can_take !== false" size="sm" @click="openRespond(ic)">Responder</Button>
                    <Button v-if="['solicitada', 'en_atencion'].includes(ic.status) && ic.can_cancel !== false" size="sm" variant="ghost" class="text-destructive" @click="openCancel(ic)">Cancelar</Button>
                    <Button size="sm" variant="ghost" title="Imprimir ITC" @click="openPrint(`/interconsultas/${ic.id}/print`)"><Printer class="h-4 w-4" /></Button>
                  </div>
                </TableCell>
              </TableRow>
              <TableRow v-if="!items.length">
                <TableCell colspan="10" class="py-8 text-center text-muted-foreground">Sin interconsultas en este filtro.</TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </div>
      </CardContent>
    </Card>

    <!-- Diálogo: nueva solicitud -->
    <Dialog v-model:open="newDialog" variant="modal" title="Solicitar interconsulta" content-class="max-w-lg">
      <div class="flex flex-col">
        <div class="shrink-0 border-b border-border px-6 py-4">
          <h2 class="flex items-center gap-2 text-base font-semibold text-foreground">
            <ArrowLeftRight class="h-[18px] w-[18px] text-primary" /> Nueva solicitud de interconsulta
          </h2>
        </div>
        <div class="space-y-3 px-6 py-5">
          <div>
            <Label class="mb-1 block text-xs">Episodio (procedimiento del paciente)</Label>
            <select v-model="newForm.study_id" class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm">
              <option :value="null" disabled>Selecciona el episodio…</option>
              <option v-for="e in episodes" :key="e.id" :value="e.id">{{ e.label }}</option>
            </select>
          </div>
          <div class="grid grid-cols-2 gap-2">
            <div>
              <Label class="mb-1 block text-xs">Especialidad solicitada</Label>
              <Input v-model="newForm.specialty" list="ic-specialties" placeholder="p. ej. Cardiología" />
              <datalist id="ic-specialties">
                <option v-for="s in specialties" :key="s" :value="s" />
              </datalist>
            </div>
            <div>
              <Label class="mb-1 block text-xs">Prioridad</Label>
              <select v-model="newForm.priority" class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm">
                <option value="ordinaria">Ordinaria</option>
                <option value="urgente">Urgente</option>
              </select>
            </div>
          </div>
          <div>
            <Label class="mb-1 block text-xs">Motivo / pregunta clínica</Label>
            <Input v-model="newForm.reason" placeholder="p. ej. valoración de riesgo cardiovascular preoperatorio" />
          </div>
          <div>
            <Label class="mb-1 block text-xs">Resumen clínico (opcional)</Label>
            <textarea v-model="newForm.summary" rows="3" class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm" placeholder="Contexto para el interconsultante"></textarea>
          </div>
          <div>
            <Label class="mb-1 block text-xs">Dirigir a un médico (opcional)</Label>
            <select v-model="newForm.assigned_to" class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm">
              <option :value="null">Bandeja de la especialidad</option>
              <option v-for="d in doctors" :key="d.id" :value="d.id">{{ d.name }}</option>
            </select>
          </div>
        </div>
        <div class="flex justify-end gap-2 border-t border-border px-6 py-4">
          <Button variant="secondary" :disabled="saving" @click="newDialog = false">Cancelar</Button>
          <Button :disabled="saving || !newForm.study_id || !newForm.specialty || !newForm.reason" @click="submitNew">Solicitar</Button>
        </div>
      </div>
    </Dialog>

    <!-- Diálogo: responder -->
    <Dialog v-model:open="respondDialog" variant="modal" title="Responder interconsulta" content-class="max-w-lg">
      <div class="flex flex-col">
        <div class="shrink-0 border-b border-border px-6 py-4">
          <h2 class="text-base font-semibold text-foreground">Responder {{ respondTarget?.folio }} — {{ respondTarget?.specialty }}</h2>
          <p class="mt-1 text-xs text-muted-foreground">
            Motivo: {{ respondTarget?.reason }}. La respuesta se sella como nota de interconsulta
            del expediente (NOM-004) y no podrá editarse — corregir será nueva versión.
          </p>
        </div>
        <div class="space-y-3 px-6 py-5">
          <div>
            <Label class="mb-1 block text-xs">Hallazgos y valoración</Label>
            <textarea v-model="respondForm.findings" rows="4" class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm"></textarea>
          </div>
          <div>
            <Label class="mb-1 block text-xs">Impresión diagnóstica (opcional)</Label>
            <Input v-model="respondForm.diagnosis" />
          </div>
          <div>
            <Label class="mb-1 block text-xs">Recomendaciones / plan sugerido</Label>
            <textarea v-model="respondForm.recommendations" rows="3" class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm"></textarea>
          </div>
        </div>
        <div class="flex justify-end gap-2 border-t border-border px-6 py-4">
          <Button variant="secondary" :disabled="saving" @click="respondDialog = false">Cancelar</Button>
          <Button :disabled="saving || !respondForm.findings || !respondForm.recommendations" @click="submitRespond">Sellar respuesta</Button>
        </div>
      </div>
    </Dialog>

    <!-- Diálogo: cancelar -->
    <Dialog v-model:open="cancelDialog" variant="modal" title="Cancelar interconsulta" content-class="max-w-md">
      <div class="flex flex-col">
        <div class="shrink-0 border-b border-border px-6 py-4">
          <h2 class="text-base font-semibold text-foreground">Cancelar {{ cancelTarget?.folio }}</h2>
        </div>
        <div class="space-y-3 px-6 py-5">
          <div>
            <Label class="mb-1 block text-xs">Motivo</Label>
            <Input v-model="cancelReason" placeholder="p. ej. resuelto por el servicio tratante" />
          </div>
        </div>
        <div class="flex justify-end gap-2 border-t border-border px-6 py-4">
          <Button variant="secondary" :disabled="saving" @click="cancelDialog = false">Volver</Button>
          <Button variant="destructive" :disabled="saving" @click="submitCancel">Cancelar interconsulta</Button>
        </div>
      </div>
    </Dialog>
  </AppLayout>
</template>

<script setup>
import { Head, router } from '@inertiajs/vue3';
import { reactive, ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardHeader, CardTitle, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Dialog } from '@/Components/ui/dialog';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/ui/table';
import { ArrowLeftRight, Plus, CheckCircle2, Printer, AlertTriangle } from 'lucide-vue-next';

const props = defineProps({
  items: { type: Array, default: () => [] },
  filter: { type: String, default: 'abiertas' },
  statusCatalog: { type: Object, default: () => ({}) },
  priorityCatalog: { type: Object, default: () => ({}) },
  specialties: { type: Array, default: () => [] },
  doctors: { type: Array, default: () => [] },
  episodes: { type: Array, default: () => [] },
  kpis: { type: Object, default: () => ({}) },
  successMessage: String,
});

const saving = ref(false);
const errorText = ref('');

const statusClass = (s) => ({
  solicitada: 'bg-amber-500/10 text-amber-700',
  en_atencion: 'bg-sky-500/10 text-sky-700',
  respondida: 'bg-emerald-500/10 text-emerald-700',
  cancelada: 'bg-slate-500/10 text-slate-600',
}[s] ?? 'bg-slate-500/10 text-slate-600');

const openPrint = (url) => window.open(url, '_blank');
const goFilter = (estado) => router.get('/interconsultas', { estado }, { preserveState: false });

// ── Nueva solicitud ──
const newDialog = ref(false);
const blankNew = () => ({ study_id: null, specialty: '', priority: 'ordinaria', reason: '', summary: '', assigned_to: null });
const newForm = reactive(blankNew());

function openNew() {
  Object.assign(newForm, blankNew());
  newDialog.value = true;
}

function submitNew() {
  saving.value = true;
  errorText.value = '';
  router.post('/interconsultas', newForm, {
    preserveScroll: true,
    onSuccess: () => { newDialog.value = false; },
    onError: (bag) => { errorText.value = Object.values(bag)[0] ?? 'No se pudo registrar la solicitud.'; },
    onFinish: () => { saving.value = false; },
  });
}

// ── Atender ──
function attend(ic) {
  saving.value = true;
  errorText.value = '';
  router.post(`/interconsultas/${ic.id}/atender`, {}, {
    preserveScroll: true,
    onError: (bag) => { errorText.value = Object.values(bag)[0] ?? 'No se pudo tomar la interconsulta.'; },
    onFinish: () => { saving.value = false; },
  });
}

// ── Responder ──
const respondDialog = ref(false);
const respondTarget = ref(null);
const respondForm = reactive({ findings: '', diagnosis: '', recommendations: '' });

function openRespond(ic) {
  respondTarget.value = ic;
  Object.assign(respondForm, { findings: '', diagnosis: '', recommendations: '' });
  respondDialog.value = true;
}

function submitRespond() {
  saving.value = true;
  errorText.value = '';
  router.post(`/interconsultas/${respondTarget.value.id}/responder`, respondForm, {
    preserveScroll: true,
    onSuccess: () => { respondDialog.value = false; },
    onError: (bag) => { errorText.value = Object.values(bag)[0] ?? 'No se pudo sellar la respuesta.'; },
    onFinish: () => { saving.value = false; },
  });
}

// ── Cancelar ──
const cancelDialog = ref(false);
const cancelTarget = ref(null);
const cancelReason = ref('');

function openCancel(ic) {
  cancelTarget.value = ic;
  cancelReason.value = '';
  cancelDialog.value = true;
}

function submitCancel() {
  saving.value = true;
  errorText.value = '';
  router.post(`/interconsultas/${cancelTarget.value.id}/cancelar`, { reason: cancelReason.value }, {
    preserveScroll: true,
    onSuccess: () => { cancelDialog.value = false; },
    onError: (bag) => { errorText.value = Object.values(bag)[0] ?? 'No se pudo cancelar.'; },
    onFinish: () => { saving.value = false; },
  });
}
</script>
