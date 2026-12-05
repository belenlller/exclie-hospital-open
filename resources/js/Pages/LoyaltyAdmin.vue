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
import { Dialog } from '@/Components/ui/dialog';
import { Table, TableHeader, TableBody, TableRow, TableHead, TableCell } from '@/Components/ui/table';
import {
  CheckCircle2, AlertCircle, Search, CalendarX, CreditCard, Calculator,
  Ban, RotateCcw, Recycle, ListOrdered,
} from 'lucide-vue-next';

/**
 * P2 · TARJETAS · ADMINISTRACIÓN — la parte del programa de puntos que crea o destruye
 * PASIVO de la empresa: ajustes, bajas, reposiciones, reversos y caducidad.
 *
 * Nada de esto se decide en el navegador: la pantalla enseña «saldo antes → después» y
 * el servidor vuelve a validar TODO (tope desde BD, signo del motivo, saldo no
 * negativo, los cuatro candados de la caducidad).
 */
const props = defineProps({
  cards: { type: Object, default: () => ({ data: [], links: [] }) },
  reasons: { type: Array, default: () => [] },
  rules: { type: Array, default: () => [] },
  filters: { type: Object, default: () => ({}) },
  notice: { type: String, default: '' },
  expiryEnabled: { type: Boolean, default: false },
  pasivoTotal: { type: Number, default: 0 },
});

const page = usePage();
const successMessage = computed(() => page.props.flash?.success);
const errorList = computed(() => Object.values(page.props.errors || {}));

const q = ref(props.filters.q || '');
const sel = ref(null);
const motivo = ref('');
const ajusteDialog = ref(false);
// Mismo permiso que las rutas de ajuste, baja, reactivación, reverso y caducidad (`can:editar`).
const puedeEditar = computed(() => !!usePage().props.auth?.can?.editar);
const bajaDialog = ref(false);
const repoDialog = ref(false);
const movDialog = ref(false);
const expiryDialog = ref(false);
const simulando = ref(false);
const cargandoMov = ref(false);
const sim = ref(null);
const movimientos = ref([]);
const ajuste = ref({ points: null, reason_id: null, note: '' });
const expiry = ref({ months: 12, confirm: '' });

const pts = (v) => Number(v || 0).toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const nombre = (c) => `${c.patient?.paternal_last_name || ''} ${c.patient?.maternal_last_name || ''}, ${c.patient?.first_name || ''}`.trim();

// El «después» que ve quien ajusta ANTES de aplicar. Es informativo: el servidor
// recalcula el saldo real desde SUM(points) y vuelve a rechazar si queda negativo.
const saldoDespues = computed(() => Number(sel.value?.balance || 0) + (Number(ajuste.value.points) || 0));

const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';

const buscar = () => router.get('/tarjetas-admin', q.value ? { q: q.value } : {}, { preserveState: true });

const abrirAjuste = (c) => { sel.value = c; ajuste.value = { points: null, reason_id: null, note: '' }; ajusteDialog.value = true; };
const abrirBaja = (c) => { sel.value = c; motivo.value = ''; bajaDialog.value = true; };
const abrirReposicion = (c) => { sel.value = c; motivo.value = ''; repoDialog.value = true; };

const aplicarAjuste = () => router.post(`/tarjetas-admin/${sel.value.id}/ajuste`, ajuste.value, {
  preserveScroll: true, onSuccess: () => { ajusteDialog.value = false; },
});

const confirmarBaja = () => router.post(`/tarjetas-admin/${sel.value.id}/baja`, { reason: motivo.value }, {
  preserveScroll: true, onSuccess: () => { bajaDialog.value = false; },
});

const reactivar = (c) => router.post(`/tarjetas-admin/${c.id}/reactivar`, {}, { preserveScroll: true });

const confirmarReposicion = () => router.post(`/tarjetas-admin/${sel.value.id}/reposicion`, { reason: motivo.value }, {
  preserveScroll: true, onSuccess: () => { repoDialog.value = false; },
});

// ── Estado de cuenta + reverso por contrapartida ────────────────────────────
const abrirMovimientos = async (c) => {
  sel.value = c;
  movimientos.value = [];
  movDialog.value = true;
  cargandoMov.value = true;
  try {
    const res = await fetch(`/tarjetas-admin/${c.id}/movimientos`, {
      headers: { Accept: 'application/json' }, credentials: 'same-origin',
    });
    if (res.ok) movimientos.value = (await res.json()).movements || [];
  } finally {
    cargandoMov.value = false;
  }
};

