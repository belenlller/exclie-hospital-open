<script setup>
import { router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Badge } from '@/Components/ui/badge';
import { Button } from '@/Components/ui/button';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/ui/table';
import { Eye, QrCode, EyeOff } from 'lucide-vue-next';

const props = defineProps({
  visits: { type: Array, default: () => [] },
  summary: { type: Object, default: () => ({ today: 0, week: 0, unique_week: 0 }) },
  tracking: { type: Object, default: () => ({}) },
});

const duration = (m) => (m < 1 ? '< 1 min' : m < 60 ? `${m} min` : `${Math.floor(m / 60)} h ${m % 60} min`);

const toggleThisBrowser = () => {
  router.post('/visitas-demo/este-navegador', { excluir: !props.tracking.this_browser_excluded }, { preserveScroll: true });
};
</script>

<template>
  <AppLayout>
    <div class="space-y-5 p-4 sm:p-6">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 class="flex items-center gap-2 text-xl font-semibold text-foreground"><Eye class="h-5 w-5 text-primary" /> Visitas a la demostración</h1>
          <p class="text-sm text-muted-foreground">
            Quién entra a ver el sistema: hora (Chihuahua), puesto, dispositivo y recorrido. Cada navegador lleva un id anónimo para ver si regresa.
            Una visita termina tras {{ tracking.idle_minutes }} min sin actividad; se conservan {{ tracking.retention_days }} días.
          </p>
        </div>
        <div class="flex items-center gap-2">
          <Badge :tone="tracking.active ? 'emerald' : 'amber'">{{ tracking.active ? 'Registro activo' : 'Registro apagado (uso real)' }}</Badge>
          <Button variant="secondary" size="sm" @click="toggleThisBrowser">
            <EyeOff class="h-4 w-4" />
            {{ tracking.this_browser_excluded ? 'Volver a registrar este navegador' : 'No registrar este navegador' }}
          </Button>
        </div>
      </div>

      <div class="grid gap-3 sm:grid-cols-3">
        <Card><CardContent class="p-4"><div class="text-xs uppercase tracking-wide text-muted-foreground">Visitas hoy</div><div class="mt-1 text-2xl font-semibold tabular-nums text-foreground">{{ summary.today }}</div></CardContent></Card>
        <Card><CardContent class="p-4"><div class="text-xs uppercase tracking-wide text-muted-foreground">Últimos 7 días</div><div class="mt-1 text-2xl font-semibold tabular-nums text-foreground">{{ summary.week }}</div></CardContent></Card>
        <Card><CardContent class="p-4"><div class="text-xs uppercase tracking-wide text-muted-foreground">Visitantes únicos (7 días)</div><div class="mt-1 text-2xl font-semibold tabular-nums text-foreground">{{ summary.unique_week }}</div></CardContent></Card>
      </div>

      <Card>
        <CardContent class="p-0">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Cuándo</TableHead><TableHead>Visitante</TableHead><TableHead>Puesto</TableHead>
                <TableHead>Dispositivo</TableHead><TableHead>Duración</TableHead><TableHead class="text-right">Páginas</TableHead>
                <TableHead>Módulos</TableHead><TableHead>QR / impresos</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              <TableRow v-for="v in visits" :key="v.id" class="align-top">
                <TableCell class="whitespace-nowrap tabular-nums">{{ v.started_at }}<div class="text-xs text-muted-foreground">hasta {{ v.last_seen_at }}</div></TableCell>
                <TableCell class="whitespace-nowrap">
                  <span class="font-mono text-xs text-muted-foreground">{{ v.visitor }}</span>
                  <div><Badge v-if="v.visit_number > 1" tone="teal">Regresa · {{ v.visit_number }}.ª visita</Badge><span v-else class="text-xs text-muted-foreground">1.ª visita</span></div>
                </TableCell>
                <TableCell>
                  <span v-if="v.role">{{ v.role }}</span><span v-else class="text-xs text-muted-foreground">sin entrar</span>
                  <div v-if="v.roles.length > 1" class="text-xs text-muted-foreground">también: {{ v.roles.filter((r) => r !== v.role).join(', ') }}</div>
                </TableCell>
                <TableCell class="whitespace-nowrap">{{ v.device }}<div class="text-xs text-muted-foreground">{{ v.browser }} · {{ v.os }}</div><div class="font-mono text-[11px] text-muted-foreground">{{ v.ip }}</div></TableCell>
                <TableCell class="whitespace-nowrap tabular-nums">{{ duration(v.minutes) }}</TableCell>
                <TableCell class="text-right tabular-nums">{{ v.pages }}</TableCell>
                <TableCell class="max-w-xs text-xs text-muted-foreground">{{ v.modules.join(' · ') }}</TableCell>
                <TableCell class="max-w-[14rem] text-xs">
                  <div v-for="d in v.documents" :key="d" class="flex items-center gap-1 truncate font-mono text-muted-foreground"><QrCode class="h-3 w-3 shrink-0" />{{ d }}</div>
                  <span v-if="!v.documents.length" class="text-muted-foreground">—</span>
                </TableCell>
              </TableRow>
              <TableRow v-if="!visits.length"><TableCell colspan="8" class="py-8 text-center text-sm text-muted-foreground">Sin visitas registradas.</TableCell></TableRow>
            </TableBody>
          </Table>
          <p v-if="visits.length" class="border-t border-border px-4 py-2 text-xs text-muted-foreground">{{ visits.length }} visita(s) más recientes (máximo 300).</p>
        </CardContent>
      </Card>
    </div>
  </AppLayout>
</template>
