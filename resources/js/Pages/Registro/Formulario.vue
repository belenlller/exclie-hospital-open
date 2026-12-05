<template>
  <Head :title="`Registro · ${kindLabel}`" />
  <div class="font-sans min-h-screen bg-[#f8fafc]">
    <div class="mx-auto max-w-3xl px-4 py-10">
      <div class="mb-6">
        <Link href="/registro" class="text-xs font-medium text-teal-700 hover:text-teal-800">← Elegir otro puesto</Link>
        <h1 class="mt-2 font-display text-3xl font-bold tracking-tight text-slate-900">Registro <span class="font-sans font-normal text-slate-400">·</span> {{ kindLabel }}</h1>
        <p class="mt-1 text-sm text-slate-500">
          {{ clinica }}. Lo que captures aquí lo revisa administración; nada aparece en el sistema
          hasta que se apruebe. Los documentos se guardan en un espacio privado.
        </p>
      </div>

      <!-- Resumen de errores, ARRIBA y en rojo. Sin esto, un envío rechazado devolvía la misma
           página sin ningún aviso visible cuando lo que fallaba era un documento: el doctor
           volvía a pulsar «Enviar» tres veces creyendo que no había pasado nada. -->
      <div v-if="listaDeErrores.length" ref="resumenErrores"
           class="mb-6 rounded-md border border-rose-300 bg-rose-50 px-4 py-3 text-sm text-rose-900">
        <p class="font-semibold">La solicitud no se envió. Revisa esto:</p>
        <ul class="mt-1 list-disc pl-5">
          <li v-for="(e, i) in listaDeErrores" :key="i">{{ e }}</li>
        </ul>
      </div>

      <form class="space-y-8" @submit.prevent="enviar">
        <!-- Campo trampa para formularios automáticos: una persona no lo ve. -->
        <input v-model="form.sitio_web" type="text" name="sitio_web" tabindex="-1" autocomplete="off"
               class="absolute -left-[9999px] h-0 w-0 opacity-0" aria-hidden="true" />

        <!-- ── Datos personales ── -->
        <Seccion titulo="Datos personales">
          <Campo label="Nombre completo *" :error="form.errors.name" class="sm:col-span-2">
            <Input v-model="form.name" required maxlength="255" placeholder="Como aparece en tu cédula" />
          </Campo>
          <Campo label="Correo electrónico *" :error="form.errors.email">
            <Input v-model="form.email" type="email" required />
          </Campo>
          <Campo label="Teléfono" :error="form.errors.phone">
            <Input v-model="form.phone" maxlength="40" />
          </Campo>
          <Campo label="CURP" :error="form.errors.curp">
            <Input v-model="form.curp" maxlength="18" class="uppercase" placeholder="18 caracteres" />
          </Campo>
          <Campo label="RFC" :error="form.errors.rfc">
            <Input v-model="form.rfc" maxlength="13" class="uppercase" />
          </Campo>
          <Campo label="Fecha de nacimiento" :error="form.errors.birth_date">
            <Input v-model="form.birth_date" type="date" />
          </Campo>
          <Campo label="Domicilio" :error="form.errors.address" class="sm:col-span-2">
            <Input v-model="form.address" maxlength="500" />
          </Campo>
        </Seccion>

        <!-- ── Datos profesionales ── -->
        <Seccion titulo="Datos profesionales">
          <Campo :label="esMedico ? 'Especialidad *' : 'Área / especialidad'" :error="form.errors.specialty">
            <Input v-model="form.specialty" :required="esMedico" maxlength="150" />
          </Campo>
          <Campo label="Universidad" :error="form.errors.university">
            <Input v-model="form.university" maxlength="255" />
          </Campo>
          <Campo :label="esMedico ? 'Cédula federal profesional *' : 'Cédula profesional'" :error="form.errors.cedula_federal">
            <Input v-model="form.cedula_federal" :required="esMedico" maxlength="30" />
          </Campo>
          <Campo label="Cédula estatal profesional" :error="form.errors.cedula_estatal">
            <Input v-model="form.cedula_estatal" maxlength="30" />
          </Campo>
          <template v-if="esMedico">
            <Campo label="Cédula federal de especialidad" :error="form.errors.cedula_especialidad_federal">
              <Input v-model="form.cedula_especialidad_federal" maxlength="30" />
            </Campo>
            <Campo label="Cédula estatal de especialidad" :error="form.errors.cedula_especialidad_estatal">
              <Input v-model="form.cedula_especialidad_estatal" maxlength="30" />
            </Campo>
            <Campo label="Consejo Mexicano de la especialidad" :error="form.errors.council" class="sm:col-span-2">
              <Input v-model="form.council" maxlength="255" placeholder="Nombre del consejo" />
            </Campo>
            <Campo label="Certificado del consejo · fecha" :error="form.errors.council_certified_on">
              <Input v-model="form.council_certified_on" type="date" />
            </Campo>
            <Campo label="Certificado del consejo · vigente hasta" :error="form.errors.council_expires_on">
              <Input v-model="form.council_expires_on" type="date" />
            </Campo>
            <Campo label="Re-certificación · fecha" :error="form.errors.recertified_on">
              <Input v-model="form.recertified_on" type="date" />
            </Campo>
            <Campo label="Re-certificación · vigente hasta" :error="form.errors.recert_expires_on">
              <Input v-model="form.recert_expires_on" type="date" />
            </Campo>
          </template>
        </Seccion>

        <!-- ── Póliza de responsabilidad civil ── -->
        <Seccion titulo="Póliza de responsabilidad civil"
                 :nota="`La clínica pide cobertura mínima de $${coberturaMinima.toLocaleString('es-MX')} MXN.`">
          <Campo label="Aseguradora" :error="form.errors.insurance_company">
            <Input v-model="form.insurance_company" maxlength="255" />
          </Campo>
          <Campo label="Número de póliza" :error="form.errors.insurance_policy">
            <Input v-model="form.insurance_policy" maxlength="60" />
          </Campo>
          <Campo label="Cobertura (MXN)" :error="form.errors.insurance_coverage">
            <Input v-model="form.insurance_coverage" type="number" min="0" step="1" />
          </Campo>
          <Campo label="Vigente hasta" :error="form.errors.insurance_expires_on">
            <Input v-model="form.insurance_expires_on" type="date" />
          </Campo>
        </Seccion>

        <!-- ── Datos bancarios ── -->
        <Seccion titulo="Datos bancarios" nota="Para el pago de honorarios. Sólo los ve administración.">
          <Campo label="Banco" :error="form.errors.bank_name">
            <Input v-model="form.bank_name" maxlength="120" />
          </Campo>
          <Campo label="CLABE (18 dígitos)" :error="form.errors.bank_clabe">
            <Input v-model="form.bank_clabe" maxlength="18" inputmode="numeric" />
          </Campo>
          <Campo label="Número de cuenta" :error="form.errors.bank_account">
            <Input v-model="form.bank_account" maxlength="30" />
          </Campo>
          <Campo label="Titular" :error="form.errors.bank_holder">
            <Input v-model="form.bank_holder" maxlength="255" />
          </Campo>
        </Seccion>

        <!-- ── Documentos ── -->
        <section class="rounded-lg border border-slate-200 bg-white p-5">
          <h2 class="text-base font-semibold text-slate-900">Documentos</h2>
          <p class="mt-1 text-xs text-slate-500">
            Formatos: <strong>PDF, Word (DOC/DOCX) o imagen (JPG, PNG, WEBP)</strong> para escaneados, hasta {{ maxTexto }} cada uno. Los marcados
            «ambos lados» llevan frente y reverso; si tu escaneo trae los dos lados en un solo archivo, súbelo en
            «Frente» y deja «Reverso» vacío. Cada archivo se sube en cuanto lo eliges; si algo no pasa, lo ves aquí mismo.
          </p>
          <p v-if="form.errors.documentos" class="mt-2 text-xs text-rose-600">{{ form.errors.documentos }}</p>

          <div class="mt-4 divide-y divide-slate-100">
            <div v-for="d in documentos" :key="d.type" class="grid gap-2 py-3 sm:grid-cols-[1fr_auto] sm:items-center">
              <div>
                <p class="text-sm font-medium text-slate-800">{{ d.label }}</p>
                <p v-if="d.ambosLados" class="text-[11px] text-slate-500">Ambos lados</p>
                <p v-for="(e, i) in erroresDelDocumento(d.type)" :key="i" class="text-xs text-rose-600">{{ e }}</p>
              </div>
              <div class="flex flex-wrap gap-2">
                <label v-for="lado in (d.ambosLados ? ['frente', 'reverso'] : [null])" :key="lado || 'unico'"
                       class="cursor-pointer rounded-md border px-3 py-1.5 text-xs font-medium"
                       :class="claseDelBoton(d.type, lado)">
                  {{ textoDelBoton(d.type, lado) }}
                  <input type="file" class="hidden" accept=".pdf,.doc,.docx,.jpg,.jpeg,.png,.webp" @change="elegirArchivo(d.type, lado, $event)" />
                </label>
              </div>
            </div>
          </div>
        </section>

        <!-- ── Aviso y envío ── -->
        <section class="space-y-4">
          <label class="flex items-start gap-3 rounded-md border border-slate-200 bg-white p-4 text-sm text-slate-700">
            <input v-model="form.acepta_aviso" type="checkbox" class="mt-0.5 h-4 w-4" />
            <span>
              Acepto que {{ clinica }} conserve estos datos y documentos para el proceso de
              credencialización, conforme a su aviso de privacidad.
            </span>
          </label>
          <p v-if="form.errors.acepta_aviso" class="text-xs text-rose-600">{{ form.errors.acepta_aviso }}</p>

          <div class="flex items-center justify-between gap-3">
            <p class="text-xs text-slate-500">
              {{ totalArchivos }} documento(s) subido(s)<span v-if="subiendo"> · subiendo {{ subiendo }}…</span>
            </p>
            <Button type="submit" variant="primary" :disabled="form.processing || !form.acepta_aviso || subiendo > 0">
              {{ form.processing ? 'Enviando…' : (subiendo > 0 ? 'Espera a que terminen de subir' : 'Enviar solicitud') }}
            </Button>
          </div>
        </section>
      </form>
    </div>
  </div>
