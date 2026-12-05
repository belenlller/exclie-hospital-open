<script setup>
import { computed, ref } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Table, TableHeader, TableBody, TableRow, TableHead, TableCell } from '@/Components/ui/table';
import { BookLock, Printer, Search, AlertCircle } from 'lucide-vue-next';

/**
 * LIBRO DE CONTROL de medicamentos controlados (COFEPRIS) — consulta e impresión.
 *
 * Fracciones I, II y III del art. 226 de la Ley General de Salud. Es el documento que una
 * revisión pide por su nombre, y lo que lo vuelve auditable es la columna de EXISTENCIA: el
 * saldo con el que quedó el almacén después de cada movimiento.
 *
 * ESTA PANTALLA NO CAPTURA NADA, y eso es la decisión, no una carencia. Los asientos los
 * escriben los hechos: finalizar una receta con medicamento controlado y mover el almacén.
 * No hay botón de «nuevo asiento», ni de editar, ni de borrar — y tampoco hay ruta en el
 * servidor que los acepte. Un libro de control que se puede corregir a mano no prueba nada.
 *
 * El IMPRESO sale con los MISMOS filtros que se están viendo (periodo, medicamento, fracción,
 * unidad): lo que el inspector recibe es lo que la pantalla muestra, no otra consulta.
 */
const props = defineProps({
  entries: { type: Array, default: () => [] },
  totals: { type: Object, default: () => ({}) },
  filters: { type: Object, default: () => ({}) },
  materials: { type: Array, default: () => [] },
  fractions: { type: Array, default: () => [] },
  branches: { type: Array, default: () => [] },
  branchLocked: { type: Boolean, default: false },
  notice: { type: String, default: '' },
});

const page = usePage();
const errorList = computed(() => Object.values(page.props.errors || {}));

const desde = ref(props.filters.desde || '');
const hasta = ref(props.filters.hasta || '');
const materialId = ref(props.filters.material_id ?? '');
const fraction = ref(props.filters.fraction ?? '');
const branchId = ref(props.filters.branch_id ?? '');

/** Los filtros vigentes, ya limpios de vacíos: los usan la consulta y el impreso. */
const queryActual = () => {
  const q = { desde: desde.value, hasta: hasta.value };
  if (materialId.value) q.material_id = materialId.value;
  if (fraction.value) q.fraction = fraction.value;
  if (branchId.value) q.branch_id = branchId.value;
  return q;
};

const buscar = () => {
  router.get('/libro-controlados', queryActual(), { preserveState: true, preserveScroll: true });
};

// El impreso abre en pestaña nueva con los mismos filtros. Cada impresión deja bitácora en
// el servidor: es un documento que SALE del sistema.
const imprimir = () => {
  const qs = new URLSearchParams(queryActual()).toString();
  window.open(`/libro-controlados/imprimir?${qs}`, '_blank');
};

/** Cantidad legible: sin ceros de relleno («2» y no «2.00», pero «2.5» conserva el medio). */
const cantidad = (n) => {
  const v = Number(n ?? 0);
  return Number.isInteger(v) ? String(v) : String(v);
};

/** Color del renglón por tipo de movimiento (prescribir no descuenta; surtir sí). */
const tonoMovimiento = (mov) =>
  mov === 'salida' ? 'rose' : mov === 'entrada' ? 'emerald' : 'sky';

const hayAsientos = computed(() => props.entries.length > 0);
</script>

