<script setup>
import { computed, onMounted, ref } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Textarea } from '@/Components/ui/textarea';
import { Dialog } from '@/Components/ui/dialog';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/ui/table';
import { Stethoscope, Plus, Search, Upload, Trash2, Download, FileText, ClipboardCheck } from 'lucide-vue-next';

// ⚠️ Estos props son EXACTAMENTE los que arma DoctorController@index. Si el servidor deja de
// mandar uno, la pantalla se queda muda sin avisar — por eso hay una prueba que lee este
// archivo y compara la lista contra el controlador (MedicosCredencializadosTest).
const props = defineProps({
  medicos: { type: Array, default: () => [] },
  filtros: { type: Object, default: () => ({ tipo: null, q: '', solo_activos: true }) },
  tipos: { type: Array, default: () => [] },
  tiposDocumento: { type: Array, default: () => [] },
  puedeVerBancarios: { type: Boolean, default: false },
  conteos: { type: Object, default: () => ({}) },
  solicitudesPendientes: { type: Number, default: 0 },
  consultorios: { type: Array, default: () => [] },
  // Cuentas que pueden firmar con e.firma (roles médicos activos): para ligar el registro (H4).
  cuentasFirmantes: { type: Array, default: () => [] },
});

const page = usePage();
const caps = computed(() => page.props.auth?.caps?.['menu.medicos'] ?? {});
const puedeCrear = computed(() => caps.value.crear === true);
const puedeEditar = computed(() => caps.value.editar === true);
const puedeEliminar = computed(() => caps.value.eliminar === true);

// ── Filtros ────────────────────────────────────────────────────────────────
const filtroTipo = ref(props.filtros.tipo ?? '');
const busqueda = ref(props.filtros.q ?? '');
const soloActivos = ref(props.filtros.solo_activos !== false);

const aplicarFiltros = () => {
  router.get('/medicos', {
    tipo: filtroTipo.value || undefined,
    q: busqueda.value || undefined,
    solo_activos: soloActivos.value ? 1 : 0,
  }, { preserveState: true, preserveScroll: true, replace: true });
};

const filtrarPorTipo = (valor) => {
  filtroTipo.value = filtroTipo.value === valor ? '' : valor;
  aplicarFiltros();
};

const etiquetaTipo = (valor) => props.tipos.find((t) => t.value === valor)?.label ?? valor;

// ── Alta / edición ─────────────────────────────────────────────────────────
const vacio = () => ({
  name: '', doctor_type: 'especialista', active: true,
  has_office: false, consulting_room_ids: [],
  email: '', phone: '', birth_date: '', address: '', notes: '',
  user_id: null,
  professional_id: '', specialty: '', specialty_license: '', university: '',
  council: '', council_expires_on: '',
  bank_name: '', bank_clabe: '', bank_account: '', bank_holder: '',
  rfc: '', curp: '', razon_social: '', regimen_fiscal: '', cp_fiscal: '',
});

const modal = ref(false);
const guardando = ref(false);
const editando = ref(null);
const pestana = ref('expediente'); // 'expediente' | 'documentos'
const form = ref(vacio());
const documentos = ref([]);
const cargandoFicha = ref(false);

const abrirAlta = () => {
  editando.value = null;
  form.value = vacio();
  documentos.value = [];
  pestana.value = 'expediente';
  modal.value = true;
};

// La ficha completa NO viene en la lista: se pide al abrir el médico. Así los datos
// bancarios de TODA la plantilla médica no viajan en cada carga de la pantalla.
const abrir = async (medico) => {
  editando.value = medico;
  form.value = { ...vacio(), name: medico.name, doctor_type: medico.doctor_type, active: medico.active };
  documentos.value = [];
  pestana.value = 'expediente';
  modal.value = true;
  cargandoFicha.value = true;
  try {
    const res = await fetch(`/medicos/${medico.id}`, { headers: { Accept: 'application/json' } });
    if (!res.ok) return;
    const data = await res.json();
    form.value = { ...vacio(), ...limpiar(data.medico) };
    documentos.value = data.documentos ?? [];
  } finally {
    cargandoFicha.value = false;
  }
};

