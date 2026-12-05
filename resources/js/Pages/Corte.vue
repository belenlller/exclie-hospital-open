<script setup>
import { router } from '@inertiajs/vue3';
import { Printer, ArrowLeft } from 'lucide-vue-next';

const props = defineProps({
  fecha: String,
  esMaestro: Boolean,
  puedeVerTodos: Boolean,
  nombreUsuario: String,
  usuarioActual: [String, Number],
  cajeros: { type: Array, default: () => [] },
  detalle: { type: Array, default: () => [] },
  pendientes: { type: Array, default: () => [] },
  porUnidad: { type: Array, default: () => [] },
  resumen: { type: Object, default: () => ({}) },
});

const money = (n) => '$ ' + Number(n || 0).toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

function verCorte(e) {
  const v = e.target.value;
  router.get('/corte', { usuario: v }, { preserveScroll: false });
}
function imprimir() { window.print(); }
</script>

<template>
  <div class="corte-doc mx-auto max-w-[1180px] bg-white p-6 text-slate-800">
    <!-- Barra de acciones (no se imprime) -->
    <div class="no-print mb-4 flex flex-wrap items-center gap-3 rounded-lg border border-slate-200 bg-slate-50 px-4 py-3">
      <button type="button" @click="router.visit('/finances')" class="inline-flex items-center gap-1 text-sm text-slate-500 hover:text-slate-700">
        <ArrowLeft class="h-4 w-4" /> Volver
      </button>
      <template v-if="puedeVerTodos">
        <label class="ml-2 text-sm font-medium text-slate-600">Ver corte de:</label>
        <select :value="usuarioActual" @change="verCorte" class="h-9 rounded-md border border-slate-300 bg-white px-3 text-sm">
          <option value="maestro">★ Corte Maestro (todos · todas las unidades)</option>
          <option v-for="c in cajeros" :key="c.id" :value="c.id">{{ c.name }}</option>
        </select>
      </template>
      <button type="button" @click="imprimir" class="ml-auto inline-flex items-center gap-2 rounded-md bg-teal-600 px-4 py-2 text-sm font-medium text-white hover:bg-teal-700">
        <Printer class="h-4 w-4" /> Imprimir
      </button>
    </div>

    <!-- Encabezado -->
    <h1 class="text-2xl font-bold text-slate-900">Corte del día {{ fecha }}</h1>
    <p class="mb-4 text-sm text-slate-600">Usuario: <strong>{{ nombreUsuario }}</strong></p>

    <!-- ① Detalle de cobros -->
    <div class="sec">① Detalle de cobros</div>
    <table class="ct">
      <thead>
        <tr>
          <th>Factura</th><th>Forma de pago</th><th>Nombre</th><th>Procedimiento</th><th>Unidad</th>
          <th>Dependencia</th><th class="r">Cantidad</th><th class="c">% Desc.</th>
          <th>Tipo de descuento</th><th>Médico tratante</th><th>Cobró</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="(d, i) in detalle" :key="i">
          <td class="c"><span v-if="d.factura === 'CFDI'" class="text-emerald-700 font-semibold">✔ CFDI</span><span v-else class="text-slate-300">—</span></td>
          <td>{{ d.forma_pago }}</td>
          <td>{{ d.paciente }}</td>
          <td>{{ d.estudio }}</td>
          <td>{{ d.unidad }}</td>
          <td>{{ d.dependencia }}</td>
          <td class="r tabular-nums">{{ money(d.cantidad) }}</td>
          <td class="c">{{ d.descuento }}</td>
          <td>{{ d.tipo_descuento }}</td>
          <td>{{ d.dr_envia }}</td>
          <td class="font-medium">{{ d.cobro }}</td>
        </tr>
        <tr v-if="detalle.length === 0"><td colspan="11" class="c py-6 text-slate-400">Sin cobros en el día.</td></tr>
      </tbody>
    </table>

    <!-- ② Resumen general del día -->
    <div class="sec">② Resumen general del día</div>
    <table class="ct resumen">
      <tbody>
        <tr>
          <td class="lbl">Total procedimientos realizados</td><td class="r">{{ resumen.estudios_realizados }}</td>
          <td class="lbl">Total de procedimientos efectivo facturados</td><td class="r tabular-nums">{{ money(resumen.fac_efectivo) }}</td>
        </tr>
        <tr>
          <td class="lbl">Total de procedimientos pagados</td><td class="r tabular-nums">{{ money(resumen.pagados) }}</td>
          <td class="lbl">Total de procedimientos tarjeta facturados</td><td class="r tabular-nums">{{ money(resumen.fac_tarjeta) }}</td>
        </tr>
        <tr>
          <td class="lbl">Total Efectivo</td><td class="r tabular-nums">{{ money(resumen.efectivo) }}</td>
          <td class="lbl">Total de procedimientos por facturar</td><td class="r tabular-nums">{{ money(resumen.por_facturar) }}</td>
        </tr>
        <tr>
          <td class="lbl">Total Tarjeta débito</td><td class="r tabular-nums">{{ money(resumen.debito) }}</td>
          <td class="lbl hlw">Total pendientes de pago</td><td class="r tabular-nums hlw">{{ money(resumen.pendientes) }}</td>
        </tr>
        <tr>
          <td class="lbl">Total Tarjeta crédito</td><td class="r tabular-nums">{{ money(resumen.credito) }}</td>
          <td class="lbl hl">Total venta del día</td><td class="r tabular-nums hl font-bold">{{ money(resumen.venta_dia) }}</td>
        </tr>
        <tr>
          <td class="lbl">Total descuentos aplicados</td><td class="r tabular-nums">{{ money(resumen.desc_monto) }}</td>
          <td class="lbl">N.º de descuentos aplicados</td><td class="r">{{ resumen.desc_count }}</td>
        </tr>
      </tbody>
    </table>

    <!-- Total por unidades (solo Corte Maestro) -->
    <template v-if="esMaestro">
      <div class="sec">Total por unidades</div>
      <table class="ct resumen" style="max-width:520px">
        <thead><tr><th>Unidad</th><th class="r">Total cobrado (c/IVA)</th></tr></thead>
        <tbody>
          <tr v-for="(u, i) in porUnidad" :key="i"><td class="lbl">{{ u.unidad }}</td><td class="r tabular-nums">{{ money(u.total) }}</td></tr>
          <tr><td class="lbl hl font-bold">TOTAL GENERAL</td><td class="r tabular-nums hl font-bold">{{ money(resumen.pagados) }}</td></tr>
        </tbody>
      </table>
    </template>

    <!-- ③ Clientes pendientes de pago -->
    <div class="sec">③ Clientes pendientes de pago (procedimientos del día sin cobrar)</div>
    <table class="ct">
      <thead><tr><th>Nombre</th><th>Procedimiento</th><th>Unidad</th><th>Dependencia</th><th class="r">Cantidad</th><th>Médico tratante</th></tr></thead>
      <tbody>
        <tr v-for="(p, i) in pendientes" :key="i">
          <td>{{ p.paciente }}</td><td>{{ p.estudio }}</td><td>{{ p.unidad }}</td>
          <td>{{ p.dependencia }}</td><td class="r tabular-nums">{{ money(p.cantidad) }}</td><td>{{ p.dr_envia }}</td>
        </tr>
        <tr v-if="pendientes.length === 0"><td colspan="6" class="c py-4 text-slate-400">Sin procedimientos pendientes de pago.</td></tr>
        <tr v-if="pendientes.length" class="font-semibold">
          <td colspan="4" class="r">TOTAL PENDIENTE</td><td class="r tabular-nums">{{ money(resumen.pendientes) }}</td><td></td>
        </tr>
      </tbody>
    </table>
  </div>
</template>

<style scoped>
.sec { background:#2c3e50; color:#fff; padding:7px 12px; margin:18px 0 0; font-size:14px; font-weight:600; }
.ct { width:100%; border-collapse:collapse; font-size:12px; }
.ct th, .ct td { border:1px solid #cbd5e1; padding:4px 7px; text-align:left; vertical-align:top; }
.ct thead th { background:#f1f5f9; font-weight:600; }
.ct .r { text-align:right; }
.ct .c { text-align:center; }
.resumen .lbl { font-weight:600; }
.resumen .hl { background:#d1f2eb; }
.resumen .hlw { background:#fdebd0; }
@media print {
  .no-print { display:none !important; }
  .corte-doc { max-width:none; padding:0; }
  @page { size: landscape; margin: 8mm; }
  .ct { font-size:9px; }
  .ct th, .ct td { padding:2px 4px; }
}
</style>