</template>

<script setup>
import { computed, h, nextTick, reactive, ref } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Button } from '@/Components/ui/button';
import { excedeTope, mensajeDeRechazo, subirArchivo } from '@/lib/subirArchivo';

const props = defineProps({
  clinica: { type: String, default: '' },
  kind: { type: String, required: true },
  kindLabel: { type: String, default: '' },
  esMedico: { type: Boolean, default: true },
  documentos: { type: Array, default: () => [] },
  coberturaMinima: { type: Number, default: 5000000 },
  maxMb: { type: Number, default: 1024 },
  maxTexto: { type: String, default: '1 GB' },
});

// Sección y campo como componentes funcionales pequeños: el formulario es largo y sin esto se
// repite el mismo bloque de etiqueta+error veinte veces.
const Seccion = (p, { slots }) => h('section', { class: 'rounded-lg border border-slate-200 bg-white p-5' }, [
  h('h2', { class: 'text-base font-semibold text-slate-900' }, p.titulo),
  p.nota ? h('p', { class: 'mt-1 text-xs text-slate-500' }, p.nota) : null,
  h('div', { class: 'mt-4 grid gap-4 sm:grid-cols-2' }, slots.default?.()),
]);
Seccion.props = { titulo: String, nota: String };

const Campo = (p, { slots, attrs }) => h('div', { class: ['space-y-1.5', attrs.class] }, [
  h(Label, null, () => p.label),
  slots.default?.(),
  p.error ? h('p', { class: 'text-xs text-rose-600' }, p.error) : null,
]);
Campo.props = { label: String, error: String };
Campo.inheritAttrs = false;

