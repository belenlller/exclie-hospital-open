<script setup>
import { computed, ref } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Textarea } from '@/Components/ui/textarea';
import { Input } from '@/Components/ui/input';
import { ArrowLeft, UserPlus, Link2, Undo2, KeyRound } from 'lucide-vue-next';

const props = defineProps({
  registro: { type: Object, required: true },
  cuestionario: { type: Array, default: () => [] },
  archivos: { type: Array, default: () => [] },
  candidatos: { type: Array, default: () => [] },
  puedeVincular: { type: Boolean, default: false },
});

const page = usePage();
const flash = computed(() => page.props.flash || {});
const errores = computed(() => Object.values(page.props.errors || {}).map((v) => (Array.isArray(v) ? v[0] : v)));
const r = props.registro;
const pendiente = computed(() => ['enviado', 'rechazado'].includes(r.status));

const sexo = { F: 'Mujer', M: 'Hombre', O: 'Otro' };
const filas = (pares) => pares.filter(([, v]) => v !== null && v !== undefined && String(v).trim() !== '');

const ficha = filas([
  ['Nombre', r.nombre], ['Nacimiento', r.birth_date ? r.birth_date.split('-').reverse().join('/') : ''], ['Sexo', sexo[r.gender] || r.gender], ['CURP', r.curp],
  ['Estado civil', r.civil_status], ['Ocupación', r.occupation], ['Escolaridad', r.education],
  ['Religión', r.religion], ['Tipo de sangre', r.blood_type],
]);
const contacto = filas([
  ['Domicilio', r.domicilio], ['Municipio', r.municipality], ['Estado', r.state],
  ['Teléfono', r.phone_primary], ['Otro teléfono', r.phone_secondary], ['Correo', r.email],
]);
const responsable = filas([
  ['Parentesco', r.responsible_relationship], ['Nombre', r.responsible_name], ['Teléfono', r.responsible_phone],
  ['Domicilio', r.responsible_address], ['Emergencia', r.emergency_contact_name], ['Tel. emergencia', r.emergency_contact_phone],
]);
const fiscal = r.wants_invoice ? filas([
  ['RFC', r.tax_id], ['Razón social', r.legal_name], ['Régimen', r.tax_system], ['C.P. fiscal', r.tax_zip], ['Uso CFDI', r.cfdi_use],
]) : [];
const clinico = filas([
  ['Peso', r.weight_kg ? `${r.weight_kg} kg` : ''], ['Estatura', r.height_cm ? `${r.height_cm} cm` : ''],
  ['Alergias', (r.allergies || []).map((a) => (a.reaction ? `${a.substance} (${a.reaction})` : a.substance)).join(', ')],
  ['Medicamentos actuales', r.current_medications],
]);

const crear = () => router.post(`/pre-registros/${r.id}/crear-expediente`);
const vincular = (id) => router.post(`/pre-registros/${r.id}/vincular`, { patient_id: id });
const otroId = ref('');
const nota = ref('');
const devolver = () => router.post(`/pre-registros/${r.id}/devolver`, { review_notes: nota.value });
const contrasena = () => router.post(`/pre-registros/${r.id}/contrasena`, {}, { preserveScroll: true });
</script>

