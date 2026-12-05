<script setup>
// Un campo de un esquema de nota (ProcedureClinicalController::NOTE_SCHEMAS). Los tipos y la
// forma de su valor los define App\Support\Clinical\NoteSchema; el servidor sanea al guardar,
// así que aquí solo se captura. Escribe directo en `model[field.key]` (el objeto `structured`
// del formulario que lo contiene), igual que hacían los v-model en línea de Interpretations.vue.
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Textarea } from '@/Components/ui/textarea';

const props = defineProps({
  field: { type: Object, required: true },
  model: { type: Object, required: true },
  vitalsFields: { type: Object, default: () => ({}) },
  disabled: { type: Boolean, default: false },
});

// Garantiza el contenedor del valor (una nota vieja puede no traer la llave, o traer texto
// donde hoy hay un objeto: se conserva el texto como «detalle» para no perderlo).
function bag() {
  const k = props.field.key;
  const v = props.model[k];
  if (v && typeof v === 'object' && !Array.isArray(v)) return v;
  props.model[k] = ['yesno'].includes(props.field.type) && typeof v === 'string' && v.trim()
    ? { v: '', detail: v } : {};
  return props.model[k];
}
function row(item) {
  const b = bag();
  if (!b[item] || typeof b[item] !== 'object') b[item] = { v: '' };
  return b[item];
}
const YESNO = [['si', 'Sí'], ['no', 'No']];
</script>

<template>
  <!-- Signos vitales: cuadrícula de campos cortos -->
  <div v-if="field.type === 'vitals'" class="space-y-1.5">
    <Label class="text-xs">{{ field.label }}</Label>
    <div class="grid grid-cols-3 gap-2 sm:grid-cols-7">
      <Input v-for="(vlabel, vkey) in vitalsFields" :key="vkey" v-model="bag()[vkey]" :placeholder="vlabel" :disabled="disabled" class="font-mono text-xs tabular-nums" />
    </div>
  </div>

  <div v-else-if="field.type === 'textarea'" class="space-y-1.5">
    <Label class="text-xs">{{ field.label }}</Label>
    <Textarea v-model="model[field.key]" rows="3" :placeholder="field.label" :disabled="disabled" />
  </div>

  <div v-else-if="field.type === 'date'" class="space-y-1.5">
    <Label class="text-xs">{{ field.label }}</Label>
    <Input v-model="model[field.key]" type="date" class="w-48 font-mono tabular-nums" :disabled="disabled" />
  </div>

  <!-- Una opción de un catálogo corto (Bueno/Regular/Malo, Programada/Urgencia…) -->
  <div v-else-if="field.type === 'choice'" class="space-y-1.5">
    <Label class="text-xs">{{ field.label }}</Label>
    <div class="flex flex-wrap gap-3">
      <label v-for="(olabel, okey) in field.options" :key="okey" class="flex items-center gap-1.5 text-xs text-foreground">
        <input v-model="model[field.key]" type="radio" :value="okey" :disabled="disabled" /> {{ olabel }}
      </label>
      <button v-if="model[field.key] && !disabled" type="button" class="text-[11px] text-muted-foreground hover:underline" @click="model[field.key] = ''">limpiar</button>
    </div>
  </div>

  <!-- Casillas independientes (factores de riesgo…) -->
  <div v-else-if="field.type === 'checks'" class="space-y-1.5">
    <Label class="text-xs">{{ field.label }}</Label>
    <div class="flex flex-wrap gap-4">
      <label v-for="(ilabel, ikey) in field.items" :key="ikey" class="flex items-center gap-1.5 text-xs text-foreground">
        <input v-model="bag()[ikey]" type="checkbox" class="h-4 w-4 rounded border-border" :disabled="disabled" /> {{ ilabel }}
      </label>
    </div>
  </div>

  <!-- Sí / No + ¿cuáles? -->
  <div v-else-if="field.type === 'yesno'" class="space-y-1.5">
    <Label class="text-xs">{{ field.label }}</Label>
    <div class="flex flex-wrap items-center gap-3">
      <label v-for="[k, l] in YESNO" :key="k" class="flex items-center gap-1.5 text-xs text-foreground">
        <input v-model="bag().v" type="radio" :value="k" :disabled="disabled" /> {{ l }}
      </label>
      <Input v-model="bag().detail" placeholder="¿Cuáles? / especifique" class="h-8 min-w-0 flex-1 text-xs" :disabled="disabled" />
    </div>
  </div>

  <!-- Tabla Sí / No por renglón (+ especificar y columnas extra) -->
  <div v-else-if="field.type === 'yesno_table'" class="space-y-1.5">
    <Label class="text-xs">{{ field.label }}</Label>
    <div class="overflow-x-auto rounded-md border border-border">
      <table class="w-full text-xs">
        <thead class="bg-muted/40 text-muted-foreground">
          <tr>
            <th class="px-2 py-1 text-left font-medium"></th>
            <th class="w-10 px-1 py-1 font-medium">Sí</th>
            <th class="w-10 px-1 py-1 font-medium">No</th>
            <th v-for="(clabel, ckey) in (field.cols || {})" :key="ckey" class="px-1 py-1 text-left font-medium">{{ clabel }}</th>
            <th v-if="field.detail !== false" class="px-1 py-1 text-left font-medium">Especificar</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="(ilabel, ikey) in field.items" :key="ikey" class="border-t border-border">
            <td class="px-2 py-1 text-foreground">{{ ilabel }}</td>
            <td class="text-center"><input v-model="row(ikey).v" type="radio" value="si" :name="`${field.key}-${ikey}`" :disabled="disabled" /></td>
            <td class="text-center"><input v-model="row(ikey).v" type="radio" value="no" :name="`${field.key}-${ikey}`" :disabled="disabled" /></td>
            <td v-for="(clabel, ckey) in (field.cols || {})" :key="ckey" class="px-1 py-0.5"><Input v-model="row(ikey)[ckey]" class="h-7 text-xs" :disabled="disabled" /></td>
            <td v-if="field.detail !== false" class="px-1 py-0.5"><Input v-model="row(ikey).detail" class="h-7 text-xs" :disabled="disabled" /></td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>

  <!-- Grupo de campos con nombre (datos generales, aparatos y sistemas, exploración…) -->
  <div v-else-if="field.type === 'fields'" class="space-y-1.5">
    <Label class="text-xs">{{ field.label }}</Label>
    <div :class="field.long ? 'space-y-1.5' : 'grid grid-cols-2 gap-2 sm:grid-cols-4'">
      <div v-for="(ilabel, ikey) in field.items" :key="ikey" :class="field.long ? 'grid grid-cols-1 items-center gap-1 sm:grid-cols-[14rem_1fr]' : ''">
        <span class="text-[11px] text-muted-foreground">{{ ilabel }}</span>
        <Input v-model="bag()[ikey]" class="h-8 text-xs" :disabled="disabled" />
      </div>
    </div>
  </div>

  <div v-else class="space-y-1.5">
    <Label class="text-xs">{{ field.label }}</Label>
    <Input v-model="model[field.key]" :placeholder="field.label" :disabled="disabled" />
  </div>
</template>
