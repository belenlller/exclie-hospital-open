<template>
  <Head title="Mi registro" />
  <div class="font-sans min-h-screen bg-[#f8fafc] pb-28">
    <!-- Encabezado -->
    <header class="sticky top-0 z-20 border-b border-slate-200 bg-white/95 backdrop-blur">
      <div class="mx-auto flex max-w-4xl items-center justify-between gap-3 px-4 py-3">
        <!-- Logo del cliente solo fuera del demo Exclie (hideBranding); el nombre es dato. -->
        <BrandLogo v-if="!hideBranding" class="h-9 w-auto object-contain" text-class="text-lg text-foreground" />
        <p v-else class="text-lg font-semibold text-slate-900">{{ clinica || $page.props.brand?.product }}</p>
        <div class="flex items-center gap-3 text-sm">
          <span class="hidden text-slate-600 sm:inline">{{ cuenta.name }}</span>
          <button type="button" class="rounded-md border border-slate-200 px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50" @click="salir">Salir</button>
        </div>
      </div>
      <nav class="mx-auto flex max-w-4xl gap-1 overflow-x-auto px-4 pb-2 text-xs">
        <a v-for="s in secciones" :key="s.id" :href="`#${s.id}`"
           class="flex shrink-0 items-center gap-1 rounded-full border px-3 py-1 font-medium"
           :class="s.listo ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-slate-200 text-slate-600 hover:bg-slate-50'">
          <Check v-if="s.listo" class="h-3 w-3" /> {{ s.titulo }}
        </a>
      </nav>
    </header>

    <main class="mx-auto max-w-4xl space-y-6 px-4 py-6">
      <div>
        <h1 class="font-display text-2xl font-bold tracking-tight text-slate-900">Hola, {{ datos.first_name || cuenta.name }}</h1>
        <p class="mt-1 text-sm text-slate-500">
          Completa lo que puedas; lo que no sepas, déjalo en blanco. Pulsa «Guardar» cuando quieras y
          «Enviar a recepción» cuando termines.
        </p>
      </div>

      <!-- Estado del registro -->
      <div class="rounded-lg border px-4 py-3 text-sm" :class="estado.clase">
        <p class="font-semibold">{{ estado.titulo }}</p>
        <p class="mt-0.5">{{ estado.texto }}</p>
        <p v-if="registro.notas_revision" class="mt-2 rounded border border-amber-300 bg-white/70 px-3 py-2">
          <strong>Nota de recepción:</strong> {{ registro.notas_revision }}
        </p>
      </div>

      <div v-if="flash.success" class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-sm text-emerald-800">{{ flash.success }}</div>
      <div v-if="flash.error" class="rounded-md border border-rose-300 bg-rose-50 px-4 py-2.5 text-sm text-rose-900">{{ flash.error }}</div>
      <div v-if="listaDeErrores.length" class="rounded-md border border-rose-300 bg-rose-50 px-4 py-3 text-sm text-rose-900">
        <p class="font-semibold">No se guardó. Revisa esto:</p>
        <ul class="mt-1 list-disc pl-5"><li v-for="(e, i) in listaDeErrores" :key="i">{{ e }}</li></ul>
      </div>

      <fieldset :disabled="!registro.editable" class="space-y-6">
        <!-- 1. Datos personales -->
        <Seccion id="personales" titulo="1. Datos personales" nota="Como aparecen en tu identificación oficial.">
          <Campo label="Nombre(s) *" :error="err('first_name')"><Input v-model="form.first_name" maxlength="100" /></Campo>
          <Campo label="Apellido paterno *" :error="err('paternal_last_name')"><Input v-model="form.paternal_last_name" maxlength="100" /></Campo>
          <Campo label="Apellido materno" :error="err('maternal_last_name')"><Input v-model="form.maternal_last_name" maxlength="100" /></Campo>
          <Campo label="Fecha de nacimiento *" :error="err('birth_date')"><Input v-model="form.birth_date" type="date" :max="hoy" /></Campo>
          <Campo label="Sexo *" :error="err('gender')">
            <Select v-model="form.gender">
              <option value="">—</option><option value="F">Mujer</option><option value="M">Hombre</option><option value="O">Otro</option>
            </Select>
          </Campo>
          <Campo label="CURP" :error="err('curp')"><Input v-model="form.curp" maxlength="18" class="uppercase" placeholder="18 caracteres" /></Campo>
          <Campo label="Estado civil" :error="err('civil_status')">
            <Select v-model="form.civil_status">
              <option value="">—</option>
              <option v-for="o in ['Soltero(a)', 'Casado(a)', 'Unión libre', 'Divorciado(a)', 'Viudo(a)']" :key="o" :value="o">{{ o }}</option>
            </Select>
          </Campo>
          <Campo label="Ocupación" :error="err('occupation')"><Input v-model="form.occupation" maxlength="150" /></Campo>
          <Campo label="Escolaridad" :error="err('education')">
            <Select v-model="form.education">
              <option value="">—</option>
              <option v-for="o in ['Primaria', 'Secundaria', 'Preparatoria', 'Licenciatura', 'Posgrado', 'Ninguna']" :key="o" :value="o">{{ o }}</option>
            </Select>
          </Campo>
          <Campo label="Religión" :error="err('religion')"><Input v-model="form.religion" maxlength="100" /></Campo>
          <Campo label="Tipo de sangre" :error="err('blood_type')">
            <Select v-model="form.blood_type">
              <option value="">No lo sé</option>
              <option v-for="t in catalogos.tiposDeSangre" :key="t" :value="t">{{ t }}</option>
            </Select>
          </Campo>
        </Seccion>

        <!-- 2. Domicilio y contacto -->
        <Seccion id="domicilio" titulo="2. Domicilio y contacto">
          <Campo label="Calle" :error="err('street')" class="sm:col-span-2"><Input v-model="form.street" maxlength="255" autocomplete="address-line1" /></Campo>
          <Campo label="Número exterior" :error="err('ext_number')"><Input v-model="form.ext_number" maxlength="20" /></Campo>
          <Campo label="Número interior" :error="err('int_number')"><Input v-model="form.int_number" maxlength="20" /></Campo>
          <Campo label="Colonia" :error="err('neighborhood')"><Input v-model="form.neighborhood" maxlength="150" /></Campo>
          <Campo label="Código postal" :error="err('zip')"><Input v-model="form.zip" maxlength="5" inputmode="numeric" autocomplete="postal-code" /></Campo>
          <Campo label="Municipio o ciudad *" :error="err('municipality')"><Input v-model="form.municipality" maxlength="100" /></Campo>
          <Campo label="Estado *" :error="err('state')"><Input v-model="form.state" maxlength="100" /></Campo>
          <Campo label="Teléfono celular *" :error="err('phone_primary')"><Input v-model="form.phone_primary" type="tel" maxlength="20" /></Campo>
          <Campo label="Otro teléfono" :error="err('phone_secondary')"><Input v-model="form.phone_secondary" type="tel" maxlength="20" /></Campo>
          <Campo label="Correo electrónico" :error="err('email')" class="sm:col-span-2"><Input v-model="form.email" type="email" maxlength="255" /></Campo>
        </Seccion>

        <!-- 3. Responsable y emergencia -->
        <Seccion id="responsable" titulo="3. Familiar responsable y contacto de emergencia"
                 nota="La persona que firma y responde por ti durante tu estancia.">
          <Campo label="Parentesco" :error="err('responsible_relationship')">
            <Select v-model="form.responsible_relationship">
              <option value="">—</option>
              <option v-for="o in ['Esposo(a)', 'Pareja', 'Madre', 'Padre', 'Hijo(a)', 'Hermano(a)', 'Otro familiar', 'Amigo(a)']" :key="o" :value="o">{{ o }}</option>
            </Select>
          </Campo>
          <Campo label="Nombre completo" :error="err('responsible_name')"><Input v-model="form.responsible_name" maxlength="255" /></Campo>
          <Campo label="Teléfono" :error="err('responsible_phone')"><Input v-model="form.responsible_phone" type="tel" maxlength="20" /></Campo>
          <Campo label="Domicilio" :error="err('responsible_address')"><Input v-model="form.responsible_address" maxlength="500" placeholder="Si es distinto al tuyo" /></Campo>
          <Campo label="Contacto de emergencia (si es otra persona)" :error="err('emergency_contact_name')"><Input v-model="form.emergency_contact_name" maxlength="255" /></Campo>
          <Campo label="Teléfono de emergencia" :error="err('emergency_contact_phone')"><Input v-model="form.emergency_contact_phone" type="tel" maxlength="20" /></Campo>
        </Seccion>

        <!-- 4. Facturación -->
        <Seccion id="facturacion" titulo="4. Facturación (opcional)">
          <label class="flex items-center gap-2 text-sm text-slate-700 sm:col-span-2">
            <input v-model="form.wants_invoice" type="checkbox" class="h-4 w-4" /> Voy a requerir factura
          </label>
          <template v-if="form.wants_invoice">
            <Campo label="RFC" :error="err('tax_id')"><Input v-model="form.tax_id" maxlength="13" class="uppercase" /></Campo>
            <Campo label="Nombre o razón social (como en tu constancia)" :error="err('legal_name')"><Input v-model="form.legal_name" maxlength="255" /></Campo>
            <Campo label="Régimen fiscal" :error="err('tax_system')">
              <Select v-model="form.tax_system">
                <option value="">—</option>
                <option v-for="r in catalogos.regimenes" :key="r.value" :value="r.value">{{ r.label }}</option>
              </Select>
            </Campo>
            <Campo label="Código postal fiscal" :error="err('tax_zip')"><Input v-model="form.tax_zip" maxlength="5" inputmode="numeric" /></Campo>
            <Campo label="Uso del CFDI" :error="err('cfdi_use')" class="sm:col-span-2">
              <Select v-model="form.cfdi_use">
                <option value="">—</option>
                <option v-for="u in catalogos.usosCfdi" :key="u.value" :value="u.value">{{ u.label }}</option>
              </Select>
            </Campo>
          </template>
        </Seccion>

        <!-- 5. Historia clínica -->
        <section id="historia" class="scroll-mt-28 rounded-lg border border-slate-200 bg-white p-5">
          <h2 class="text-base font-semibold text-slate-900">5. Mi historia clínica</h2>
          <p class="mt-1 text-xs text-slate-500">
            Tu médico la revisa contigo en la consulta. Contesta con lo que sepas; si tienes duda, déjalo en blanco.
          </p>

          <div class="mt-4 grid gap-4 sm:grid-cols-3">
            <Campo label="Peso (kg)" :error="err('weight_kg')"><Input v-model="form.weight_kg" type="number" step="0.1" min="1" max="400" inputmode="decimal" /></Campo>
            <Campo label="Estatura (cm)" :error="err('height_cm')"><Input v-model="form.height_cm" type="number" step="1" min="30" max="250" inputmode="numeric" /></Campo>
          </div>

          <!-- Alergias -->
          <div class="mt-5 space-y-2">
            <Label>¿Es alérgico(a) a algún medicamento, alimento o material (látex, yodo…)?</Label>
            <div v-for="(a, i) in form.allergies" :key="i" class="grid gap-2 sm:grid-cols-[1fr_1fr_auto]">
              <Input v-model="a.substance" placeholder="¿A qué? (ej. penicilina)" maxlength="255" />
              <Input v-model="a.reaction" placeholder="¿Qué le pasa? (ej. ronchas)" maxlength="255" />
              <button type="button" class="rounded-md border border-slate-200 px-2 text-slate-500 hover:bg-slate-50" title="Quitar" @click="form.allergies.splice(i, 1)">
                <X class="h-4 w-4" />
              </button>
            </div>
            <button type="button" class="text-xs font-medium text-teal-700 hover:text-teal-800" @click="form.allergies.push({ substance: '', reaction: '' })">
              + Agregar alergia
            </button>
          </div>

          <div class="mt-5 space-y-1.5">
            <Label>Medicamentos que toma actualmente (nombre, dosis y cada cuánto)</Label>
            <Textarea v-model="form.current_medications" rows="3" maxlength="2000" />
          </div>

          <div class="mt-5 space-y-5">
            <NoteSchemaField v-for="f in cuestionario" :key="f.key" :field="f" :model="form.questionnaire" :disabled="!registro.editable" />
          </div>
        </section>
      </fieldset>

      <!-- 6. Estudios y análisis -->
      <section id="estudios" class="scroll-mt-28 rounded-lg border border-slate-200 bg-white p-5">
        <h2 class="text-base font-semibold text-slate-900">6. Mis estudios y análisis</h2>
        <p class="mt-1 text-xs text-slate-500">
          Sube tus análisis de laboratorio, estudios de imagen (ultrasonido, mastografía, radiografías) u otros
          documentos médicos. PDF o foto (JPG, PNG), hasta {{ maxTexto }} cada uno. Se guardan en un espacio privado.
        </p>

        <div class="mt-4 grid gap-3 rounded-md border border-dashed border-slate-300 p-3 sm:grid-cols-[10rem_1fr_auto] sm:items-end">
          <div class="space-y-1.5">
            <Label>Tipo</Label>
            <Select v-model="nuevo.kind">
              <option v-for="k in catalogos.tiposDeArchivo" :key="k.value" :value="k.value">{{ k.label }}</option>
            </Select>
          </div>
          <div class="space-y-1.5">
            <Label>¿Qué estudio es?</Label>
            <Input v-model="nuevo.title" maxlength="255" placeholder="Ej. Biometría hemática, agosto 2026" />
          </div>
          <label class="cursor-pointer rounded-md border px-3 py-2 text-center text-sm font-medium"
                 :class="subiendo ? 'border-slate-300 bg-slate-50 text-slate-500' : 'border-teal-300 bg-teal-50 text-teal-800 hover:bg-teal-100'">
            {{ subiendo ? `Subiendo ${avance}%…` : 'Elegir archivo' }}
            <input type="file" class="hidden" accept=".pdf,.jpg,.jpeg,.png,.webp,image/*" :disabled="subiendo" @change="subir" />
          </label>
          <p v-if="errorArchivo" class="text-xs text-rose-600 sm:col-span-3">{{ errorArchivo }}</p>
        </div>

        <ul class="mt-4 divide-y divide-slate-100">
          <li v-if="!lista.length" class="py-3 text-sm text-slate-500">Todavía no has subido estudios.</li>
          <li v-for="a in lista" :key="a.id" class="flex flex-wrap items-center justify-between gap-2 py-2.5">
            <div class="min-w-0">
              <p class="truncate text-sm font-medium text-slate-800">{{ a.title }}</p>
              <p class="text-xs text-slate-500">{{ a.kind_label }} · {{ a.uploaded_at }}<span v-if="a.in_record"> · en tu expediente</span></p>
            </div>
            <div class="flex gap-2">
              <a :href="`/portal/estudios/${a.id}`" target="_blank" rel="noopener" class="rounded-md border border-slate-200 px-2.5 py-1 text-xs text-slate-700 hover:bg-slate-50">Ver</a>
              <button v-if="!a.in_record" type="button" class="rounded-md border border-slate-200 px-2.5 py-1 text-xs text-rose-700 hover:bg-rose-50" @click="quitar(a)">Quitar</button>
            </div>
          </li>
        </ul>
      </section>
    </main>

    <!-- Barra de acciones -->
    <div v-if="registro.editable" class="fixed inset-x-0 bottom-0 z-20 border-t border-slate-200 bg-white/95 backdrop-blur">
      <div class="mx-auto flex max-w-4xl flex-wrap items-center justify-between gap-2 px-4 py-3">
        <p class="text-xs text-slate-500">
          <span v-if="form.isDirty">Tienes cambios sin guardar.</span>
          <span v-else-if="registro.faltan.length">Para enviar falta: {{ registro.faltan.join(', ') }}.</span>
          <span v-else>Todo listo para enviar.</span>
        </p>
        <div class="flex gap-2">
          <Button type="button" variant="secondary" :disabled="form.processing" @click="guardar">Guardar</Button>
          <Button type="button" variant="primary" :disabled="form.processing" @click="enviarRecepcion">
            {{ registro.status === 'enviado' ? 'Guardar y reenviar' : 'Enviar a recepción' }}
          </Button>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import BrandLogo from '@/Components/BrandLogo.vue';
