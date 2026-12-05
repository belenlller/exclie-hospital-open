<script setup>
/**
 * Laboratorios / estudios preoperatorios (NOM-026).
 *
 * Se extrajo de Interpretations.vue para poder usarlo TAMBIÉN en la Lista de Trabajo:
 * quien realmente recibe y captura estos documentos es RECEPCIÓN, y si no puede hacerlo
 * desde su pantalla, los estudios no entran al expediente hasta que el caso llega a
 * Procedimientos (ya con el médico), que es demasiado tarde.
 *
 * Autocontenido: recibe el estudio y emite `refresh` para que la pantalla recargue.
 */
import { ref, computed } from 'vue';
import { router } from '@inertiajs/vue3';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Textarea } from '@/Components/ui/textarea';
import { Select } from '@/Components/ui/select';
import { AlertTriangle, CheckCircle2, Plus, Printer, Trash2, Upload } from 'lucide-vue-next';

const props = defineProps({
  study: { type: Object, required: true },
  labTests: { type: Object, default: () => ({}) },
  requiredPreop: { type: Array, default: () => [] },
  // En el panel lateral de recepción el ancho es la mitad: apila los campos.
  compact: { type: Boolean, default: false },
});
const emit = defineEmits(['refresh']);
const refresh = () => emit('refresh');

const formatDate = (d) => (d ? new Date(d).toLocaleDateString('es-MX', { day: '2-digit', month: 'short', year: 'numeric' }) : '');

// ── Semáforo preoperatorio ────────────────────────────────────────────────
const labOrders = computed(() => props.study?.lab_orders ?? []);
const loadedTestKeys = computed(() => new Set(
  labOrders.value.flatMap((o) => (o.items ?? []).filter((i) => i.status === 'cargado').map((i) => i.test_key)),
));
const preopChecklist = computed(() => {
  const labs = (props.requiredPreop ?? []).map((key) => ({
    label: props.labTests?.[key]?.name ?? key,
    ok: loadedTestKeys.value.has(key),
  }));
  const s = props.study ?? {};
  return [
    ...labs,
    { label: 'Consentimiento firmado', ok: (s.consent_forms ?? []).some((c) => c.type === 'procedimiento' && c.signed_at) },
    // La valoración cuenta hecha con el texto libre viejo O con el formato estructurado nuevo
    // (pre_eval, F3b): basta que tenga plan anestésico o ASA capturado.
    { label: 'Valoración preanestésica', ok: !!(s.anesthesia_record?.pre_assessment || s.anesthesia_record?.pre_eval?.plan || s.anesthesia_record?.pre_eval?.asa) },
    { label: 'Ayuno confirmado', ok: !!s.surgery?.fasting_confirmed },
  ];
});

// ── Nueva solicitud ───────────────────────────────────────────────────────
const labForm = ref({ tests: [], other_name: '', notes: '' });
const labSaving = ref(false);
const saveLabOrder = () => {
  labSaving.value = true;
  router.post(`/studies/${props.study.id}/lab-orders`, labForm.value, {
    preserveScroll: true,
    onSuccess: () => { labForm.value = { tests: [], other_name: '', notes: '' }; refresh(); },
    onFinish: () => { labSaving.value = false; },
  });
};
const deleteLabOrder = (o) => {
  if (!window.confirm('¿Eliminar esta solicitud de estudios?')) return;
  router.delete(`/lab-orders/${o.id}`, { preserveScroll: true, onSuccess: refresh });
};
const openLabPrint = (o) => window.open(`/lab-orders/${o.id}/print`, '_blank');

// ── Resultado por renglón: PDF y/o valores con rango de referencia ────────
const resultEditor = ref({ itemId: null, file: null, values: [] });
const labResultSaving = ref(false);
const toggleResultEditor = (item) => {
  resultEditor.value = resultEditor.value.itemId === item.id
    ? { itemId: null, file: null, values: [] }
    : { itemId: item.id, file: null, values: (item.values ?? []).map((v) => ({ ...v })) };
};
const submitLabResult = (item) => {
  labResultSaving.value = true;
  const values = resultEditor.value.values.filter((v) => v.label && `${v.value ?? ''}`.trim());
  router.post(`/lab-items/${item.id}/result`, { file: resultEditor.value.file, values }, {
    forceFormData: true,
    preserveScroll: true,
    onSuccess: () => { resultEditor.value = { itemId: null, file: null, values: [] }; refresh(); },
    onFinish: () => { labResultSaving.value = false; },
  });
};