// `/medicos?abrir=ID[&pestana=documentos]`: abre esa ficha al llegar (el enlace de una solicitud
// aprobada lleva aquí; antes apuntaba a /medicos/ID, que es el JSON de la ficha).
onMounted(async () => {
  const q = new URLSearchParams(window.location.search);
  const id = Number(q.get('abrir'));
  if (!id) return;
  const m = props.medicos.find((x) => x.id === id) ?? { id, name: '', doctor_type: 'especialista', active: true };
  await abrir(m);
  if (!editando.value?.name && form.value.name) editando.value = { ...editando.value, name: form.value.name };
  if (q.get('pestana') === 'documentos') pestana.value = 'documentos';
});

// El servidor manda `null` donde no hay dato; los inputs quieren ''. Además descarta las
// llaves de solo lectura (id, etiquetas) para no mandarlas de regreso en el formulario.
const limpiar = (medico) => {
  const fuera = ['id', 'type_label', 'certificacion_vencida'];
  const out = {};
  Object.entries(medico ?? {}).forEach(([k, v]) => {
    if (fuera.includes(k)) return;
    // `user_id` se queda en null: es la opción «Sin cuenta» del selector.
    out[k] = v === null || v === undefined ? (k === 'user_id' ? null : '') : v;
  });
  out.active = medico?.active === true;
  out.has_office = medico?.has_office === true;
  out.consulting_room_ids = Array.isArray(medico?.consulting_room_ids) ? medico.consulting_room_ids : [];
  return out;
};

const guardar = () => {
  guardando.value = true;
  const done = {
    preserveScroll: true,
    onSuccess: () => { modal.value = false; },
    onFinish: () => { guardando.value = false; },
  };
  if (editando.value) router.put(`/medicos/${editando.value.id}`, form.value, done);
  else router.post('/medicos', form.value, done);
};

// ── Firma autógrafa ────────────────────────────────────────────────────────
// `firmaVersion` fuerza a recargar la imagen tras subirla: el navegador la tiene
// cacheada por URL y sin esto seguiría enseñando la anterior.
const firmaVersion = ref(0);

const subirFirma = (evento) => {
  const archivo = evento.target.files?.[0];
  if (!archivo || !editando.value) return;

  router.post(`/medicos/${editando.value.id}/firma`, { signature: archivo }, {
    forceFormData: true,
    preserveScroll: true,
    onSuccess: () => {
      firmaVersion.value += 1;
      if (editando.value) editando.value.signature_path = true;
    },
  });
  evento.target.value = '';
};

// ── Documentos ─────────────────────────────────────────────────────────────
const docForm = ref({ type: 'cedula', name: '', issued_on: '', expires_on: '', notes: '' });
const archivo = ref(null);
const subiendo = ref(false);

const elegirArchivo = (e) => { archivo.value = e.target.files?.[0] ?? null; };

const subirDocumento = () => {
  if (!editando.value || !archivo.value) return;
  subiendo.value = true;
  router.post(`/medicos/${editando.value.id}/documentos`, {
    ...docForm.value,
    file: archivo.value,
  }, {
    forceFormData: true,
    preserveScroll: true,
    preserveState: true,
    onSuccess: async () => {
      docForm.value = { type: 'cedula', name: '', issued_on: '', expires_on: '', notes: '' };
      archivo.value = null;
      await recargarDocumentos();
    },
    onFinish: () => { subiendo.value = false; },
  });
};

const recargarDocumentos = async () => {
  if (!editando.value) return;
  const res = await fetch(`/medicos/${editando.value.id}`, { headers: { Accept: 'application/json' } });
  if (!res.ok) return;
  const data = await res.json();
  documentos.value = data.documentos ?? [];
};

const borrarDocumento = (doc) => {
  if (!editando.value) return;
  if (!window.confirm(`¿Eliminar «${doc.name}»? El archivo se borra con el registro.`)) return;
  router.delete(`/medicos/${editando.value.id}/documentos/${doc.id}`, {
    preserveScroll: true,
    preserveState: true,
    onSuccess: () => recargarDocumentos(),
  });
};

const urlDescarga = (doc) => (editando.value ? `/medicos/${editando.value.id}/documentos/${doc.id}` : '#');

const pesoLegible = (bytes) => {
  if (!bytes) return '—';
  const kb = bytes / 1024;
  return kb < 1024 ? `${Math.round(kb)} KB` : `${(kb / 1024).toFixed(1)} MB`;
};
</script>