// LOS ARCHIVOS VIAJAN DE UNO EN UNO, NO EN EL ENVÍO FINAL.
//
// Cloud Run cortaba en el balanceador toda petición de más de 32 MB. Con veintitantos documentos
// (hoy de hasta 1 GB cada uno), mandarlos juntos nunca iba a caber: el segundo médico real vio «Request
// Entity Too Large» y nada quedó en ningún registro. Además, así el aviso de un archivo malo
// aparece junto al archivo, en el momento, y no al final de cuatro pantallas.
//
// El token lo genera este navegador al abrir el formulario y ata los borradores entre sí y con
// el envío final, que ya no lleva archivos.
const token = (crypto.randomUUID ? crypto.randomUUID() : `${Date.now()}-${Math.random()}`.replace('.', ''));

const form = useForm({
  sitio_web: '',
  token,
  name: '', email: '', phone: '', curp: '', rfc: '', birth_date: '', address: '',
  specialty: '', university: '',
  cedula_federal: '', cedula_estatal: '', cedula_especialidad_federal: '', cedula_especialidad_estatal: '',
  council: '', council_certified_on: '', council_expires_on: '', recertified_on: '', recert_expires_on: '',
  insurance_company: '', insurance_policy: '', insurance_coverage: '', insurance_expires_on: '',
  bank_name: '', bank_clabe: '', bank_account: '', bank_holder: '',
  acepta_aviso: false,
});

