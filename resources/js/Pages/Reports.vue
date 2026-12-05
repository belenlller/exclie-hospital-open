<script setup>
import { reactive, computed } from 'vue';
import { router } from '@inertiajs/vue3';
import {
  BarChart3, Building2, Layers, Activity, Search, Download, ScrollText, Wallet,
  GraduationCap, TrendingUp, FileText, SlidersHorizontal, UserX, CreditCard, HeartPulse,
} from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardHeader, CardTitle, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import BarReport from '@/charts/BarReport.vue';

/**
 * REPORTES — modelo del legacy `/reporte`. Un solo motor de montos vive en el servidor
 * (`app/Domain/Reports/SabanaService.php`): aquí solo se PINTA lo que ya viene calculado.
 * Ninguna cifra se recalcula en el cliente — si la vista sumara por su cuenta volveríamos
 * al problema que este módulo corrige (dos números para el mismo periodo).
 */
const props = defineProps({
  tipo: { type: String, default: 'sabana' },
  report: { type: Object, default: () => ({}) },
  filters: { type: Object, default: () => ({}) },
  catalogs: { type: Object, default: () => ({}) },
  branchLocked: { type: Boolean, default: false },
  // Segunda puerta al mismo motor (`/reportes/terapias`): el servidor recorta la lista de
  // tipos ofrecidos y dice sobre qué ruta recargar/exportar. `null` = módulo completo.
  allowedTypes: { type: Array, default: null },
  basePath: { type: String, default: '/reports' },
});

const ALL_REPORT_TYPES = [
  { value: 'sabana', title: 'Sábana', desc: 'Línea por servicio, montos auditables', icon: ScrollText },
  { value: 'corte', title: 'Corte de caja', desc: 'Cobrado vs no cobrado, por cajero', icon: Wallet },
  { value: 'productividad', title: 'Productividad', desc: 'Por médico responsable y técnico', icon: Activity },
  { value: 'modalidad', title: 'Por departamento', desc: 'Demanda e ingreso por departamento', icon: Layers },
  { value: 'directivo', title: 'Directivo', desc: 'Servicios, honorarios y convenios', icon: Building2 },
  { value: 'facturas', title: 'Facturación', desc: 'CFDI del periodo y clientes receptores', icon: FileText },
  { value: 'rentabilidad', title: 'Rentabilidad', desc: 'Utilidad y margen sobre la sábana', icon: TrendingUp },
  { value: 'residentes', title: 'Residentes', desc: 'KPIs docentes del Hospital Escuela', icon: GraduationCap },
  { value: 'sinmedico', title: 'Sin médico que envía', desc: 'Registros a medias y su tendencia por mes', icon: UserX },
  // Décimo: NO es de periodo. Un pasivo es un saldo al día de hoy (ver ReportController).
  { value: 'puntos', title: 'Pasivo de puntos', desc: 'Lo que el programa debe, al día de hoy', icon: CreditCard },
  // Undécimo: rehabilitación. Único reporte que NO exige `ver-reportes` (lo ven admin,
  // médico y enfermería) y por eso tiene su propia entrada de menú.
  { value: 'terapias', title: 'Terapias (semanal)', desc: 'Cuántas asistieron y qué terapia se dio', icon: HeartPulse },
];

// Con `allowedTypes` la pantalla se acota a lo que esa puerta ofrece: quien entra por
// `/reportes/terapias` no ve los botones de la sábana ni del corte — no podría abrirlos.
const reportTypes = computed(() => (props.allowedTypes
  ? ALL_REPORT_TYPES.filter((t) => props.allowedTypes.includes(t.value))
  : ALL_REPORT_TYPES));

// El formulario arranca de los filtros que devolvió el servidor (fuente única).
const first = (v) => (Array.isArray(v) ? (v.length ? v[0] : '') : (v ?? ''));
const form = reactive({
  tipo: props.tipo,
  start_date: props.filters.start_date ?? '',
  end_date: props.filters.end_date ?? '',
  branch_id: props.filters.branch_id ?? '',
  payer_id: first(props.filters.payer_id),
  study_type_id: first(props.filters.study_type_id),
  modality_id: first(props.filters.modality_id),
  surgeon_id: first(props.filters.surgeon_id),
  operator_id: first(props.filters.operator_id),
  doctor_id: first(props.filters.doctor_id),
  status: first(props.filters.status),
  payment_method: first(props.filters.payment_method),
  patient_q: props.filters.patient_q ?? '',
  // Filtro propio del reporte de terapias (no existe en ReportFilters: los otros diez
  // reportes no saben qué es una terapia).
  therapy_type_id: props.filters.therapy_type_id ?? '',
});

const activeTitle = computed(() => ALL_REPORT_TYPES.find((r) => r.value === props.tipo)?.title ?? 'Reporte');

// Gráfica: la serie ya viene armada por el servidor en `report.chart`.
const chartData = computed(() => {
  if (props.report.chart) return props.report.chart;
  if (props.tipo === 'corte') {
    return [...(props.report.collected || []), ...(props.report.notCollected || [])]
      .map((r) => ({ label: r.label, value: r.total }));
  }
  return [];
});
const chartIsMoney = computed(() => props.tipo === 'corte');
const showChart = computed(() => chartData.value.length > 0);
const chartTitle = computed(() => ({
  productividad: 'Procedimientos por médico responsable',
  modalidad: 'Procedimientos por departamento',
  directivo: 'Procedimientos por servicio',
  corte: 'Cobro por forma de pago',
  sinmedico: 'Tendencia del hueco por mes (¿crece o se cierra?)',
  terapias: 'Asistencias a terapia por semana',
}[props.tipo] ?? 'Resumen'));

function money(value) {
  return '$' + Number(value || 0).toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}
