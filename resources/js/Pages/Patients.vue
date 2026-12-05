<template>
  <AppLayout>
    <div class="space-y-6">
      <!-- El alta no confirmaba nada: el diálogo se cerraba en silencio y la paciente
           no aparecía en la lista (nunca tiene procedimientos todavía). Recepción no sabía si se
           había guardado, y la reacción natural es volver a capturarla → expedientes duplicados.
           El servidor SÍ mandaba el aviso; esta pantalla no lo pintaba. -->
      <div v-if="$page.props.flash?.success"
           class="flex items-start gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-sm text-emerald-800">
        <CheckCircle2 class="mt-0.5 h-4 w-4 shrink-0" />
        <span>{{ $page.props.flash.success }}</span>
      </div>

      <!-- Barra superior: buscador + alta -->
      <Card class="cr-rise">
        <CardContent class="p-4">
          <form @submit.prevent="searchPatients" class="space-y-3">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
              <div class="relative flex-1">
                <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--text-subtle)]" />
                <Input
                  v-model="searchForm.search"
                  class="pl-9"
                  placeholder="Nombre, expediente, correo o teléfono (con o sin guiones)…"
                />
              </div>
              <div class="flex flex-wrap gap-2">
                <Button type="submit" variant="primary">
                  <Search class="h-4 w-4" />
                  Buscar
                </Button>
                <Button type="button" variant="ghost" @click="showFilters = !showFilters">
                  <SlidersHorizontal class="h-4 w-4" />
                  Filtros
                </Button>
                <Button as="a" :href="exportUrl" variant="ghost" title="Exporta exactamente lo que se está viendo, con los filtros aplicados. La descarga queda registrada en la bitácora.">
                  <Download class="h-4 w-4" />
                  Exportar
                </Button>
                <!-- Pre-registros que los pacientes llenaron solos en el portal; el número dice si hay algo que revisar. -->
                <Button type="button" variant="ghost" @click="goPreRegistros">
                  <ClipboardList class="h-4 w-4" />
                  Pre-registros
                  <span v-if="preRegistrosPendientes" class="ml-1 rounded-full bg-amber-100 px-2 text-xs font-semibold text-amber-800">{{ preRegistrosPendientes }}</span>
                </Button>
                <Button v-if="canCreate" type="button" variant="secondary" @click="openWizardModal()">
                  <UserPlus class="h-4 w-4" />
                  Nuevo Paciente
                </Button>
              </div>
            </div>

            <!-- CHIPS de segmentación: con un clic, la lista de a quién llamar. -->
            <div class="flex flex-wrap items-center gap-2">
              <button
                v-for="c in chips"
                :key="c.key"
                type="button"
                class="rounded-full border px-3 py-1 text-xs font-medium transition-colors"
                :class="searchForm.chip === c.key
                  ? 'border-primary bg-primary text-primary-foreground'
                  : 'border-border bg-card text-muted-foreground hover:text-foreground'"
                :title="c.hint"
                @click="toggleChip(c.key)"
              >{{ c.label }}</button>

              <!-- Válvula de seguridad: el histórico solo muestra a quien YA tiene
                   procedimientos. Sin esta casilla, el paciente recién dado de alta no
                   aparece y recepción concluye que el alta falló. -->
              <label
                class="ml-auto flex cursor-pointer items-center gap-2 text-xs text-muted-foreground"
                title="El histórico solo lista pacientes con procedimientos. Marca esta casilla para ver también a los recién dados de alta."
              >
                <input v-model="searchForm.padron" type="checkbox" class="cr-check" @change="searchPatients" />
                Ver padrón completo (incluye pacientes sin procedimientos)
              </label>
            </div>

            <!-- Filtros avanzados -->
            <div v-if="showFilters" class="grid grid-cols-2 gap-3 border-t border-border pt-3 sm:grid-cols-4 lg:grid-cols-7">
              <div class="space-y-1">
                <Label class="text-[11px]">Desde</Label>
                <Input v-model="searchForm.from" type="date" />
              </div>
              <div class="space-y-1">
                <Label class="text-[11px]">Hasta</Label>
                <Input v-model="searchForm.to" type="date" />
              </div>
              <div class="space-y-1">
                <Label class="text-[11px]">Dependencia / convenio</Label>
                <Select v-model="searchForm.payer_id">
                  <option :value="null">Todas</option>
                  <option v-for="pa in catalogs.payers" :key="pa.id" :value="pa.id">{{ pa.name }}</option>
                </Select>
              </div>
              <div class="space-y-1">
                <Label class="text-[11px]">Servicio</Label>
                <Select v-model="searchForm.study_type_id">
                  <option :value="null">Todos</option>
                  <option v-for="st in catalogs.studyTypes" :key="st.id" :value="st.id">{{ st.name }}</option>
                </Select>
              </div>
              <div class="space-y-1">
                <Label class="text-[11px]">Sexo</Label>
                <Select v-model="searchForm.gender">
                  <option :value="null">Ambos</option>
                  <option value="F">Femenino</option>
                  <option value="M">Masculino</option>
                  <option value="O">Otro</option>
                </Select>
              </div>
              <div class="space-y-1">
                <Label class="text-[11px]">Edad mín.</Label>
                <Input v-model="searchForm.age_min" type="number" min="0" max="130" />
              </div>
              <div class="space-y-1">
                <Label class="text-[11px]">Edad máx.</Label>
                <Input v-model="searchForm.age_max" type="number" min="0" max="130" />
              </div>
            </div>
          </form>
        </CardContent>
      </Card>

      <!-- Tabla de pacientes -->
      <Card class="cr-rise overflow-hidden">
        <Table>
          <TableHeader>
            <TableRow class="hover:bg-transparent">
              <TableHead>Nombre Completo</TableHead>
              <TableHead>Género</TableHead>
              <TableHead class="text-center">Edad</TableHead>
              <TableHead>Contacto</TableHead>
              <TableHead>Primer procedimiento</TableHead>
              <TableHead>Último procedimiento</TableHead>
              <TableHead class="text-center">Procedimientos</TableHead>
              <TableHead class="text-right">Acciones</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            <TableRow v-for="patient in patients.data" :key="patient.id">
              <TableCell class="font-medium text-foreground">
                {{ patient.paternal_last_name }} {{ patient.maternal_last_name || '' }}, {{ patient.first_name }}
              </TableCell>
              <TableCell>
                <!-- Valor real de patient.gender (BD: Masculino/Femenino/Otro) -->
                <Badge :tone="genderTone(patient.gender)">{{ genderLabel(patient.gender) }}</Badge>
              </TableCell>
              <TableCell class="text-center tabular-nums text-muted-foreground">
                {{ patient.age != null ? patient.age + ' años' : '—' }}
              </TableCell>
              <!-- Teléfono y correo en una sola celda: la columna de nacimiento se fue
                   (la edad ya la dice) y el correo se conserva como canal de contacto. -->
              <TableCell class="text-muted-foreground">
                <div class="tabular-nums">{{ patient.phone_primary || '—' }}</div>
                <div class="text-xs">{{ patient.email || 'Sin correo' }}</div>
              </TableCell>
              <TableCell class="font-mono text-xs tabular-nums text-muted-foreground">{{ soloFecha(patient.first_study) }}</TableCell>
              <TableCell class="font-mono text-xs tabular-nums text-muted-foreground">{{ soloFecha(patient.last_study) }}</TableCell>
              <TableCell class="text-center">
                <Badge tone="teal">{{ patient.studies_count }} {{ Number(patient.studies_count) === 1 ? 'procedimiento' : 'procedimientos' }}</Badge>
              </TableCell>
              <TableCell class="text-right">
                <div class="flex items-center justify-end gap-1">
                  <!-- El enlace lo arma el SERVIDOR. Si el teléfono no normalizó a 10
                       dígitos llega null y el botón no existe: un enlace roto es peor. -->
                  <a
                    v-if="patient.whatsapp_url"
                    :href="patient.whatsapp_url"
                    target="_blank"
                    rel="noopener"
                    class="inline-flex h-9 w-9 items-center justify-center rounded-md text-emerald-600 transition-colors hover:bg-emerald-50"
                    title="Escribirle por WhatsApp"
                  >
                    <MessageCircle class="h-4 w-4" />
                  </a>
                  <Button variant="ghost" size="icon" @click="openExpediente(patient.id)" title="Expediente Clínico">
                    <FolderOpen class="h-4 w-4" />
                  </Button>
                  <Button variant="ghost" size="icon" @click="viewHistory(patient.id)" title="Ver Historial Clínico">
                    <History class="h-4 w-4" />
                  </Button>
                  <Button v-if="$page.props.auth?.can?.cobrar" variant="ghost" size="icon" @click="openStatement(patient.id)" title="Estado de cuenta">
                    <Receipt class="h-4 w-4" />
                  </Button>
                  <Button v-if="$page.props.auth?.can?.legales" variant="ghost" size="icon" @click="openExport(patient.id)" title="Exportar datos (ARCO / portabilidad)">
                    <ShieldCheck class="h-4 w-4" />
                  </Button>
                  <Button v-if="canEdit" variant="ghost" size="icon" @click="openWizardModal(patient)" title="Editar Datos">
                    <Pencil class="h-4 w-4" />
                  </Button>
                </div>
              </TableCell>
            </TableRow>
            <TableRow v-if="patients.data.length === 0" class="hover:bg-transparent">
              <TableCell colspan="8" class="py-10 text-center text-muted-foreground">
                <p v-if="searchForm.search">No hay ningún paciente que coincida con esa búsqueda.</p>
                <p v-else>Ningún paciente con procedimientos coincide con estos filtros.</p>
                <p v-if="!searchForm.padron && !searchForm.search" class="mt-1 text-xs">
                  El histórico solo lista a quien ya tiene procedimientos. Marca
                  <strong>«Ver padrón completo»</strong> para incluir a los recién dados de alta.
                  <span class="block">Al escribir un nombre en el buscador se incluyen siempre.</span>
                </p>
              </TableCell>
            </TableRow>
          </TableBody>
        </Table>

        <!-- Paginación -->
        <div class="flex items-center justify-between border-t border-border px-4 py-3">
          <span class="text-xs text-muted-foreground">
            Mostrando registros {{ patients.from || 0 }} - {{ patients.to || 0 }} de {{ patients.total }}
          </span>
          <div class="flex flex-wrap items-center gap-1">
            <button
              v-for="(link, idx) in patients.links"
              :key="idx"
              type="button"
              :disabled="!link.url"
              @click="navigatePage(link.url)"
              :class="[
                'inline-flex h-8 min-w-8 items-center justify-center rounded-md px-2 text-sm font-medium transition-colors duration-150 ease-out focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-40',
                link.active
                  ? 'bg-primary text-primary-foreground'
                  : 'text-muted-foreground hover:bg-muted hover:text-foreground',
              ]"
              v-html="link.label"
            ></button>
          </div>
        </div>
      </Card>
    </div>

    <!-- WIZARD: alta/edición en 2 pasos -->
    <Dialog
      v-model:open="wizardModal"
      variant="modal"
      :title="patientForm.id ? 'Editar Paciente' : 'Registro de Paciente (Expediente)'"
      content-class="max-w-2xl"
    >
      <template #default="{ close }">
        <div class="flex max-h-[92vh] flex-col">
          <!-- Cabecera -->
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">
              {{ patientForm.id ? 'Editar Paciente' : 'Registro de Paciente (Expediente)' }}
            </h2>
            <p class="mt-1 text-sm text-muted-foreground">
              {{ step === 1 ? 'Paso 1 de 2 — Datos generales del expediente.' : 'Paso 2 de 2 — Antecedentes clínicos.' }}
            </p>
          </div>

          <!-- Indicador de pasos -->
          <div class="flex shrink-0 items-center gap-6 border-b border-border bg-muted/50 px-6 py-3">
            <div class="flex items-center gap-2 text-xs font-medium" :class="step === 1 ? 'text-primary' : 'text-muted-foreground'">
              <span
                class="flex h-5 w-5 items-center justify-center rounded-full text-[11px]"
                :class="step === 1 ? 'bg-primary text-primary-foreground' : 'bg-slate-200 text-slate-500'"
              >1</span>
              DATOS GENERALES
            </div>
            <div class="h-px flex-1 bg-border"></div>
            <div class="flex items-center gap-2 text-xs font-medium" :class="step === 2 ? 'text-primary' : 'text-muted-foreground'">
              <span
                class="flex h-5 w-5 items-center justify-center rounded-full text-[11px]"
                :class="step === 2 ? 'bg-primary text-primary-foreground' : 'bg-slate-200 text-slate-500'"
              >2</span>
              ANTECEDENTES CLÍNICOS
            </div>
          </div>

          <!-- Cuerpo -->
          <div class="flex-1 overflow-y-auto px-6 py-5">
            <!-- PASO 1: GENERALES -->
            <div v-if="step === 1" class="grid grid-cols-1 gap-4 sm:grid-cols-3">
              <!-- Captura por foto de identificación (IA) -->
              <div class="sm:col-span-3 flex flex-wrap items-center gap-3 rounded-md border border-dashed border-border bg-muted/40 p-3">
                <input ref="idFileInput" type="file" accept="image/*" capture="environment" class="hidden" @change="onIdFileSelected" />
                <Button type="button" variant="secondary" :disabled="scan.loading" @click="triggerIdScan">
                  <Loader2 v-if="scan.loading" class="h-4 w-4 animate-spin" />
                  <Camera v-else class="h-4 w-4" />
                  {{ scan.loading ? 'Leyendo identificación…' : 'Escanear identificación (IA)' }}
                </Button>
                <span class="text-xs text-muted-foreground">Toma o sube una foto del INE/IFE/credencial y la IA rellena los datos.</span>
                <p v-if="scan.error" class="w-full text-xs text-rose-600">{{ scan.error }}</p>
                <p v-else-if="scan.result" class="w-full text-xs text-emerald-600">
                  Datos prellenados desde {{ scan.result.document_type }}. Revisa y corrige antes de guardar.
                </p>
              </div>
              <div class="space-y-1.5">
                <Label>Nombre(s)</Label>
                <Input v-model="patientForm.first_name" />
              </div>
              <div class="space-y-1.5">
                <Label>Apellido Paterno</Label>
                <Input v-model="patientForm.paternal_last_name" />
              </div>
              <div class="space-y-1.5">
                <Label>Apellido Materno</Label>
                <Input v-model="patientForm.maternal_last_name" />
              </div>

              <div class="space-y-1.5">
                <Label>Género</Label>
                <Select v-model="patientForm.gender">
                  <option value="M">Masculino</option>
                  <option value="F">Femenino</option>
                  <option value="O">Otro</option>
                </Select>
              </div>
              <div class="space-y-1.5">
                <Label>Fecha de Nacimiento</Label>
                <Input v-model="patientForm.birth_date" type="date" />
              </div>
              <div class="space-y-1.5">
                <Label>CURP</Label>
                <Input v-model="patientForm.curp" maxlength="18" placeholder="18 caracteres" class="uppercase" />
              </div>
              <div class="space-y-1.5">
                <Label>Estado Civil</Label>
                <Select v-model="patientForm.civil_status">
                  <option value="Soltero(a)">Soltero(a)</option>
                  <option value="Casado(a)">Casado(a)</option>
                  <option value="Divorciado(a)">Divorciado(a)</option>
                  <option value="Viudo(a)">Viudo(a)</option>
                  <option value="Unión Libre">Unión Libre</option>
                </Select>
              </div>
              <!-- Ficha de identificación de la clínica: «Tipo de sangre / RH». -->
              <div class="space-y-1.5">
                <Label>Tipo de sangre / RH</Label>
                <Select v-model="patientForm.blood_type">
                  <option value="">Sin dato</option>
                  <option v-for="bt in bloodTypes" :key="bt" :value="bt">{{ bt }}</option>
                </Select>
              </div>

              <div class="space-y-1.5 sm:col-span-1">
                <Label>Celular / Teléfono Primario</Label>
                <Input v-model="patientForm.phone_primary" />
              </div>
              <div class="space-y-1.5 sm:col-span-2">
                <Label>Teléfono Secundario</Label>
                <Input v-model="patientForm.phone_secondary" />
              </div>

              <div class="space-y-1.5 sm:col-span-2">
                <Label>Correo Electrónico</Label>
                <Input v-model="patientForm.email" type="email" />
              </div>
              <div class="space-y-1.5">
                <Label>Ocupación</Label>
                <Input v-model="patientForm.occupation" />
              </div>

              <div class="space-y-1.5">
                <Label>Estado</Label>
                <Input v-model="patientForm.state" />
              </div>
              <div class="space-y-1.5 sm:col-span-2">
                <Label>Municipio</Label>
                <Input v-model="patientForm.municipality" />
              </div>

              <div class="space-y-1.5 sm:col-span-3">
                <Label>Dirección Completa (Calle, Número, Colonia)</Label>
                <Input v-model="patientForm.address" />
              </div>
            </div>

            <!-- PASO 2: ANTECEDENTES -->
            <div v-if="step === 2" class="space-y-5">
              <div class="space-y-1.5">
                <Label>Referido por / Médico Tratante</Label>
                <Input v-model="patientForm.referred_by" />
              </div>

              <div>
                <h3 class="mb-3 text-sm font-semibold text-foreground">
                  Antecedentes de relevancia quirúrgica (alergias, implantes, marcapasos…)
                </h3>
                <div class="space-y-2.5">
                  <label class="flex items-center gap-2.5 text-sm text-foreground">
                    <input v-model="patientForm.medical_history.prosthesis" type="checkbox" class="cr-check" />
                    ¿Tiene prótesis, implantes o material metálico (incluye implantes previos)?
                  </label>
                  <label class="flex items-center gap-2.5 text-sm text-foreground">
                    <input v-model="patientForm.medical_history.pacemaker" type="checkbox" class="cr-check" />
                    ¿Tiene marcapasos cardíaco?
                  </label>
                  <label class="flex items-center gap-2.5 text-sm text-foreground">
                    <input v-model="patientForm.medical_history.allergies" type="checkbox" class="cr-check" />
                    ¿Es alérgico a algún medicamento, al látex o a la anestesia?
                  </label>
                  <label class="flex items-center gap-2.5 text-sm text-foreground">
                    <input v-model="patientForm.medical_history.pregnancy" type="checkbox" class="cr-check" />
                    ¿Hay posibilidad de embarazo? (Mujeres)
                  </label>
                </div>
              </div>

              <div class="space-y-1.5">
                <Label>Notas Clínicas / Observaciones Adicionales</Label>
                <Textarea v-model="patientForm.medical_history.notes" rows="4" />
              </div>
            </div>
          </div>

          <!-- Pie -->
          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button v-if="step === 2" variant="secondary" @click="step = 1">
              <ChevronLeft class="h-4 w-4" />
              Anterior
            </Button>
            <Button v-if="step === 1" variant="primary" @click="step = 2">
              Siguiente
              <ChevronRight class="h-4 w-4" />
            </Button>
            <Button v-if="step === 2" variant="primary" @click="savePatient(close)">
              <Save class="h-4 w-4" />
              Guardar Paciente
            </Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- HISTORIAL CLÍNICO -->
    <Dialog
      v-model:open="historyModal"
      variant="modal"
      title="Historial de Procedimientos"
      content-class="max-w-3xl"
    >
      <template #default="{ close }">
        <div v-if="selectedHistory" class="flex max-h-[92vh] flex-col">
          <!-- Cabecera -->
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">Historial de Procedimientos</h2>
            <p class="mt-1 text-sm text-muted-foreground">
              Expediente: {{ selectedHistory.patient.first_name }} {{ selectedHistory.patient.paternal_last_name }}
            </p>
          </div>

          <!-- Cuerpo -->
          <div class="flex-1 overflow-y-auto px-6 py-5">
            <div v-if="selectedHistory.studies.length === 0" class="py-10 text-center text-muted-foreground">
              Este paciente no cuenta con procedimientos previos en el sistema.
            </div>

            <!-- Timeline de estudios -->
            <ol v-else class="relative space-y-4 border-l border-border pl-6">
              <li
                v-for="study in selectedHistory.studies"
                :key="study.id"
                class="relative"
              >
                <span class="absolute -left-[27px] top-3 h-2.5 w-2.5 rounded-full border-2 border-card bg-primary"></span>
                <div class="rounded-lg border border-border bg-muted/40 p-4">
                  <div class="mb-2 flex items-center justify-between">
                    <span class="text-sm font-semibold text-foreground">Estudio #{{ study.id }}</span>
                    <Badge tone="teal">{{ study.branch?.name }}</Badge>
                  </div>
                  <div class="mb-2 text-xs font-medium text-muted-foreground">
                    Fecha: {{ study.study_date.substring(0, 10) }}
                  </div>

                  <div class="mb-2 flex flex-wrap items-center gap-1 text-sm text-foreground">
                    <span class="mr-1 font-medium">Servicio(s):</span>
                    <Badge v-for="type in study.study_types" :key="type.id" tone="neutral">{{ type.name }}</Badge>
                  </div>

                  <div class="mt-2 flex items-center justify-between border-t border-border pt-2">
                    <div class="text-xs text-muted-foreground">
                      Costo Total:
                      <span class="font-mono font-semibold text-foreground tabular-nums">${{ parseFloat(study.total_price).toFixed(2) }}</span>
                    </div>
                    <Badge :tone="statusTone(study.status)">Estatus: {{ study.status }}</Badge>
                  </div>
                </div>
              </li>
            </ol>
          </div>

          <!-- Pie -->
          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cerrar Historial</Button>
          </div>
        </div>
      </template>
    </Dialog>
  </AppLayout>
