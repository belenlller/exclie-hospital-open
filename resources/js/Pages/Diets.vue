<template>
  <AppLayout>
    <Head title="Dietas" />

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

    <!-- Resumen del censo de dietas -->
    <div class="mb-4 grid grid-cols-2 gap-3 md:grid-cols-4">
      <Card>
        <CardContent class="p-4">
          <p class="text-xs uppercase text-muted-foreground">Camas ocupadas</p>
          <p class="mt-1 text-2xl font-semibold tabular-nums">{{ censo.length }}</p>
        </CardContent>
      </Card>
      <Card>
        <CardContent class="p-4">
          <p class="text-xs uppercase text-muted-foreground">Con dieta activa</p>
          <p class="mt-1 text-2xl font-semibold tabular-nums text-emerald-600">{{ withDiet.length }}</p>
        </CardContent>
      </Card>
      <Card>
        <CardContent class="p-4">
          <p class="text-xs uppercase text-muted-foreground">Sin dieta activa</p>
          <p class="mt-1 text-2xl font-semibold tabular-nums" :class="withoutDiet.length ? 'text-amber-600' : ''">{{ withoutDiet.length }}</p>
        </CardContent>
      </Card>
      <Card>
        <CardContent class="p-4">
          <p class="text-xs uppercase text-muted-foreground">En ayuno (NPO)</p>
          <p class="mt-1 text-2xl font-semibold tabular-nums" :class="npoCount ? 'text-rose-600' : ''">{{ npoCount }}</p>
        </CardContent>
      </Card>
    </div>

    <!-- Censo por cama -->
    <Card class="mb-4">
      <CardHeader class="flex flex-row items-center justify-between border-b border-border pb-4">
        <div>
          <CardTitle class="flex items-center gap-2 text-base">
            <Utensils class="h-[18px] w-[18px] text-primary" />
            Censo de dietas por cama
          </CardTitle>
          <p class="mt-1 text-sm text-muted-foreground">
            Camas ocupadas y su orden de dieta activa. El cambio de dieta genera una orden nueva (historial NOM-004).
          </p>
        </div>
        <Button variant="secondary" @click="openPrint('/dietas/cocina/print')">
          <Printer class="h-4 w-4" /> Lista de cocina
        </Button>
      </CardHeader>
      <CardContent class="pt-4">
        <div class="overflow-x-auto">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Área</TableHead>
                <TableHead>Cama</TableHead>
                <TableHead>Paciente</TableHead>
                <TableHead>Dieta activa</TableHead>
                <TableHead>Restricciones</TableHead>
                <TableHead>Desde</TableHead>
                <TableHead class="text-right">Acciones</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              <TableRow v-for="row in censo" :key="row.bed_id">
                <TableCell class="text-muted-foreground">{{ row.area }}</TableCell>
                <TableCell class="font-medium">{{ row.bed_name }}</TableCell>
                <TableCell>
                  {{ row.patient_name ?? '—' }}
                  <div v-if="row.allergies?.length" class="mt-0.5 flex flex-wrap gap-1">
                    <Badge v-for="a in row.allergies" :key="a" class="bg-rose-500/10 text-rose-700">Alergia: {{ a }}</Badge>
                  </div>
                </TableCell>
                <TableCell>
                  <Badge v-if="row.is_npo" class="bg-rose-500/10 text-rose-700">AYUNO (NPO)</Badge>
                  <Badge v-else-if="row.diet_type" class="bg-emerald-500/10 text-emerald-700">{{ row.diet_type }}</Badge>
                  <Badge v-else class="bg-amber-500/10 text-amber-700">Sin dieta activa</Badge>
                </TableCell>
                <TableCell class="max-w-[220px] truncate text-muted-foreground">{{ row.restrictions ?? '—' }}</TableCell>
                <TableCell class="tabular-nums text-muted-foreground">{{ row.since ?? '—' }}</TableCell>
                <TableCell class="text-right">
                  <div class="flex justify-end gap-1">
                    <Button v-if="row.study_id" size="sm" :variant="row.diet_type ? 'secondary' : 'default'" @click="openAssign(row)">
                      {{ row.diet_type ? 'Cambiar' : 'Asignar dieta' }}
                    </Button>
                    <Button v-if="row.order_id" size="sm" variant="ghost" title="Imprimir orden" @click="openPrint(`/diet-orders/${row.order_id}/print`)">
                      <Printer class="h-4 w-4" />
                    </Button>
                  </div>
                </TableCell>
              </TableRow>
              <TableRow v-if="!censo.length">
                <TableCell colspan="7" class="py-8 text-center text-muted-foreground">
                  Sin camas ocupadas: el censo de dietas se llena al asignar camas a los episodios.
                </TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </div>
      </CardContent>
    </Card>

    <!-- Órdenes recientes -->
    <Card class="mb-4">
      <CardHeader class="border-b border-border pb-4">
        <CardTitle class="text-base">Órdenes de dieta recientes</CardTitle>
      </CardHeader>
      <CardContent class="pt-4">
        <div class="overflow-x-auto">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Folio</TableHead>
                <TableHead>Paciente</TableHead>
                <TableHead>Dieta</TableHead>
                <TableHead>Estado</TableHead>
                <TableHead>Inicio</TableHead>
                <TableHead>Fin</TableHead>
                <TableHead>Indicó</TableHead>
                <TableHead class="text-right">Acciones</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              <TableRow v-for="o in recentOrders" :key="o.id">
                <TableCell class="font-mono text-xs tabular-nums">{{ o.folio }}</TableCell>
                <TableCell>{{ o.patient_name }}</TableCell>
                <TableCell>
                  {{ o.diet_type }}
                  <Badge v-if="o.is_npo" class="ml-1 bg-rose-500/10 text-rose-700">NPO</Badge>
                </TableCell>
                <TableCell><Badge :class="statusClass(o.status)">{{ o.status_label }}</Badge></TableCell>
                <TableCell class="tabular-nums text-muted-foreground">{{ o.starts_at }}</TableCell>
                <TableCell class="tabular-nums text-muted-foreground">{{ o.ends_at ?? '—' }}</TableCell>
                <TableCell class="text-muted-foreground">{{ o.ordered_by ?? '—' }}</TableCell>
                <TableCell class="text-right">
                  <div class="flex justify-end gap-1">
                    <Button v-if="o.status === 'activa'" size="sm" variant="ghost" @click="openSuspend(o)">Suspender</Button>
                    <Button v-if="o.status === 'suspendida'" size="sm" variant="ghost" @click="setStatus(o, 'activa')">Reanudar</Button>
                    <Button size="sm" variant="ghost" title="Imprimir orden" @click="openPrint(`/diet-orders/${o.id}/print`)">
                      <Printer class="h-4 w-4" />
                    </Button>
                  </div>
                </TableCell>
              </TableRow>
              <TableRow v-if="!recentOrders.length">
                <TableCell colspan="8" class="py-8 text-center text-muted-foreground">Aún no hay órdenes de dieta.</TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </div>
      </CardContent>
    </Card>

    <!-- Catálogo de dietas (white label) -->
    <Card>
      <CardHeader class="flex flex-row items-center justify-between border-b border-border pb-4">
        <div>
          <CardTitle class="text-base">Catálogo de dietas del hospital</CardTitle>
          <p class="mt-1 text-sm text-muted-foreground">Configuración white label: cada hospital define sus dietas.</p>
        </div>
        <Button variant="secondary" @click="openType(null)"><Plus class="h-4 w-4" /> Nueva dieta</Button>
      </CardHeader>
      <CardContent class="pt-4">
        <div class="overflow-x-auto">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Dieta</TableHead>
                <TableHead>Descripción</TableHead>
                <TableHead>NPO</TableHead>
                <TableHead>Activa</TableHead>
                <TableHead class="text-right">Acciones</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              <TableRow v-for="t in dietTypes" :key="t.id">
                <TableCell class="font-medium">{{ t.name }}</TableCell>
                <TableCell class="max-w-[340px] truncate text-muted-foreground">{{ t.description ?? '—' }}</TableCell>
                <TableCell>
                  <Badge v-if="t.is_npo" class="bg-rose-500/10 text-rose-700">Ayuno</Badge>
                  <span v-else class="text-muted-foreground">—</span>
                </TableCell>
                <TableCell>
                  <Badge :class="t.active ? 'bg-emerald-500/10 text-emerald-700' : 'bg-slate-500/10 text-slate-600'">
                    {{ t.active ? 'Sí' : 'No' }}
                  </Badge>
                </TableCell>
                <TableCell class="text-right">
                  <Button size="sm" variant="ghost" @click="openType(t)">Editar</Button>
                </TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </div>
      </CardContent>
    </Card>

    <!-- Diálogo: asignar/cambiar dieta -->
    <Dialog v-model:open="assignDialog" variant="modal" title="Orden de dieta" content-class="max-w-lg">
      <div class="flex flex-col">
        <div class="shrink-0 border-b border-border px-6 py-4">
          <h2 class="flex items-center gap-2 text-base font-semibold text-foreground">
            <Utensils class="h-[18px] w-[18px] text-primary" />
            {{ assignRow?.diet_type ? 'Cambiar dieta' : 'Asignar dieta' }} — {{ assignRow?.patient_name }}
          </h2>
          <p v-if="assignRow?.diet_type" class="mt-1 text-xs text-muted-foreground">
            La dieta actual ({{ assignRow.diet_type }}) se finaliza y queda en el historial del episodio.
          </p>
        </div>
        <div class="space-y-3 px-6 py-5">
          <div>
            <Label class="mb-1 block text-xs">Dieta</Label>
            <select v-model="assignForm.diet_type_id" class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm" @change="applyTypeDefaults">
              <option :value="null" disabled>Selecciona la dieta…</option>
              <option v-for="t in activeTypes" :key="t.id" :value="t.id">{{ t.name }}</option>
            </select>
          </div>
          <div>
            <Label class="mb-1 block text-xs">Restricciones (opcional)</Label>
            <Input v-model="assignForm.restrictions" placeholder="p. ej. sin irritantes, sin lácteos" />
          </div>
          <div>
            <Label class="mb-1 block text-xs">Indicaciones a cocina / paciente (opcional)</Label>
            <textarea
              v-model="assignForm.indications"
              rows="3"
              class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
              placeholder="Se precargan las indicaciones sugeridas de la dieta seleccionada"
            ></textarea>
          </div>
          <details class="rounded-md border border-border px-3 py-2">
            <summary class="cursor-pointer text-xs font-medium text-muted-foreground">Plan por tiempos de comida (opcional)</summary>
            <div class="mt-2 space-y-2">
              <div v-for="(slotLabel, slot) in mealSlots" :key="slot">
                <Label class="mb-1 block text-xs">{{ slotLabel }}</Label>
                <Input v-model="assignForm.meal_plan[slot]" :placeholder="`Indicación para ${slotLabel.toLowerCase()}`" />
              </div>
            </div>
          </details>
        </div>
        <div class="flex justify-end gap-2 border-t border-border px-6 py-4">
          <Button variant="secondary" :disabled="saving" @click="assignDialog = false">Cancelar</Button>
          <Button :disabled="saving || !assignForm.diet_type_id" @click="submitAssign">Guardar orden</Button>
        </div>
      </div>
    </Dialog>

    <!-- Diálogo: suspender orden -->
    <Dialog v-model:open="suspendDialog" variant="modal" title="Suspender dieta" content-class="max-w-md">
      <div class="flex flex-col">
        <div class="shrink-0 border-b border-border px-6 py-4">
          <h2 class="text-base font-semibold text-foreground">Suspender {{ suspendOrder?.folio }}</h2>
        </div>
        <div class="space-y-3 px-6 py-5">
          <div>
            <Label class="mb-1 block text-xs">Motivo</Label>
            <Input v-model="suspendReason" placeholder="p. ej. preparación para procedimiento" />
          </div>
        </div>
        <div class="flex justify-end gap-2 border-t border-border px-6 py-4">
          <Button variant="secondary" :disabled="saving" @click="suspendDialog = false">Cancelar</Button>
          <Button :disabled="saving" @click="submitSuspend">Suspender</Button>
        </div>
      </div>
    </Dialog>

    <!-- Diálogo: alta/edición de dieta del catálogo -->
    <Dialog v-model:open="typeDialog" variant="modal" title="Dieta del catálogo" content-class="max-w-md">
      <div class="flex flex-col">
        <div class="shrink-0 border-b border-border px-6 py-4">
          <h2 class="text-base font-semibold text-foreground">{{ typeForm.id ? 'Editar dieta' : 'Nueva dieta' }}</h2>
        </div>
        <div class="space-y-3 px-6 py-5">
          <div>
            <Label class="mb-1 block text-xs">Nombre</Label>
            <Input v-model="typeForm.name" placeholder="p. ej. Dieta blanda" />
          </div>
          <div>
            <Label class="mb-1 block text-xs">Descripción (opcional)</Label>
            <Input v-model="typeForm.description" placeholder="Cuándo se indica" />
          </div>
          <div>
            <Label class="mb-1 block text-xs">Indicaciones sugeridas (se precargan al asignar)</Label>
            <textarea v-model="typeForm.default_indications" rows="3" class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm"></textarea>
          </div>
          <div class="flex items-center gap-4">
            <label class="flex items-center gap-2 text-sm">
              <input v-model="typeForm.is_npo" type="checkbox" class="h-4 w-4 rounded border-input" />
              Ayuno (NPO): cocina no prepara charola
            </label>
            <label class="flex items-center gap-2 text-sm">
              <input v-model="typeForm.active" type="checkbox" class="h-4 w-4 rounded border-input" />
              Activa
            </label>
          </div>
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
import { Head, router } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardHeader, CardTitle, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Dialog } from '@/Components/ui/dialog';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/ui/table';
import { Utensils, Plus, CheckCircle2, Printer, AlertTriangle } from 'lucide-vue-next';