import { computed, h, reactive, ref } from 'vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { Check, X } from 'lucide-vue-next';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Button } from '@/Components/ui/button';
import { Select } from '@/Components/ui/select';
import { Textarea } from '@/Components/ui/textarea';
import NoteSchemaField from '@/Components/clinical/NoteSchemaField.vue';
import { excedeTope, mensajeDeRechazo, subirArchivo } from '@/lib/subirArchivo';

// con el demo Exclie (DEMO_HIDE_BRANDING) no se sirve el logo del cliente.
const hideBranding = computed(() => usePage().props.settings?.demo_hide_branding === true);

const props = defineProps({
  clinica: { type: String, default: '' },
  cuenta: { type: Object, required: true },
  registro: { type: Object, required: true },
  datos: { type: Object, required: true },
  archivos: { type: Array, default: () => [] },
  cuestionario: { type: Array, default: () => [] },
  catalogos: { type: Object, default: () => ({}) },
  maxMb: { type: Number, default: 1024 },
  maxTexto: { type: String, default: '1 GB' },
});

const page = usePage();
const flash = computed(() => page.props.flash || {});
const hoy = new Date().toISOString().slice(0, 10);

const Seccion = (p, { slots }) => h('section', { id: p.id, class: 'scroll-mt-28 rounded-lg border border-slate-200 bg-white p-5' }, [
  h('h2', { class: 'text-base font-semibold text-slate-900' }, p.titulo),
  p.nota ? h('p', { class: 'mt-1 text-xs text-slate-500' }, p.nota) : null,
  h('div', { class: 'mt-4 grid gap-4 sm:grid-cols-2' }, slots.default?.()),
]);
Seccion.props = { id: String, titulo: String, nota: String };