</template>

<script>
import { router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Search, UserPlus, History, FolderOpen, Pencil, ChevronLeft, ChevronRight, Save, Camera, Loader2, Receipt, ShieldCheck, SlidersHorizontal, Download, MessageCircle, CheckCircle2, ClipboardList } from 'lucide-vue-next';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Textarea } from '@/Components/ui/textarea';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Table, TableHeader, TableBody, TableRow, TableHead, TableCell } from '@/Components/ui/table';
import { Dialog } from '@/Components/ui/dialog';

/**
 * El formulario de alta, en blanco.
 *
 * Existe como FÁBRICA y no como lista de asignaciones sueltas por lo que costó tenerlo así: el
 * «Nuevo paciente» reiniciaba campo por campo y se le había olvidado `curp`, de modo que la
 * CURP de la paciente anterior viajaba en silencio a la siguiente y el servidor la aceptaba
 *. Dos expedientes con la misma CURP es de lo primero que encuentra una revisión
 * SIRES/NOM-024, y se producía capturando dos pacientes seguidas, sin hacer nada raro.
 *
 * Con la fábrica, el próximo campo que se agregue al formulario nace vacío sin que nadie tenga
 * que acordarse de reiniciarlo.
 */
const expedienteEnBlanco = () => ({
  id: null,
  first_name: '',
  paternal_last_name: '',
  maternal_last_name: '',
  gender: 'M',
  curp: '',
  birth_date: '',
  civil_status: 'Soltero(a)',
  blood_type: '',
  phone_primary: '',
  phone_secondary: '',
  email: '',
  occupation: '',
  state: 'CHIHUAHUA',
  municipality: 'CHIHUAHUA',
  address: '',
  referred_by: '',
  medical_history: {
    prosthesis: false,
    pacemaker: false,
    allergies: false,
    pregnancy: false,
    notes: '',
  },
});

