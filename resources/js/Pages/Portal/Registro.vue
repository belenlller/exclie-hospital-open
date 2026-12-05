<template>
  <Head title="Crea tu cuenta de paciente" />
  <div class="font-sans min-h-screen lg:grid lg:grid-cols-[1.1fr_1fr]">
    <AuthBrandPanel />
    <div class="flex items-center justify-center bg-[#f8fafc] px-4 py-10">
      <div class="w-full max-w-md cr-rise">
        <div class="mb-6">
          <div class="mb-6 flex justify-center lg:hidden">
            <!-- Logo del cliente solo fuera del demo Exclie (hideBranding); el nombre es dato. -->
            <BrandLogo v-if="!hideBranding" class="h-14 w-auto object-contain" text-class="text-2xl text-foreground" />
            <p v-else class="text-lg font-semibold text-slate-900">{{ clinica || $page.props.brand?.product }}</p>
          </div>
          <h1 class="font-display text-3xl font-bold tracking-tight text-slate-900">Crea tu cuenta</h1>
          <p class="mt-1 text-sm text-slate-500">
            Llena tus datos y tu historia clínica desde casa y sube tus estudios. Recepción de
            {{ clinica }} los revisa antes de tu cita: llegas y no esperas.
          </p>
        </div>

        <form class="space-y-4" @submit.prevent="enviar">
          <input v-model="form.sitio_web" type="text" name="sitio_web" tabindex="-1" autocomplete="off"
                 class="absolute -left-[9999px] h-0 w-0 opacity-0" aria-hidden="true" />

          <div class="grid gap-4 sm:grid-cols-2">
            <Campo label="Nombre(s) *" :error="err('first_name')" class="sm:col-span-2">
              <Input v-model="form.first_name" required maxlength="100" autocomplete="given-name" />
            </Campo>
            <Campo label="Apellido paterno *" :error="err('paternal_last_name')">
              <Input v-model="form.paternal_last_name" required maxlength="100" autocomplete="family-name" />
            </Campo>
            <Campo label="Apellido materno" :error="err('maternal_last_name')">
              <Input v-model="form.maternal_last_name" maxlength="100" />
            </Campo>
            <Campo label="Fecha de nacimiento *" :error="err('birth_date')">
              <Input v-model="form.birth_date" type="date" required :max="hoy" />
            </Campo>
            <Campo label="Teléfono celular *" :error="err('phone_primary')">
              <Input v-model="form.phone_primary" type="tel" required maxlength="20" autocomplete="tel" placeholder="10 dígitos" />
            </Campo>
            <Campo label="Correo electrónico *" :error="err('email')" class="sm:col-span-2">
              <Input v-model="form.email" type="email" required autocomplete="email" />
            </Campo>
            <Campo label="Contraseña *" :error="err('password')">
              <Input v-model="form.password" type="password" required minlength="8" autocomplete="new-password" placeholder="Mínimo 8 caracteres" />
            </Campo>
            <Campo label="Repite la contraseña *" :error="err('password_confirmation')">
              <Input v-model="form.password_confirmation" type="password" required minlength="8" autocomplete="new-password" />
            </Campo>
          </div>

          <div class="space-y-2 rounded-md border border-slate-200 bg-white p-3 text-sm text-slate-700">
            <label class="flex items-start gap-3">
              <input v-model="form.acepta_aviso" type="checkbox" class="mt-0.5 h-4 w-4" />
              <span>
                Leí y acepto el
                <a href="/portal/aviso-de-privacidad" target="_blank" rel="noopener" class="font-medium text-teal-700 underline hover:text-teal-800">aviso de privacidad</a>
                de {{ clinica }}.
              </span>
            </label>
            <label class="flex items-start gap-3">
              <input v-model="form.acepta_datos_sensibles" type="checkbox" class="mt-0.5 h-4 w-4" />
              <span>
                Doy mi <strong>consentimiento expreso</strong> para que {{ clinica }} guarde y use mis
                datos de salud (antecedentes, estudios y análisis) para mi atención médica.
              </span>
            </label>
            <p v-if="err('acepta_aviso')" class="text-xs text-rose-600">{{ err('acepta_aviso') }}</p>
            <p v-if="err('acepta_datos_sensibles')" class="text-xs text-rose-600">{{ err('acepta_datos_sensibles') }}</p>
          </div>

          <Button type="submit" variant="primary" class="w-full" :disabled="form.processing || !form.acepta_aviso || !form.acepta_datos_sensibles">
            {{ form.processing ? 'Creando tu cuenta…' : 'Crear mi cuenta' }}
          </Button>
        </form>

        <p class="mt-5 text-center text-sm text-slate-600">
          ¿Ya tienes cuenta?
          <Link href="/portal/entrar" class="font-medium text-teal-700 hover:text-teal-800">Entra aquí</Link>
        </p>
      </div>
    </div>
  </div>
</template>

<script setup>
import BrandLogo from '@/Components/BrandLogo.vue';
import { h, computed } from 'vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import AuthBrandPanel from '@/Components/AuthBrandPanel.vue';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Button } from '@/Components/ui/button';

// con el demo Exclie (DEMO_HIDE_BRANDING) no se sirve el logo del cliente.
const hideBranding = computed(() => usePage().props.settings?.demo_hide_branding === true);

defineProps({ clinica: { type: String, default: '' } });

const hoy = new Date().toISOString().slice(0, 10);

const Campo = (p, { slots, attrs }) => h('div', { class: ['space-y-1.5', attrs.class] }, [
  h(Label, null, () => p.label),
  slots.default?.(),
  p.error ? h('p', { class: 'text-xs text-rose-600' }, p.error) : null,
]);
Campo.props = { label: String, error: String };
Campo.inheritAttrs = false;

const form = useForm({
  sitio_web: '',
  first_name: '', paternal_last_name: '', maternal_last_name: '',
  birth_date: '', phone_primary: '', email: '',
  password: '', password_confirmation: '',
  acepta_aviso: false, acepta_datos_sensibles: false,
});

// El servidor comparte los errores como lista por campo; aquí se muestra el primero.
const err = (k) => { const v = form.errors[k]; return Array.isArray(v) ? v[0] : v; };

const enviar = () => form.post('/portal/registro', { onFinish: () => form.reset('password', 'password_confirmation') });
</script>
