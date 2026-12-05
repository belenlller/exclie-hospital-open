<script setup>
import { ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { useCaps } from '@/composables/useCaps';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Textarea } from '@/Components/ui/textarea';
import { Dialog } from '@/Components/ui/dialog';
import { ShieldCheck, Plus, Save } from 'lucide-vue-next';

const props = defineProps({
  requests: { type: Array, default: () => [] },
  types: { type: Object, default: () => ({}) },
  statuses: { type: Object, default: () => ({}) },
});

const modal = ref(false);
const saving = ref(false);
const blank = () => ({ requester_name: '', requester_contact: '', type: 'acceso', details: '' });
const form = ref(blank());

const statusTone = (s) => ({
  recibida: 'bg-sky-100 text-sky-700',
  en_proceso: 'bg-amber-100 text-amber-700',
  resuelta: 'bg-emerald-100 text-emerald-700',
  rechazada: 'bg-rose-100 text-rose-700',
}[s] || 'bg-muted text-muted-foreground');

const open = () => { form.value = blank(); modal.value = true; };
const save = () => {
  if (!form.value.requester_name.trim()) return;
  saving.value = true;
  router.post('/arco', form.value, {
    preserveScroll: true,
    onSuccess: () => { modal.value = false; },
    onFinish: () => { saving.value = false; },
  });
};
// Mismo permiso que la ruta (`can:editar` + `cap:menu.arco,editar`).
const { can: vcan } = useCaps();
const changeStatus = (r, status) => router.post(`/arco/${r.id}/status`, { status }, { preserveScroll: true });
</script>

<template>
  <AppLayout>
    <div class="space-y-5 p-4 sm:p-6">
      <div class="flex items-center justify-between">
        <div>
          <h1 class="flex items-center gap-2 text-xl font-semibold text-foreground"><ShieldCheck class="h-5 w-5 text-primary" /> Derechos ARCO</h1>
          <p class="text-sm text-muted-foreground">Solicitudes de Acceso, Rectificación, Cancelación y Oposición (LFPDPPP). El export de datos del paciente se descarga desde su ficha en Pacientes.</p>
        </div>
        <Button variant="primary" @click="open"><Plus class="h-4 w-4" /> Nueva solicitud</Button>
      </div>

      <Card>
        <CardContent class="p-0">
          <table class="w-full text-sm">
            <thead>
              <tr class="border-b border-border text-left text-xs uppercase tracking-wide text-muted-foreground">
                <th class="px-4 py-2">Folio</th><th class="px-4 py-2">Solicitante</th><th class="px-4 py-2">Tipo</th>
                <th class="px-4 py-2">Fecha</th><th class="px-4 py-2">Detalle</th><th class="px-4 py-2">Estatus</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="r in requests" :key="r.id" class="border-b border-border/60 hover:bg-muted/40 align-top">
                <td class="px-4 py-2 font-mono tabular-nums">#{{ r.id }}</td>
                <td class="px-4 py-2 text-foreground">{{ r.requester_name }}<div v-if="r.requester_contact" class="text-xs text-muted-foreground">{{ r.requester_contact }}</div><div v-if="r.patient" class="text-xs text-muted-foreground">Paciente: {{ r.patient }}</div></td>
                <td class="px-4 py-2">{{ r.type_label }}</td>
                <td class="px-4 py-2 tabular-nums text-muted-foreground">{{ r.created_at }}</td>
                <td class="px-4 py-2 max-w-xs text-xs text-muted-foreground">{{ r.details || '—' }}</td>
                <td class="px-4 py-2">
                  <select :value="r.status" :disabled="!vcan('menu.arco', 'editar') || !$page.props.auth?.can?.editar" @change="changeStatus(r, $event.target.value)"
                    class="rounded-md border-0 px-2 py-1 text-xs font-medium focus:ring-1 focus:ring-ring" :class="statusTone(r.status)">
                    <option v-for="(label, key) in statuses" :key="key" :value="key">{{ label }}</option>
                  </select>
                </td>
              </tr>
              <tr v-if="!requests.length"><td colspan="6" class="px-4 py-8 text-center text-sm text-muted-foreground">Sin solicitudes ARCO registradas.</td></tr>
            </tbody>
          </table>
        </CardContent>
      </Card>
    </div>

    <Dialog v-model:open="modal" variant="modal" title="Nueva solicitud ARCO" content-class="max-w-lg">
      <template #default>
        <div class="flex max-h-[80vh] flex-col">
          <div class="border-b border-border px-6 py-4"><h2 class="text-base font-semibold text-foreground">Nueva solicitud ARCO</h2></div>
          <div class="flex-1 space-y-4 overflow-y-auto px-6 py-4">
            <div class="space-y-1.5"><Label>Solicitante (titular o representante) *</Label><Input v-model="form.requester_name" placeholder="Nombre completo" /></div>
            <div class="space-y-1.5"><Label>Contacto (correo / teléfono)</Label><Input v-model="form.requester_contact" placeholder="Para notificar la resolución" /></div>
            <div class="space-y-1.5">
              <Label>Tipo de derecho</Label>
              <Select v-model="form.type">
                <option v-for="(label, key) in types" :key="key" :value="key">{{ label }}</option>
              </Select>
            </div>
            <div class="space-y-1.5"><Label>Detalle de la solicitud</Label><Textarea v-model="form.details" rows="4" placeholder="Describa qué datos y qué solicita el titular…" /></div>
            <p class="text-[11px] text-muted-foreground">La cancelación procede salvo la información que deba conservarse por obligación legal (expediente clínico, NOM-004, mín. 5 años).</p>
          </div>
          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="modal = false">Cancelar</Button>
            <Button variant="primary" :disabled="!form.requester_name || saving" @click="save"><Save class="h-4 w-4" /> {{ saving ? 'Guardando…' : 'Registrar solicitud' }}</Button>
          </div>
        </div>
      </template>
    </Dialog>
  </AppLayout>
</template>
