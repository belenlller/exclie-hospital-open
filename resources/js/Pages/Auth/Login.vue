<template>
  <Head title="Iniciar sesión" />
  <div class="font-sans min-h-screen lg:grid lg:grid-cols-[1.1fr_1fr]">
    <!-- Panel de marca (izquierda, solo desktop) — extraído a componente reutilizable -->
    <AuthBrandPanel />

    <!-- Formulario (derecha) -->
    <div class="flex items-center justify-center bg-[#f8fafc] px-4 py-12">
      <div class="w-full max-w-sm cr-rise">
        <!-- Marca compacta (visible en móvil) + encabezado -->
        <div class="mb-7">
          <div v-if="!hideBranding" class="mb-7 flex justify-center lg:hidden">
            <BrandLogo class="h-16 w-auto object-contain" text-class="text-3xl text-slate-900" />
          </div>
          <h1 class="font-display text-3xl font-bold tracking-tight text-slate-900">Inicia sesión</h1>
          <p class="mt-1 text-sm text-slate-500">Ingresa con tu cuenta del sistema.</p>
        </div>

        <!-- Confirmación tras restablecer la contraseña -->
        <div v-if="status"
          class="mb-4 flex items-start gap-2.5 rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2.5 text-sm text-emerald-700">
          <CheckCircle2 class="mt-0.5 h-4 w-4 shrink-0" />
          <span>{{ status }}</span>
        </div>

        <form class="space-y-4" @submit.prevent="submit">
          <div class="space-y-1.5">
            <Label for="email">Correo electrónico</Label>
            <div class="relative">
              <Mail class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
              <Input id="email" v-model="form.email" type="email" autocomplete="email" required
                :placeholder="'tu@correo.com'" :invalid="!!form.errors.email" class="pl-9" />
            </div>
            <p v-if="form.errors.email" class="flex items-center gap-1.5 text-xs text-rose-600">
              <AlertCircle class="h-3.5 w-3.5" /> {{ form.errors.email }}
            </p>
          </div>

          <div class="space-y-1.5">
            <div class="flex items-center justify-between">
              <Label for="password">Contraseña</Label>
              <Link href="/forgot-password"
                class="text-xs font-medium text-teal-700 transition-colors duration-150 hover:text-teal-800 focus-visible:outline-none focus-visible:rounded focus-visible:ring-2 focus-visible:ring-ring">
                ¿Olvidaste tu contraseña?
              </Link>
            </div>
            <div class="relative">
              <Lock class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
              <Input id="password" v-model="form.password" :type="showPassword ? 'text' : 'password'"
                autocomplete="current-password" required placeholder="••••••••"
                :invalid="!!form.errors.password" class="px-9" />
              <button type="button" @click="showPassword = !showPassword"
                :aria-label="showPassword ? 'Ocultar contraseña' : 'Mostrar contraseña'"
                class="absolute right-2.5 top-1/2 -translate-y-1/2 rounded p-1 text-slate-400 transition-colors duration-150 hover:text-slate-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                <EyeOff v-if="showPassword" class="h-4 w-4" />
                <Eye v-else class="h-4 w-4" />
              </button>
            </div>
            <p v-if="form.errors.password" class="flex items-center gap-1.5 text-xs text-rose-600">
              <AlertCircle class="h-3.5 w-3.5" /> {{ form.errors.password }}
            </p>
          </div>

          <label class="flex cursor-pointer items-center gap-2 text-sm text-slate-600 select-none">
            <input v-model="form.remember" type="checkbox"
              class="h-4 w-4 rounded border-slate-300 accent-teal-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring" />
            Recordarme
          </label>

          <Button type="submit" class="w-full" :disabled="form.processing">
            <Loader2 v-if="form.processing" class="h-4 w-4 animate-spin" />
            <span>{{ form.processing ? 'Iniciando…' : 'Iniciar sesión' }}</span>
            <ArrowRight v-if="!form.processing" class="h-4 w-4" />
          </Button>
        </form>

        <!-- Registro público de médicos, anestesiólogos y enfermería. Deja una solicitud que
             administración aprueba; no crea cuentas. -->
        <p class="mt-5 text-center text-sm text-slate-600">
          ¿Eres médico, anestesiólogo o de enfermería?
          <Link href="/registro" class="font-medium text-teal-700 transition-colors hover:text-teal-800 focus-visible:outline-none focus-visible:rounded focus-visible:ring-2 focus-visible:ring-ring">
            Regístrate
          </Link>
        </p>
        <!-- Portal del paciente: auto-registro (pre-registro que Admisión valida). -->
        <p class="mt-2 text-center text-sm text-slate-600">
          ¿Eres paciente?
          <Link href="/portal/registro" class="font-medium text-teal-700 transition-colors hover:text-teal-800 focus-visible:outline-none focus-visible:rounded focus-visible:ring-2 focus-visible:ring-ring">
            Crea tu cuenta
          </Link>
          ·
          <Link href="/portal/entrar" class="font-medium text-teal-700 transition-colors hover:text-teal-800 focus-visible:outline-none focus-visible:rounded focus-visible:ring-2 focus-visible:ring-ring">
            Entra a tu portal
          </Link>
        </p>

        <div v-if="showQuickAccess" class="my-5 flex items-center gap-3">
          <span class="h-px flex-1 bg-slate-200"></span>
          <span class="text-xs font-medium uppercase tracking-wide text-slate-400">Accesos rápidos de prueba</span>
          <span class="h-px flex-1 bg-slate-200"></span>
        </div>

        <div v-if="showQuickAccess" class="grid grid-cols-2 gap-2">
          <button v-for="role in testingAccounts" :key="role.email" type="button"
            @click="quickLogin(role.email)" :disabled="form.processing || quickForm.processing"
            class="inline-flex items-center justify-center gap-2 rounded-md border border-slate-200 bg-white px-3 py-2 text-sm font-medium text-slate-700 transition-colors duration-150 ease-out hover:border-slate-300 hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:pointer-events-none disabled:opacity-50">
            <User class="h-4 w-4 text-slate-400" />
            {{ role.name }}
          </button>
        </div>

        <!-- Aviso del registro de visitas de la demostración (LFPDPPP: informar la finalidad). -->
        <p v-if="page.props.demoVisitNotice" class="mt-5 text-center text-xs text-slate-400">
          En esta demostración registramos visitas (hora, puesto, dispositivo e IP) para dar seguimiento comercial.
        </p>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, ref } from 'vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import {
  Mail, Lock, Eye, EyeOff, AlertCircle,
  ArrowRight, User, Loader2, CheckCircle2,
} from 'lucide-vue-next';
import AuthBrandPanel from '@/Components/AuthBrandPanel.vue';
import BrandLogo from '@/Components/BrandLogo.vue';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';

const showPassword = ref(false);

const page = usePage();
const status = computed(() => page.props.flash?.status);
const hideBranding = computed(() => page.props.settings?.demo_hide_branding === true);
// Accesos rápidos de prueba (cuentas de demostración, sin PHI). La lista la manda el
// servidor (App\Support\DemoQuickAccess) y solo con nombre y correo: antes vivía aquí con
// la contraseña en claro, dentro del JS público, y apagar la bandera no la sacaba de ahí.
// Llega vacía con `LOGIN_QUICK_ACCESS` apagado o con la base en datos reales
//; ocultar es lo cosmético, lo que cierra es que `/login/rapido` responde 403.
const testingAccounts = computed(() => page.props.testingAccounts ?? []);
const showQuickAccess = computed(
  () => page.props.quickAccess === true && testingAccounts.value.length > 0,
);

const form = useForm({
  email: '',
  password: '',
  remember: false,
});

const quickForm = useForm({ email: '' });

const quickLogin = (email) => {
  quickForm.email = email;
  quickForm.post('/login/rapido');
};

const submit = () => {
  form.post('/login', {
    onFinish: () => form.reset('password'),
  });
};
</script>
