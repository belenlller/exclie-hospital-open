<template>
  <!-- Fuera del layout: la tablet vive a pantalla completa sobre el mostrador. Sin
       menú y SIN sesión — se autentica cada checada con el PIN, no la pantalla. -->
  <div class="flex min-h-screen flex-col items-center justify-center bg-slate-900 p-6 text-slate-100">
    <div class="mb-8 text-center">
      <p class="text-2xl font-semibold tracking-tight">Registro de asistencia</p>
      <p class="mt-1 text-[11px] uppercase tracking-[0.2em] text-sky-300">Art. 132 LFT</p>
    </div>

    <div class="w-full max-w-sm rounded-2xl bg-slate-800/70 p-6 shadow-2xl ring-1 ring-white/10">
      <div class="mb-5 text-center">
        <p class="font-mono text-4xl tabular-nums">{{ reloj }}</p>
        <p class="mt-1 text-xs text-slate-400">{{ fechaLarga }}</p>
      </div>

      <div v-if="branches.length > 1" class="mb-4">
        <label class="mb-1 block text-[11px] uppercase tracking-wide text-slate-400">Unidad</label>
        <select
          v-model="branchId"
          class="w-full rounded-md border border-white/10 bg-slate-900 px-3 py-2 text-sm text-slate-100"
        >
          <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
        </select>
      </div>
      <p v-else class="mb-4 text-center text-xs text-slate-400">{{ branch.name }}</p>

      <!-- El PIN se muestra enmascarado: la tablet está a la vista de la sala de espera. -->
      <div class="mb-4 flex justify-center gap-3">
        <span
          v-for="i in 4"
          :key="i"
          class="flex h-14 w-12 items-center justify-center rounded-lg border border-white/10 bg-slate-900 text-2xl"
        >{{ pin.length >= i ? '•' : '' }}</span>
      </div>

      <div class="grid grid-cols-3 gap-2">
        <button
          v-for="n in [1,2,3,4,5,6,7,8,9]"
          :key="n"
          type="button"
          class="rounded-lg bg-slate-700 py-4 text-xl font-medium transition-colors hover:bg-slate-600 active:bg-sky-600"
          :disabled="enviando"
          @click="teclear(String(n))"
        >{{ n }}</button>

        <button
          type="button"
          class="rounded-lg bg-slate-700/60 py-4 text-sm transition-colors hover:bg-slate-600"
          :disabled="enviando"
          @click="pin = ''"
        >Borrar</button>
        <button
          type="button"
          class="rounded-lg bg-slate-700 py-4 text-xl font-medium transition-colors hover:bg-slate-600 active:bg-sky-600"
          :disabled="enviando"
          @click="teclear('0')"
        >0</button>
        <button
          type="button"
          class="rounded-lg bg-slate-700/60 py-4 text-sm transition-colors hover:bg-slate-600"
          :disabled="enviando"
          @click="pin = pin.slice(0, -1)"
        >←</button>
      </div>

      <p class="mt-4 text-center text-[11px] text-slate-500">
        Teclee su PIN de 4 dígitos. El sistema decide solo si es entrada o salida.
      </p>
    </div>

    <!-- Confirmación grande: quien checa la ve de pie y a un metro de distancia. -->
    <transition name="fade">
      <div
        v-if="resultado"
        class="mt-6 w-full max-w-sm rounded-xl px-5 py-4 text-center"
        :class="resultado.ok
          ? 'bg-emerald-500/15 ring-1 ring-emerald-400/30'
          : 'bg-rose-500/15 ring-1 ring-rose-400/30'"
      >
        <p v-if="resultado.nombre" class="text-lg font-semibold">{{ resultado.nombre }}</p>
        <p class="text-sm" :class="resultado.ok ? 'text-emerald-300' : 'text-rose-300'">
          {{ resultado.mensaje }}
          <span v-if="resultado.hora" class="font-mono">· {{ resultado.hora }}</span>
        </p>
      </div>
    </transition>
  </div>
</template>

<script setup>
import { onMounted, onUnmounted, ref } from 'vue';

const props = defineProps({
  branch: { type: Object, required: true },
  branches: { type: Array, default: () => [] },
  csrf: { type: String, default: '' },
});

const pin = ref('');
const branchId = ref(props.branch.id);
const resultado = ref(null);
const enviando = ref(false);
const reloj = ref('');
const fechaLarga = ref('');

let tic = null;
let limpiar = null;

// El reloj de la pantalla es decorativo: la hora que QUEDA REGISTRADA la pone el
// servidor, no el navegador de la tablet.
function actualizarReloj() {
  const ahora = new Date();
  reloj.value = ahora.toLocaleTimeString('es-MX', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
  fechaLarga.value = ahora.toLocaleDateString('es-MX', {
    weekday: 'long', day: '2-digit', month: 'long', year: 'numeric',
  });
}

onMounted(() => {
  actualizarReloj();
  tic = setInterval(actualizarReloj, 1000);
  window.addEventListener('keydown', porTeclado);
});

onUnmounted(() => {
  if (tic) clearInterval(tic);
  if (limpiar) clearTimeout(limpiar);
  window.removeEventListener('keydown', porTeclado);
});

// Teclado físico: si la tablet trae uno, o si se usa desde una computadora.
function porTeclado(e) {
  if (e.key >= '0' && e.key <= '9') teclear(e.key);
  if (e.key === 'Backspace') pin.value = pin.value.slice(0, -1);
}

function teclear(digito) {
  if (enviando.value || pin.value.length >= 4) return;
  pin.value += digito;
  // Al cuarto dígito se envía solo: nadie tiene que buscar el botón de aceptar.
  if (pin.value.length === 4) enviar();
}

async function enviar() {
  enviando.value = true;
  resultado.value = null;

  try {
    const res = await fetch('/checador/punch', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        'X-CSRF-TOKEN': props.csrf,
      },
      body: JSON.stringify({ pin: pin.value, branch_id: branchId.value }),
    });
    resultado.value = await res.json();
  } catch {
    resultado.value = { ok: false, mensaje: 'Sin conexión con el servidor. Avise en recepción.' };
  }

  pin.value = '';
  enviando.value = false;

  // La confirmación se va sola: la siguiente persona no debe ver el nombre de la anterior.
  if (limpiar) clearTimeout(limpiar);
  limpiar = setTimeout(() => { resultado.value = null; }, 5000);
}
</script>

<style scoped>
.fade-enter-active, .fade-leave-active { transition: opacity 0.25s ease; }
.fade-enter-from, .fade-leave-to { opacity: 0; }
</style>
