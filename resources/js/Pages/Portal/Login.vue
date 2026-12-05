<template>
  <Head title="Portal del paciente" />
  <div class="font-sans min-h-screen lg:grid lg:grid-cols-[1.1fr_1fr]">
    <AuthBrandPanel />
    <div class="flex items-center justify-center bg-[#f8fafc] px-4 py-12">
      <div class="w-full max-w-sm cr-rise">
        <div class="mb-7">
          <div class="mb-6 flex justify-center lg:hidden">
            <!-- Logo del cliente solo fuera del demo Exclie (hideBranding); el nombre es dato. -->
            <BrandLogo v-if="!hideBranding" class="h-14 w-auto object-contain" text-class="text-2xl text-foreground" />
            <p v-else class="text-lg font-semibold text-slate-900">{{ clinica || $page.props.brand?.product }}</p>
          </div>
          <h1 class="font-display text-3xl font-bold tracking-tight text-slate-900">Portal del paciente</h1>
          <p class="mt-1 text-sm text-slate-500">Entra para completar tus datos, tu historia clínica y subir tus estudios.</p>
        </div>

        <form class="space-y-4" @submit.prevent="entrar">
          <div class="space-y-1.5">
            <Label for="email">Correo electrónico</Label>
            <Input id="email" v-model="form.email" type="email" autocomplete="email" required />
            <p v-if="err('email')" class="text-xs text-rose-600">{{ err('email') }}</p>
          </div>
          <div class="space-y-1.5">
            <Label for="password">Contraseña</Label>
            <Input id="password" v-model="form.password" type="password" autocomplete="current-password" required />
            <p v-if="err('password')" class="text-xs text-rose-600">{{ err('password') }}</p>
          </div>
          <label class="flex items-center gap-2 text-sm text-slate-600">
            <input v-model="form.remember" type="checkbox" class="h-4 w-4" /> Recordarme en este dispositivo
          </label>
          <Button type="submit" variant="primary" class="w-full" :disabled="form.processing">
            {{ form.processing ? 'Entrando…' : 'Entrar' }}
          </Button>
        </form>

        <p class="mt-4 text-center text-xs text-slate-500">
          ¿Olvidaste tu contraseña? Pide en recepción una contraseña temporal.
        </p>
        <p class="mt-5 text-center text-sm text-slate-600">
          ¿Primera vez?
          <Link href="/portal/registro" class="font-medium text-teal-700 hover:text-teal-800">Crea tu cuenta</Link>
        </p>
      </div>
    </div>
  </div>
</template>

<script setup>
import BrandLogo from '@/Components/BrandLogo.vue';
import { computed } from 'vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import AuthBrandPanel from '@/Components/AuthBrandPanel.vue';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Button } from '@/Components/ui/button';

// con el demo Exclie (DEMO_HIDE_BRANDING) no se sirve el logo del cliente.
const hideBranding = computed(() => usePage().props.settings?.demo_hide_branding === true);

defineProps({ clinica: { type: String, default: '' } });

const form = useForm({ email: '', password: '', remember: false });
const err = (k) => { const v = form.errors[k]; return Array.isArray(v) ? v[0] : v; };
const entrar = () => form.post('/portal/entrar', { onFinish: () => form.reset('password') });
</script>
