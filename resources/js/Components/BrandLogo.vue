<template>
  <!-- Logotipo de la instalación (config/brand.php). Sin imagen configurada, el nombre de la
       clínica escrito (Configuración → Datos de la empresa): el repositorio no trae logotipos. -->
  <img v-if="src" :src="src" :alt="name" v-bind="$attrs" />
  <span v-else :class="textClass" class="font-display font-bold leading-tight tracking-tight">{{ name }}</span>
</template>

<script setup>
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';

defineOptions({ inheritAttrs: false });

const props = defineProps({
  // Qué imagen de la marca: 'logo' (fondo claro), 'logo_dark' o 'symbol'.
  variant: { type: String, default: 'logo' },
  textClass: { type: String, default: 'text-2xl text-foreground' },
});

const page = usePage();
const src = computed(() => page.props.brand?.[props.variant] || null);
const name = computed(() => page.props.settings?.institution_name || page.props.settings?.clinic_name || page.props.brand?.product || '');
</script>
