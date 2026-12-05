<script setup>
import {
  DialogRoot, DialogPortal, DialogOverlay, DialogContent,
  DialogTitle, DialogDescription, DialogClose, useForwardPropsEmits,
} from 'reka-ui';
import { computed } from 'vue';
import { X } from 'lucide-vue-next';
import { cn } from '@/lib/utils';

// Dialog shadcn-vue sobre Reka UI (DESIGN-SYSTEM §7). Dos presentaciones:
//  - variant="modal": panel centrado (POS de cobro).
//  - variant="drawer": slide-over a la derecha (alta de paciente/estudio).
// Foco gestionado por Reka (trap + restore), Escape cierra, Enter confirma en el form.
const props = defineProps({
  open: { type: Boolean, default: false },
  variant: { type: String, default: 'modal' }, // 'modal' | 'drawer'
  title: { type: String, default: '' },
  description: { type: String, default: '' },
  contentClass: { type: null, default: '' },
  // Cuando el formulario tiene datos capturados, pide confirmación antes de cerrar con
  // Escape o clic fuera. Sin esto, un Escape accidental borraba minutos de captura
  // (p. ej. un servicio con su consentimiento) sin ningún aviso (beta test 2026-07-24).
  confirmClose: { type: Boolean, default: false },
});
const emit = defineEmits(['update:open']);

const forwarded = useForwardPropsEmits({ open: props.open }, emit);

const contentClasses = computed(() =>
  props.variant === 'drawer'
    ? 'cr-dialog-drawer fixed inset-y-0 right-0 z-50 flex h-full w-full max-w-[560px] flex-col border-l border-border bg-card shadow-[0_8px_24px_rgba(15,23,42,0.12)] focus:outline-none'
    : 'cr-dialog-modal fixed left-1/2 top-1/2 z-50 flex max-h-[92vh] w-[calc(100%-2rem)] max-w-[520px] -translate-x-1/2 -translate-y-1/2 flex-col rounded-lg border border-border bg-card shadow-[0_8px_24px_rgba(15,23,42,0.12)] focus:outline-none',
);

// El botón de cierre se adapta a la cabecera: clara sobre el drawer oscuro (slate-900),
// oscura sobre el modal de fondo blanco. Antes asumía cabecera oscura y quedaba invisible en modales.
// Escape / clic fuera con el formulario lleno: confirma antes de descartar.
const guardClose = (e) => {
  if (!props.confirmClose) return;
  if (!window.confirm('Hay datos capturados sin guardar. ¿Descartar los cambios?')) {
    e.preventDefault();
  }
};

const closeClasses = computed(() =>
  props.variant === 'drawer'
    ? 'text-slate-300 hover:bg-white/10 hover:text-white focus-visible:ring-white/60'
    : 'text-muted-foreground hover:bg-muted hover:text-foreground focus-visible:ring-ring',
);
</script>

<template>
  <DialogRoot :open="open" @update:open="emit('update:open', $event)">
    <DialogPortal>
      <DialogOverlay
        class="cr-dialog-overlay fixed inset-0 z-50 bg-slate-900/30 backdrop-blur-[1px]"
      />
      <DialogContent
        :class="cn(contentClasses, contentClass)"
        @open-auto-focus="(e) => $emit('open-auto-focus', e)"
        @escape-key-down="guardClose"
        @pointer-down-outside="guardClose"
      >
        <DialogTitle v-if="title" class="sr-only">{{ title }}</DialogTitle>
        <DialogDescription v-if="description" class="sr-only">{{ description }}</DialogDescription>
        <slot :close="() => emit('update:open', false)" />
        <DialogClose
          :class="cn('absolute right-3 top-3 flex h-8 w-8 items-center justify-center rounded-md transition-colors focus-visible:outline-none focus-visible:ring-2', closeClasses)"
          aria-label="Cerrar"
        >
          <slot name="close-icon"><X class="h-4 w-4" /></slot>
        </DialogClose>
      </DialogContent>
    </DialogPortal>
  </DialogRoot>
</template>
