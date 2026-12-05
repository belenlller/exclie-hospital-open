<script setup>
// Configuración → e.firma: datos profesionales que exige la ley en cada documento (RAM arts. 64-65), subir la
// e.firma del SAT una vez (custodia cifrada; la contraseña NO se guarda), desbloquear por jornada y bloquear.
import { computed, ref } from 'vue';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardHeader, CardTitle, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { FileSignature, IdCard, Lock, Unlock, Upload, AlertTriangle, CheckCircle2, ChevronLeft } from 'lucide-vue-next';

const props = defineProps({
  certificate: { type: Object, default: null },
  unlockedUntil: { type: String, default: null },
  profile: { type: Object, default: () => ({}) },
  missingProfile: { type: Array, default: () => [] },
  credencial: { type: Object, default: null },
  establishmentReady: { type: Boolean, default: false },
  custodyReady: { type: Boolean, default: true },
  // Modo demostración: { requirements, password, certificate } o null fuera de demo.
  demo: { type: Object, default: null },
  unlockHours: { type: Number, default: 12 },
  consentVersion: { type: String, default: '' },
  custodia: { type: String, default: 'local' },
});

const flash = computed(() => usePage().props.flash || {});

const profileForm = useForm({
  rfc: props.profile.rfc ?? '',
  curp: props.profile.curp ?? '',
  degree_institution: props.profile.degree_institution ?? '',
});
const saveProfile = () => profileForm.put('/configuracion/efirma/datos', { preserveScroll: true });

const uploadForm = useForm({ cer: null, key: null, password: '', acepta_custodia: false });
const cerInput = ref(null);
const keyInput = ref(null);
const upload = () => uploadForm.post('/configuracion/efirma', {
  forceFormData: true,
  preserveScroll: true,
  onFinish: () => { uploadForm.password = ''; },
});

const demoForm = useForm({});
const loadDemo = () => demoForm.post('/configuracion/efirma/demostracion', { preserveScroll: true });

const unlockForm = useForm({ password: '' });
const unlock = () => unlockForm.post('/configuracion/efirma/desbloquear', { preserveScroll: true, onFinish: () => unlockForm.reset() });
const lockForm = useForm({});
const lock = () => lockForm.post('/configuracion/efirma/bloquear', { preserveScroll: true });

const fmtDate = (d) => (d ? new Date(`${d}T12:00:00`).toLocaleDateString('es-MX', { dateStyle: 'medium' }) : '');
const until = computed(() => (props.unlockedUntil ? new Date(props.unlockedUntil).toLocaleTimeString('es-MX', { timeStyle: 'short' }) : null));
const revocationLabel = { good: 'Vigente según el SAT', revoked: 'Revocada', unknown: 'Sin confirmar con el SAT', demo: 'Demostración: sin consulta al SAT' };
</script>