// ── Documentos del procedimiento (PDF/imagen) ─────────────────────────────
const studyFiles = computed(() => props.study?.clinical_files ?? []);
const docForm = ref({ title: '', kind: 'laboratorio', file: null });
const docSaving = ref(false);
const uploadStudyDoc = () => {
  docSaving.value = true;
  router.post(`/patients/${props.study.patient_id}/files`, { ...docForm.value, study_id: props.study.id }, {
    forceFormData: true,
    preserveScroll: true,
    onSuccess: () => { docForm.value = { title: '', kind: 'laboratorio', file: null }; refresh(); },
    onFinish: () => { docSaving.value = false; },
  });
};
</script>

<template>
  <div class="space-y-4 py-4">
    <!-- Semáforo preoperatorio -->
    <div class="rounded-md border border-border p-3">
      <h4 class="mb-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Checklist preoperatorio (NOM-026)</h4>
      <div class="flex flex-wrap gap-2">
        <Badge v-for="c in preopChecklist" :key="c.label" :tone="c.ok ? 'emerald' : 'amber'">
          <CheckCircle2 v-if="c.ok" class="h-3 w-3" /><AlertTriangle v-else class="h-3 w-3" /> {{ c.label }}
        </Badge>
      </div>
    </div>

    <!-- Nueva solicitud -->
    <div class="space-y-3 rounded-md border border-border bg-muted/20 p-3">
      <h4 class="text-sm font-semibold text-foreground">Nueva solicitud de estudios</h4>
      <div :class="['grid gap-1.5', compact ? 'grid-cols-1' : 'grid-cols-1 sm:grid-cols-2 lg:grid-cols-3']">
        <label v-for="(t, key) in labTests" :key="key" class="flex items-center gap-2 text-xs text-foreground">
          <input v-model="labForm.tests" type="checkbox" class="h-4 w-4 rounded border-border" :value="key" />
          {{ t.name }} <span v-if="requiredPreop.includes(key)" class="text-[10px] font-semibold text-primary">(preop)</span>
        </label>
      </div>
      <Input v-if="labForm.tests.includes('otro')" v-model="labForm.other_name" placeholder="Nombre del otro estudio" />
      <Textarea v-model="labForm.notes" rows="2" placeholder="Indicaciones para el paciente/laboratorio (opcional)" />
      <Button type="button" :disabled="!labForm.tests.length || labSaving" @click="saveLabOrder">
        <Plus class="h-4 w-4" /> Crear solicitud
      </Button>
    </div>

    <!-- Solicitudes existentes -->
    <div v-for="o in labOrders" :key="o.id" class="rounded-md border border-border bg-card p-3">
      <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
        <span class="text-xs text-muted-foreground">
          Solicitud <span class="font-mono tabular-nums">LAB-{{ o.id }}</span> · {{ o.orderer?.name ?? '—' }} · <span class="font-mono tabular-nums">{{ formatDate(o.created_at) }}</span>
        </span>
        <span class="flex items-center gap-2">
          <Badge :tone="o.status === 'completo' ? 'emerald' : (o.status === 'parcial' ? 'amber' : 'neutral')">{{ o.status }}</Badge>
          <button type="button" class="flex items-center gap-1 text-xs font-medium text-primary hover:underline" @click="openLabPrint(o)">
            <Printer class="h-3 w-3" /> Imprimir
          </button>
          <button v-if="o.status === 'solicitado'" type="button" class="text-xs font-medium text-rose-600 hover:underline" @click="deleteLabOrder(o)">Eliminar</button>
        </span>
      </div>
      <div v-for="item in o.items" :key="item.id" class="border-t border-border/60 py-2">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <span class="text-sm text-foreground">
            {{ item.test_name }}
            <span v-if="item.loinc" class="font-mono text-[10px] text-muted-foreground">LOINC {{ item.loinc }}</span>
          </span>
          <span class="flex items-center gap-2">
            <Badge v-if="item.has_abnormal" tone="rose"><AlertTriangle class="h-3 w-3" /> Valores anormales</Badge>
            <Badge :tone="item.status === 'cargado' ? 'emerald' : 'amber'">{{ item.status === 'cargado' ? 'Resultado cargado' : 'Pendiente' }}</Badge>
            <a v-if="item.clinical_file_id" :href="`/clinical-files/${item.clinical_file_id}`" target="_blank" class="text-xs font-medium text-primary hover:underline">Ver documento</a>
            <button type="button" class="text-xs font-medium text-primary hover:underline" @click="toggleResultEditor(item)">
              {{ resultEditor.itemId === item.id ? 'Cerrar' : (item.status === 'cargado' ? 'Actualizar' : 'Cargar resultado') }}
            </button>
          </span>
        </div>
        <div v-if="(item.values || []).length" class="mt-1 flex flex-wrap gap-x-4 gap-y-0.5 text-xs">
          <span v-for="(v, i) in item.values" :key="i" :class="v.abnormal ? 'font-semibold text-rose-600' : 'text-muted-foreground'">
            {{ v.label }}: <span class="font-mono tabular-nums">{{ v.value }}</span> {{ v.unit }}
            <template v-if="v.ref_low != null || v.ref_high != null">(ref {{ v.ref_low ?? '' }}–{{ v.ref_high ?? '' }})</template>
          </span>
        </div>
        <div v-if="resultEditor.itemId === item.id" class="mt-2 space-y-2 rounded-md border border-border bg-muted/20 p-2">
          <div class="flex items-center gap-2">
            <input type="file" accept=".pdf,image/*" class="text-xs" @change="(e) => (resultEditor.file = e.target.files[0] ?? null)" />
            <span class="text-[10px] text-muted-foreground">PDF/imagen del resultado (laboratorio externo)</span>
          </div>
          <div v-for="(v, i) in resultEditor.values" :key="i" :class="['grid items-center gap-1', compact ? 'grid-cols-2' : 'grid-cols-2 sm:grid-cols-6']">
            <Input v-model="v.label" placeholder="Analito (ej. Hb)" class="text-xs" />
            <Input v-model="v.value" placeholder="Valor" class="font-mono text-xs tabular-nums" />
            <Input v-model="v.unit" placeholder="Unidad" class="text-xs" />
            <Input v-model="v.ref_low" type="number" step="any" placeholder="Ref. mín" class="text-xs" />
            <Input v-model="v.ref_high" type="number" step="any" placeholder="Ref. máx" class="text-xs" />
            <button type="button" class="justify-self-start text-muted-foreground hover:text-rose-600" @click="resultEditor.values.splice(i, 1)"><Trash2 class="h-3.5 w-3.5" /></button>
          </div>
          <div class="flex flex-wrap gap-2">
            <Button type="button" variant="secondary" size="sm" @click="resultEditor.values.push({ label: '', value: '', unit: '', ref_low: null, ref_high: null })">
              <Plus class="h-3.5 w-3.5" /> Agregar valor
            </Button>
            <Button type="button" size="sm" :disabled="labResultSaving || (!resultEditor.file && !resultEditor.values.some((v) => v.label && v.value))" @click="submitLabResult(item)">
              <Upload class="h-3.5 w-3.5" /> Guardar resultado
            </Button>
          </div>
        </div>
      </div>
    </div>
    <p v-if="!labOrders.length" class="py-4 text-center text-xs text-muted-foreground">Sin solicitudes de estudios para este procedimiento.</p>

    <!-- Repositorio documental del procedimiento -->
    <div class="space-y-3 rounded-md border border-border p-3">
      <h4 class="text-sm font-semibold text-foreground">Documentos del procedimiento (PDF)</h4>
      <div class="flex flex-wrap items-end gap-2">
        <div class="min-w-48 flex-1"><Label class="text-xs">Título</Label>
          <Input v-model="docForm.title" placeholder="ej. Valoración cardiológica" /></div>
        <div><Label class="text-xs">Tipo</Label>
          <Select v-model="docForm.kind" class="w-36">
            <option value="laboratorio">Laboratorio</option>
            <option value="imagen">Imagen</option>
            <option value="otro">Otro</option>
          </Select></div>
        <input type="file" accept=".pdf,image/*" class="text-xs" @change="(e) => (docForm.file = e.target.files[0] ?? null)" />
        <Button type="button" size="sm" :disabled="!docForm.title || !docForm.file || docSaving" @click="uploadStudyDoc">
          <Upload class="h-3.5 w-3.5" /> Subir
        </Button>
      </div>
      <div v-for="f in studyFiles" :key="f.id" class="flex items-center justify-between border-t border-border/60 py-1.5 text-sm">
        <span class="text-foreground">{{ f.title }} <span class="text-xs text-muted-foreground">· {{ f.kind }} · {{ f.uploader?.name ?? '—' }}</span></span>
        <a :href="`/clinical-files/${f.id}`" target="_blank" class="text-xs font-medium text-primary hover:underline">Ver / descargar</a>
      </div>
      <p v-if="!studyFiles.length" class="text-center text-xs text-muted-foreground">Sin documentos adjuntos.</p>
    </div>
  </div>
</template>