// Estado por «tipo|lado»: { estado: 'subiendo'|'listo'|'error', nombre, id, mensaje, avance }.
const archivos = reactive({});
const clave = (type, side) => `${type}|${side ?? ''}`;
const subiendo = computed(() => Object.values(archivos).filter((a) => a.estado === 'subiendo').length);
const totalArchivos = computed(() => Object.values(archivos).filter((a) => a.estado === 'listo').length);
const nombreCorto = (n) => (n.length > 18 ? `${n.slice(0, 15)}…` : n);

const textoDelBoton = (type, side) => {
  const a = archivos[clave(type, side)];
  const base = side ? (side === 'frente' ? 'Frente' : 'Reverso') : 'Elegir archivo';
  if (!a) return base;
  if (a.estado === 'subiendo') return `Subiendo ${a.avance ?? 0}% · ${nombreCorto(a.nombre)}`;
  if (a.estado === 'error') return `${base} — reintentar`;
  // Ya subido: se sigue leyendo QUÉ lado es (05-nov: con los dos en verde solo se veía el nombre
  // recortado de cada archivo y no se sabía cuál era el frente y cuál el reverso).
  return side ? `${base} ✓ · ${nombreCorto(a.nombre)}` : `✓ ${nombreCorto(a.nombre)}`;
};
const claseDelBoton = (type, side) => {
  const a = archivos[clave(type, side)];
  if (!a) return 'border-slate-200 text-slate-700 hover:bg-slate-50';
  if (a.estado === 'subiendo') return 'border-slate-300 bg-slate-50 text-slate-500';
  if (a.estado === 'error') return 'border-rose-300 bg-rose-50 text-rose-800';
  return 'border-emerald-300 bg-emerald-50 text-emerald-800';
};

const elegirArchivo = async (type, side, ev) => {
  const f = ev.target.files?.[0];
  ev.target.value = '';
  if (!f) return;
  const k = clave(type, side);
  if (excedeTope(f, props.maxMb)) {
    archivos[k] = { estado: 'error', nombre: f.name, id: null, mensaje: `El archivo pesa más de ${props.maxTexto}. Reduce la resolución del escaneo o divídelo.` };
    return;
  }
  archivos[k] = { estado: 'subiendo', nombre: f.name, id: null, mensaje: '', avance: 0 };

  const fd = new FormData();
  fd.append('token', token);
  fd.append('type', type);
  if (side) fd.append('side', side);
  fd.append('file', f);

  const r = await subirArchivo(`/registro/${props.kind}/adjunto`, fd, {
    onProgress: (p) => { if (archivos[k]?.estado === 'subiendo') archivos[k].avance = p; },
  });
  archivos[k] = r.ok
    ? { estado: 'listo', nombre: r.data.original_name || f.name, id: r.data.id, mensaje: '' }
    : { estado: 'error', nombre: f.name, id: null, mensaje: mensajeDeRechazo(r, props.maxTexto) };
};

// Errores por documento: los inmediatos de la subida, más los que pudiera devolver el envío final.
const etiquetaDe = (type) => props.documentos.find((d) => d.type === type)?.label || type;
const erroresDelDocumento = (type) => [
  ...Object.entries(archivos)
    .filter(([k, a]) => k.startsWith(`${type}|`) && a.estado === 'error')
    .map(([k, a]) => `${k.split('|')[1] ? `${k.split('|')[1]}: ` : ''}${a.mensaje}`),
  ...Object.entries(form.errors)
    .filter(([k]) => k.startsWith('documentos.'))
    .map(([, msg]) => msg),
];
const listaDeErrores = computed(() => Object.entries(form.errors).map(([k, msg]) => {
  if (k.startsWith('documentos.')) return `Documentos: ${msg}`;
  return msg;
}));
const resumenErrores = ref(null);

const enviar = () => {
  // Los vacíos no viajan: el servidor valida lo que llega, y una cadena vacía en una fecha es
  // un error de formato, no una fecha ausente. El envío final ya no lleva archivos.
  form.transform((d) => Object.fromEntries(Object.entries(d).filter(([, v]) => v !== '' && v !== null)))
    .post(`/registro/${props.kind}`, {
      // Al rechazo, subir hasta el resumen: el botón de enviar está al final de un formulario
      // de cuatro pantallas y el aviso quedaba fuera de la vista.
      onError: () => nextTick(() => resumenErrores.value?.scrollIntoView({ behavior: 'smooth', block: 'start' })),
    });
};
</script>
