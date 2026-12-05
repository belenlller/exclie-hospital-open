<script setup>
import { computed, ref } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Label } from '@/Components/ui/label';
import { Textarea } from '@/Components/ui/textarea';
import { Dialog } from '@/Components/ui/dialog';
import { Download, CheckCircle2, XCircle, AlertTriangle } from 'lucide-vue-next';

const props = defineProps({
  solicitud: { type: Object, required: true },
  kindLabel: { type: String, default: '' },
  statusLabel: { type: String, default: '' },
  documentos: { type: Array, default: () => [] },
  faltantes: { type: Array, default: () => [] },
  polizaCubre: { type: Boolean, default: null },
  coberturaMinima: { type: Number, default: 5000000 },
  puedeVerBancarios: { type: Boolean, default: false },
  puedeResolver: { type: Boolean, default: false },
});

const page = usePage();
const puedeAprobar = computed(() => page.props.auth?.caps?.['menu.medicos']?.crear === true);
const puedeRechazar = computed(() => page.props.auth?.caps?.['menu.medicos']?.editar === true);
const flash = computed(() => page.props.flash?.success);
const errorAprobar = computed(() => page.props.errors?.aprobar);

// Computada: tras aprobar o rechazar, Inertia trae la solicitud nueva en el mismo componente;
// una copia fija dejaba el estado viejo (la etiqueta «Aprobada» salía en ámbar de pendiente).
const s = computed(() => props.solicitud);
const fecha = (v) => (v ? String(v).slice(0, 10) : '—');
const dinero = (v) => (v == null ? '—' : `$${Number(v).toLocaleString('es-MX', { minimumFractionDigits: 2 })}`);

const rechazoAbierto = ref(false);
const motivo = ref('');
const procesando = ref(false);

const aprobar = () => {
  procesando.value = true;
  router.post(`/medicos/solicitudes/${s.value.id}/aprobar`, {}, { preserveScroll: true, onFinish: () => { procesando.value = false; } });
};
const rechazar = () => {
  procesando.value = true;
  router.post(`/medicos/solicitudes/${s.value.id}/rechazar`, { review_notes: motivo.value }, {
    preserveScroll: true,
    onSuccess: () => { rechazoAbierto.value = false; },
    onFinish: () => { procesando.value = false; },
  });
};

const bloques = computed(() => [
  { titulo: 'Personales', filas: [
    ['Nombre', s.value.name], ['Correo', s.value.email], ['Teléfono', s.value.phone],
    ['Fecha de nacimiento', fecha(s.value.birth_date)], ['Domicilio', s.value.address],
    ...(props.puedeVerBancarios ? [['CURP', s.value.curp], ['RFC', s.value.rfc]] : []),
  ] },
  { titulo: 'Profesionales', filas: [
    ['Especialidad', s.value.specialty], ['Universidad', s.value.university],
    ['Cédula federal profesional', s.value.cedula_federal], ['Cédula estatal profesional', s.value.cedula_estatal],
    ['Cédula federal de especialidad', s.value.cedula_especialidad_federal], ['Cédula estatal de especialidad', s.value.cedula_especialidad_estatal],
    ['Consejo', s.value.council], ['Certificado del consejo', `${fecha(s.value.council_certified_on)} → ${fecha(s.value.council_expires_on)}`],
    ['Re-certificación', `${fecha(s.value.recertified_on)} → ${fecha(s.value.recert_expires_on)}`],
  ] },
  { titulo: 'Póliza de responsabilidad civil', filas: [
    ['Aseguradora', s.value.insurance_company], ['Póliza', s.value.insurance_policy],
    ['Cobertura', dinero(s.value.insurance_coverage)], ['Vigente hasta', fecha(s.value.insurance_expires_on)],
  ] },
  ...(props.puedeVerBancarios ? [{ titulo: 'Bancarios', filas: [
    ['Banco', s.value.bank_name], ['CLABE', s.value.bank_clabe], ['Cuenta', s.value.bank_account], ['Titular', s.value.bank_holder],
  ] }] : []),
]);
</script>

