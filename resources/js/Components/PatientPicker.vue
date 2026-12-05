<script setup>
import { ref, watch, onMounted } from 'vue';
import { Search, UserPlus } from 'lucide-vue-next';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Button } from '@/Components/ui/button';

/**
 * M1 · Buscador de paciente ÚNICO de las dos agendas de la clínica:
 * AgendaQX (`/agenda-qx`) y Lista de Trabajo (`/main`).
 *
 * El comportamiento bueno —el que ya tenía AgendaQX— es éste: al abrir el modal
 * ya se ve el listado de pacientes recientes. La Lista de Trabajo arrancaba con
 * el campo vacío y solo pintaba algo a partir del 2º carácter, así que quien no
 * recordaba el nombre exacto se quedaba mirando la nada. El error era de
 * plantilla, no de datos.
 *
 * Contrato: `patients` son los recientes que ya manda el controlador (son el
 * listado inicial, SIN teclear); desde el 2º carácter se consulta
 * `/patients/autocomplete`, que sí ve el padrón completo.
 *
 * Sin debounce: una petición por tecla a partir del 2º carácter. Se acepta por
 * volumen bajo; si el tráfico crece, aquí es donde va.
 */
const props = defineProps({
  /** patient_id seleccionado (v-model). */
  modelValue: { type: [Number, String], default: null },
  /** Pacientes recientes del controlador: es el listado inicial, sin teclear. */
  patients: { type: Array, default: () => [] },
  label: { type: String, default: 'Paciente' },
  placeholder: { type: String, default: 'Buscar por nombre o teléfono…' },
  /**
   * Alta rápida dentro del buscador. Se apaga donde la pantalla ya tiene su
   * propio alta completa (Lista de Trabajo: pestaña «Nuevo paciente» con
   * escaneo de identificación), para no ofrecer dos altas distintas juntas.
   */
  quickRegister: { type: Boolean, default: true },
});

const emit = defineEmits(['update:modelValue', 'select']);

const query = ref('');
const results = ref([]);
const selected = ref(null);

const nameOf = (p) => p?.full_name ?? p?.fullName ?? p?.label ?? '';

// Sin texto: recientes. Con ≥2 caracteres: autocompletado del servidor.
watch(query, async (val) => {
  if (val && val.length >= 2) {
    try {
      const res = await fetch(`/patients/autocomplete?q=${encodeURIComponent(val)}`);
      results.value = await res.json();
    } catch (e) {
      console.error('Error buscando pacientes', e);
    }
  } else {
    results.value = [...props.patients];
  }
});

// Si el padre limpia el patient_id (reset del formulario), se limpia la selección.
watch(() => props.modelValue, (val) => {
  if (val == null) {
    selected.value = null;
    query.value = '';
    results.value = [...props.patients];
  }
});

function pick(p) {
  selected.value = p;
  query.value = '';
  emit('update:modelValue', p.id);
  emit('select', p);
}

function clear() {
  selected.value = null;
  query.value = '';
  results.value = [...props.patients];
  emit('update:modelValue', null);
  emit('select', null);
}

// ── Alta rápida de paciente ─────────────────────────────────────────────────
const showQuickRegister = ref(false);
const quickSaving = ref(false);
const quickError = ref('');
const blankQuick = () => ({
  first_name: '', paternal_last_name: '', maternal_last_name: '',
  phone_primary: '', birth_date: '', gender: 'O',
});
const quickForm = ref(blankQuick());

function xsrf() {
  const m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
  return m ? decodeURIComponent(m[1]) : '';
}

async function doQuickRegister() {
  quickError.value = '';
  quickSaving.value = true;
  try {
    const res = await fetch('/patients/quick', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        'X-XSRF-TOKEN': xsrf(),
        'X-Requested-With': 'XMLHttpRequest',
      },
      body: JSON.stringify(quickForm.value),
    });
    if (!res.ok) {
      const err = await res.json().catch(() => ({}));
      quickError.value = err.message || 'No se pudo registrar el paciente.';
      return;
    }
    pick(await res.json());
    showQuickRegister.value = false;
    quickForm.value = blankQuick();
  } catch {
    quickError.value = 'Error de red al registrar.';
  } finally {
    quickSaving.value = false;
  }
}