const props = defineProps({
  censo: { type: Array, default: () => [] },
  recentOrders: { type: Array, default: () => [] },
  dietTypes: { type: Array, default: () => [] },
  mealSlots: { type: Object, default: () => ({}) },
  successMessage: String,
});

const saving = ref(false);
const errorText = ref('');

const withDiet = computed(() => props.censo.filter((r) => r.diet_type));
const withoutDiet = computed(() => props.censo.filter((r) => r.study_id && !r.diet_type));
const npoCount = computed(() => props.censo.filter((r) => r.is_npo).length);
const activeTypes = computed(() => props.dietTypes.filter((t) => t.active));

const statusClass = (s) => ({
  activa: 'bg-emerald-500/10 text-emerald-700',
  suspendida: 'bg-amber-500/10 text-amber-700',
  finalizada: 'bg-slate-500/10 text-slate-600',
}[s] ?? 'bg-slate-500/10 text-slate-600');

const openPrint = (url) => window.open(url, '_blank');

// ── Asignar / cambiar dieta ──
const assignDialog = ref(false);
const assignRow = ref(null);
const blankSlots = () => Object.fromEntries(Object.keys(props.mealSlots).map((k) => [k, '']));
const assignForm = reactive({ diet_type_id: null, restrictions: '', indications: '', meal_plan: blankSlots() });