<template>
  <AppLayout>
    <div class="mx-auto max-w-3xl space-y-5 p-4 sm:p-6">
      <div>
        <Link href="/configuracion" class="inline-flex items-center gap-1 text-xs text-muted-foreground hover:text-foreground"><ChevronLeft class="h-3.5 w-3.5" /> Configuración</Link>
        <h1 class="mt-1 flex items-center gap-2 text-xl font-semibold text-foreground"><FileSignature class="h-5 w-5 text-primary" /> Mi e.firma</h1>
        <p class="text-sm text-muted-foreground">
          Con tu e.firma del SAT firmas recetas, notas, solicitudes y consentimientos. Cada documento lleva folio, sello y un QR que
          farmacias, laboratorios y otros hospitales verifican en línea.
        </p>
      </div>

      <!-- Modo demostración: qué pedirá la instalación real y la contraseña del certificado ficticio. -->
      <div v-if="demo" class="space-y-2 rounded-md border-2 border-rose-300 bg-rose-50 px-4 py-3 text-sm text-rose-900">
        <p class="font-semibold">Modo demostración — los documentos que firmes aquí no tienen validez legal.</p>
        <p>{{ demo.requirements }}</p>
        <p v-if="demo.certificate">Tu certificado de demostración ya está cargado. Para firmar desbloquéalo con la contraseña <span class="font-mono font-semibold">{{ demo.password }}</span>.</p>
        <div v-else class="flex flex-wrap items-center gap-2">
          <span>¿Sin e.firma? Carga un certificado de demostración (ficticio, «SIN VALIDEZ») y desbloquéalo con <span class="font-mono font-semibold">{{ demo.password }}</span>.</span>
          <Button size="sm" variant="secondary" :disabled="demoForm.processing" @click="loadDemo"><FileSignature class="h-4 w-4" /> Cargar certificado de demostración</Button>
        </div>
      </div>

      <p v-if="flash.success" class="rounded-md border border-emerald-300 bg-emerald-50 px-3 py-2 text-sm text-emerald-800">{{ flash.success }}</p>
      <p v-if="!establishmentReady && !demo" class="flex items-start gap-2 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900">
        <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" /> Falta el domicilio del establecimiento (Facturación → Emisor). Sin él no se puede emitir ningún documento: la ley lo exige.
      </p>

      <p v-if="!custodyReady && !demo" class="flex items-start gap-2 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900">
        <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" /> La custodia de e.firmas aún no está configurada en este servidor. Sistemas debe configurar la llave de cifrado antes de recibir e.firmas.
      </p>

      <!-- 1. Datos profesionales -->
      <Card>
        <CardHeader><CardTitle class="flex items-center gap-2"><IdCard class="h-[18px] w-[18px] text-primary" /> 1. Datos profesionales</CardTitle></CardHeader>
        <CardContent>
          <p v-if="missingProfile.length" class="mb-3 text-xs text-amber-700">Para firmar falta: {{ missingProfile.join(', ') }}.</p>
          <form class="grid gap-3 sm:grid-cols-2" @submit.prevent="saveProfile">
            <div class="sm:col-span-2 rounded-md border bg-muted/40 p-3 text-xs">
              <p class="font-medium">Datos de tu registro en Médicos (los captura administración)</p>
              <p v-if="credencial" class="mt-1">Cédula profesional: {{ credencial.cedula || 'sin capturar' }}<span v-if="credencial.especialidad"> · Especialidad: {{ credencial.especialidad }} · Cédula de especialidad: {{ credencial.cedula_especialidad || 'sin capturar' }}</span></p>
              <p v-else class="mt-1 text-amber-700">Tu cuenta no está ligada a un registro en Médicos: pide a administración que lo ligue para poder firmar.</p>
            </div>
            <div><Label>RFC</Label><Input v-model="profileForm.rfc" class="uppercase" maxlength="13" /><p v-if="profileForm.errors.rfc" class="mt-1 text-xs text-rose-600">{{ profileForm.errors.rfc }}</p></div>
            <div class="sm:col-span-2"><Label>Institución que expidió el título</Label><Input v-model="profileForm.degree_institution" /><p v-if="profileForm.errors.degree_institution" class="mt-1 text-xs text-rose-600">{{ profileForm.errors.degree_institution }}</p></div>
            <div><Label>CURP (opcional)</Label><Input v-model="profileForm.curp" class="uppercase" maxlength="18" /><p v-if="profileForm.errors.curp" class="mt-1 text-xs text-rose-600">{{ profileForm.errors.curp }}</p></div>
            <div class="flex items-end"><Button type="submit" :disabled="profileForm.processing">Guardar datos</Button></div>
          </form>
        </CardContent>
      </Card>

      <!-- 2. e.firma en custodia -->
      <Card>
        <CardHeader><CardTitle class="flex items-center gap-2"><FileSignature class="h-[18px] w-[18px] text-primary" /> 2. e.firma del SAT</CardTitle></CardHeader>
        <CardContent class="space-y-4">
          <div v-if="certificate" class="rounded-md border border-border bg-muted/30 p-3 text-sm">
            <div class="flex flex-wrap items-center gap-2">
              <span class="font-medium text-foreground">{{ certificate.nombre }}</span>
              <Badge v-if="certificate.demo" tone="rose">Demostración · sin validez legal</Badge>
              <Badge :tone="certificate.usable ? 'emerald' : 'rose'">{{ certificate.usable ? 'Lista para firmar' : (certificate.estado === 'blocked' ? 'Pausada (OCSP sin respuesta)' : 'No utilizable') }}</Badge>
            </div>
            <div class="mt-1 text-xs text-muted-foreground">
              RFC {{ certificate.rfc }} · Certificado {{ certificate.serie }} · Vigente del {{ fmtDate(certificate.vigente_desde) }} al {{ fmtDate(certificate.vigente_hasta) }} · {{ revocationLabel[certificate.revocacion] || certificate.revocacion }}
            </div>
          </div>

          <form class="space-y-3" @submit.prevent="upload">
            <p class="text-xs text-muted-foreground">{{ certificate ? 'Para reemplazarla (renovación) sube la nueva:' : 'Sube tu .cer y tu .key tal como te los dio el SAT.' }} La contraseña solo se usa para comprobar que la llave abre; no se guarda.</p>
            <div class="grid gap-3 sm:grid-cols-2">
              <div><Label>Certificado (.cer)</Label><input ref="cerInput" type="file" accept=".cer" class="mt-1 block w-full text-sm" @change="uploadForm.cer = $event.target.files[0]" /><p v-if="uploadForm.errors.cer" class="mt-1 text-xs text-rose-600">{{ uploadForm.errors.cer }}</p></div>
              <div><Label>Llave privada (.key)</Label><input ref="keyInput" type="file" accept=".key" class="mt-1 block w-full text-sm" @change="uploadForm.key = $event.target.files[0]" /><p v-if="uploadForm.errors.key" class="mt-1 text-xs text-rose-600">{{ uploadForm.errors.key }}</p></div>
              <div class="sm:col-span-2"><Label>Contraseña de la e.firma</Label><Input v-model="uploadForm.password" type="password" autocomplete="off" /></div>
            </div>
            <label class="flex items-start gap-2 text-xs text-foreground">
              <input v-model="uploadForm.acepta_custodia" type="checkbox" class="mt-0.5" />
              <span>Acepto que el hospital custodie mi e.firma cifrada (versión {{ consentVersion }}): la llave se guarda dentro de un sobre cifrado con una
                llave maestra {{ custodia === 'kms' ? 'en un servicio de llaves administrado' : 'que guarda el servidor del hospital' }}; nadie puede firmar sin mi contraseña, cada desbloqueo me llega por correo y todo uso queda en bitácora.
                Puedo reemplazarla o pedir su baja en cualquier momento.</span>
            </label>
            <p v-if="uploadForm.errors.acepta_custodia" class="text-xs text-rose-600">{{ uploadForm.errors.acepta_custodia }}</p>
            <Button type="submit" :disabled="uploadForm.processing || !uploadForm.cer || !uploadForm.key || !uploadForm.password"><Upload class="h-4 w-4" /> Validar y guardar</Button>
          </form>
        </CardContent>
      </Card>

      <!-- 3. Desbloqueo por jornada -->
      <Card v-if="certificate">
        <CardHeader><CardTitle class="flex items-center gap-2"><Unlock class="h-[18px] w-[18px] text-primary" /> 3. Firmar durante la jornada</CardTitle></CardHeader>
        <CardContent class="space-y-3 text-sm">
          <div v-if="unlockedUntil" class="flex flex-wrap items-center justify-between gap-3 rounded-md border border-emerald-300 bg-emerald-50 px-3 py-2 text-emerald-800">
            <span class="flex items-center gap-2"><CheckCircle2 class="h-4 w-4" /> Desbloqueada en este navegador hasta las {{ until }}.</span>
            <Button size="sm" variant="secondary" :disabled="lockForm.processing" @click="lock"><Lock class="h-4 w-4" /> Bloquear ahora</Button>
          </div>
          <form v-else class="space-y-2" @submit.prevent="unlock">
            <p class="text-xs text-muted-foreground">Teclea tu contraseña una vez y firma {{ unlockHours }} horas desde este navegador. Se cierra al salir de sesión o con "Bloquear".</p>
            <div class="flex flex-col gap-2 sm:flex-row">
              <Input v-model="unlockForm.password" type="password" autocomplete="off" class="flex-1" />
              <Button type="submit" :disabled="unlockForm.processing || !unlockForm.password || !certificate.usable"><Unlock class="h-4 w-4" /> Desbloquear</Button>
            </div>
            <p v-if="unlockForm.errors.password" class="text-xs text-rose-600">{{ unlockForm.errors.password }}</p>
          </form>
        </CardContent>
      </Card>
    </div>
  </AppLayout>
</template>