function pct(value) {
  return Number(value || 0).toLocaleString('es-MX', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + '%';
}

/** Solo lo que trae valor viaja en la URL: filtros vacíos no ensucian el enlace. */
function query() {
  const out = {};
  Object.entries(form).forEach(([k, v]) => {
    if (v !== '' && v !== null && v !== undefined) out[k] = v;
  });
  return out;
}

function selectType(value) {
  form.tipo = value;
  applyFilters();
}

function applyFilters() {
  // La ruta la manda el servidor (`basePath`): la puerta de terapias recarga sobre la suya,
  // que es la única que su rol puede abrir.
  router.get(props.basePath, query(), { preserveState: true, preserveScroll: true });
}

function exportCSV() {
  window.location.href = `${props.basePath}/export?${new URLSearchParams(query()).toString()}`;
}
</script>

<template>
  <AppLayout>
    <div class="mx-auto max-w-[1400px] space-y-6">
      <!-- Selector de tipo de reporte -->
      <section>
        <h3 class="mb-3 text-sm font-semibold text-foreground">Tipo de reporte</h3>
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <button
            v-for="(t, i) in reportTypes"
            :key="t.value"
            type="button"
            @click="selectType(t.value)"
            :style="{ '--i': i }"
            :class="[
              'cr-stagger group flex items-start gap-3 rounded-lg border bg-card p-4 text-left shadow-[0_1px_2px_rgba(15,23,42,0.04)] transition-colors duration-150 ease-out focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
              tipo === t.value ? 'border-primary ring-1 ring-primary' : 'border-border hover:border-primary',
            ]"
          >
            <span
              :class="[
                'flex h-10 w-10 shrink-0 items-center justify-center rounded-lg transition-colors',
                tipo === t.value ? 'bg-teal-50 text-primary' : 'bg-muted text-muted-foreground group-hover:bg-teal-50 group-hover:text-primary',
              ]"
            >
              <component :is="t.icon" class="h-5 w-5" />
            </span>
            <span>
              <span class="block text-sm font-medium text-foreground">{{ t.title }}</span>
              <span class="mt-0.5 block text-xs text-muted-foreground">{{ t.desc }}</span>
            </span>
          </button>
        </div>
      </section>

      <!-- Filtros comunes a los nueve reportes de periodo. «Pasivo de puntos» NO los
           lleva: es un saldo al día de hoy y un rango daría una cifra que parece un
           pasivo sin serlo. Se ocultan en vez de dejarlos ahí sin efecto. -->
      <Card class="cr-rise">
        <CardHeader>
          <CardTitle class="flex items-center gap-2">
            <SlidersHorizontal class="h-[18px] w-[18px] text-primary" /> Filtros
          </CardTitle>
        </CardHeader>
        <CardContent class="space-y-4 pt-3">
          <p v-if="tipo === 'puntos'" class="rounded-md border border-amber-200 bg-amber-50/60 px-3 py-2 text-xs text-amber-900">
            Este reporte no tiene filtros: un <strong>pasivo es un saldo al día de hoy</strong>,
            no de un periodo. El histórico por mes de abajo sí es acumulado.
          </p>
          <div v-if="tipo !== 'puntos'" class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <label class="block">
              <span class="mb-1 block text-xs font-medium text-muted-foreground">Desde</span>
              <input v-model="form.start_date" type="date" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring" />
            </label>
            <label class="block">
              <span class="mb-1 block text-xs font-medium text-muted-foreground">Hasta</span>
              <input v-model="form.end_date" type="date" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring" />
            </label>
            <label class="block">
              <span class="mb-1 block text-xs font-medium text-muted-foreground">Unidad</span>
              <select v-model="form.branch_id" :disabled="branchLocked" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-60">
                <option value="">Todas las unidades</option>
                <option v-for="b in catalogs.branches" :key="b.id" :value="b.id">{{ b.name }}</option>
              </select>
            </label>
            <label class="block">
              <span class="mb-1 block text-xs font-medium text-muted-foreground">Dependencia / convenio</span>
              <select v-model="form.payer_id" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                <option value="">Todas</option>
                <option v-for="p in catalogs.payers" :key="p.id" :value="p.id">{{ p.name }}</option>
              </select>
            </label>
            <label class="block">
              <span class="mb-1 block text-xs font-medium text-muted-foreground">Servicio</span>
              <select v-model="form.study_type_id" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                <option value="">Todos</option>
                <option v-for="s in catalogs.studyTypes" :key="s.id" :value="s.id">{{ s.name }}</option>
              </select>
            </label>
            <label class="block">
              <span class="mb-1 block text-xs font-medium text-muted-foreground">Departamento</span>
              <select v-model="form.modality_id" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                <option value="">Todos</option>
                <option v-for="m in catalogs.modalities" :key="m.id" :value="m.id">{{ m.name }}</option>
              </select>
            </label>
            <label class="block">
              <span class="mb-1 block text-xs font-medium text-muted-foreground">Médico responsable</span>
              <select v-model="form.surgeon_id" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                <option value="">Todos</option>
                <option v-for="u in catalogs.surgeons" :key="u.id" :value="u.id">{{ u.name }}</option>
              </select>
            </label>
            <label class="block">
              <span class="mb-1 block text-xs font-medium text-muted-foreground">Técnico / operador</span>
              <select v-model="form.operator_id" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                <option value="">Todos</option>
                <option v-for="u in catalogs.operators" :key="u.id" :value="u.id">{{ u.name }}</option>
              </select>
            </label>
            <!--
              En «Sin médico que envía» este filtro se deshabilita a la vista: ese reporte
              vive de que el médico sea NULL, así que elegir uno dejaría la pantalla vacía.
              El servidor también lo descarta (`ReportFilters::withoutDoctorFilter`); aquí
              solo se hace visible el porqué en vez de dejar al usuario adivinando.
            -->
            <label class="block">
              <span class="mb-1 block text-xs font-medium text-muted-foreground">Médico que envía</span>
              <select v-model="form.doctor_id" :disabled="tipo === 'sinmedico'" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-60">
                <option value="">Todos</option>
                <option v-for="d in catalogs.doctors" :key="d.id" :value="d.id">{{ d.name }}</option>
              </select>
              <span v-if="tipo === 'sinmedico'" class="mt-1 block text-[11px] text-muted-foreground">No aplica: este reporte busca justo los que no lo tienen.</span>
            </label>
            <label class="block">
              <span class="mb-1 block text-xs font-medium text-muted-foreground">Estado del procedimiento</span>
              <select v-model="form.status" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                <option value="">Todos (menos cancelados)</option>
                <option v-for="s in catalogs.statuses" :key="s.value" :value="s.value">{{ s.label }}</option>
              </select>
            </label>
            <label class="block">
              <span class="mb-1 block text-xs font-medium text-muted-foreground">Forma de pago</span>
              <select v-model="form.payment_method" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                <option value="">Todas</option>
                <option v-for="m in catalogs.paymentMethods" :key="m.value" :value="m.value">{{ m.label }}</option>
              </select>
            </label>
            <label class="block">
              <span class="mb-1 block text-xs font-medium text-muted-foreground">Paciente</span>
              <input v-model="form.patient_q" type="search" placeholder="Apellido o nombre" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring" />
            </label>
            <!-- Filtro propio de terapias: solo aparece donde significa algo. -->
            <label v-if="tipo === 'terapias'" class="block">
              <span class="mb-1 block text-xs font-medium text-muted-foreground">Tipo de terapia</span>
              <select v-model="form.therapy_type_id" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                <option value="">Todas</option>
                <option v-for="t in catalogs.therapyTypes" :key="t.id" :value="t.id">{{ t.name }}</option>
              </select>
            </label>
          </div>
          <!--
            Decir en voz alta qué NO aplica, en vez de dejar que un filtro heredado del reporte
            anterior devuelva cero filas sin explicar por qué (la lección de «Sin médico que
            envía»). Una sesión de terapia no tiene dinero: dependencia, forma de pago, médico
            responsable y estatus del procedimiento no la tocan.
          -->
          <p v-if="tipo === 'terapias'" class="rounded-md border border-sky-200 bg-sky-50/60 px-3 py-2 text-xs text-sky-900">
            Este reporte usa <strong>rango de fechas, unidad, paciente y tipo de terapia</strong>. Los filtros de
            dependencia, forma de pago, médico responsable y estatus del procedimiento no aplican: una sesión de
            terapia no lleva cobro ni estatus quirúrgico.
          </p>
          <div class="flex items-center gap-2">
            <Button v-if="tipo !== 'puntos'" variant="primary" @click="applyFilters"><Search class="h-4 w-4" /> Generar</Button>
            <Button variant="secondary" @click="exportCSV"><Download class="h-4 w-4" /> Exportar CSV</Button>
          </div>
        </CardContent>
      </Card>

      <!-- Encabezado del reporte vigente -->
      <div class="flex items-center justify-between">
        <h2 class="flex items-center gap-2 text-lg font-semibold text-foreground">
          <BarChart3 class="h-[18px] w-[18px] text-primary" /> Reporte {{ activeTitle }}
        </h2>
        <!-- El pasivo no es de un periodo: pintar el rango aquí sería mentir sobre la cifra. -->
        <Badge tone="teal">
          <template v-if="tipo === 'puntos'">Al día de hoy</template>
          <template v-else>{{ filters.start_date }} — {{ filters.end_date }}</template>
        </Badge>
      </div>

      <Card v-if="showChart" class="cr-rise">
        <CardHeader>
          <CardTitle class="flex items-center gap-2"><BarChart3 class="h-[18px] w-[18px] text-primary" /> {{ chartTitle }}</CardTitle>
        </CardHeader>
        <CardContent><BarReport :data="chartData" :money="chartIsMoney" /></CardContent>
      </Card>

      <!-- ================= SÁBANA ================= -->
      <template v-if="tipo === 'sabana'">
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
          <Card v-for="(k, i) in [
            { label: 'Total c/IVA', value: report.totals?.total, tone: 'text-foreground' },
            { label: 'Pagado (caja)', value: report.totals?.paid, tone: 'text-emerald-600' },
            { label: 'Pendiente (por cobrar)', value: report.totals?.pending, tone: 'text-amber-600' },
          ]" :key="i" :style="{ '--i': i }" class="cr-stagger">
            <CardContent>
              <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">{{ k.label }}</div>
              <div :class="['mt-2 font-mono text-2xl font-semibold tabular-nums', k.tone]">{{ money(k.value) }}</div>
            </CardContent>
          </Card>
        </div>

        <Card class="cr-rise">
          <CardHeader>
            <CardTitle>Sábana — {{ report.totals?.lines || 0 }} líneas · {{ report.totals?.studies || 0 }} procedimientos</CardTitle>
          </CardHeader>
          <CardContent class="pt-3">
            <div class="max-h-[640px] overflow-auto">
              <table class="w-full">
                <thead class="sticky top-0 bg-card">
                  <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                    <th class="pb-2 font-medium">ID</th>
                    <th class="pb-2 font-medium">Fecha</th>
                    <th class="pb-2 font-medium">Hora</th>
                    <th class="pb-2 font-medium">Folio</th>
                    <th class="pb-2 font-medium">Paciente</th>
                    <th class="pb-2 font-medium">Servicio</th>
                    <th class="pb-2 font-medium">Dependencia</th>
                    <th class="pb-2 font-medium">Médico</th>
                    <th class="pb-2 text-right font-medium">s/IVA</th>
                    <th class="pb-2 text-right font-medium">IVA</th>
                    <th class="pb-2 text-right font-medium">c/IVA</th>
                    <th class="pb-2 text-center font-medium">Pago</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(l, i) in report.lines" :key="i" class="border-b border-border/60 last:border-0 transition-colors hover:bg-muted/60">
                    <td class="py-2 font-mono text-xs text-muted-foreground tabular-nums">{{ l.study_id }}</td>
                    <td class="py-2 font-mono text-xs text-muted-foreground tabular-nums">{{ l.date }}</td>
                    <td class="py-2 font-mono text-xs text-muted-foreground tabular-nums">{{ l.time }}</td>
                    <td class="py-2 font-mono text-xs text-muted-foreground tabular-nums">{{ l.folio || '—' }}</td>
                    <td class="py-2 text-sm text-foreground">{{ l.patient }}</td>
                    <td class="py-2 text-sm text-foreground">
                      {{ l.service }}
                      <span v-if="l.mark" class="ml-1 text-xs text-rose-600">· {{ l.mark }}</span>
                    </td>
                    <td class="py-2 text-xs text-muted-foreground">{{ l.payer }}</td>
                    <td class="py-2 text-xs text-muted-foreground">{{ l.surgeon }}</td>
                    <td class="py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">{{ money(l.price_subtotal) }}</td>
                    <td class="py-2 text-right font-mono text-xs text-muted-foreground tabular-nums">{{ money(l.iva) }}</td>
                    <td class="py-2 text-right font-mono text-sm font-medium text-foreground tabular-nums">{{ money(l.price_total) }}</td>
                    <td class="py-2 text-center"><Badge :tone="l.status === 'Pagado' ? 'emerald' : 'amber'">{{ l.status }}</Badge></td>
                  </tr>
                  <tr v-if="!report.lines?.length">
                    <td colspan="12" class="py-6 text-center text-xs text-muted-foreground">Sin procedimientos en el periodo</td>
                  </tr>
                </tbody>
              </table>
            </div>
          </CardContent>
        </Card>
      </template>

      <!-- ================= CORTE ================= -->
      <template v-if="tipo === 'corte'">
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
          <Card v-for="(k, i) in [
            { label: 'Cobrado (entra a caja)', value: report.totals?.collected, tone: 'text-emerald-600' },
            { label: 'No cobrado (cortesía / crédito)', value: report.totals?.not_collected, tone: 'text-amber-600' },
            { label: 'Total de cobros', value: report.totals?.total, tone: 'text-foreground' },
            { label: 'Venta del periodo', value: report.totals?.sales, tone: 'text-foreground' },
          ]" :key="i" :style="{ '--i': i }" class="cr-stagger">
            <CardContent>
              <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">{{ k.label }}</div>
              <div :class="['mt-2 font-mono text-xl font-semibold tabular-nums', k.tone]">{{ money(k.value) }}</div>
            </CardContent>
          </Card>
        </div>

        <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
          <Card class="cr-rise">
            <CardHeader><CardTitle>Cobrado — entra a caja</CardTitle></CardHeader>
            <CardContent class="pt-3">
              <table class="w-full">
                <thead>
                  <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                    <th class="pb-2 font-medium">Forma de pago</th>
                    <th class="pb-2 text-right font-medium">Cobros</th>
                    <th class="pb-2 text-right font-medium">Total</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(r, i) in report.collected" :key="i" class="border-b border-border/60 last:border-0">
                    <td class="py-2 text-sm text-foreground">{{ r.label }}</td>
                    <td class="py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">{{ r.count }}</td>
                    <td class="py-2 text-right font-mono text-sm font-medium text-emerald-600 tabular-nums">{{ money(r.total) }}</td>
                  </tr>
                  <tr v-if="!report.collected?.length"><td colspan="3" class="py-6 text-center text-xs text-muted-foreground">Sin cobros en el periodo</td></tr>
                </tbody>
              </table>
            </CardContent>
          </Card>

          <Card class="cr-rise">
            <CardHeader><CardTitle>No cobrado — venta sin dinero en caja</CardTitle></CardHeader>
            <CardContent class="pt-3">
              <table class="w-full">
                <thead>
                  <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                    <th class="pb-2 font-medium">Forma de pago</th>
                    <th class="pb-2 text-right font-medium">Cobros</th>
                    <th class="pb-2 text-right font-medium">Total</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(r, i) in report.notCollected" :key="i" class="border-b border-border/60 last:border-0">
                    <td class="py-2 text-sm text-foreground">{{ r.label }}</td>
                    <td class="py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">{{ r.count }}</td>
                    <td class="py-2 text-right font-mono text-sm font-medium text-amber-600 tabular-nums">{{ money(r.total) }}</td>
                  </tr>
                  <tr v-if="!report.notCollected?.length"><td colspan="3" class="py-6 text-center text-xs text-muted-foreground">Nada fuera de caja en el periodo</td></tr>
                </tbody>
              </table>
            </CardContent>
          </Card>
        </div>

        <Card class="cr-rise">
          <CardHeader><CardTitle>Por cajero y forma de pago</CardTitle></CardHeader>
          <CardContent class="pt-3">
            <div v-for="(c, i) in report.byCashier" :key="i" class="border-b border-border/60 py-3 last:border-0">
              <div class="flex items-center justify-between">
                <span class="text-sm font-medium text-foreground">{{ c.cashier }}</span>
                <span class="font-mono text-sm font-semibold text-foreground tabular-nums">{{ money(c.total) }} · {{ c.count }} cobros</span>
              </div>
              <div class="mt-1 flex flex-wrap gap-2">
                <Badge v-for="(m, j) in c.methods" :key="j" :tone="m.collected ? 'emerald' : 'amber'">
                  {{ m.method }}: {{ money(m.total) }}
                </Badge>
              </div>
            </div>
            <p v-if="!report.byCashier?.length" class="py-6 text-center text-xs text-muted-foreground">Sin cobros en el periodo</p>
          </CardContent>
        </Card>

        <Card class="cr-rise">
          <CardHeader><CardTitle>Resumen por dependencia / convenio</CardTitle></CardHeader>
          <CardContent class="pt-3">
            <table class="w-full">
              <thead>
                <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                  <th class="pb-2 font-medium">Dependencia</th>
                  <th class="pb-2 text-right font-medium">Pacientes</th>
                  <th class="pb-2 text-right font-medium">Procedimientos</th>
                  <th class="pb-2 text-right font-medium">Total</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(r, i) in report.byPayer" :key="i" class="border-b border-border/60 last:border-0">
                  <td class="py-2 text-sm text-foreground">{{ r.payer }}</td>
                  <td class="py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">{{ r.patients }}</td>
                  <td class="py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">{{ r.studies }}</td>
                  <td class="py-2 text-right font-mono text-sm font-medium text-foreground tabular-nums">{{ money(r.total) }}</td>
                </tr>
                <tr v-if="!report.byPayer?.length"><td colspan="4" class="py-6 text-center text-xs text-muted-foreground">Sin cobros en el periodo</td></tr>
              </tbody>
            </table>
          </CardContent>
        </Card>

        <Card class="cr-rise">
          <CardHeader><CardTitle>Pendientes de pago — {{ money(report.totals?.pending) }}</CardTitle></CardHeader>
          <CardContent class="pt-3">
            <div class="max-h-[420px] overflow-auto">
              <table class="w-full">
                <thead class="sticky top-0 bg-card">
                  <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                    <th class="pb-2 font-medium">ID</th>
                    <th class="pb-2 font-medium">Fecha</th>
                    <th class="pb-2 font-medium">Paciente</th>
                    <th class="pb-2 font-medium">Dependencia</th>
                    <th class="pb-2 text-right font-medium">Importe c/IVA</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(r, i) in report.pending" :key="i" class="border-b border-border/60 last:border-0">
                    <td class="py-2 font-mono text-xs text-muted-foreground tabular-nums">{{ r.study_id }}</td>
                    <td class="py-2 font-mono text-xs text-muted-foreground tabular-nums">{{ r.date }}</td>
                    <td class="py-2 text-sm text-foreground">{{ r.patient }}</td>
                    <td class="py-2 text-xs text-muted-foreground">{{ r.payer }}</td>
                    <td class="py-2 text-right font-mono text-sm font-medium text-amber-600 tabular-nums">{{ money(r.total) }}</td>
                  </tr>
                  <tr v-if="!report.pending?.length"><td colspan="5" class="py-6 text-center text-xs text-muted-foreground">Nada por cobrar en el periodo</td></tr>
                </tbody>
              </table>
            </div>
          </CardContent>
        </Card>
      </template>

      <!-- ================= PRODUCTIVIDAD ================= -->
      <template v-if="tipo === 'productividad'">
        <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
          <Card v-for="(block, bi) in [
            { title: 'Por médico responsable', rows: report.surgeons, who: 'Médico' },
            { title: 'Por técnico / operador', rows: report.operators, who: 'Técnico' },
          ]" :key="bi" class="cr-rise">
            <CardHeader><CardTitle>{{ block.title }}</CardTitle></CardHeader>
            <CardContent class="pt-3">
              <table class="w-full">
                <thead>
                  <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                    <th class="pb-2 font-medium">{{ block.who }}</th>
                    <th class="pb-2 text-right font-medium">Procedimientos</th>
                    <th class="pb-2 text-right font-medium">Monto c/IVA</th>
                    <th class="pb-2 text-right font-medium">Honorarios</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(r, i) in block.rows" :key="i" class="border-b border-border/60 last:border-0 transition-colors hover:bg-muted/60">
                    <td class="py-2 text-sm font-medium text-foreground">{{ r.name }}</td>
                    <td class="py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">{{ r.studies }}</td>
                    <td class="py-2 text-right font-mono text-sm text-foreground tabular-nums">{{ money(r.amount) }}</td>
                    <td class="py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">{{ money(r.fees) }}</td>
                  </tr>
                  <tr v-if="!block.rows?.length"><td colspan="4" class="py-6 text-center text-xs text-muted-foreground">Sin procedimientos en el periodo</td></tr>
                </tbody>
              </table>
            </CardContent>
          </Card>
        </div>
      </template>

      <!-- ================= DEPARTAMENTO ================= -->
      <template v-if="tipo === 'modalidad'">
        <Card class="cr-rise">
          <CardHeader><CardTitle>Procedimientos e ingreso por departamento</CardTitle></CardHeader>
          <CardContent class="pt-3">
            <table class="w-full">
              <thead>
                <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                  <th class="pb-2 font-medium">Departamento</th>
                  <th class="pb-2 text-right font-medium">Procedimientos</th>
                  <th class="pb-2 text-right font-medium">Servicios</th>
                  <th class="pb-2 text-right font-medium">Monto c/IVA</th>
                  <th class="pb-2 text-right font-medium">Pagado</th>
                  <th class="pb-2 text-right font-medium">Pendiente</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(r, i) in report.rows" :key="i" class="border-b border-border/60 last:border-0 transition-colors hover:bg-muted/60">
                  <td class="py-2 text-sm font-medium text-foreground">{{ r.name }}</td>
                  <td class="py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">{{ r.studies }}</td>
                  <td class="py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">{{ r.services }}</td>
                  <td class="py-2 text-right font-mono text-sm font-medium text-foreground tabular-nums">{{ money(r.amount) }}</td>
                  <td class="py-2 text-right font-mono text-sm text-emerald-600 tabular-nums">{{ money(r.paid) }}</td>
                  <td class="py-2 text-right font-mono text-sm text-amber-600 tabular-nums">{{ money(r.pending) }}</td>
                </tr>
                <tr v-if="!report.rows?.length"><td colspan="6" class="py-6 text-center text-xs text-muted-foreground">Sin procedimientos en el periodo</td></tr>
              </tbody>
            </table>
          </CardContent>
        </Card>
      </template>

      <!-- ================= DIRECTIVO ================= -->
      <template v-if="tipo === 'directivo'">
        <Card class="cr-rise">
          <CardHeader>
            <CardTitle>Servicios — {{ money(report.totals?.amount) }} c/IVA · honorarios {{ money(report.totals?.doctor_fees) }} médico / {{ money(report.totals?.technician_fees) }} técnico</CardTitle>
          </CardHeader>
          <CardContent class="pt-3">
            <table class="w-full">
              <thead>
                <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                  <th class="pb-2 font-medium">Servicio</th>
                  <th class="pb-2 text-right font-medium">Procedimientos</th>
                  <th class="pb-2 text-right font-medium">Hon. médico</th>
                  <th class="pb-2 text-right font-medium">Hon. técnico</th>
                  <th class="pb-2 text-right font-medium">Monto c/IVA</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(r, i) in report.rows" :key="i" class="border-b border-border/60 last:border-0 transition-colors hover:bg-muted/60">
                  <td class="py-2 text-sm font-medium text-foreground">{{ r.name }}</td>
                  <td class="py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">{{ r.studies }}</td>
                  <td class="py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">{{ money(r.doctor_fees) }}</td>
                  <td class="py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">{{ money(r.technician_fees) }}</td>
                  <td class="py-2 text-right font-mono text-sm font-medium text-foreground tabular-nums">{{ money(r.amount) }}</td>
                </tr>
                <tr v-if="!report.rows?.length"><td colspan="5" class="py-6 text-center text-xs text-muted-foreground">Sin procedimientos en el periodo</td></tr>
              </tbody>
            </table>
          </CardContent>
        </Card>

        <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
          <Card v-for="(block, bi) in [
            { title: 'Por dependencia / convenio', rows: report.byPayer, head: 'Dependencia' },
            { title: 'Por unidad', rows: report.byBranch, head: 'Unidad' },
          ]" :key="bi" class="cr-rise">
            <CardHeader><CardTitle>{{ block.title }}</CardTitle></CardHeader>
            <CardContent class="pt-3">
              <table class="w-full">
                <thead>
                  <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                    <th class="pb-2 font-medium">{{ block.head }}</th>
                    <th class="pb-2 text-right font-medium">Procedimientos</th>
                    <th class="pb-2 text-right font-medium">Monto c/IVA</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(r, i) in block.rows" :key="i" class="border-b border-border/60 last:border-0">
                    <td class="py-2 text-sm text-foreground">{{ r.name }}</td>
                    <td class="py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">{{ r.studies }}</td>
                    <td class="py-2 text-right font-mono text-sm font-medium text-foreground tabular-nums">{{ money(r.amount) }}</td>
                  </tr>
                  <tr v-if="!block.rows?.length"><td colspan="3" class="py-6 text-center text-xs text-muted-foreground">Sin datos en el periodo</td></tr>
                </tbody>
              </table>
            </CardContent>
          </Card>
        </div>
      </template>

      <!-- ================= FACTURACIÓN ================= -->
      <template v-if="tipo === 'facturas'">
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
          <Card v-for="(k, i) in [
            { label: 'Emitidas', value: money(report.totals?.issued_amount), sub: (report.totals?.issued_count || 0) + ' CFDI' },
            { label: 'Canceladas', value: money(report.totals?.canceled_amount), sub: (report.totals?.canceled_count || 0) + ' CFDI' },
            { label: 'Pacientes atendidos', value: report.totals?.patients_total || 0, sub: 'en el periodo' },
            { label: 'Clientes facturados', value: report.totals?.clients_total || 0, sub: 'receptores distintos' },
          ]" :key="i" :style="{ '--i': i }" class="cr-stagger">
            <CardContent>
              <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">{{ k.label }}</div>
              <div class="mt-2 font-mono text-xl font-semibold text-foreground tabular-nums">{{ k.value }}</div>
              <div class="mt-1 text-xs text-muted-foreground">{{ k.sub }}</div>
            </CardContent>
          </Card>
        </div>

        <Card class="cr-rise">
          <CardHeader><CardTitle>CFDI del periodo</CardTitle></CardHeader>
          <CardContent class="pt-3">
            <div class="max-h-[520px] overflow-auto">
              <table class="w-full">
                <thead class="sticky top-0 bg-card">
                  <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                    <th class="pb-2 font-medium">Serie-Folio</th>
                    <th class="pb-2 font-medium">Fecha</th>
                    <th class="pb-2 font-medium">Cliente</th>
                    <th class="pb-2 font-medium">RFC</th>
                    <th class="pb-2 text-right font-medium">Total</th>
                    <th class="pb-2 text-center font-medium">Estado</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(r, i) in report.rows" :key="i" class="border-b border-border/60 last:border-0">
                    <td class="py-2 font-mono text-xs text-muted-foreground tabular-nums">{{ r.serie_folio }}</td>
                    <td class="py-2 font-mono text-xs text-muted-foreground tabular-nums">{{ r.date }}</td>
                    <td class="py-2 text-sm text-foreground">{{ r.client }}</td>
                    <td class="py-2 font-mono text-xs text-muted-foreground">{{ r.tax_id }}</td>
                    <td class="py-2 text-right font-mono text-sm font-medium text-foreground tabular-nums">{{ money(r.total) }}</td>
                    <td class="py-2 text-center"><Badge :tone="r.status === 'Cancelada' ? 'amber' : 'emerald'">{{ r.status }}</Badge></td>
                  </tr>
                  <tr v-if="!report.rows?.length"><td colspan="6" class="py-6 text-center text-xs text-muted-foreground">Sin facturas en el periodo</td></tr>
                </tbody>
              </table>
            </div>
          </CardContent>
        </Card>

        <Card class="cr-rise">
          <CardHeader><CardTitle>Clientes receptores</CardTitle></CardHeader>
          <CardContent class="pt-3">
            <table class="w-full">
              <thead>
                <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                  <th class="pb-2 font-medium">Cliente</th>
                  <th class="pb-2 font-medium">RFC</th>
                  <th class="pb-2 text-right font-medium">Facturas</th>
                  <th class="pb-2 text-right font-medium">Procedimientos</th>
                  <th class="pb-2 text-right font-medium">Total</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(r, i) in report.byClient" :key="i" class="border-b border-border/60 last:border-0">
                  <td class="py-2 text-sm text-foreground">{{ r.client }}</td>
                  <td class="py-2 font-mono text-xs text-muted-foreground">{{ r.tax_id }}</td>
                  <td class="py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">{{ r.invoices_count }}</td>
                  <td class="py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">{{ r.studies_count }}</td>
                  <td class="py-2 text-right font-mono text-sm font-medium text-foreground tabular-nums">{{ money(r.total) }}</td>
                </tr>
                <tr v-if="!report.byClient?.length"><td colspan="5" class="py-6 text-center text-xs text-muted-foreground">Sin facturas en el periodo</td></tr>
              </tbody>
            </table>
          </CardContent>
        </Card>
      </template>

      <!-- ================= RENTABILIDAD ================= -->
      <template v-if="tipo === 'rentabilidad'">
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
          <Card v-for="(k, i) in [
            { label: 'Ingreso c/IVA', value: money(report.summary?.ingreso), tone: 'text-foreground' },
            { label: 'Ingreso s/IVA', value: money(report.summary?.ingreso_neto), tone: 'text-foreground' },
            { label: 'Costo directo', value: money(report.summary?.costo), tone: 'text-amber-600' },
            { label: 'Utilidad · margen', value: money(report.summary?.utilidad) + ' · ' + pct(report.summary?.margen), tone: 'text-emerald-600' },
          ]" :key="i" :style="{ '--i': i }" class="cr-stagger">
            <CardContent>
              <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">{{ k.label }}</div>
              <div :class="['mt-2 font-mono text-xl font-semibold tabular-nums', k.tone]">{{ k.value }}</div>
            </CardContent>
          </Card>
        </div>

        <Card v-for="(block, bi) in [
          { title: 'Por médico responsable', rows: report.byDoctor, head: 'Médico' },
          { title: 'Por servicio / procedimiento', rows: report.byProcedure, head: 'Servicio' },
        ]" :key="bi" class="cr-rise">
          <CardHeader><CardTitle>{{ block.title }}</CardTitle></CardHeader>
          <CardContent class="pt-3">
            <table class="w-full">
              <thead>
                <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                  <th class="pb-2 font-medium">{{ block.head }}</th>
                  <th class="pb-2 text-right font-medium">Cantidad</th>
                  <th class="pb-2 text-right font-medium">Ingreso s/IVA</th>
                  <th class="pb-2 text-right font-medium">Costo</th>
                  <th class="pb-2 text-right font-medium">Utilidad</th>
                  <th class="pb-2 text-right font-medium">Margen</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(r, i) in block.rows" :key="i" class="border-b border-border/60 last:border-0 transition-colors hover:bg-muted/60">
                  <td class="py-2 text-sm font-medium text-foreground">{{ r.name }}</td>
                  <td class="py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">{{ r.services }}</td>
                  <td class="py-2 text-right font-mono text-sm text-foreground tabular-nums">{{ money(r.net) }}</td>
                  <td class="py-2 text-right font-mono text-sm text-amber-600 tabular-nums">{{ money(r.costo) }}</td>
                  <td class="py-2 text-right font-mono text-sm font-medium text-emerald-600 tabular-nums">{{ money(r.utilidad) }}</td>
                  <td class="py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">{{ pct(r.margen) }}</td>
                </tr>
                <tr v-if="!block.rows?.length"><td colspan="6" class="py-6 text-center text-xs text-muted-foreground">Sin procedimientos en el periodo</td></tr>
              </tbody>
            </table>
          </CardContent>
        </Card>
      </template>

      <!-- ================= RESIDENTES ================= -->
      <template v-if="tipo === 'residentes'">
        <Card class="cr-rise">
          <CardHeader>
            <CardTitle>{{ report.title }} — {{ report.totals?.residentes || 0 }} residentes · {{ report.totals?.practicas || 0 }} prácticas</CardTitle>
          </CardHeader>
          <CardContent class="pt-3">
            <div class="overflow-auto">
              <table class="w-full">
                <thead>
                  <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                    <th class="pb-2 font-medium">Residente</th>
                    <th class="pb-2 font-medium">Grado</th>
                    <th class="pb-2 text-right font-medium">Volumen</th>
                    <th class="pb-2 text-right font-medium">Calificadas</th>
                    <th class="pb-2 text-right font-medium">Promedio</th>
                    <th class="pb-2 text-right font-medium">Mediana</th>
                    <th class="pb-2 text-right font-medium">Corrección</th>
                    <th class="pb-2 text-right font-medium">Min prom.</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(r, i) in report.rows" :key="i" class="border-b border-border/60 last:border-0">
                    <td class="py-2 text-sm font-medium text-foreground">{{ r.name }}</td>
                    <td class="py-2 text-xs text-muted-foreground">{{ r.grade_level }}</td>
                    <td class="py-2 text-right font-mono text-sm text-foreground tabular-nums">{{ r.volume }}</td>
                    <td class="py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">{{ r.graded }}</td>
                    <td class="py-2 text-right font-mono text-sm text-foreground tabular-nums">{{ r.avg ?? '—' }}</td>
                    <td class="py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">{{ r.median ?? '—' }}</td>
                    <td class="py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">{{ r.correction_rate }}%</td>
                    <td class="py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">{{ r.avg_minutes ?? '—' }}</td>
                  </tr>
                  <tr v-if="!report.rows?.length"><td colspan="8" class="py-6 text-center text-xs text-muted-foreground">Sin prácticas en el periodo</td></tr>
                </tbody>
              </table>
            </div>
          </CardContent>
        </Card>
      </template>

      <!-- ================= SIN MÉDICO QUE ENVÍA ================= -->
      <!--
        El hueco es `doctor_id IS NULL` en el servidor — nunca una lista de ids-comodín del
        catálogo. Se lee de arriba abajo: primero el tamaño del hueco, luego la TENDENCIA
        por mes (¿crece o se cierra?) y al final el detalle para ir a cerrarlo.
      -->
      <template v-if="tipo === 'sinmedico'">
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
          <Card v-for="(k, i) in [
            { label: 'Sin médico que envía', value: report.totals?.total || 0, sub: 'procedimientos del periodo', tone: 'text-foreground' },
            { label: 'Con motivo capturado', value: report.totals?.with_reason || 0, sub: 'recepción sí dejó razón', tone: 'text-emerald-600' },
            { label: 'Sin motivo capturado', value: report.totals?.without_reason || 0, sub: 'doblemente incompletos', tone: 'text-rose-600' },
            { label: 'Pacientes distintos', value: report.totals?.patients || 0, sub: (report.totals?.canceled || 0) + ' cancelados incluidos', tone: 'text-foreground' },
          ]" :key="i" :style="{ '--i': i }" class="cr-stagger">
            <CardContent>
              <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">{{ k.label }}</div>
              <div :class="['mt-2 font-mono text-2xl font-semibold tabular-nums', k.tone]">{{ k.value }}</div>
              <div class="mt-1 text-xs text-muted-foreground">{{ k.sub }}</div>
            </CardContent>
          </Card>
        </div>

        <Card class="cr-rise">
          <CardHeader><CardTitle>Resumen por mes — el más reciente primero</CardTitle></CardHeader>
          <CardContent class="pt-3">
            <table class="w-full">
              <thead>
                <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                  <th class="pb-2 font-medium">Mes</th>
                  <th class="pb-2 text-right font-medium">Sin médico</th>
                  <th class="pb-2 text-right font-medium">Con motivo</th>
                  <th class="pb-2 text-right font-medium">Sin motivo</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(m, i) in report.byMonth" :key="i" class="border-b border-border/60 last:border-0 transition-colors hover:bg-muted/60">
                  <td class="py-2 text-sm font-medium text-foreground">{{ m.label }}</td>
                  <td class="py-2 text-right font-mono text-sm font-medium text-foreground tabular-nums">{{ m.total }}</td>
                  <td class="py-2 text-right font-mono text-sm text-emerald-600 tabular-nums">{{ m.with_reason }}</td>
                  <td class="py-2 text-right font-mono text-sm text-rose-600 tabular-nums">{{ m.without_reason }}</td>
                </tr>
                <tr v-if="!report.byMonth?.length"><td colspan="4" class="py-6 text-center text-xs text-muted-foreground">Ningún procedimiento quedó sin médico que envía en el periodo</td></tr>
              </tbody>
            </table>
          </CardContent>
        </Card>

        <Card class="cr-rise">
          <CardHeader>
            <CardTitle>Detalle — las filas en rojo ni siquiera tienen motivo capturado</CardTitle>
          </CardHeader>
          <CardContent class="pt-3">
            <div class="max-h-[520px] overflow-auto">
              <table class="w-full">
                <thead class="sticky top-0 bg-card">
                  <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                    <th class="pb-2 font-medium">Fecha</th>
                    <th class="pb-2 font-medium">Paciente</th>
                    <th class="pb-2 font-medium">Servicio</th>
                    <th class="pb-2 font-medium">Unidad</th>
                    <th class="pb-2 font-medium">Dependencia</th>
                    <th class="pb-2 font-medium">Estado</th>
                    <th class="pb-2 font-medium">Motivo capturado</th>
                    <th class="pb-2 font-medium">Pistas de quién refiere</th>
                  </tr>
                </thead>
                <tbody>
                  <tr
                    v-for="(r, i) in report.rows"
                    :key="i"
                    :class="['border-b border-border/60 last:border-0 transition-colors', r.reason ? 'hover:bg-muted/60' : 'bg-rose-50/60 hover:bg-rose-50']"
                  >
                    <td class="py-2 font-mono text-xs text-muted-foreground tabular-nums">{{ r.date }} {{ r.time }}</td>
                    <td class="py-2 text-sm text-foreground">
                      {{ r.patient }}
                      <span v-if="r.phone" class="block font-mono text-[11px] text-muted-foreground tabular-nums">{{ r.phone }}</span>
                    </td>
                    <td class="py-2 text-xs text-muted-foreground">{{ r.service }}</td>
                    <td class="py-2 text-xs text-muted-foreground">{{ r.branch }}</td>
                    <td class="py-2 text-xs text-muted-foreground">{{ r.payer }}</td>
                    <td class="py-2"><Badge :tone="r.canceled ? 'amber' : 'teal'">{{ r.status }}</Badge></td>
                    <td class="py-2 text-xs" :class="r.reason ? 'text-foreground' : 'font-medium text-rose-600'">
                      {{ r.reason || 'SIN MOTIVO CAPTURADO' }}
                    </td>
                    <td class="py-2 text-xs text-muted-foreground">
                      <span v-if="r.admission_referrer" class="block">Ingreso: {{ r.admission_referrer }}</span>
                      <span v-if="r.patient_referrer" class="block">Expediente: {{ r.patient_referrer }}</span>
                      <span v-if="!r.admission_referrer && !r.patient_referrer">—</span>
                    </td>
                  </tr>
                  <tr v-if="!report.rows?.length"><td colspan="8" class="py-6 text-center text-xs text-muted-foreground">Ningún procedimiento quedó sin médico que envía en el periodo</td></tr>
                </tbody>
              </table>
            </div>
            <p class="mt-3 text-xs text-muted-foreground">
              Las «pistas» son texto libre — el de la Hoja de Ingreso y el «referido por» del expediente —
              y sirven para cerrar el hueco sin llamar a nadie, pero el dato que gobierna es el médico del
              catálogo. Los cancelados se incluyen a propósito: el registro incompleto ya se creó.
            </p>
          </CardContent>
        </Card>
      </template>

      <!-- ================= PASIVO DE PUNTOS ================= -->
      <template v-if="tipo === 'puntos'">
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
          <Card v-for="(k, i) in [
            { label: 'Pasivo (equivalente en pesos)', value: money(report.liability * (report.point_value ?? 1)), tone: 'text-amber-600' },
            { label: 'Puntos vivos', value: Number(report.liability ?? 0).toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 }), tone: 'text-foreground' },
            { label: 'Clientes con saldo', value: report.clients_with_balance ?? 0, tone: 'text-foreground' },
            { label: 'Tarjetas activas / emitidas', value: (report.cards_active ?? 0) + ' / ' + (report.cards_total ?? 0), tone: 'text-muted-foreground' },
          ]" :key="i" :style="{ '--i': i }" class="cr-stagger">
            <CardContent>
              <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">{{ k.label }}</div>
              <div :class="['mt-2 font-mono text-2xl font-semibold tabular-nums', k.tone]">{{ k.value }}</div>
            </CardContent>
          </Card>
        </div>

        <Card class="cr-rise">
          <CardHeader>
            <CardTitle class="flex items-center gap-2"><CreditCard class="h-[18px] w-[18px] text-primary" /> Clientes con saldo (mayor primero)</CardTitle>
          </CardHeader>
          <CardContent>
            <div class="overflow-x-auto">
              <table class="w-full min-w-[560px] text-sm">
                <thead>
                  <tr class="border-b border-border text-left text-xs uppercase tracking-wide text-muted-foreground">
                    <th class="py-2 pr-3 font-medium">Expediente</th>
                    <th class="py-2 pr-3 font-medium">Paciente</th>
                    <th class="py-2 pr-3 text-right font-medium">Saldo (pts)</th>
                    <th class="py-2 text-right font-medium">Último movimiento</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="r in report.top" :key="r.patient_id" class="border-b border-border/60">
                    <td class="py-2 pr-3 font-mono tabular-nums text-muted-foreground">{{ r.patient_id }}</td>
                    <td class="py-2 pr-3 text-foreground">{{ r.name }}</td>
                    <td class="py-2 pr-3 text-right font-mono font-semibold tabular-nums text-amber-700">{{ r.balance.toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) }}</td>
                    <td class="py-2 text-right font-mono text-xs tabular-nums text-muted-foreground">{{ r.last_movement || '—' }}</td>
                  </tr>
                  <tr v-if="!report.top?.length"><td colspan="4" class="py-6 text-center text-xs text-muted-foreground">Ningún cliente tiene saldo de puntos</td></tr>
                </tbody>
              </table>
            </div>
            <p class="mt-3 text-xs text-muted-foreground">
              Un cliente que ya gastó todo deja de contar como pasivo aunque conserve su tarjeta:
              se filtra por saldo &gt; 0, no por tener tarjeta. Se listan los 25 mayores; el CSV los trae todos.
            </p>
          </CardContent>
        </Card>

        <Card class="cr-rise">
          <CardHeader>
            <CardTitle class="flex items-center gap-2"><TrendingUp class="h-[18px] w-[18px] text-primary" /> Histórico por mes (otorgados vs usados)</CardTitle>
          </CardHeader>
          <CardContent>
            <div class="overflow-x-auto">
              <table class="w-full min-w-[560px] text-sm">
                <thead>
                  <tr class="border-b border-border text-left text-xs uppercase tracking-wide text-muted-foreground">
                    <th class="py-2 pr-3 font-medium">Mes</th>
                    <th class="py-2 pr-3 text-right font-medium">Otorgados</th>
                    <th class="py-2 pr-3 text-right font-medium">Usados</th>
                    <th class="py-2 pr-3 text-right font-medium">Neto</th>
                    <th class="py-2 text-right font-medium">Movimientos</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="m in report.by_month" :key="m.month" class="border-b border-border/60">
                    <td class="py-2 pr-3 text-foreground">{{ m.label }}</td>
                    <td class="py-2 pr-3 text-right font-mono tabular-nums text-emerald-600">{{ m.granted.toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) }}</td>
                    <td class="py-2 pr-3 text-right font-mono tabular-nums text-amber-700">{{ m.used.toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) }}</td>
                    <td class="py-2 pr-3 text-right font-mono font-semibold tabular-nums text-foreground">{{ m.net.toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) }}</td>
                    <td class="py-2 text-right font-mono tabular-nums text-muted-foreground">{{ m.movements }}</td>
                  </tr>
                  <tr v-if="!report.by_month?.length"><td colspan="5" class="py-6 text-center text-xs text-muted-foreground">Todavía no hay movimientos de puntos</td></tr>
                </tbody>
              </table>
            </div>
          </CardContent>
        </Card>
      </template>

      <!-- ============ TERAPIAS DE REHABILITACIÓN (SEMANAL) ============ -->
      <!-- Las dos preguntas de la clínica, en este orden: cuántas asistieron y qué terapia
           se dio. Todo viene calculado del servidor; aquí no se suma nada. -->
      <template v-if="tipo === 'terapias'">
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
          <Card v-for="(k, i) in [
            { label: 'Pacientes que asistieron', value: report.totals?.patients ?? 0, tone: 'text-emerald-600' },
            { label: 'Sesiones impartidas', value: report.totals?.attended ?? 0, tone: 'text-foreground' },
            { label: 'Inasistencias', value: report.totals?.missed ?? 0, tone: 'text-amber-700' },
            { label: '% de asistencia', value: pct(report.totals?.attendance_rate ?? 0), tone: 'text-foreground' },
          ]" :key="i" :style="{ '--i': i }" class="cr-stagger">
            <CardContent>
              <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">{{ k.label }}</div>
              <div :class="['mt-2 font-mono text-2xl font-semibold tabular-nums', k.tone]">{{ k.value }}</div>
            </CardContent>
          </Card>
        </div>

        <Card class="cr-rise">
          <CardHeader>
            <CardTitle class="flex items-center gap-2"><HeartPulse class="h-[18px] w-[18px] text-primary" /> Resumen por semana</CardTitle>
          </CardHeader>
          <CardContent>
            <div class="overflow-x-auto">
              <table class="w-full min-w-[720px] text-sm">
                <thead>
                  <tr class="border-b border-border text-left text-xs uppercase tracking-wide text-muted-foreground">
                    <th class="py-2 pr-3 font-medium">Semana</th>
                    <th class="py-2 pr-3 text-right font-medium">Citadas</th>
                    <th class="py-2 pr-3 text-right font-medium">Asistieron</th>
                    <th class="py-2 pr-3 text-right font-medium">Faltaron</th>
                    <th class="py-2 pr-3 text-right font-medium">Pacientes</th>
                    <th class="py-2 font-medium">Terapias que se dieron</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="w in report.byWeek" :key="w.period" class="border-b border-border/60">
                    <td class="py-2 pr-3 text-foreground">{{ w.label }}</td>
                    <td class="py-2 pr-3 text-right font-mono tabular-nums text-muted-foreground">{{ w.sessions }}</td>
                    <td class="py-2 pr-3 text-right font-mono font-semibold tabular-nums text-emerald-600">{{ w.attended }}</td>
                    <td class="py-2 pr-3 text-right font-mono tabular-nums text-amber-700">{{ w.missed }}</td>
                    <td class="py-2 pr-3 text-right font-mono tabular-nums text-foreground">{{ w.patients }}</td>
                    <td class="py-2 text-xs text-muted-foreground">
                      <span v-for="t in w.types" :key="t.name" class="mr-2 whitespace-nowrap">{{ t.name }}: <strong class="text-foreground">{{ t.attended }}</strong></span>
                      <span v-if="!w.types.length">—</span>
                    </td>
                  </tr>
                  <tr v-if="!report.byWeek?.length"><td colspan="6" class="py-6 text-center text-xs text-muted-foreground">Sin sesiones de terapia en el periodo</td></tr>
                </tbody>
              </table>
            </div>
          </CardContent>
        </Card>

        <Card class="cr-rise">
          <CardHeader>
            <CardTitle class="flex items-center gap-2"><Layers class="h-[18px] w-[18px] text-primary" /> Qué terapia se dio</CardTitle>
          </CardHeader>
          <CardContent>
            <div class="overflow-x-auto">
              <table class="w-full min-w-[560px] text-sm">
                <thead>
                  <tr class="border-b border-border text-left text-xs uppercase tracking-wide text-muted-foreground">
                    <th class="py-2 pr-3 font-medium">Tipo de terapia</th>
                    <th class="py-2 pr-3 text-right font-medium">Citadas</th>
                    <th class="py-2 pr-3 text-right font-medium">Asistieron</th>
                    <th class="py-2 pr-3 text-right font-medium">Faltaron</th>
                    <th class="py-2 text-right font-medium">Pacientes distintas</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="r in report.byType" :key="r.name" class="border-b border-border/60">
                    <td class="py-2 pr-3 text-foreground">{{ r.name }}</td>
                    <td class="py-2 pr-3 text-right font-mono tabular-nums text-muted-foreground">{{ r.sessions }}</td>
                    <td class="py-2 pr-3 text-right font-mono font-semibold tabular-nums text-emerald-600">{{ r.attended }}</td>
                    <td class="py-2 pr-3 text-right font-mono tabular-nums text-amber-700">{{ r.missed }}</td>
                    <td class="py-2 text-right font-mono tabular-nums text-foreground">{{ r.patients }}</td>
                  </tr>
                  <tr v-if="!report.byType?.length"><td colspan="5" class="py-6 text-center text-xs text-muted-foreground">Sin terapias impartidas en el periodo</td></tr>
                </tbody>
              </table>
            </div>
          </CardContent>
        </Card>

        <!-- LA AGENDA: día por día, en orden cronológico (así se lee hacia adelante). -->
        <Card class="cr-rise">
          <CardHeader>
            <CardTitle class="flex items-center gap-2"><ScrollText class="h-[18px] w-[18px] text-primary" /> Agenda del periodo</CardTitle>
          </CardHeader>
          <CardContent class="space-y-4">
            <div v-for="d in report.agenda" :key="d.date">
              <div class="mb-1 flex items-center justify-between border-b border-border pb-1">
                <span class="text-sm font-semibold text-foreground">{{ d.label }}</span>
                <span class="font-mono text-xs tabular-nums text-muted-foreground">{{ d.attended }} de {{ d.sessions }} asistieron</span>
              </div>
              <div class="overflow-x-auto">
                <table class="w-full min-w-[620px] text-sm">
                  <tbody>
                    <tr v-for="s in d.rows" :key="s.id" class="border-b border-border/60">
                      <!-- La hora la formateó el servidor: aquí no se reinterpreta la zona. -->
                      <td class="w-16 py-2 pr-3 font-mono tabular-nums text-muted-foreground">{{ s.time }}</td>
                      <td class="py-2 pr-3 text-foreground">{{ s.patient }}</td>
                      <td class="py-2 pr-3 text-muted-foreground">{{ s.therapy }}</td>
                      <td class="py-2 pr-3 font-mono text-xs tabular-nums text-muted-foreground">Sesión {{ s.session_number }}</td>
                      <td class="py-2 pr-3 text-muted-foreground">{{ s.therapist }}</td>
                      <td class="py-2 text-right">
                        <Badge v-if="s.attended" tone="emerald">Asistió</Badge>
                        <span v-else class="text-xs text-amber-700">No asistió</span>
                      </td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </div>
            <p v-if="!report.agenda?.length" class="py-6 text-center text-xs text-muted-foreground">Sin sesiones agendadas en el periodo</p>
          </CardContent>
        </Card>
      </template>
    </div>
  </AppLayout>
</template>
