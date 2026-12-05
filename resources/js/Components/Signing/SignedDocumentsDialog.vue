<script setup>
// Documentos firmados con e.firma del procedimiento: qué se puede firmar, lo ya emitido (ver/imprimir, verificar,
// cancelar) y redactar informe/constancia. Si la e.firma está bloqueada (423) pide la contraseña aquí mismo.
import { ref, watch } from 'vue';
import { Dialog } from '@/Components/ui/dialog';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Textarea } from '@/Components/ui/textarea';
import { FileSignature, Lock, Printer, ShieldCheck, Ban, Loader2, FileText } from 'lucide-vue-next';

const props = defineProps({
  open: { type: Boolean, default: false },
  studyId: { type: Number, default: null },
  // Desde el expediente: todos los documentos firmados del paciente (solo consulta, sin firmar).
  patientId: { type: Number, default: null },
});
const emit = defineEmits(['update:open']);

const data = ref({ can_sign: false, demo: null, signable: [], narratives: [], documents: [] });
const loading = ref(false);
const busy = ref(false);
const error = ref('');
const notice = ref('');
const locked = ref(false);
const password = ref('');
const pending = ref(null); // acción a reintentar tras desbloquear
const narrative = ref(null); // { slug, label }
const narrativeForm = ref({});

const xsrf = () => decodeURIComponent((document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN=')) || '=').split('=')[1] || '');
const request = async (method, url, body) => {
  const r = await fetch(url, {
    method,
    credentials: 'same-origin',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf() },
    body: body ? JSON.stringify(body) : undefined,
  });
  const json = await r.json().catch(() => ({}));
  return { status: r.status, json };
};
const firstError = (json) => Object.values(json.errors || {}).flat()[0] || json.message || 'No se pudo completar.';

const load = async () => {
  const url = props.studyId ? `/studies/${props.studyId}/documentos-firmados`
    : (props.patientId ? `/patients/${props.patientId}/documentos-firmados` : null);
  if (!url) return;
  loading.value = true;
  error.value = '';
  const { status, json } = await request('GET', url);
  loading.value = false;
  if (status === 200) data.value = json; else error.value = firstError(json);
};
watch(() => [props.open, props.studyId, props.patientId], ([o]) => { if (o) { notice.value = ''; narrative.value = null; load(); } }, { immediate: true });

const run = async (method, url, body) => {
  busy.value = true;
  error.value = '';
  notice.value = '';
  const { status, json } = await request(method, url, body);
  busy.value = false;
  if (status === 423) { locked.value = true; pending.value = { method, url, body }; return; }
  if (status >= 400) { error.value = firstError(json); return; }
  const docs = json.documents || (json.document ? [json.document] : []);
  notice.value = docs.length ? `Listo: ${docs.map((d) => d.folio).join(', ')}` : 'Listo.';
  narrative.value = null;
  await load();
};

const unlock = async () => {
  busy.value = true;
  const { status, json } = await request('POST', '/configuracion/efirma/desbloquear', { password: password.value });
  busy.value = false;
  password.value = '';
  if (status >= 400) { error.value = firstError(json); return; }
  locked.value = false;
  if (pending.value) { const p = pending.value; pending.value = null; await run(p.method, p.url, p.body); }
};

const sign = (row) => run('POST', `/documentos-firmados/${row.kind}/${row.id}`);
const openNarrative = (n) => { narrative.value = n; narrativeForm.value = { titulo: '', destinatario: '', cuerpo: '', reposo_desde: '', reposo_hasta: '' }; };
const signNarrative = () => {
  const body = Object.fromEntries(Object.entries(narrativeForm.value).filter(([, v]) => v !== ''));
  run('POST', `/studies/${props.studyId}/documentos-firmados/${narrative.value.slug}`, body);
};
const cancel = (doc) => {
  const reason = window.prompt(`Motivo de cancelación de ${doc.folio} (queda en la verificación pública):`);
  if (reason && reason.trim().length >= 5) run('POST', `/documentos-firmados/${doc.uuid}/cancelar`, { reason: reason.trim() });
};
const openUrl = (url) => window.open(url, '_blank', 'noopener');
const fmt = (iso) => (iso ? new Date(iso).toLocaleString('es-MX', { dateStyle: 'short', timeStyle: 'short' }) : '');
</script>

<template>
  <Dialog :open="open" variant="drawer" title="Documentos firmados (e.firma)"
    description="Recetas, notas, solicitudes y consentimientos con folio, sello y QR verificable."
    @update:open="emit('update:open', $event)">
    <div class="flex-1 space-y-5 overflow-y-auto p-5 text-sm">
      <h2 class="flex items-center gap-2 pr-8 text-base font-semibold text-foreground"><FileSignature class="h-[18px] w-[18px] text-primary" /> Documentos firmados (e.firma)</h2>
      <div v-if="loading" class="flex items-center gap-2 text-muted-foreground"><Loader2 class="h-4 w-4 animate-spin" /> Cargando…</div>
      <p v-if="data.demo" class="rounded-md border-2 border-rose-300 bg-rose-50 px-3 py-2 text-xs text-rose-900">
        <span class="font-semibold">Modo demostración:</span> lo que se firma aquí lleva la banda «Documento de demostración — sin validez legal». {{ data.demo.requirements }}
      </p>
      <p v-if="error" class="rounded-md border border-rose-300 bg-rose-50 px-3 py-2 text-rose-800">{{ error }}</p>
      <p v-if="notice" class="rounded-md border border-emerald-300 bg-emerald-50 px-3 py-2 text-emerald-800">{{ notice }}</p>

      <form v-if="locked" class="space-y-2 rounded-md border border-amber-300 bg-amber-50 p-3" @submit.prevent="unlock">
        <p class="flex items-center gap-2 font-medium text-amber-900"><Lock class="h-4 w-4" /> Desbloquea tu e.firma para firmar</p>
        <Label class="text-xs">Contraseña de tu e.firma (no se guarda)</Label>
        <div class="flex flex-col gap-2 sm:flex-row">
          <Input v-model="password" type="password" autocomplete="off" class="flex-1" />
          <Button type="submit" :disabled="busy || !password">Desbloquear</Button>
        </div>
      </form>

      <section v-if="data.can_sign">
        <h3 class="mb-2 font-semibold text-foreground">Para firmar</h3>
        <p v-if="!data.signable.length" class="text-xs text-muted-foreground">No hay documentos finalizados por firmar. Finaliza la receta o la nota primero.</p>
        <ul class="space-y-2">
          <li v-for="row in data.signable" :key="`${row.kind}-${row.id}`" class="flex items-center justify-between gap-3 rounded-md border border-border bg-card px-3 py-2">
            <div class="min-w-0">
              <div class="font-medium text-foreground">{{ row.label }}</div>
              <div class="text-xs text-muted-foreground">
                {{ row.patient_copy ? 'Copia para el paciente' : 'Nota médica: no se entrega al paciente' }}
                <span v-if="row.signed.length"> · firmado {{ row.signed.join(', ') }}</span>
              </div>
            </div>
            <Button size="sm" :variant="row.signed.length ? 'secondary' : 'primary'" :disabled="busy" @click="sign(row)">
              <FileSignature class="h-4 w-4" /> {{ row.signed.length ? 'Firmar de nuevo' : 'Firmar' }}
            </Button>
          </li>
        </ul>
        <div class="mt-3 flex flex-wrap gap-2">
          <Button v-for="n in data.narratives" :key="n.slug" size="sm" variant="secondary" :disabled="busy" @click="openNarrative(n)">
            <FileSignature class="h-4 w-4" /> Redactar {{ n.label.toLowerCase() }}
          </Button>
        </div>
        <form v-if="narrative" class="mt-3 space-y-2 rounded-md border border-border bg-muted/30 p-3" @submit.prevent="signNarrative">
          <p class="font-medium text-foreground">{{ narrative.label }}</p>
          <div v-if="narrative.slug === 'informe'"><Label class="text-xs">Título</Label><Input v-model="narrativeForm.titulo" placeholder="Informe médico" /></div>
          <div><Label class="text-xs">Dirigido a</Label><Input v-model="narrativeForm.destinatario" placeholder="A quien corresponda" /></div>
          <div><Label class="text-xs">Texto</Label><Textarea v-model="narrativeForm.cuerpo" rows="6" /></div>
          <div v-if="narrative.slug === 'constancia'" class="grid grid-cols-2 gap-2">
            <div><Label class="text-xs">Reposo desde</Label><Input v-model="narrativeForm.reposo_desde" type="date" /></div>
            <div><Label class="text-xs">Reposo hasta</Label><Input v-model="narrativeForm.reposo_hasta" type="date" /></div>
          </div>
          <div class="flex gap-2">
            <Button type="submit" size="sm" :disabled="busy || narrativeForm.cuerpo.trim().length < 10"><FileSignature class="h-4 w-4" /> Firmar y emitir</Button>
            <Button type="button" size="sm" variant="ghost" @click="narrative = null">Cancelar</Button>
          </div>
        </form>
      </section>
      <p v-else-if="!loading && studyId" class="rounded-md border border-border bg-muted/30 px-3 py-2 text-xs text-muted-foreground">
        Firmar requiere el módulo de firma electrónica encendido y un rol médico con e.firma. Aquí puedes ver e imprimir lo ya firmado.
      </p>

      <section>
        <h3 class="mb-2 font-semibold text-foreground">Emitidos</h3>
        <p v-if="!data.documents.length" class="text-xs text-muted-foreground">Aún no hay documentos firmados{{ studyId ? ' en este procedimiento' : ' de este paciente' }}.</p>
        <ul class="space-y-2">
          <li v-for="d in data.documents" :key="d.uuid" class="rounded-md border border-border bg-card px-3 py-2">
            <div class="flex flex-wrap items-center gap-2">
              <span class="font-mono text-xs font-semibold text-foreground">{{ d.folio }}</span>
              <span class="font-medium text-foreground">{{ d.title }}</span>
              <Badge v-if="d.group" tone="violet">Fracción {{ d.group }}</Badge>
              <Badge :tone="d.status === 'cancelled' ? 'rose' : 'emerald'">{{ d.status === 'cancelled' ? 'Cancelado' : 'Vigente' }}</Badge>
              <Badge v-if="!d.patient_visible" tone="neutral">Solo expediente</Badge>
              <Badge v-if="d.is_demo" tone="rose">Demostración</Badge>
            </div>
            <div class="mt-0.5 text-xs text-muted-foreground">{{ d.issuer }} · {{ fmt(d.issued_at) }}<span v-if="d.cancellation_reason"> · {{ d.cancellation_reason }}</span></div>
            <div class="mt-2 flex flex-wrap gap-2">
              <Button size="sm" variant="secondary" @click="openUrl(d.view_url)"><Printer class="h-4 w-4" /> Ver / imprimir</Button>
              <Button size="sm" variant="ghost" @click="openUrl(d.verify_url)"><ShieldCheck class="h-4 w-4" /> Verificación</Button>
              <!-- Cadena original completa (datos clínicos): ya no sale en la verificación pública (M5). -->
              <Button v-if="d.canonical_url" size="sm" variant="ghost" @click="openUrl(d.canonical_url)"><FileText class="h-4 w-4" /> Cadena original</Button>
              <Button v-if="d.can_cancel" size="sm" variant="ghost" :disabled="busy" @click="cancel(d)"><Ban class="h-4 w-4" /> Cancelar</Button>
            </div>
          </li>
        </ul>
      </section>
    </div>
  </Dialog>
</template>