<template>
  <AppLayout>
    <div class="space-y-5 p-4 sm:p-6">
      <div v-if="flash" class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-sm text-emerald-800">{{ flash }}</div>
      <div v-if="errorAprobar" class="flex items-start gap-2 rounded-md border border-rose-200 bg-rose-50 px-4 py-2.5 text-sm text-rose-800">
        <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" /> {{ errorAprobar }}
      </div>

      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <Button variant="ghost" size="sm" @click="router.get('/medicos/solicitudes')">← Solicitudes</Button>
          <h1 class="mt-1 text-xl font-semibold text-foreground">
            #{{ s.id }} · {{ s.name }}
            <Badge class="ml-2" tone="neutral">{{ kindLabel }}</Badge>
            <Badge class="ml-1" :tone="{ pendiente: 'amber', aprobada: 'emerald', rechazada: 'rose' }[s.status] || 'neutral'">{{ statusLabel }}</Badge>
          </h1>
          <p class="text-xs text-muted-foreground">Recibida {{ s.submitted_at ? String(s.submitted_at).slice(0, 16).replace('T', ' ') : '—' }}</p>
        </div>
        <div v-if="puedeResolver" class="flex gap-2">
          <Button v-if="puedeRechazar" variant="destructive" :disabled="procesando" @click="rechazoAbierto = true">
            <XCircle class="h-4 w-4" /> Rechazar
          </Button>
          <Button v-if="puedeAprobar" :disabled="procesando || faltantes.length > 0" @click="aprobar">
            <CheckCircle2 class="h-4 w-4" /> Aprobar
          </Button>
        </div>
      </div>

      <!-- Lo que falta para poder aprobar, dicho antes del clic. -->
      <div v-if="puedeResolver && faltantes.length" class="rounded-md border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900">
        <strong>Todavía no se puede aprobar.</strong> Falta: {{ faltantes.join(' · ') }}.
      </div>
      <div v-if="polizaCubre === false" class="rounded-md border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900">
        La póliza declarada ({{ dinero(s.insurance_coverage) }}) está por debajo de la cobertura mínima
        ({{ dinero(coberturaMinima) }}). No impide aprobar, pero conviene pedir la actualizada.
      </div>
      <div v-if="s.status !== 'pendiente'" class="rounded-md border border-border bg-muted/40 px-4 py-3 text-sm">
        Resuelta por <strong>{{ s.reviewer?.name || '—' }}</strong> el {{ fecha(s.reviewed_at) }}.
        <span v-if="s.review_notes" class="block text-muted-foreground">Notas: {{ s.review_notes }}</span>
        <!-- /medicos/{id} es el JSON de la ficha, no una pantalla: el enlace abre la ficha dentro de Médicos. -->
        <span v-if="s.doctor" class="block">Expediente:
          <a :href="`/medicos?abrir=${s.doctor.id}&pestana=documentos`" class="font-medium text-primary underline"
             @click.prevent="router.get('/medicos', { abrir: s.doctor.id, pestana: 'documentos' })">{{ s.doctor.name }}</a>
          <span class="text-muted-foreground"> · sus documentos ya están en la pestaña «Documentos» de su ficha.</span>
        </span>
        <span v-if="s.nurse" class="block">Ficha: <strong>{{ s.nurse.name }}</strong> en Catálogos › Enfermería.
          <span class="text-muted-foreground">Sus documentos se consultan aquí, en esta solicitud; también desde el botón «Documentos» de su renglón en el catálogo.</span>
        </span>
      </div>

      <div class="grid gap-4 lg:grid-cols-2">
        <Card v-for="b in bloques" :key="b.titulo">
          <CardContent class="p-4">
            <h2 class="mb-3 text-sm font-semibold text-foreground">{{ b.titulo }}</h2>
            <dl class="grid grid-cols-[minmax(0,1fr)_minmax(0,1.4fr)] gap-x-3 gap-y-1.5 text-sm">
              <template v-for="[k, v] in b.filas" :key="k">
                <dt class="text-muted-foreground">{{ k }}</dt>
                <dd class="text-foreground">{{ v || '—' }}</dd>
              </template>
            </dl>
          </CardContent>
        </Card>

        <Card class="lg:col-span-2">
          <CardContent class="p-4">
            <h2 class="mb-3 text-sm font-semibold text-foreground">Documentos ({{ documentos.length }})</h2>
            <div v-if="documentos.length" class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
              <a v-for="d in documentos" :key="d.id" :href="`/medicos/solicitudes/${s.id}/documentos/${d.id}`"
                 class="flex items-center justify-between rounded-md border border-border px-3 py-2 text-sm hover:bg-muted/40">
                <span>
                  <span class="block text-foreground">{{ d.type_label }}<span v-if="d.side" class="text-muted-foreground"> · {{ d.side }}</span></span>
                  <span class="block text-[11px] text-muted-foreground">{{ d.original_name }} · {{ d.size_kb }} KB</span>
                </span>
                <Download class="h-4 w-4 shrink-0 text-muted-foreground" />
              </a>
            </div>
            <p v-else class="text-sm italic text-muted-foreground">Sin documentos adjuntos.</p>
          </CardContent>
        </Card>
      </div>
    </div>

    <Dialog v-model:open="rechazoAbierto" title="Rechazar solicitud">
      <div class="space-y-4 p-5">
        <h2 class="text-base font-semibold text-foreground">Rechazar la solicitud de {{ s.name }}</h2>
        <p class="text-sm text-muted-foreground">La persona tiene derecho a saber por qué. El motivo queda escrito.</p>
        <div class="space-y-1.5">
          <Label>Motivo *</Label>
          <Textarea v-model="motivo" rows="3" maxlength="1000" placeholder="Qué falta o qué no procede." />
        </div>
        <div class="flex justify-end gap-2">
          <Button variant="ghost" @click="rechazoAbierto = false">Cancelar</Button>
          <Button variant="destructive" :disabled="procesando || motivo.trim().length < 5" @click="rechazar">Rechazar</Button>
        </div>
      </div>
    </Dialog>
  </AppLayout>
</template>
