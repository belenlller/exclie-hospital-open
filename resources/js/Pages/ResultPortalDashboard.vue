<template>
  <Head title="Mi espacio" />
  <!-- Portal del paciente — pacientes de cirugía plástica de perfil alto.
       Estética sobria de clínica privada: fondo marfil, serif en los títulos,
       la fotografía como protagonista y aire entre secciones. Nada de tablas
       administrativas: esto es acompañamiento, no un sistema. -->
  <div class="min-h-screen bg-stone-50 font-sans text-stone-800 antialiased">
    <!-- Barra superior -->
    <header class="border-b border-stone-200 bg-white/90 backdrop-blur">
      <div class="mx-auto flex max-w-5xl items-center justify-between px-5 py-4">
        <div>
          <!-- Marca desde `ClinicIdentity`, la misma fuente que el membrete de los impresos.
             Al portar esta pantalla venía quemado el nombre del consultorio de origen. -->
          <p class="font-serif text-lg tracking-tight text-stone-900">{{ clinic.name }}</p>
          <p v-if="clinic.tagline" class="text-[11px] uppercase tracking-[0.18em] text-teal-700">{{ clinic.tagline }}</p>
        </div>
        <form @submit.prevent="logout">
          <button type="submit" class="text-sm text-stone-500 transition-colors hover:text-stone-800">
            Cerrar sesión
          </button>
        </form>
      </div>
    </header>

    <main class="mx-auto max-w-5xl px-5 pb-20">
      <!-- Bienvenida -->
      <section class="pb-8 pt-10">
        <p class="text-sm text-stone-500">Su espacio personal</p>
        <h1 class="mt-1 font-serif text-3xl tracking-tight text-stone-900 sm:text-4xl">
          {{ firstName }}, este es el registro de su evolución.
        </h1>
        <div
          v-if="successMessage"
          class="mt-4 rounded-md border border-teal-200 bg-teal-50 px-4 py-2.5 text-sm text-teal-900"
          role="status"
        >{{ successMessage }}</div>
      </section>

      <!-- Próxima cita -->
      <section v-if="nextAppointment" class="mb-10">
        <div class="flex flex-col justify-between gap-4 rounded-lg border border-stone-200 bg-white p-6 sm:flex-row sm:items-center">
          <div class="flex items-start gap-4">
            <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-teal-50 ring-1 ring-teal-100">
              <CalendarDays class="h-5 w-5 text-teal-700" />
            </div>
            <div>
              <p class="text-[11px] font-semibold uppercase tracking-[0.15em] text-teal-700">Su próxima cita</p>
              <p class="mt-1 font-serif text-xl text-stone-900">{{ formatFullDate(nextAppointment.date) }}</p>
              <p class="mt-0.5 text-sm text-stone-500">
                {{ (nextAppointment.services || []).join(' · ') }}
                <template v-if="nextAppointment.branch"> — {{ nextAppointment.branch }}</template>
              </p>
            </div>
          </div>
          <p class="text-xs text-stone-400 sm:max-w-[200px] sm:text-right">
            Si necesita reagendar, comuníquese al consultorio con gusto le atendemos.
          </p>
        </div>
      </section>

      <!-- Tarjeta Cliente Frecuente: lo que ha acumulado. Sin tabla administrativa:
           el saldo grande y el detalle detrás de un clic, como el resto del portal. -->
      <section v-if="tieneTarjeta" class="mb-12">
        <div class="rounded-lg border border-stone-200 bg-white p-6">
          <div class="flex flex-col gap-5 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex items-start gap-4">
              <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-teal-50 ring-1 ring-teal-100">
                <CreditCard class="h-5 w-5 text-teal-700" />
              </div>
              <div>
                <p class="text-[11px] font-semibold uppercase tracking-[0.15em] text-teal-700">Tarjeta Cliente Frecuente</p>
                <p class="mt-1 font-serif text-3xl leading-none text-stone-900">
                  {{ fmtPuntos(loyalty?.balance) }}
                  <span class="font-sans text-sm font-normal text-stone-400">puntos</span>
                </p>
                <p class="mt-1.5 text-sm text-stone-500">
                  Equivalen a <span class="text-stone-700">{{ fmtPesos(loyalty?.balance) }}</span> en sus próximos servicios.
                </p>
              </div>
            </div>
            <div class="sm:text-right">
              <p v-if="loyalty?.card && !loyalty.card.active" class="text-xs text-amber-700">
                Su tarjeta está inactiva por el momento. Pregunte en recepción.
              </p>
              <button
                v-if="loyalty?.movements?.length"
                type="button"
                class="text-sm text-teal-700 underline-offset-4 transition-colors hover:text-teal-900 hover:underline"
                @click="movimientosVisibles = !movimientosVisibles"
              >
                {{ movimientosVisibles ? 'Ocultar movimientos' : 'Ver mis movimientos' }}
              </button>
            </div>
          </div>

          <div v-if="movimientosVisibles && loyalty?.movements?.length" class="mt-5 space-y-2 border-t border-stone-100 pt-5">
            <div
              v-for="m in loyalty.movements"
              :key="m.id"
              class="flex items-baseline justify-between gap-4 text-sm"
            >
              <div class="min-w-0">
                <p class="truncate text-stone-700">{{ m.concept }}</p>
                <p class="text-xs text-stone-400">{{ formatFullDate(m.date) }}</p>
              </div>
              <p
                class="shrink-0 font-medium tabular-nums"
                :class="m.points >= 0 ? 'text-teal-700' : 'text-amber-700'"
              >{{ m.points >= 0 ? '+' : '' }}{{ fmtPuntos(m.points) }}</p>
            </div>
          </div>

          <p class="mt-4 text-xs text-stone-400">
            Un punto equivale a un peso. Se acumulan solos con cada servicio y se usan en recepción.
          </p>
        </div>
      </section>

      <!-- Mi evolución: fotografía compartida por el médico -->
      <!-- ALCANCE DE ESTE PORTAL (02-sep-2026). Un portal hermano de la familia comparte
           además fotografías de avance, simulaciones («resultados esperados») y videos.
           Aquí no van: el responsable del producto decidió el 29-ago que la clínica omite «Resultados
           esperados» y «Videos», y el set comparativo antes/después es dato sensible que
           el propio módulo marca como no compartible. Este portal entrega lo que la
           obligación transversal pide: el resultado firmado y su PDF. -->
      <section class="mb-12">
        <h2 class="font-serif text-2xl tracking-tight text-stone-900">Mis documentos</h2>
        <p class="mt-1 text-sm text-stone-500">Reportes oficiales de sus consultas, firmados por el doctor.</p>

        <div class="mt-5 overflow-hidden rounded-lg border border-stone-200 bg-white">
          <ul v-if="documentStudies.length" class="divide-y divide-stone-100">
            <li v-for="study in documentStudies" :key="study.id"
              class="flex flex-wrap items-center justify-between gap-3 px-5 py-4"
              :class="{ 'bg-teal-50/40': study.id === highlightStudyId }">
              <div>
                <p class="text-sm font-medium text-stone-800">{{ serviceNames(study) }}</p>
                <p class="mt-0.5 text-xs text-stone-400">{{ formatDate(study.study_date) }}<template v-if="study.branch?.name"> · {{ study.branch.name }}</template></p>
              </div>
              <button type="button"
                class="inline-flex items-center gap-1.5 rounded-md border border-teal-600 px-3.5 py-1.5 text-sm font-medium text-teal-700 transition-colors hover:bg-teal-600 hover:text-white"
                @click="downloadPdf(study.id)">
                <FileDown class="h-4 w-4" /> Descargar PDF
              </button>
            </li>
          </ul>
          <p v-else class="px-5 py-10 text-center text-sm text-stone-400">
            Aún no hay reportes aprobados para descargar. En cuanto el doctor firme su reporte,
            aparecerá aquí.
          </p>
        </div>
      </section>

      <!-- Pie -->
      <footer class="border-t border-stone-200 pt-6 text-xs leading-relaxed text-stone-400">
        <p>
          Este espacio es personal y confidencial. La información clínica que aparece aquí fue
          compartida expresamente por su médico tratante. Ante cualquier duda sobre su tratamiento,
          la palabra del doctor es siempre la referencia.
        </p>
        <p v-if="clinic.footer" class="mt-1">{{ clinic.footer }}</p>
      </footer>
    </main>
  </div>