const Campo = (p, { slots, attrs }) => h('div', { class: ['space-y-1.5', attrs.class] }, [
  h(Label, null, () => p.label),
  slots.default?.(),
  p.error ? h('p', { class: 'text-xs text-rose-600' }, p.error) : null,
]);
Campo.props = { label: String, error: String };
Campo.inheritAttrs = false;

const form = useForm(JSON.parse(JSON.stringify(props.datos)));
const err = (k) => { const v = form.errors[k]; return Array.isArray(v) ? v[0] : v; };
const listaDeErrores = computed(() => Object.values(form.errors).map((v) => (Array.isArray(v) ? v[0] : v)));

const lleno = (...ks) => ks.every((k) => String(form[k] ?? '').trim() !== '');
const secciones = computed(() => [
  { id: 'personales', titulo: 'Datos personales', listo: lleno('first_name', 'paternal_last_name', 'birth_date', 'gender') },
  { id: 'domicilio', titulo: 'Domicilio', listo: lleno('phone_primary', 'municipality', 'state') },
  { id: 'responsable', titulo: 'Responsable', listo: lleno('responsible_name', 'responsible_phone') },
  { id: 'facturacion', titulo: 'Facturación', listo: !form.wants_invoice || lleno('tax_id', 'legal_name', 'tax_system', 'tax_zip') },
  { id: 'historia', titulo: 'Historia clínica', listo: lleno('weight_kg', 'height_cm') },
  { id: 'estudios', titulo: 'Estudios', listo: lista.value.length > 0 },
]);