<template>
  <AppLayout>
    <div class="space-y-5 p-4 sm:p-6">
      <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 class="flex items-center gap-2 text-xl font-semibold text-foreground">
            <Stethoscope class="h-5 w-5 text-primary" /> Médicos credencializados
          </h1>
          <p class="text-sm text-muted-foreground">
            Expediente del médico: datos profesionales, bancarios y fiscales, y sus documentos.
          </p>
        </div>
        <div class="flex flex-wrap gap-2">
          <!-- Solicitudes del registro público: el número dice si hay algo que revisar. -->
          <Button variant="outline" @click="router.get('/medicos/solicitudes')">
            <ClipboardCheck class="h-4 w-4" /> Solicitudes
            <span v-if="solicitudesPendientes" class="ml-1 rounded-full bg-amber-100 px-2 text-xs font-semibold text-amber-800">{{ solicitudesPendientes }}</span>
          </Button>
          <Button v-if="puedeCrear" @click="abrirAlta"><Plus class="h-4 w-4" /> Nuevo médico</Button>
        </div>
      </div>

      <!-- Las 3 clasificaciones del documento de la clínica, como filtro. -->
      <div class="flex flex-wrap items-center gap-2">
        <button
          v-for="t in tipos" :key="t.value" type="button"
          class="rounded-md border px-3 py-1.5 text-xs font-medium transition"
          :class="filtroTipo === t.value ? 'border-primary bg-primary/10 text-primary' : 'border-border text-muted-foreground hover:bg-muted'"
          @click="filtrarPorTipo(t.value)"
        >
          {{ t.label }} · {{ conteos[t.value] ?? 0 }}
        </button>
      </div>

      <Card>
        <CardContent class="space-y-4 p-4">
          <div class="flex flex-wrap items-end gap-3">
            <div class="min-w-[220px] flex-1 space-y-1.5">
              <Label>Buscar</Label>
              <Input v-model="busqueda" placeholder="Nombre, especialidad o cédula" @keyup.enter="aplicarFiltros" />
            </div>
            <label class="flex items-center gap-2 pb-2 text-xs text-muted-foreground">
              <input v-model="soloActivos" type="checkbox" class="h-3.5 w-3.5 rounded border-border" @change="aplicarFiltros" />
              Solo activos
            </label>
            <Button variant="outline" @click="aplicarFiltros"><Search class="h-4 w-4" /> Filtrar</Button>
          </div>

          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Médico</TableHead>
                <TableHead>Clasificación</TableHead>
                <TableHead>Especialidad</TableHead>
                <TableHead>Cédula</TableHead>
                <TableHead class="text-center">Certificación</TableHead>
                <TableHead class="text-center">Docs.</TableHead>
                <TableHead class="text-center">Estado</TableHead>
                <TableHead class="text-right">Acciones</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              <TableRow v-for="m in medicos" :key="m.id">
                <TableCell>
                  <div class="font-medium text-foreground">{{ m.name }}</div>
                  <div v-if="m.phone || m.email" class="text-[11px] text-muted-foreground">
                    {{ [m.phone, m.email].filter(Boolean).join(' · ') }}
                  </div>
                  <Badge v-if="m.has_office" tone="teal" class="mt-1">{{ m.consultorios || 'Con consultorio' }}</Badge>
                </TableCell>
                <TableCell><Badge tone="sky">{{ m.type_label }}</Badge></TableCell>
                <TableCell class="text-sm">{{ m.specialty || '—' }}</TableCell>
                <TableCell class="text-sm tabular-nums">{{ m.professional_id || '—' }}</TableCell>
                <TableCell class="text-center text-sm">
                  <Badge v-if="m.certificacion_vencida === true" tone="rose">Vencida</Badge>
                  <Badge v-else-if="m.certificacion_vencida === false" tone="emerald">Vigente</Badge>
                  <span v-else class="text-muted-foreground">Sin fecha</span>
                </TableCell>
                <TableCell class="text-center text-sm tabular-nums">{{ m.documentos }}</TableCell>
                <TableCell class="text-center">
                  <Badge :tone="m.active ? 'emerald' : 'neutral'">{{ m.active ? 'Activo' : 'Inactivo' }}</Badge>
                </TableCell>
                <TableCell class="text-right">
                  <Button variant="ghost" size="sm" @click="abrir(m)">
                    {{ puedeEditar ? 'Abrir / editar' : 'Ver' }}
                  </Button>
                </TableCell>
              </TableRow>
              <TableRow v-if="!medicos.length">
                <TableCell colspan="8" class="py-10 text-center text-sm text-muted-foreground">
                  No hay médicos que cumplan el filtro.
                </TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </CardContent>
      </Card>
    </div>

    <!-- Ficha del médico: las DOS pestañas que pide la spec. -->
    <Dialog v-model:open="modal" variant="drawer" title="Médico credencializado">
      <div class="flex-1 space-y-4 overflow-y-auto p-5">
        <h2 class="text-base font-semibold text-foreground">
          {{ editando ? editando.name : 'Alta de médico' }}
        </h2>

        <div class="flex gap-2 border-b border-border">
          <button
            type="button" class="border-b-2 px-3 py-2 text-sm font-medium transition"
            :class="pestana === 'expediente' ? 'border-primary text-primary' : 'border-transparent text-muted-foreground'"
            @click="pestana = 'expediente'"
          >
            Información general
          </button>
          <button
            type="button" class="border-b-2 px-3 py-2 text-sm font-medium transition"
            :class="pestana === 'documentos' ? 'border-primary text-primary' : 'border-transparent text-muted-foreground'"
            :disabled="!editando"
            @click="pestana = 'documentos'"
          >
            Documentos <span v-if="editando">({{ documentos.length }})</span>
          </button>
        </div>

        <p v-if="cargandoFicha" class="text-xs text-muted-foreground">Cargando ficha…</p>

        <!-- Pestaña 1 -->
        <div v-show="pestana === 'expediente'" class="space-y-5">
          <div class="grid grid-cols-2 gap-3">
            <div class="col-span-2 space-y-1.5">
              <Label>Nombre completo</Label>
              <Input v-model="form.name" :disabled="!puedeEditar && !!editando" />
            </div>
            <div class="space-y-1.5">
              <Label>Clasificación</Label>
              <Select v-model="form.doctor_type" :disabled="!puedeEditar && !!editando">
                <option v-for="t in tipos" :key="t.value" :value="t.value">{{ t.label }}</option>
              </Select>
            </div>
            <div class="space-y-1.5">
              <Label>Estado</Label>
              <Select v-model="form.active" :disabled="!puedeEditar && !!editando">
                <option :value="true">Activo</option>
                <option :value="false">Inactivo</option>
              </Select>
            </div>
            <div class="space-y-1.5">
              <Label>Teléfono</Label>
              <Input v-model="form.phone" :disabled="!puedeEditar && !!editando" />
            </div>
            <div class="space-y-1.5">
              <Label>Correo</Label>
              <Input v-model="form.email" type="email" :disabled="!puedeEditar && !!editando" />
            </div>
            <div class="space-y-1.5">
              <Label>Fecha de nacimiento</Label>
              <Input v-model="form.birth_date" type="date" :disabled="!puedeEditar && !!editando" />
            </div>
            <div class="col-span-2 space-y-1.5">
              <Label>Domicilio</Label>
              <Input v-model="form.address" :disabled="!puedeEditar && !!editando" />
            </div>
          </div>

          <div class="space-y-3">
            <h3 class="text-sm font-semibold text-foreground">Datos profesionales</h3>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5">
                <Label>Cédula profesional</Label>
                <Input v-model="form.professional_id" :disabled="!puedeEditar && !!editando" />
              </div>
              <div class="space-y-1.5">
                <Label>Especialidad</Label>
                <Input v-model="form.specialty" :disabled="!puedeEditar && !!editando" />
              </div>
              <div class="space-y-1.5">
                <Label>Cédula de especialidad</Label>
                <Input v-model="form.specialty_license" :disabled="!puedeEditar && !!editando" />
              </div>
              <div class="col-span-2 space-y-1.5">
                <Label>Cuenta del sistema con la que firma</Label>
                <Select v-model="form.user_id" :disabled="!puedeEditar && !!editando">
                  <option :value="null">Sin cuenta (no firma con e.firma)</option>
                  <option v-for="c in cuentasFirmantes" :key="c.id" :value="c.id">{{ c.name }} · {{ c.email }}</option>
                </Select>
                <p class="text-xs text-muted-foreground">La cédula y la especialidad de esta ficha son las que salen en lo que firme esa cuenta.</p>
              </div>
              <div class="space-y-1.5">
                <Label>Universidad</Label>
                <Input v-model="form.university" :disabled="!puedeEditar && !!editando" />
              </div>
              <div class="space-y-1.5">
                <Label>Consejo certificador</Label>
                <Input v-model="form.council" :disabled="!puedeEditar && !!editando" />
              </div>
              <div class="space-y-1.5">
                <Label>Certificación vigente hasta</Label>
                <Input v-model="form.council_expires_on" type="date" :disabled="!puedeEditar && !!editando" />
              </div>
            </div>
          </div>

          <!-- CONSULTORIO EN RENTA (19-oct). Hay médicos que operan y tienen consultorio, otros
               que operan sin consultorio y otros (dermatólogos) que solo consultan. Marcarlo y
               elegir consultorio le crea su agenda en «Agendas». Un consultorio se puede compartir. -->
          <div class="space-y-3">
            <h3 class="text-sm font-semibold text-foreground">Consultorio</h3>
            <label class="flex items-center gap-2 text-sm text-foreground">
              <input v-model="form.has_office" type="checkbox" class="h-4 w-4" :disabled="!puedeEditar && !!editando" />
              Tiene consultorio en las instalaciones
            </label>
            <div v-if="form.has_office" class="space-y-1.5">
              <p class="text-xs text-muted-foreground">¿Cuál? (puede compartirlo con otros médicos)</p>
              <div v-if="consultorios.length" class="flex flex-wrap gap-x-4 gap-y-1.5">
                <label v-for="c in consultorios" :key="c.id" class="flex items-center gap-1.5 text-sm text-foreground">
                  <input v-model="form.consulting_room_ids" type="checkbox" :value="c.id" class="h-4 w-4" :disabled="!puedeEditar && !!editando" />
                  {{ c.name }}
                </label>
              </div>
              <p v-else class="text-xs text-amber-700">Aún no hay consultorios. Dalos de alta en Catálogos → Consultorios.</p>
            </div>
          </div>

          <!-- FIRMA AUTÓGRAFA. Hasta el 02-sep-2026 sólo se podía cargar desde
               Catálogos → «Médicos tratantes», una pestaña que duplicaba esta pantalla con
               menos campos. Es parte del expediente credencializado: es la que sale en las
               notas y recetas que este médico firma. -->
          <div v-if="editando" class="space-y-3">
            <h3 class="text-sm font-semibold text-foreground">Firma autógrafa</h3>
            <p class="text-xs text-muted-foreground">
              Se imprime en las notas y recetas que firma este médico. PNG o JPG, máximo 2 MB;
              se ve mejor con fondo transparente o blanco.
            </p>
            <div class="flex items-center gap-3">
              <img
                v-if="editando.signature_path"
                :src="`/medicos/${editando.id}/firma?v=${firmaVersion}`"
                alt="Firma autógrafa"
                class="h-12 w-auto rounded border border-border bg-white object-contain p-1"
              />
              <span v-else class="text-xs text-muted-foreground">Sin firma cargada.</span>
              <input
                v-if="puedeEditar" type="file" accept="image/png,image/jpeg"
                class="text-xs" @change="subirFirma"
              />
            </div>
          </div>

          <!-- Bloque SENSIBLE: si el usuario no tiene el permiso, el servidor ni siquiera
               manda estos campos. No se ocultan con CSS: no llegan. -->
          <div v-if="puedeVerBancarios" class="space-y-3">
            <h3 class="text-sm font-semibold text-foreground">Datos bancarios</h3>
            <p class="text-[11px] text-muted-foreground">
              Datos personales del médico. Solo administración los ve y solo se usan para pagarle.
            </p>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5">
                <Label>Banco</Label>
                <Input v-model="form.bank_name" :disabled="!puedeEditar && !!editando" />
              </div>
              <div class="space-y-1.5">
                <Label>Titular de la cuenta</Label>
                <Input v-model="form.bank_holder" :disabled="!puedeEditar && !!editando" />
              </div>
              <div class="space-y-1.5">
                <Label>CLABE</Label>
                <Input v-model="form.bank_clabe" :disabled="!puedeEditar && !!editando" />
              </div>
              <div class="space-y-1.5">
                <Label>Cuenta</Label>
                <Input v-model="form.bank_account" :disabled="!puedeEditar && !!editando" />
              </div>
            </div>

            <h3 class="text-sm font-semibold text-foreground">Datos fiscales</h3>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5">
                <Label>RFC</Label>
                <Input v-model="form.rfc" :disabled="!puedeEditar && !!editando" />
              </div>
              <div class="space-y-1.5">
                <Label>CURP</Label>
                <Input v-model="form.curp" maxlength="18" class="uppercase" :disabled="!puedeEditar && !!editando" />
              </div>
              <div class="space-y-1.5">
                <Label>Razón social</Label>
                <Input v-model="form.razon_social" :disabled="!puedeEditar && !!editando" />
              </div>
              <div class="space-y-1.5">
                <Label>Régimen fiscal</Label>
                <Input v-model="form.regimen_fiscal" :disabled="!puedeEditar && !!editando" />
              </div>
              <div class="space-y-1.5">
                <Label>C.P. fiscal</Label>
                <Input v-model="form.cp_fiscal" :disabled="!puedeEditar && !!editando" />
              </div>
            </div>
          </div>

          <div class="space-y-1.5">
            <Label>Notas</Label>
            <Textarea v-model="form.notes" rows="3" :disabled="!puedeEditar && !!editando" />
          </div>
        </div>

        <!-- Pestaña 2 -->
        <div v-show="pestana === 'documentos'" class="space-y-4">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Documento</TableHead>
                <TableHead>Tipo</TableHead>
                <TableHead class="text-center">Vigencia</TableHead>
                <TableHead class="text-right">Acciones</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              <TableRow v-for="d in documentos" :key="d.id">
                <TableCell>
                  <div class="flex items-center gap-2 font-medium text-foreground">
                    <FileText class="h-4 w-4 text-muted-foreground" /> {{ d.name }}
                  </div>
                  <div class="text-[11px] text-muted-foreground">
                    {{ d.original_name }} · {{ pesoLegible(d.size_bytes) }} · {{ d.subido }}
                  </div>
                </TableCell>
                <TableCell class="text-sm">{{ d.type_label }}</TableCell>
                <TableCell class="text-center text-sm">
                  <Badge v-if="d.vencido === true" tone="rose">Vencido</Badge>
                  <Badge v-else-if="d.vencido === false" tone="emerald">{{ d.expires_on }}</Badge>
                  <span v-else class="text-muted-foreground">—</span>
                </TableCell>
                <TableCell class="text-right">
                  <a :href="urlDescarga(d)" class="inline-flex items-center gap-1 text-xs text-primary hover:underline">
                    <Download class="h-3.5 w-3.5" /> Descargar
                  </a>
                  <Button v-if="puedeEliminar" variant="ghost" size="sm" @click="borrarDocumento(d)">
                    <Trash2 class="h-4 w-4" />
                  </Button>
                </TableCell>
              </TableRow>
              <TableRow v-if="!documentos.length">
                <TableCell colspan="4" class="py-8 text-center text-sm text-muted-foreground">
                  Sin documentos cargados.
                </TableCell>
              </TableRow>
            </TableBody>
          </Table>

          <div v-if="puedeCrear" class="space-y-3 rounded-md border border-border p-3">
            <h3 class="text-sm font-semibold text-foreground">Cargar documento (PDF o imagen)</h3>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5">
                <Label>Tipo</Label>
                <Select v-model="docForm.type">
                  <option v-for="t in tiposDocumento" :key="t.value" :value="t.value">{{ t.label }}</option>
                </Select>
              </div>
              <div class="space-y-1.5">
                <Label>Nombre</Label>
                <Input v-model="docForm.name" placeholder="Ej. Cédula profesional" />
              </div>
              <div class="space-y-1.5">
                <Label>Expedido</Label>
                <Input v-model="docForm.issued_on" type="date" />
              </div>
              <div class="space-y-1.5">
                <Label>Vence</Label>
                <Input v-model="docForm.expires_on" type="date" />
              </div>
              <div class="col-span-2 space-y-1.5">
                <Label>Archivo</Label>
                <input
                  type="file" accept=".pdf,.png,.jpg,.jpeg,.webp"
                  class="block w-full text-sm text-muted-foreground"
                  @change="elegirArchivo"
                />
              </div>
            </div>
            <Button :disabled="subiendo || !archivo || !docForm.name" @click="subirDocumento">
              <Upload class="h-4 w-4" /> {{ subiendo ? 'Subiendo…' : 'Cargar documento' }}
            </Button>
          </div>
        </div>
      </div>

      <div class="flex justify-end gap-2 border-t border-border p-4">
        <Button variant="outline" @click="modal = false">Cerrar</Button>
        <Button v-if="puedeEditar || (!editando && puedeCrear)" :disabled="guardando || !form.name" @click="guardar">
          {{ guardando ? 'Guardando…' : 'Guardar' }}
        </Button>
      </div>
    </Dialog>
  </AppLayout>
</template>
