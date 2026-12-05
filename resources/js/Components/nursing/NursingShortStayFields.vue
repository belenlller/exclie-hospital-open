<script setup>
// Registro de Enfermería en Corta Estancia + time-out (formato de la clínica p. 18) dentro de
// la hoja de enfermería. Escribe en el objeto `short_stay` del formulario padre; el servidor
// lo normaliza (NursingShortStay). El time-out de aquí es el de procedimientos invasivos que
// valida enfermería; no sustituye la Lista de Cirugía Segura (pestaña Cirugía segura).
import { Input } from '@/Components/ui/input';
import {
  SHORT_STAY_ANTECEDENTS, SHORT_STAY_PHASES, SHORT_STAY_VITALS, SHORT_STAY_TIMEOUT, FALL_RISK,
} from '@/lib/nursingForms';

defineProps({ ss: { type: Object, required: true } });
</script>

<template>
  <div class="space-y-3 text-xs">
    <div class="space-y-1.5">
      <p class="font-medium uppercase tracking-wide text-muted-foreground">Antecedentes</p>
      <div class="flex flex-wrap gap-3">
        <label v-for="[k, l] in SHORT_STAY_ANTECEDENTS" :key="k" class="flex items-center gap-1.5 text-foreground">
          <input v-model="ss.antecedentes[k]" type="checkbox" class="h-4 w-4 rounded border-border" /> {{ l }}
        </label>
      </div>
      <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
        <Input v-model="ss.antecedentes.especifique" placeholder="Especifique (patológicos)" class="h-8 text-xs" />
        <Input v-model="ss.antecedentes.drogas" placeholder="Dependencia a drogas o medicamentos" class="h-8 text-xs" />
      </div>
      <div class="flex flex-wrap items-center gap-3">
        <span class="text-muted-foreground">Cirugías previas:</span>
        <label class="flex items-center gap-1"><input v-model="ss.antecedentes.cirugias_previas.v" type="radio" value="no" /> No</label>
        <label class="flex items-center gap-1"><input v-model="ss.antecedentes.cirugias_previas.v" type="radio" value="si" /> Sí</label>
        <Input v-if="ss.antecedentes.cirugias_previas.v === 'si'" v-model="ss.antecedentes.cirugias_previas.detail" placeholder="¿Cuáles?" class="h-8 min-w-0 flex-1 text-xs" />
      </div>
    </div>

    <div class="grid grid-cols-2 gap-2 sm:grid-cols-4">
      <Input v-model="ss.peso" placeholder="Peso" class="h-8 text-xs" />
      <Input v-model="ss.talla" placeholder="Talla" class="h-8 text-xs" />
      <Input v-model="ss.ayuno_horas" placeholder="Ayuno (horas)" class="h-8 text-xs" />
      <Input v-model="ss.ultima_comida" placeholder="Hora de última comida" class="h-8 text-xs" />
      <Input v-model="ss.barreras" placeholder="Barreras para la atención" class="col-span-2 h-8 text-xs" />
      <Input v-model="ss.deglucion" placeholder="Problemas para deglución" class="col-span-2 h-8 text-xs" />
      <Input v-model="ss.medicamentos_actuales" placeholder="Medicamentos que toma actualmente" class="col-span-2 h-8 text-xs sm:col-span-4" />
    </div>

    <div class="flex flex-wrap items-center gap-x-5 gap-y-2">
      <span class="flex items-center gap-2"><span class="text-muted-foreground">Riesgo de caída:</span>
        <label v-for="[k, l] in FALL_RISK" :key="k" class="flex items-center gap-1"><input v-model="ss.riesgo_caida" type="radio" :value="k" /> {{ l }}</label></span>
      <span class="flex items-center gap-2"><span class="text-muted-foreground">Prótesis dentales:</span>
        <label class="flex items-center gap-1"><input v-model="ss.protesis_dental" type="radio" value="si" /> Sí</label>
        <label class="flex items-center gap-1"><input v-model="ss.protesis_dental" type="radio" value="no" /> No</label></span>
    </div>
    <div class="flex flex-wrap items-center gap-3">
      <span class="text-muted-foreground">¿Se realizó la preparación previa?</span>
      <label class="flex items-center gap-1"><input v-model="ss.preparacion_previa.v" type="radio" value="si" /> Sí</label>
      <label class="flex items-center gap-1"><input v-model="ss.preparacion_previa.v" type="radio" value="no" /> No</label>
      <Input v-model="ss.preparacion_previa.detail" placeholder="¿Cuál?" class="h-8 min-w-0 flex-1 text-xs" />
    </div>

    <div>
      <p class="mb-1 font-medium uppercase tracking-wide text-muted-foreground">Signos vitales por fase</p>
      <table class="w-full">
        <thead><tr class="text-muted-foreground"><th></th><th v-for="[k, l] in SHORT_STAY_VITALS" :key="k" class="font-medium">{{ l }}</th></tr></thead>
        <tbody>
          <tr v-for="[p, pl] in SHORT_STAY_PHASES" :key="p">
            <td class="pr-2 text-foreground">{{ pl }}</td>
            <td v-for="[k] in SHORT_STAY_VITALS" :key="k" class="px-0.5"><Input v-model="ss.vitals_phases[p][k]" class="h-7 text-center font-mono tabular-nums" /></td>
          </tr>
        </tbody>
      </table>
    </div>

    <div>
      <p class="mb-1 font-medium uppercase tracking-wide text-muted-foreground">Time-out (procedimientos invasivos)</p>
      <div class="grid grid-cols-1 gap-x-6 gap-y-1 sm:grid-cols-2">
        <div v-for="[k, l] in SHORT_STAY_TIMEOUT" :key="k" class="flex items-center justify-between gap-2">
          <span class="text-foreground">{{ l }}</span>
          <span class="flex gap-3">
            <label class="flex items-center gap-1"><input v-model="ss.timeout[k]" type="radio" value="si" /> Sí</label>
            <label class="flex items-center gap-1"><input v-model="ss.timeout[k]" type="radio" value="no" /> No</label>
          </span>
        </div>
      </div>
      <div class="mt-2 flex flex-wrap items-center gap-3">
        <span class="text-muted-foreground">Documento contra el que se valida:</span>
        <label class="flex items-center gap-1"><input v-model="ss.documento_valida.consentimiento" type="checkbox" class="h-4 w-4 rounded border-border" /> Consentimiento informado</label>
        <label class="flex items-center gap-1"><input v-model="ss.documento_valida.otro" type="checkbox" class="h-4 w-4 rounded border-border" /> Otro</label>
        <Input v-if="ss.documento_valida.otro" v-model="ss.documento_valida.cual" placeholder="¿Cuál?" class="h-8 min-w-0 flex-1 text-xs" />
      </div>
    </div>
  </div>
</template>