const estado = computed(() => ({
  borrador: { titulo: 'Aún no lo envías', texto: 'Tus datos se guardan en tu cuenta. Cuando termines, pulsa «Enviar a recepción».', clase: 'border-slate-200 bg-white text-slate-700' },
  enviado: { titulo: `Recepción lo está revisando (enviado ${props.registro.enviado || ''})`, texto: 'Todavía puedes corregir y reenviar.', clase: 'border-sky-200 bg-sky-50 text-sky-900' },
  rechazado: { titulo: 'Recepción te pide corregir algo', texto: 'Corrige lo que indica la nota y vuelve a enviarlo.', clase: 'border-amber-300 bg-amber-50 text-amber-900' },
  vinculado: { titulo: 'Tus datos ya están en tu expediente', texto: 'Si algo cambió, avísale a recepción. Puedes seguir subiendo estudios: entran directo a tu expediente.', clase: 'border-emerald-200 bg-emerald-50 text-emerald-900' },
}[props.registro.status]));

// Se manda TODO: el servidor convierte vacíos a nulos y sanea el cuestionario.
const opciones = { preserveScroll: true, onSuccess: () => form.defaults() };
const guardar = () => form.put('/portal/mis-datos', opciones);
const enviarRecepcion = () => form.post('/portal/mis-datos/enviar', opciones);
const salir = () => router.post('/portal/salir');

