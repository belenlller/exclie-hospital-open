<template>
  <AppLayout>
    <Head title="Captura de resultados" />

    <!-- Flash de éxito (mismo patrón que Interpretations/Inventory) -->
    <div
      v-if="successMessage"
      class="mb-4 flex items-start gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700"
      role="status"
    >
      <CheckCircle2 class="mt-0.5 h-4 w-4 shrink-0" />
      <span>{{ successMessage }}</span>
    </div>

    <Card>
      <CardHeader class="flex flex-row items-start justify-between border-b border-border pb-4">
        <div>
        <CardTitle class="flex items-center gap-2 text-base">
          <ClipboardList class="h-[18px] w-[18px] text-primary" />
          Captura de resultados
        </CardTitle>
        <p class="mt-1 text-sm text-muted-foreground">
          Estudio #{{ study.id }}
          <span v-if="study.patient"> — {{ study.patient.name }}</span>
        </p>
        <Link href="/main" class="mt-1 inline-block text-xs text-primary hover:underline">← Volver a la lista de trabajo</Link>
        </div>
        <div class="flex items-center gap-2">
          <!-- Dictado de valores: el químico dicta "hemoglobina diez punto nueve,
               glucosa ciento dieciocho…" y la IA reparte por analito. -->
          <SmartDictateButton
            v-if="analytes.length"
            :fields="analytes.map((a) => ({
              key: String(a.analyte_id),
              label: `${a.name}${a.unit_ucum ? ' (' + a.unit_ucum + ')' : ''}`,
              type: 'text',
            }))"
            :context="`Captura de resultados de laboratorio del estudio ${study.id}`"
            label="Dictar resultados"
            @apply="applyDictation"
          />
          <a
            :href="`/studies/${study.id}/results/print`" target="_blank"
            class="inline-flex h-9 items-center gap-1.5 rounded-md border border-border px-3 text-sm font-medium text-foreground transition-colors hover:bg-muted"
          >
            <Printer class="h-4 w-4" /> Imprimir reporte
          </a>
        </div>
      </CardHeader>

      <CardContent class="pt-6">
        <p v-if="analytes.length === 0" class="text-sm text-muted-foreground">
          Este estudio no tiene analitos ordenados para capturar.
        </p>

        <Table v-else>
          <TableHeader>
            <TableRow>
              <TableHead>Analito</TableHead>
              <TableHead>Valor vigente</TableHead>
              <TableHead>Bandera</TableHead>
              <TableHead class="w-[42%]">Capturar</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            <TableRow v-for="a in analytes" :key="a.analyte_id">
              <!-- Analito + LOINC/UCUM -->
              <TableCell>
                <div class="font-medium text-foreground">{{ a.name }}</div>
                <div class="text-xs text-muted-foreground">
                  <span v-if="a.loinc_code">LOINC {{ a.loinc_code }}</span>
                  <span v-if="a.unit_ucum"> · {{ a.unit_ucum }}</span>
                </div>
              </TableCell>

              <!-- Valor vigente (versión / capturó) -->
              <TableCell>
                <template v-if="a.result">
                  <div class="font-medium text-foreground">
                    {{ a.result.value_num ?? a.result.value_text }}
                    <span v-if="a.result.unit_ucum" class="text-xs text-muted-foreground">{{ a.result.unit_ucum }}</span>
                  </div>
                  <div class="text-xs text-muted-foreground">
                    v{{ a.result.version }}
                    <span v-if="a.result.entered_by"> · {{ a.result.entered_by }}</span>
                  </div>
                </template>
                <span v-else class="text-xs text-muted-foreground">Sin captura</span>
              </TableCell>

              <!-- Bandera derivada y pintada server-side (§6): color viene del backend -->
              <TableCell>
                <Badge v-if="a.result" :tone="badgeTone(a.result.flag.color)">
                  {{ a.result.flag.label }}
                  <span v-if="a.result.flag.symbol" class="ml-1">{{ a.result.flag.symbol }}</span>
                </Badge>
                <span v-else class="text-xs text-muted-foreground">—</span>
              </TableCell>

              <!-- Formulario de captura por analito -->
              <TableCell>
                <form class="flex flex-wrap items-end gap-2" @submit.prevent="submit(a)">
                  <div class="space-y-1">
                    <label class="text-xs font-medium text-muted-foreground">Valor</label>
                    <Input
                      v-model="forms[a.analyte_id].value_num"
                      type="number"
                      step="any"
                      inputmode="decimal"
                      placeholder="Numérico"
                      class="w-28"
                    />
                  </div>
                  <div class="space-y-1">
                    <label class="text-xs font-medium text-muted-foreground">o Texto</label>
                    <Input
                      v-model="forms[a.analyte_id].value_text"
                      type="text"
                      placeholder="Cualitativo"
                      class="w-32"
                    />
                  </div>
                  <Button type="submit" size="sm" :disabled="busyId === a.analyte_id">
                    <Save class="h-4 w-4" />
                    Guardar
                  </Button>
                  <p
                    v-if="errors[a.analyte_id]"
                    class="w-full text-xs text-rose-600"
                    role="alert"
                  >
                    {{ errors[a.analyte_id] }}
                  </p>
                </form>
              </TableCell>
            </TableRow>
          </TableBody>
        </Table>
      </CardContent>
    </Card>
  </AppLayout>
</template>

<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { reactive, ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardHeader, CardTitle, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/ui/table';
import { ClipboardList, CheckCircle2, Save, Printer } from 'lucide-vue-next';
import SmartDictateButton from '@/Components/SmartDictateButton.vue';

const props = defineProps({
  study: { type: Object, required: true },
  analytes: { type: Array, default: () => [] },
  successMessage: String,
});

// Un borrador de captura por analito (numérico o textual). No se cachea nada del flag:
// el backend lo deriva al releer tras el POST.
const forms = reactive(
  Object.fromEntries(
    props.analytes.map((a) => [a.analyte_id, { value_num: '', value_text: '' }]),
  ),
);
const errors = reactive({});
const busyId = ref(null);

// El color semántico (teal/amber/slate) lo decide el backend (§6). Aquí solo se adapta
// el token 'slate' a la tono 'neutral' del componente Badge; sin re-mapear la semántica.
function badgeTone(color) {
  return color === 'slate' ? 'neutral' : color;
}

// Dictado → repartir cada valor a su borrador (numérico si parsea; texto si no).
function applyDictation(vals) {
  Object.entries(vals).forEach(([key, value]) => {
    const draft = forms[key];
    if (!draft || value === null || value === undefined || value === '') return;
    const num = Number(String(value).replace(',', '.'));
    if (Number.isFinite(num)) draft.value_num = String(num);
    else draft.value_text = String(value);
  });
}

function submit(analyte) {
  const draft = forms[analyte.analyte_id];
  errors[analyte.analyte_id] = null;
  busyId.value = analyte.analyte_id;

  router.post(
    '/results',
    {
      study_id: props.study.id,
      analyte_id: analyte.analyte_id,
      value_num: draft.value_num === '' ? null : draft.value_num,
      value_text: draft.value_text === '' ? null : draft.value_text,
    },
    {
      preserveScroll: true,
      onSuccess: () => {
        draft.value_num = '';
        draft.value_text = '';
      },
      onError: (bag) => {
        errors[analyte.analyte_id] =
          bag.value_num || bag.value_text || bag.analyte_id || 'No se pudo guardar el resultado.';
      },
      onFinish: () => {
        busyId.value = null;
      },
    },
  );
}
</script>