<template>
  <AppLayout>
    <div class="space-y-5 p-4 sm:p-6">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <button type="button" class="mb-1 flex items-center gap-1 text-xs text-muted-foreground hover:text-foreground" @click="router.get('/pre-registros', { status: r.status })">
            <ArrowLeft class="h-3.5 w-3.5" /> Pre-registros
          </button>
          <h1 class="text-xl font-semibold text-foreground">{{ r.nombre || '(sin nombre)' }}</h1>
          <p class="mt-1 flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
            <Badge tone="sky">{{ r.status_label }}</Badge>
            <span v-if="r.enviado">Enviado {{ r.enviado }}</span>
            <span v-if="r.aviso">· Aviso de privacidad {{ r.aviso }}</span>
            <span v-if="r.revisado">· Revisó {{ r.revisado }}</span>
          </p>
        </div>
        <Button v-if="r.expediente" @click="router.get(`/patients/${r.expediente.id}/expediente`)">
          Ver expediente #{{ r.expediente.id }}
        </Button>
      </div>

      <div v-if="flash.success" class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-sm text-emerald-800">{{ flash.success }}</div>
      <div v-if="flash.error" class="rounded-md border border-rose-300 bg-rose-50 px-4 py-2.5 text-sm text-rose-900">{{ flash.error }}</div>
      <div v-if="errores.length" class="rounded-md border border-rose-300 bg-rose-50 px-4 py-2.5 text-sm text-rose-900">{{ errores.join(' · ') }}</div>
      <p v-if="r.faltan.length" class="rounded-md border border-amber-300 bg-amber-50 px-4 py-2 text-sm text-amber-900">
        Falta para abrir expediente: {{ r.faltan.join(', ') }}.
      </p>

      <!-- Decisión de Admisión -->
      <Card v-if="pendiente && puedeVincular">
        <CardContent class="space-y-4 p-5">
          <h2 class="text-sm font-semibold text-foreground">¿Ya tiene expediente?</h2>
          <div v-if="candidatos.length" class="divide-y divide-border rounded-md border border-border">
            <div v-for="c in candidatos" :key="c.id" class="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-sm">
              <div>
                <p class="font-medium">#{{ c.id }} · {{ c.nombre }}</p>
                <p class="text-xs text-muted-foreground">{{ c.nacimiento }} · {{ c.telefono || 'sin teléfono' }} · {{ c.curp || 'sin CURP' }} — <strong>{{ c.motivo }}</strong></p>
              </div>
              <Button size="sm" variant="secondary" @click="vincular(c.id)"><Link2 class="h-4 w-4" /> Unir a este expediente</Button>
            </div>
          </div>
          <p v-else class="text-sm text-muted-foreground">No encontré expedientes con la misma CURP, nacimiento y apellido, ni teléfono.</p>

          <div class="flex flex-wrap items-end gap-2">
            <div class="space-y-1">
              <p class="text-xs text-muted-foreground">Unir a otro expediente (número)</p>
              <Input v-model="otroId" type="number" min="1" class="w-36" placeholder="Ej. 125" />
            </div>
            <Button variant="secondary" :disabled="!otroId" @click="vincular(Number(otroId))"><Link2 class="h-4 w-4" /> Unir</Button>
            <span class="mx-2 text-xs text-muted-foreground">o</span>
            <Button :disabled="r.faltan.length > 0" @click="crear"><UserPlus class="h-4 w-4" /> Abrir expediente nuevo</Button>
          </div>
          <p class="text-xs text-muted-foreground">
            Al unir a un expediente existente solo se completan los campos vacíos; no se cambia nada de lo que ya tenía.
            Pasan también las alergias, los estudios subidos y, si pidió factura, sus datos fiscales.
          </p>

          <div class="space-y-2 border-t border-border pt-4">
            <p class="text-xs font-medium text-foreground">Devolver al paciente para que corrija</p>
            <Textarea v-model="nota" rows="2" placeholder="Qué tiene que corregir (el paciente lo verá en su portal)" />
            <Button variant="secondary" size="sm" :disabled="!nota.trim()" @click="devolver"><Undo2 class="h-4 w-4" /> Devolver</Button>
          </div>
        </CardContent>
      </Card>

      <div class="grid gap-5 lg:grid-cols-2">
        <Card v-for="bloque in [
          { t: 'Ficha de identificación', f: ficha },
          { t: 'Domicilio y contacto', f: contacto },
          { t: 'Responsable y emergencia', f: responsable },
          { t: 'Facturación', f: fiscal },
          { t: 'Datos clínicos declarados', f: clinico },
        ]" :key="bloque.t">
          <CardContent class="p-5">
            <h2 class="mb-3 text-sm font-semibold text-foreground">{{ bloque.t }}</h2>
            <dl v-if="bloque.f.length" class="grid grid-cols-[9rem_1fr] gap-x-3 gap-y-1.5 text-sm">
              <template v-for="[k, v] in bloque.f" :key="k">
                <dt class="text-muted-foreground">{{ k }}</dt><dd class="whitespace-pre-line text-foreground">{{ v }}</dd>
              </template>
            </dl>
            <p v-else class="text-sm text-muted-foreground">Sin datos.</p>
          </CardContent>
        </Card>

        <Card>
          <CardContent class="p-5">
            <h2 class="mb-3 text-sm font-semibold text-foreground">Estudios subidos ({{ archivos.length }})</h2>
            <ul class="divide-y divide-border text-sm">
              <li v-if="!archivos.length" class="py-2 text-muted-foreground">No subió estudios.</li>
              <li v-for="a in archivos" :key="a.id" class="flex items-center justify-between gap-2 py-2">
                <div class="min-w-0">
                  <p class="truncate font-medium">{{ a.title }}</p>
                  <p class="text-xs text-muted-foreground">{{ a.kind_label }} · {{ a.uploaded_at }}<span v-if="a.in_record"> · en expediente</span></p>
                </div>
                <a :href="`/pre-registros/${r.id}/archivos/${a.id}`" target="_blank" rel="noopener" class="text-xs font-medium text-primary hover:underline">Ver</a>
              </li>
            </ul>
          </CardContent>
        </Card>
      </div>

      <Card>
        <CardContent class="p-5">
          <h2 class="text-sm font-semibold text-foreground">Cuestionario de historia clínica (lo que declaró el paciente)</h2>
          <p class="mb-3 text-xs text-muted-foreground">
            Es referencia para el médico: al abrir la historia clínica del procedimiento sale precargada con esto, y él la revisa y la asienta.
          </p>
          <dl v-if="cuestionario.length" class="space-y-3 text-sm">
            <div v-for="q in cuestionario" :key="q.label">
              <dt class="text-xs font-medium text-muted-foreground">{{ q.label }}</dt>
              <dd class="whitespace-pre-line text-foreground">{{ q.texto }}</dd>
            </div>
          </dl>
          <p v-else class="text-sm text-muted-foreground">No contestó el cuestionario.</p>
        </CardContent>
      </Card>

      <Card>
        <CardContent class="flex flex-wrap items-center justify-between gap-3 p-5 text-sm">
          <div>
            <p class="font-medium">Cuenta del portal: {{ r.cuenta.email }}</p>
            <p class="text-xs text-muted-foreground">Último acceso: {{ r.cuenta.ultimo_acceso || '—' }}</p>
          </div>
          <Button variant="secondary" size="sm" @click="contrasena"><KeyRound class="h-4 w-4" /> Contraseña temporal</Button>
        </CardContent>
      </Card>
    </div>
  </AppLayout>
</template>