// ── Archivos: uno por petición, JSON (mismo patrón que el registro de médicos) ──
const lista = ref([...props.archivos]);
const nuevo = reactive({ kind: 'laboratorio', title: '' });
const subiendo = ref(false);
const avance = ref(0);
const errorArchivo = ref('');
const xsrf = () => decodeURIComponent((document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/) || [])[1] || '');
const cabeceras = () => ({ 'X-XSRF-TOKEN': xsrf(), 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' });

const subir = async (ev) => {
  const f = ev.target.files?.[0];
  ev.target.value = '';
  if (!f) return;
  errorArchivo.value = '';
  if (!nuevo.title.trim()) {
    errorArchivo.value = 'Primero escribe qué estudio es.';
    return;
  }
  if (excedeTope(f, props.maxMb)) {
    errorArchivo.value = `El archivo pesa más de ${props.maxTexto}. Toma la foto con menos resolución o divídelo.`;
    return;
  }
  const fd = new FormData();
  fd.append('kind', nuevo.kind);
  fd.append('title', nuevo.title.trim());
  fd.append('file', f);
  subiendo.value = true;
  avance.value = 0;
  const r = await subirArchivo('/portal/estudios', fd, { onProgress: (p) => { avance.value = p; } });
  if (r.ok) {
    lista.value.unshift(r.data);
    nuevo.title = '';
  } else {
    errorArchivo.value = mensajeDeRechazo(r, props.maxTexto);
  }
  subiendo.value = false;
};

const quitar = async (a) => {
  const res = await fetch(`/portal/estudios/${a.id}`, { method: 'DELETE', credentials: 'same-origin', headers: cabeceras() });
  if (res.ok) {
    lista.value = lista.value.filter((x) => x.id !== a.id);
  } else {
    errorArchivo.value = (await res.json().catch(() => ({}))).message || 'No se pudo quitar.';
  }
};
</script>
