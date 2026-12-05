<script setup>
import { ref, computed, watch } from 'vue';
import { Building2 } from 'lucide-vue-next';

/**
 * MULTI-RFC: con qué RFC del grupo se emite el CFDI.
 *
 * Por default factura la EMPRESA MADRE del grupo (el servidor hace exactamente lo mismo
 * cuando no le llega `emisor_id`). El checkbox abre el selector para cambiar a un RFC
 * hijo — el de cada médico —, que tiene sus propios datos fiscales y su propio CSD.
 *
 * v-model = id del RFC elegido; `null` significa «la madre por default».
 */
const props = defineProps({
  emisores: { type: Array, default: () => [] },
});
const emisorId = defineModel({ default: null });

const madre = computed(() => props.emisores.find((e) => e.is_parent) ?? props.emisores[0] ?? null);
// Solo tiene sentido ofrecer el selector si hay más de un RFC dado de alta.
const puedeElegir = computed(() => props.emisores.length > 1);
const otro = ref(emisorId.value !== null);

watch(otro, (v) => {
  emisorId.value = v ? (props.emisores.find((e) => e.id !== madre.value?.id)?.id ?? null) : null;
});

function etiqueta(e) {
  return `${e.is_parent ? 'Empresa' : 'RFC'}: ${e.name}${e.rfc ? ` · ${e.rfc}` : ' · sin RFC'}`;
}
</script>

<template>
  <div v-if="madre" class="rounded-lg border border-border bg-muted/20 p-3">
    <h4 class="mb-1.5 flex items-center gap-1.5 text-xs font-semibold text-foreground">
      <Building2 class="h-3.5 w-3.5 text-primary" /> RFC que emite
    </h4>
    <p v-if="!otro" class="text-xs text-muted-foreground">
      <span class="font-medium text-foreground">{{ madre.name }}</span>
      <span v-if="madre.rfc" class="font-mono"> · {{ madre.rfc }}</span>
      <span class="ml-1">(empresa por default)</span>
    </p>
    <label v-if="puedeElegir" class="mt-2 flex items-center gap-2 text-xs text-foreground">
      <input v-model="otro" type="checkbox" class="h-3.5 w-3.5 rounded border-input" />
      Facturar con otro RFC del grupo
    </label>
    <select
      v-if="otro" v-model="emisorId"
      class="mt-2 h-9 w-full rounded-md border border-input bg-card px-3 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
    >
      <option v-for="e in emisores" :key="e.id" :value="e.id">{{ etiqueta(e) }}</option>
    </select>
  </div>
</template>