export default {
  components: {
    AppLayout,
    Search, UserPlus, History, Pencil, ChevronLeft, ChevronRight, Save, Camera, Loader2,
    // FolderOpen/Receipt/ShieldCheck se usaban en la tabla sin estar registrados: los
    // iconos de esas tres acciones no llegaban a pintarse. Se registran con los nuevos.
    SlidersHorizontal, Download, MessageCircle, FolderOpen, Receipt, ShieldCheck, ClipboardList,
    Card, CardContent, Button, Badge, Input, Textarea, Label, Select,
    Table, TableHeader, TableBody, TableRow, TableHead, TableCell,
    Dialog,
  },
  props: {
    patients: Object,
    filters: Object,
    catalogs: { type: Object, default: () => ({ payers: [], studyTypes: [] }) },
    bloodTypes: { type: Array, default: () => [] },
    preRegistrosPendientes: { type: Number, default: 0 },
  },
  data() {
    return {
      searchForm: {
        search: this.filters.search || '',
        chip: this.filters.chip || null,
        from: this.filters.from || '',
        to: this.filters.to || '',
        payer_id: this.filters.payer_id || null,
        study_type_id: this.filters.study_type_id || null,
        gender: this.filters.gender || null,
        age_min: this.filters.age_min ?? '',
        age_max: this.filters.age_max ?? '',
        padron: !!this.filters.padron,
      },
      showFilters: !!(this.filters.from || this.filters.to || this.filters.payer_id
        || this.filters.study_type_id || this.filters.gender
        || this.filters.age_min != null || this.filters.age_max != null),
      // Las chips, con su regla en el título: recepción sabe qué está pidiendo sin tener
      // que preguntar. «Sin venir» mira el ÚLTIMO procedimiento y «Nuevos» el PRIMERO.
      chips: [
        { key: 'frecuentes', label: 'Frecuentes (10+)', hint: 'Pacientes con 10 o más procedimientos' },
        { key: 'sin6m', label: 'Sin venir 6 meses', hint: 'Su último procedimiento fue hace más de 6 meses' },
        { key: 'sin12m', label: 'Sin venir 12 meses', hint: 'Su último procedimiento fue hace más de 12 meses' },
        { key: 'nuevos', label: 'Nuevos del mes', hint: 'Su PRIMER procedimiento fue en el último mes' },
        { key: 'hoy', label: 'Hoy', hint: 'Con procedimiento el día de hoy' },
      ],
      step: 1,
      wizardModal: false,
      historyModal: false,
      selectedHistory: null,
      scan: { loading: false, error: null, result: null },

      patientForm: expedienteEnBlanco()
    };
  },
  computed: {
    // El export apunta a la MISMA consulta de la pantalla: mismos parámetros, misma lista.
    exportUrl() {
      const q = new URLSearchParams(this.queryParams()).toString();
      return '/patients/history-export' + (q ? '?' + q : '');
    },
    // Capacidades por vista (Configuración → Usuarios y permisos). El backend bloquea con cap:.
    caps() {
      return this.$page.props.auth?.caps?.['menu.pacientes'] ?? {};
    },
    canCreate() {
      return this.caps.crear !== false;
    },
    canEdit() {
      return this.caps.editar !== false;
    },
  },
  methods: {
    goPreRegistros() {
      router.get('/pre-registros');
    },
    // Solo presentación: etiqueta legible del género (acepta M/F y texto completo heredado).
    genderLabel(gender) {
      const map = { m: 'Masculino', f: 'Femenino' };
      const g = (gender || '').toLowerCase();
      return map[g] || gender || 'No especificado';
    },
    // Solo presentación: tono del badge según el valor real de gender (texto o código heredado).
    genderTone(gender) {
      const g = (gender || '').toLowerCase();
      if (g === 'femenino' || g === 'f') return 'rose';
      if (g === 'masculino' || g === 'm') return 'sky';
      return 'neutral';
    },
    // Solo presentación: tono del badge de estatus del estudio.
    statusTone(status) {
      const s = (status || '').toLowerCase();
      if (s.includes('pag') || s.includes('entrega') || s.includes('finaliz')) return 'emerald';
      if (s.includes('cancel')) return 'rose';
      if (s.includes('pend')) return 'amber';
      return 'sky';
    },
    logout() {
      router.post('/logout');
    },
    searchPatients() {
      router.get('/patients', this.queryParams(), { preserveState: true });
    },
    // Solo viajan los filtros con valor: la URL queda limpia y compartible.
    queryParams() {
      const out = {};
      Object.entries(this.searchForm).forEach(([k, v]) => {
        if (v === null || v === undefined || v === '' || v === false) return;
        out[k] = v === true ? 1 : v;
      });
      return out;
    },
    toggleChip(key) {
      this.searchForm.chip = this.searchForm.chip === key ? null : key;
      this.searchPatients();
    },
    // La fecha ya viene formateada del servidor; aquí solo se recorta la hora.
    soloFecha(v) {
      return v ? String(v).substring(0, 10) : '—';
    },
    navigatePage(url) {
      if (url) {
        router.get(url, {}, { preserveState: true });
      }
    },
    openWizardModal(patient = null) {
      this.step = 1;
      // Se ASIGNA el formulario completo: alta en blanco, o los datos del expediente encima.
      // Nunca se reinicia campo por campo (así se perdió `curp`).
      this.patientForm = expedienteEnBlanco();

      if (patient) {
        Object.assign(this.patientForm, {
          id: patient.id,
          first_name: patient.first_name,
          paternal_last_name: patient.paternal_last_name,
          maternal_last_name: patient.maternal_last_name || '',
          gender: patient.gender,
          curp: patient.curp || '',
          birth_date: patient.birth_date ? patient.birth_date.substring(0, 10) : '',
          civil_status: patient.civil_status || 'Soltero(a)',
          blood_type: patient.blood_type || '',
          phone_primary: patient.phone_primary,
          phone_secondary: patient.phone_secondary || '',
          email: patient.email || '',
          occupation: patient.occupation || '',
          state: patient.state || 'CHIHUAHUA',
          municipality: patient.municipality || 'CHIHUAHUA',
          address: patient.address || '',
          referred_by: patient.referred_by || '',
          medical_history: { ...this.patientForm.medical_history, ...(patient.medical_history || {}) },
        });
      }

      this.wizardModal = true;
    },
    savePatient(close) {
      router.post('/patients', this.patientForm, {
        onSuccess: () => {
          if (typeof close === 'function') close();
          else this.wizardModal = false;
        }
      });
    },
    triggerIdScan() {
      this.scan.error = null;
      this.$refs.idFileInput?.click();
    },
    async onIdFileSelected(e) {
      const file = e.target.files?.[0];
      if (!file) return;
      this.scan = { loading: true, error: null, result: null };
      try {
        const fd = new FormData();
        fd.append('image', file);
        const xsrf = decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || '');
        const res = await fetch('/patients/scan-id', {
          method: 'POST',
          headers: { 'X-XSRF-TOKEN': xsrf, Accept: 'application/json' },
          body: fd,
          credentials: 'same-origin',
        });
        const data = await res.json();
        if (!res.ok) {
          this.scan.error = data.error || 'No se pudo leer la identificación.';
          return;
        }
        // Prellenar solo los campos detectados; el usuario revisa y corrige antes de guardar.
        const f = data.fields || {};
        ['first_name', 'paternal_last_name', 'maternal_last_name', 'gender', 'birth_date', 'state', 'municipality', 'address']
          .forEach((k) => { if (f[k]) this.patientForm[k] = f[k]; });
        this.scan.result = data;
      } catch (err) {
        this.scan.error = 'Error de red al escanear la identificación.';
      } finally {
        this.scan.loading = false;
        e.target.value = '';
      }
    },
    openExpediente(id) {
      router.get(`/patients/${id}/expediente`);
    },
    openStatement(id) {
      window.open(`/patients/${id}/statement`, '_blank');
    },
    openExport(id) {
      window.open(`/patients/${id}/export`, '_blank');
    },
    viewHistory(patientId) {
      fetch(`/patients/history?id=${patientId}`)
        .then(res => res.json())
        .then(data => {
          this.selectedHistory = data;
          this.historyModal = true;
        });
    }
  }
};
</script>

<style scoped>
/* Checkbox sobrio con acento teal (DESIGN-SYSTEM §3). */
.cr-check {
  height: 1rem;
  width: 1rem;
  border-radius: 4px;
  accent-color: var(--primary);
  cursor: pointer;
}
</style>
