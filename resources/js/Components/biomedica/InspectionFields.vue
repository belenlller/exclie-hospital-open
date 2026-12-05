<script setup>
// Formato de inspección de equipo médico (bitácora de Biomédica, 19-oct). Parámetros de
// NOM-016-SSA3-2012 (programa de mantenimiento), IEC 62353 / IEC 60601-1 (seguridad eléctrica)
// y NOM-240-SSA1-2012 (tecnovigilancia). El catálogo viene del servidor (InspectionProtocol):
// aquí solo se pinta. El dictamen es del técnico; los límites son de referencia.
import { computed } from 'vue';
import { Input } from '@/Components/ui/input';
import { Select } from '@/Components/ui/select';
import { Label } from '@/Components/ui/label';

const props = defineProps({
  form: { type: Object, required: true }, // { equipment_id, inspection }
  equipment: { type: Array, default: () => [] },
  protocol: { type: Object, required: true },
});

const insp = computed(() => props.form.inspection);
const elegido = computed(() => props.equipment.find((e) => e.id === props.form.equipment_id) || null);
const bloquea = computed(() => elegido.value?.critical && elegido.value?.room && insp.value.result === 'fuera_servicio');
</script>

<template>
  <div class="space-y-3 rounded-md border border-teal-200 bg-teal-50/40 p-3">
    <p class="text-xs font-semibold uppercase tracking-wide text-teal-800">Inspección de equipo médico</p>
    <div class="grid gap-3 sm:grid-cols-2">
      <div>
        <Label class="mb-1 block text-xs">Equipo</Label>
        <Select v-model.number="form.equipment_id">
          <option :value="null">— Selecciona —</option>
          <option v-for="e in equipment" :key="e.id" :value="e.id">
            {{ e.name }}{{ e.code ? ` (${e.code})` : '' }}{{ e.room ? ` · ${e.room}` : '' }}{{ e.out ? ' · FUERA DE SERVICIO' : '' }}
          </option>
        </Select>
        <p v-if="elegido" class="mt-1 text-[11px] text-muted-foreground">
          {{ elegido.critical ? 'Primera necesidad para quirófano.' : 'No bloquea el quirófano.' }}
          <span v-if="elegido.next"> Próximo mantenimiento: {{ elegido.next }}.</span>
        </p>
      </div>
      <div>
        <Label class="mb-1 block text-xs">Tipo de intervención</Label>
        <Select v-model="insp.type">
          <option :value="null">—</option>
          <option v-for="(l, k) in protocol.types" :key="k" :value="k">{{ l }}</option>
        </Select>
      </div>
    </div>

    <div class="overflow-x-auto">
      <table class="w-full text-xs">
        <thead>
          <tr class="text-left text-muted-foreground">
            <th class="py-1 pr-2 font-medium">Parámetro</th>
            <th class="py-1 pr-2 font-medium">Referencia</th>
            <th class="w-24 py-1 pr-2 font-medium">Medición</th>
            <th class="w-28 py-1 font-medium">Dictamen</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="c in protocol.checks" :key="c.key" class="border-t border-border/60">
            <td class="py-1 pr-2 text-foreground">{{ c.label }}</td>
            <td class="py-1 pr-2 text-muted-foreground">{{ c.ref }}</td>
            <td class="py-1 pr-2">
              <Input v-model="insp.checks[c.key].v" class="h-7 text-xs" :placeholder="c.unit" />
            </td>
            <td class="py-1">
              <Select v-model="insp.checks[c.key].r" class="h-7 text-xs">
                <option :value="null">—</option>
                <option v-for="(l, k) in protocol.checkResults" :key="k" :value="k">{{ l }}</option>
              </Select>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <div class="grid gap-3 sm:grid-cols-3">
      <div>
        <Label class="mb-1 block text-xs">Resultado</Label>
        <Select v-model="insp.result">
          <option :value="null">—</option>
          <option v-for="(l, k) in protocol.results" :key="k" :value="k">{{ l }}</option>
        </Select>
      </div>
      <div>
        <Label class="mb-1 block text-xs">Próximo mantenimiento</Label>
        <Input v-model="insp.next_due" type="date" />
      </div>
      <div>
        <Label class="mb-1 block text-xs">Empresa / técnico</Label>
        <Input v-model="insp.provider" maxlength="160" placeholder="ej. proveedor externo" />
      </div>
    </div>
    <label v-if="insp.type === 'incidente'" class="flex items-center gap-2 text-xs text-foreground">
      <input v-model="insp.tecnovigilancia" type="checkbox" class="h-4 w-4" />
      Se notificó a tecnovigilancia (NOM-240-SSA1-2012)
    </label>
    <p v-if="bloquea" class="rounded-md border border-rose-300 bg-rose-50 px-3 py-2 text-xs text-rose-800">
      Al guardar, <strong>{{ elegido.room }}</strong> quedará BLOQUEADO en la agenda hasta que biomédica registre el equipo como apto.
    </p>
    <p v-else-if="insp.result === 'fuera_servicio' && elegido" class="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-800">
      El equipo quedará fuera de servicio. No es de primera necesidad: la agenda solo avisará.
    </p>
  </div>
</template>