<template>
  <AppLayout>
    <div class="mx-auto max-w-[1280px] space-y-5">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <h2 class="flex items-center gap-2 text-lg font-semibold text-foreground">
          <BookLock class="h-[18px] w-[18px] text-primary" /> Libro de control de medicamentos controlados
        </h2>
        <Button variant="ghost" size="sm" title="Imprimir el libro con los filtros actuales" @click="imprimir">
          <Printer class="h-4 w-4" /> Imprimir libro
        </Button>
      </div>

      <div v-if="errorList.length" class="space-y-1 rounded-md border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700">
        <div v-for="(err, i) in errorList" :key="i" class="flex items-start gap-2">
          <AlertCircle class="mt-0.5 h-4 w-4 shrink-0" /> <span>{{ err }}</span>
        </div>
      </div>

      <p class="rounded-md border border-amber-200 bg-amber-50/70 px-3 py-2 text-[12px] text-amber-800">
        {{ notice }}
      </p>

      <!-- Filtros: periodo (obligatorio), medicamento, fracción y unidad. -->
      <Card>
        <CardContent class="grid gap-3 py-4 md:grid-cols-5">
          <div>
            <Label class="text-xs">Desde</Label>
            <Input v-model="desde" type="date" />
          </div>
          <div>
            <Label class="text-xs">Hasta</Label>
            <Input v-model="hasta" type="date" />
          </div>
          <div>
            <Label class="text-xs">Medicamento</Label>
            <Select v-model="materialId">
              <option value="">Todos los controlados</option>
              <option v-for="m in materials" :key="m.id" :value="m.id">
                {{ m.name }}{{ m.presentation ? ' · ' + m.presentation : '' }}
              </option>
            </Select>
          </div>
          <div>
            <Label class="text-xs">Fracción</Label>
            <Select v-model="fraction">
              <option value="">I, II y III</option>
              <option v-for="f in fractions" :key="f.value" :value="f.value">{{ f.label }}</option>
            </Select>
          </div>
          <div class="flex items-end gap-2">
            <div v-if="!branchLocked" class="flex-1">
              <Label class="text-xs">Unidad</Label>
              <Select v-model="branchId">
                <option value="">Todas</option>
                <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
              </Select>
            </div>
            <Button size="sm" @click="buscar"><Search class="h-4 w-4" /> Consultar</Button>
          </div>
        </CardContent>
      </Card>

      <!-- Totales del periodo. Se muestran separados a propósito: prescrito NO descuenta
           existencia (la receta puede surtirse en otra farmacia), salidas sí, y entradas
           son devoluciones. Un total único no cuadraría con ningún almacén. -->
      <div class="grid gap-3 sm:grid-cols-4">
        <Card><CardContent class="py-3">
          <p class="text-[11px] uppercase tracking-wide text-muted-foreground">Prescrito</p>
          <p class="text-xl font-semibold tabular-nums text-foreground">{{ cantidad(totals.prescrito) }}</p>
        </CardContent></Card>
        <Card><CardContent class="py-3">
          <p class="text-[11px] uppercase tracking-wide text-muted-foreground">Salidas (surtido)</p>
          <p class="text-xl font-semibold tabular-nums text-foreground">{{ cantidad(totals.salidas) }}</p>
        </CardContent></Card>
        <Card><CardContent class="py-3">
          <p class="text-[11px] uppercase tracking-wide text-muted-foreground">Entradas / devoluciones</p>
          <p class="text-xl font-semibold tabular-nums text-foreground">{{ cantidad(totals.entradas) }}</p>
        </CardContent></Card>
        <Card><CardContent class="py-3">
          <p class="text-[11px] uppercase tracking-wide text-muted-foreground">Saldo al cierre</p>
          <p class="text-xl font-semibold tabular-nums text-foreground">
            {{ totals.saldo_final === null || totals.saldo_final === undefined ? '—' : cantidad(totals.saldo_final) }}
          </p>
        </CardContent></Card>
      </div>

      <Card>
        <CardContent class="py-3">
          <div class="overflow-x-auto">
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead class="w-[3rem]">Núm.</TableHead>
                  <TableHead class="w-[7rem]">Fecha</TableHead>
                  <TableHead>Medicamento</TableHead>
                  <TableHead>Paciente</TableHead>
                  <TableHead>Médico</TableHead>
                  <TableHead class="w-[7rem]">Cédula</TableHead>
                  <TableHead class="w-[8rem]">Folio</TableHead>
                  <TableHead class="w-[8rem]">Movimiento</TableHead>
                  <TableHead class="w-[5rem] text-right">Cantidad</TableHead>
                  <TableHead class="w-[6rem] text-right">Existencia</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                <TableRow v-for="(e, i) in entries" :key="e.id">
                  <TableCell class="tabular-nums text-muted-foreground">{{ i + 1 }}</TableCell>
                  <TableCell class="whitespace-nowrap tabular-nums">
                    {{ e.date }} <span class="text-muted-foreground">{{ e.time }}</span>
                  </TableCell>
                  <TableCell>
                    <span class="font-medium text-foreground">{{ e.material }}</span>
                    <span v-if="e.presentation" class="text-muted-foreground"> · {{ e.presentation }}</span>
                    <div class="text-[11px] text-muted-foreground">{{ e.fraction_label }}</div>
                  </TableCell>
                  <TableCell>{{ e.patient }}</TableCell>
                  <TableCell>{{ e.doctor }}</TableCell>
                  <TableCell class="tabular-nums">{{ e.license || '—' }}</TableCell>
                  <TableCell class="tabular-nums">{{ e.folio || '—' }}</TableCell>
                  <TableCell>
                    <Badge :tone="tonoMovimiento(e.movement)">{{ e.movement_label }}</Badge>
                  </TableCell>
                  <TableCell class="text-right tabular-nums">{{ cantidad(e.quantity) }}</TableCell>
                  <TableCell class="text-right font-semibold tabular-nums">{{ cantidad(e.balance_after) }}</TableCell>
                </TableRow>
              </TableBody>
            </Table>
          </div>

          <p v-if="!hayAsientos" class="py-6 text-center text-xs text-muted-foreground">
            Sin movimientos de medicamentos controlados en el periodo seleccionado.
          </p>
        </CardContent>
      </Card>
    </div>
  </AppLayout>
</template>