function openAssign(row) {
  assignRow.value = row;
  assignForm.diet_type_id = null;
  assignForm.restrictions = '';
  assignForm.indications = '';
  assignForm.meal_plan = blankSlots();
  assignDialog.value = true;
}

function applyTypeDefaults() {
  const t = props.dietTypes.find((x) => x.id === assignForm.diet_type_id);
  if (t?.default_indications && !assignForm.indications) assignForm.indications = t.default_indications;
}

function submitAssign() {
  saving.value = true;
  errorText.value = '';
  router.post(`/studies/${assignRow.value.study_id}/diet-orders`, assignForm, {
    preserveScroll: true,
    onSuccess: () => { assignDialog.value = false; },
    onError: (bag) => { errorText.value = Object.values(bag)[0] ?? 'No se pudo registrar la orden.'; },
    onFinish: () => { saving.value = false; },
  });
}

// ── Suspender / reanudar ──
const suspendDialog = ref(false);
const suspendOrder = ref(null);
const suspendReason = ref('');

function openSuspend(order) {
  suspendOrder.value = order;
  suspendReason.value = '';
  suspendDialog.value = true;
}

function submitSuspend() {
  setStatus(suspendOrder.value, 'suspendida', suspendReason.value, () => { suspendDialog.value = false; });
}

