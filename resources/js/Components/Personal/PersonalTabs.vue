<template>
  <!-- Navegación del módulo. Enlaces reales (no pestañas de estado) para que cada
       pantalla tenga su URL: la asistencia de un día concreto se comparte por liga. -->
  <div class="flex flex-wrap gap-1 border-b border-border">
    <Link
      v-for="t in tabs"
      :key="t.key"
      :href="t.href"
      class="border-b-2 px-3 py-2 text-sm transition-colors"
      :class="t.key === actual
        ? 'border-primary font-medium text-foreground'
        : 'border-transparent text-muted-foreground hover:text-foreground'"
    >
      <component :is="t.icon" class="mr-1 inline h-4 w-4 align-text-bottom" />{{ t.label }}
    </Link>
  </div>
</template>

<script setup>
import { Link } from '@inertiajs/vue3';
import { Users, CalendarCheck, Clock, CalendarOff, CalendarRange } from 'lucide-vue-next';

defineProps({ actual: { type: String, required: true } });

const tabs = [
  { key: 'empleados', label: 'Empleados', href: '/personal', icon: Users },
  { key: 'asistencia', label: 'Asistencia del día', href: '/personal/asistencia', icon: CalendarCheck },
  { key: 'semana', label: 'Horas de la semana', href: '/personal/semana', icon: Clock },
  { key: 'incidencias', label: 'Incidencias', href: '/personal/incidencias', icon: CalendarOff },
  { key: 'horarios', label: 'Horarios', href: '/personal/horarios', icon: CalendarRange },
];
</script>