const reversar = (m) => {
  const razon = window.prompt('Motivo del reverso (queda en la bitácora):', '');
  if (!razon) return;
  router.post(`/tarjetas-admin/movimientos/${m.id}/reverso`, { reason: razon }, {
    preserveScroll: true,
    onSuccess: () => { movDialog.value = false; },
  });
};

// ── Caducidad: simular siempre, aplicar solo con el interruptor encendido ────
const simular = async () => {
  simulando.value = true;
  sim.value = null;
  try {
    const res = await fetch('/tarjetas-admin/caducidad/simular', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf() },
      credentials: 'same-origin',
      body: JSON.stringify({ months: expiry.value.months }),
    });
    if (res.ok) sim.value = await res.json();
  } finally {
    simulando.value = false;
  }
};

const aplicarCaducidad = () => router.post('/tarjetas-admin/caducidad/aplicar', {
  run_id: sim.value.run_id, confirm: expiry.value.confirm,
}, { preserveScroll: true, onSuccess: () => { expiryDialog.value = false; sim.value = null; } });
</script>

<template>
  <AppLayout>
    <div class="mx-auto max-w-[1200px] space-y-5">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <h2 class="flex items-center gap-2 text-lg font-semibold text-foreground">
          <CreditCard class="h-[18px] w-[18px] text-primary" /> Tarjeta Cliente Frecuente · Administración
        </h2>
        <Button variant="secondary" size="sm" @click="expiryDialog = true">
          <CalendarX class="h-4 w-4" /> Caducidad
          <Badge :tone="expiryEnabled ? 'amber' : 'neutral'">{{ expiryEnabled ? 'ENCENDIDA' : 'apagada' }}</Badge>
        </Button>
      </div>

      <div v-if="successMessage" class="flex items-center gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">
        <CheckCircle2 class="h-4 w-4 shrink-0" /> {{ successMessage }}
      </div>
      <div v-if="errorList.length" class="space-y-1 rounded-md border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700">
        <div v-for="(err, i) in errorList" :key="i" class="flex items-start gap-2">
          <AlertCircle class="mt-0.5 h-4 w-4 shrink-0" /> <span>{{ err }}</span>
        </div>
      </div>

      <p class="rounded-md border border-amber-200 bg-amber-50/70 px-3 py-2 text-[12px] text-amber-800">
        {{ notice }}
      </p>

      <form class="flex flex-wrap items-center gap-2" @submit.prevent="buscar">
        <Input v-model="q" placeholder="Expediente o nombre…" class="max-w-xs" />
        <Button type="submit" variant="secondary"><Search class="h-4 w-4" /> Buscar</Button>
        <span class="ml-auto text-xs text-muted-foreground">
          Pasivo total del programa:
          <span class="font-mono font-semibold tabular-nums text-foreground">{{ pts(pasivoTotal) }} pts</span>
        </span>
      </form>

      <Card>
        <CardContent class="p-0">
          <div class="overflow-x-auto">
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Paciente</TableHead>
                  <TableHead class="text-right">Saldo</TableHead>
                  <TableHead class="text-center">Último movimiento</TableHead>
                  <TableHead class="text-center">Impresiones</TableHead>
                  <TableHead class="text-center">Estado</TableHead>
                  <TableHead class="text-right">Acciones</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                <TableRow v-for="c in cards.data" :key="c.id">
                  <TableCell>
                    <div class="font-medium text-foreground">{{ nombre(c) }}</div>
                    <div class="font-mono text-[11px] text-muted-foreground">Exp. {{ c.patient_id }}</div>
                  </TableCell>
                  <TableCell class="text-right font-mono font-semibold tabular-nums">{{ pts(c.balance) }}</TableCell>
                  <TableCell class="text-center font-mono text-xs tabular-nums">{{ c.last_movement || '—' }}</TableCell>
                  <TableCell class="text-center font-mono tabular-nums">{{ c.print_count }}</TableCell>
                  <TableCell class="text-center">
                    <Badge :tone="c.active ? 'emerald' : 'rose'">{{ c.active ? 'Activa' : 'Baja' }}</Badge>
                    <div v-if="c.deactivation_reason" class="mt-1 text-[11px] text-muted-foreground">{{ c.deactivation_reason }}</div>
                  </TableCell>
                  <TableCell class="text-right">
                    <div class="flex justify-end gap-1">
                      <Button v-if="puedeEditar" variant="ghost" size="sm" title="Ajustar puntos" @click="abrirAjuste(c)"><Calculator class="h-4 w-4" /></Button>
                      <Button variant="ghost" size="sm" title="Estado de cuenta / reverso" @click="abrirMovimientos(c)"><ListOrdered class="h-4 w-4" /></Button>
                      <Button v-if="c.active && puedeEditar" variant="ghost" size="sm" title="Dar de baja" @click="abrirBaja(c)"><Ban class="h-4 w-4" /></Button>
                      <Button v-else-if="puedeEditar" variant="ghost" size="sm" title="Reactivar" @click="reactivar(c)"><RotateCcw class="h-4 w-4" /></Button>
                      <Button variant="ghost" size="sm" title="Reposición del plástico" @click="abrirReposicion(c)"><Recycle class="h-4 w-4" /></Button>
                    </div>
                  </TableCell>
                </TableRow>
                <TableRow v-if="!cards.data.length">
                  <TableCell colspan="6" class="py-10 text-center text-sm text-muted-foreground">
                    Sin tarjetas. Se dan de alta desde el expediente o solas, en el primer cobro con puntos.
                  </TableCell>
                </TableRow>
              </TableBody>
            </Table>
          </div>
        </CardContent>
      </Card>

      <div v-if="cards.links?.length > 3" class="flex flex-wrap items-center gap-1">
        <button
          v-for="(link, idx) in cards.links" :key="idx" type="button" :disabled="!link.url"
          class="inline-flex h-8 min-w-8 items-center justify-center rounded-md px-2 text-sm transition-colors disabled:opacity-40"
          :class="link.active ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:bg-muted'"
          @click="link.url && router.get(link.url, {}, { preserveState: true })"
          v-html="link.label"
        ></button>
      </div>
    </div>

    <!-- AJUSTE MANUAL: saldo antes → después, motivo con signo, tope desde BD -->
    <Dialog v-model:open="ajusteDialog" variant="modal" title="Ajustar puntos" content-class="max-w-md">
      <div class="flex flex-col">
        <div class="shrink-0 border-b border-border px-6 py-4">
          <h2 class="text-base font-semibold text-foreground">Ajustar puntos · {{ sel ? nombre(sel) : '' }}</h2>
        </div>
        <div class="space-y-3 px-6 py-5">
          <div class="grid grid-cols-2 gap-3 text-center">
            <div class="rounded-md border border-border p-3">
              <div class="text-[11px] uppercase tracking-wide text-muted-foreground">Saldo actual</div>
              <div class="font-mono text-lg font-semibold tabular-nums text-foreground">{{ pts(sel?.balance) }}</div>
            </div>
            <div class="rounded-md border border-amber-200 bg-amber-50/60 p-3">
              <div class="text-[11px] uppercase tracking-wide text-amber-800">Saldo después</div>
              <div class="font-mono text-lg font-semibold tabular-nums" :class="saldoDespues < 0 ? 'text-rose-600' : 'text-amber-900'">
                {{ pts(saldoDespues) }}
              </div>
            </div>
          </div>
          <div>
            <Label for="aj-pts" class="mb-1 block text-xs">Puntos (con signo) *</Label>
            <Input id="aj-pts" v-model.number="ajuste.points" type="number" step="0.01" class="font-mono tabular-nums" placeholder="ej. 50 o -50" />
          </div>
          <div>
            <Label for="aj-motivo" class="mb-1 block text-xs">Motivo *</Label>
            <Select id="aj-motivo" v-model="ajuste.reason_id">
              <option :value="null">— Elegir —</option>
              <option v-for="r in reasons" :key="r.id" :value="r.id">
                {{ r.name }}{{ r.sign === 1 ? ' (solo abona)' : r.sign === -1 ? ' (solo descuenta)' : '' }}
              </option>
            </Select>
          </div>
          <div>
            <Label for="aj-nota" class="mb-1 block text-xs">Nota (opcional)</Label>
            <Input id="aj-nota" v-model="ajuste.note" maxlength="200" />
          </div>
        </div>
        <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
          <Button variant="secondary" @click="ajusteDialog = false">Cancelar</Button>
          <Button :disabled="!ajuste.points || !ajuste.reason_id || saldoDespues < 0" @click="aplicarAjuste">Aplicar ajuste</Button>
        </div>
      </div>
    </Dialog>

    <!-- BAJA LÓGICA: corta el beneficio, conserva el saldo -->
    <Dialog v-model:open="bajaDialog" variant="modal" title="Dar de baja la tarjeta" content-class="max-w-md">
      <div class="flex flex-col">
        <div class="shrink-0 border-b border-border px-6 py-4">
          <h2 class="text-base font-semibold text-foreground">Dar de baja la tarjeta</h2>
        </div>
        <div class="space-y-3 px-6 py-5">
          <p class="rounded-md border border-sky-200 bg-sky-50 px-3 py-2 text-[12px] text-sky-800">
            La baja corta la acumulación Y el canje desde este momento, pero el saldo se
            CONSERVA. Reactivarla la deja exactamente como estaba.
          </p>
          <div>
            <Label for="baja-motivo" class="mb-1 block text-xs">Motivo *</Label>
            <Input id="baja-motivo" v-model="motivo" maxlength="120" placeholder="ej. Tarjeta extraviada" />
          </div>
        </div>
        <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
          <Button variant="secondary" @click="bajaDialog = false">Cancelar</Button>
          <Button variant="destructive" :disabled="!motivo" @click="confirmarBaja">Dar de baja</Button>
        </div>
      </div>
    </Dialog>

    <!-- REPOSICIÓN DEL PLÁSTICO: bitácora, no saldo -->
    <Dialog v-model:open="repoDialog" variant="modal" title="Reposición del plástico" content-class="max-w-md">
      <div class="flex flex-col">
        <div class="shrink-0 border-b border-border px-6 py-4">
          <h2 class="text-base font-semibold text-foreground">Reposición del plástico</h2>
        </div>
        <div class="space-y-3 px-6 py-5">
          <p class="text-sm text-muted-foreground">
            No toca la tarjeta ni su saldo: el monedero es el mismo. Solo queda la
            constancia en la bitácora de impresiones.
          </p>
          <div>
            <Label for="repo-motivo" class="mb-1 block text-xs">Motivo *</Label>
            <Input id="repo-motivo" v-model="motivo" maxlength="160" placeholder="ej. Plástico dañado" />
          </div>
        </div>
        <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
          <Button variant="secondary" @click="repoDialog = false">Cancelar</Button>
          <Button :disabled="!motivo" @click="confirmarReposicion">Registrar reposición</Button>
        </div>
      </div>
    </Dialog>

    <!-- ESTADO DE CUENTA + REVERSO POR CONTRAPARTIDA -->
    <Dialog v-model:open="movDialog" variant="modal" title="Estado de cuenta de puntos" content-class="max-w-2xl">
      <div class="flex flex-col">
        <div class="shrink-0 border-b border-border px-6 py-4">
          <h2 class="text-base font-semibold text-foreground">Estado de cuenta · {{ sel ? nombre(sel) : '' }}</h2>
          <p class="mt-1 text-[11px] text-muted-foreground">
            Deshacer un movimiento NO lo borra: inserta su contrapartida. Por eso el saldo
            siempre cuadra con la suma de la columna.
          </p>
        </div>
        <div class="max-h-[60vh] overflow-y-auto px-6 py-4">
          <p v-if="cargandoMov" class="py-6 text-center text-sm text-muted-foreground">Cargando…</p>
          <table v-else class="w-full text-sm">
            <thead>
              <tr class="border-b border-border text-left text-[11px] uppercase tracking-wide text-muted-foreground">
                <th class="py-1.5">Fecha</th><th>Tipo</th><th>Concepto</th>
                <th class="text-right">Puntos</th><th class="text-right">Acción</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="m in movimientos" :key="m.id" class="border-b border-border/60">
                <td class="py-1.5 font-mono text-xs tabular-nums">{{ m.date }}</td>
                <td class="text-xs">{{ m.type }}</td>
                <td class="max-w-[260px] truncate text-xs" :title="m.concept">{{ m.concept }}</td>
                <td class="text-right font-mono tabular-nums" :class="m.points < 0 ? 'text-rose-600' : 'text-emerald-700'">
                  {{ m.points > 0 ? '+' : '' }}{{ pts(m.points) }}
                </td>
                <td class="text-right">
                  <Badge v-if="m.is_reversal" tone="neutral">reverso</Badge>
                  <Badge v-else-if="m.already_reversed" tone="amber">reversado</Badge>
                  <Button v-else-if="puedeEditar" variant="ghost" size="sm" @click="reversar(m)">Reversar</Button>
                </td>
              </tr>
              <tr v-if="!movimientos.length">
                <td colspan="5" class="py-8 text-center text-sm text-muted-foreground">Sin movimientos.</td>
              </tr>
            </tbody>
          </table>
        </div>
        <div class="flex shrink-0 items-center justify-end border-t border-border px-6 py-4">
          <Button variant="secondary" @click="movDialog = false">Cerrar</Button>
        </div>
      </div>
    </Dialog>

    <!-- CADUCIDAD: simular siempre; aplicar solo con el interruptor encendido -->
    <Dialog v-model:open="expiryDialog" variant="modal" title="Caducidad de puntos" content-class="max-w-lg">
      <div class="flex flex-col">
        <div class="shrink-0 border-b border-border px-6 py-4">
          <h2 class="text-base font-semibold text-foreground">Caducidad de puntos</h2>
        </div>
        <div class="space-y-3 px-6 py-5">
          <p
            class="rounded-md border px-3 py-2 text-[12px]"
            :class="expiryEnabled ? 'border-amber-200 bg-amber-50 text-amber-800' : 'border-border bg-muted/40 text-muted-foreground'"
          >
            <template v-if="expiryEnabled">
              La caducidad está ENCENDIDA. Aplicar exige teclear CADUCAR, que el recálculo
              coincida con la simulación y respetar el tope del pasivo.
            </template>
            <template v-else>
              APAGADA: no existe política de negocio (meses y base) y no hay proceso
              automático — nada caduca solo. Puedes simular para ver el impacto, no aplicar.
            </template>
          </p>
          <div class="flex items-end gap-2">
            <div>
              <Label for="cad-meses" class="mb-1 block text-xs">Meses de inactividad</Label>
              <Input id="cad-meses" v-model.number="expiry.months" type="number" min="1" max="60" class="w-28 font-mono tabular-nums" />
            </div>
            <Button variant="secondary" :disabled="!expiry.months || simulando" @click="simular">
              {{ simulando ? 'Simulando…' : 'Simular' }}
            </Button>
          </div>

          <div v-if="sim" class="space-y-2 rounded-md border border-border p-3">
            <div class="grid grid-cols-3 gap-2 text-center">
              <div>
                <div class="text-[11px] uppercase tracking-wide text-muted-foreground">Pacientes</div>
                <div class="font-mono font-semibold tabular-nums">{{ sim.patients }}</div>
              </div>
              <div>
                <div class="text-[11px] uppercase tracking-wide text-muted-foreground">Puntos</div>
                <div class="font-mono font-semibold tabular-nums">{{ pts(sim.points) }}</div>
              </div>
              <div>
                <div class="text-[11px] uppercase tracking-wide text-muted-foreground">% del pasivo</div>
                <div class="font-mono font-semibold tabular-nums">
                  {{ sim.pasivo > 0 ? ((sim.points / sim.pasivo) * 100).toFixed(1) : '0.0' }}%
                </div>
              </div>
            </div>
            <p class="text-[11px] text-muted-foreground">
              La simulación no escribió ningún movimiento: solo quedó su constancia.
            </p>
            <div v-if="expiryEnabled" class="flex items-end gap-2 border-t border-border pt-2">
              <div class="flex-1">
                <Label for="cad-confirm" class="mb-1 block text-xs">Escribe CADUCAR para confirmar</Label>
                <Input id="cad-confirm" v-model="expiry.confirm" placeholder="CADUCAR" />
              </div>
              <Button v-if="puedeEditar" variant="destructive" :disabled="expiry.confirm !== 'CADUCAR'" @click="aplicarCaducidad">Aplicar</Button>
            </div>
          </div>
        </div>
        <div class="flex shrink-0 items-center justify-end border-t border-border px-6 py-4">
          <Button variant="secondary" @click="expiryDialog = false">Cerrar</Button>
        </div>
      </div>
    </Dialog>
  </AppLayout>
</template>