function setStatus(order, status, reason = '', onDone = null) {
  saving.value = true;
  errorText.value = '';
  router.post(`/diet-orders/${order.id}/estado`, { status, reason }, {
    preserveScroll: true,
    onSuccess: () => { onDone?.(); },
    onError: (bag) => { errorText.value = Object.values(bag)[0] ?? 'No se pudo cambiar el estado.'; },
    onFinish: () => { saving.value = false; },
  });
}

// ── Catálogo ──
const typeDialog = ref(false);
const typeForm = reactive({ id: null, name: '', description: '', default_indications: '', is_npo: false, active: true });

function openType(t) {
  typeForm.id = t?.id ?? null;
  typeForm.name = t?.name ?? '';
  typeForm.description = t?.description ?? '';
  typeForm.default_indications = t?.default_indications ?? '';
  typeForm.is_npo = t?.is_npo ?? false;
  typeForm.active = t?.active ?? true;
  typeDialog.value = true;
}

function submitType() {
  saving.value = true;
  errorText.value = '';
  const opts = {
    preserveScroll: true,
    onSuccess: () => { typeDialog.value = false; },
    onError: (bag) => { errorText.value = Object.values(bag)[0] ?? 'No se pudo guardar la dieta.'; },
    onFinish: () => { saving.value = false; },
  };
  if (typeForm.id) router.put(`/dietas/tipos/${typeForm.id}`, typeForm, opts);
  else router.post('/dietas/tipos', typeForm, opts);
}
</script>