</template>

<script setup>
import { computed, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import { CalendarDays, FileDown, Info, CreditCard } from 'lucide-vue-next';

const props = defineProps({
  patient: { type: Object, required: true },
  clinic: { type: Object, default: () => ({ name: '', tagline: '', footer: '' }) },
  studies: { type: Array, default: () => [] },
  nextAppointment: { type: Object, default: null },
  highlightStudyId: { type: Number, default: null },
  successMessage: { type: String, default: null },
  // Tarjeta Cliente Frecuente {card, movements, balance} del paciente de la sesión.
  loyalty: { type: Object, default: null },
});

// Puntos: 1 punto = $1. Se muestran sin decimales (es un saldo que se lee de un
// vistazo, no un estado de cuenta bancario), pero el equivalente en pesos sí los
// lleva porque es dinero.
const fmtPuntos = (n) => Math.round(Number(n ?? 0)).toLocaleString('es-MX');
const fmtPesos = (n) => Number(n ?? 0).toLocaleString('es-MX', { style: 'currency', currency: 'MXN' });
const tieneTarjeta = computed(() => !!props.loyalty?.card || (props.loyalty?.movements?.length ?? 0) > 0);
const movimientosVisibles = ref(false);

const firstName = computed(() => {
  const n = (props.patient?.full_name || '').trim().split(/\s+/)[0] || '';
  return n.charAt(0) + n.slice(1).toLowerCase();
});

/** Estudios con reporte aprobado: los únicos con PDF descargable. */
const documentStudies = computed(() =>
  props.studies.filter((s) => (s.interpretations || []).length > 0));

const serviceNames = (study) =>
  (study.study_types || study.studyTypes || []).map((t) => t.name).join(' · ') || 'Consulta';

const formatDate = (iso) => iso
  ? new Date(iso).toLocaleDateString('es-MX', { day: '2-digit', month: 'long', year: 'numeric' })
  : '';

const formatFullDate = (iso) => {
  if (!iso) return '';
  const d = new Date(iso);
  const fecha = d.toLocaleDateString('es-MX', { weekday: 'long', day: '2-digit', month: 'long' });
  const hora = d.toLocaleTimeString('es-MX', { hour: '2-digit', minute: '2-digit' });
  return `${fecha.charAt(0).toUpperCase()}${fecha.slice(1)} · ${hora}`;
};

const downloadPdf = (studyId) => window.open(`/resultados/pdf/${studyId}`, '_blank');
const logout = () => router.post('/resultados/logout');
</script>
