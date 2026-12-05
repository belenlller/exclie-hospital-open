<script setup>
// Nota postquirúrgica (formato de referencia p. 21): lo que la nota Qx no capturaba —
// cirugía programada/urgencia, signos vitales, conteo de instrumental y estudios de servicios
// auxiliares transoperatorios. Escribe en el formulario de la nota quirúrgica del padre; se
// guarda y se sella con ella (finalizada = inmutable).
import { Input } from '@/Components/ui/input';

defineProps({
  form: { type: Object, required: true },
  vitalsFields: { type: Object, default: () => ({}) },
  disabled: { type: Boolean, default: false },
});
</script>

<template>
  <div class="rounded-md border border-border p-4">
    <h4 class="mb-3 text-sm font-semibold text-foreground">Nota postquirúrgica</h4>
    <div class="space-y-3 text-xs">
      <div class="flex flex-wrap items-center gap-4">
        <span class="text-muted-foreground">Tipo de cirugía:</span>
        <label class="flex items-center gap-1"><input v-model="form.surgery_urgency" type="radio" value="programada" :disabled="disabled" /> Programada</label>
        <label class="flex items-center gap-1"><input v-model="form.surgery_urgency" type="radio" value="urgencia" :disabled="disabled" /> Urgencia</label>
      </div>
      <div>
        <p class="mb-1 text-muted-foreground">Signos vitales</p>
        <div class="grid grid-cols-3 gap-2 sm:grid-cols-7">
          <Input v-for="(l, k) in vitalsFields" :key="k" v-model="form.vitals[k]" :placeholder="l" :disabled="disabled" class="font-mono text-xs tabular-nums" />
        </div>
      </div>
      <div class="flex flex-wrap items-center gap-3">
        <span class="text-muted-foreground">Instrumental quirúrgico (conteo completo):</span>
        <label class="flex items-center gap-1"><input v-model="form.instrument_count_complete" type="radio" :value="true" :disabled="disabled" /> Sí</label>
        <label class="flex items-center gap-1"><input v-model="form.instrument_count_complete" type="radio" :value="false" :disabled="disabled" /> No</label>
        <Input v-model="form.instrument_count_detail" placeholder="¿Cuáles?" :disabled="disabled" class="h-8 min-w-0 flex-1 text-xs" />
      </div>
      <div class="flex flex-wrap items-center gap-3">
        <span class="text-muted-foreground">Estudios de servicios auxiliares transoperatorios:</span>
        <label class="flex items-center gap-1"><input v-model="form.trans_studies" type="radio" :value="true" :disabled="disabled" /> Sí</label>
        <label class="flex items-center gap-1"><input v-model="form.trans_studies" type="radio" :value="false" :disabled="disabled" /> No</label>
        <Input v-model="form.trans_studies_detail" placeholder="¿Cuáles?" :disabled="disabled" class="h-8 min-w-0 flex-1 text-xs" />
      </div>
    </div>
  </div>
</template>