// El listado se puebla con los recientes ANTES de que el usuario escriba nada:
// éste es exactamente el hueco que M1 vino a cerrar, y por eso NO se gatea con
// `query.length >= 2`.
onMounted(() => {
  results.value = [...props.patients];
  // Si el padre ya traía un paciente elegido (p. ej. al volver a la pestaña de
  // búsqueda), se recupera su ficha en vez de mostrar el buscador en blanco.
  if (props.modelValue != null) {
    selected.value = props.patients.find((p) => p.id === props.modelValue) ?? selected.value;
  }
});
watch(() => props.patients, (list) => {
  if (!query.value) results.value = [...list];
});
</script>

<template>
  <div class="space-y-1.5">
    <div class="flex items-center justify-between">
      <Label class="text-xs">{{ label }}</Label>
      <button
        v-if="quickRegister"
        type="button"
        class="flex items-center gap-1 text-xs font-medium text-primary hover:underline"
        @click="showQuickRegister = !showQuickRegister"
      >
        <UserPlus class="h-3.5 w-3.5" /> Registrar nuevo
      </button>
    </div>

    <!-- Alta rápida -->
    <div v-if="quickRegister && showQuickRegister" class="space-y-2 rounded-md border border-border bg-muted/30 p-3">
      <div class="grid grid-cols-1 gap-2 sm:grid-cols-3">
        <Input v-model="quickForm.first_name" placeholder="Nombre(s) *" />
        <Input v-model="quickForm.paternal_last_name" placeholder="Apellido paterno *" />
        <Input v-model="quickForm.maternal_last_name" placeholder="Apellido materno" />
      </div>
      <div class="grid grid-cols-1 gap-2 sm:grid-cols-3">
        <Input v-model="quickForm.phone_primary" placeholder="Teléfono *" />
        <Input v-model="quickForm.birth_date" type="date" aria-label="Fecha de nacimiento (obligatoria)" title="Fecha de nacimiento *" required />
        <Select v-model="quickForm.gender">
          <option value="O">Género…</option>
          <option value="F">Femenino</option>
          <option value="M">Masculino</option>
        </Select>
      </div>
      <p v-if="quickError" class="text-xs text-rose-600">{{ quickError }}</p>
      <div class="flex justify-end">
        <Button type="button" variant="primary" size="sm" :disabled="quickSaving" @click="doQuickRegister">
          <UserPlus class="h-3.5 w-3.5" />
          {{ quickSaving ? 'Registrando…' : 'Registrar paciente' }}
        </Button>
      </div>
    </div>

    <!-- Paciente elegido -->
    <div
      v-if="selected"
      class="flex flex-wrap items-center gap-x-3 gap-y-1 rounded-md border border-border bg-muted/30 px-3 py-2 text-xs text-foreground"
    >
      <span class="text-sm font-semibold">{{ nameOf(selected) }}</span>
      <span v-if="selected.age != null">{{ selected.age }} años</span>
      <span v-if="selected.phone_primary" class="font-mono tabular-nums">{{ selected.phone_primary }}</span>
      <span v-if="selected.studies_count != null">{{ selected.studies_count }} estudios previos</span>
      <button type="button" class="ml-auto text-primary underline" @click="clear">Cambiar</button>
    </div>

    <!-- Buscador + listado: visible desde el primer momento, sin teclear -->
    <template v-else>
      <div class="relative">
        <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
        <Input v-model="query" class="pl-9" :placeholder="placeholder" autocomplete="off" />
      </div>
      <div v-if="results.length" class="max-h-44 overflow-y-auto rounded-md border border-border">
        <button
          v-for="p in results"
          :key="p.id"
          type="button"
          class="block w-full px-3 py-2 text-left text-sm text-foreground transition-colors hover:bg-muted"
          @click="pick(p)"
        >
          {{ p.label ?? nameOf(p) }}
        </button>
      </div>
      <p v-else class="px-1 py-1 text-xs text-muted-foreground">
        {{ query.length >= 2 ? 'Sin coincidencias.' : 'No hay pacientes recientes; escriba para buscar.' }}
      </p>
    </template>
  </div>
</template>
