<template>
  <AppLayout>
    <!-- Aviso flotante: análisis IA (MedGemma) listo. Visible aunque el médico esté en otro estudio. -->
    <div v-if="aiAlert" class="fixed right-4 top-4 z-50 w-[22rem] max-w-[90vw] rounded-lg border border-emerald-300 bg-white shadow-lg dark:border-emerald-800 dark:bg-zinc-900">
      <div class="flex items-start gap-3 p-4">
        <div class="mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-emerald-100 text-emerald-600 dark:bg-emerald-900/50 dark:text-emerald-300">
          <CheckCircle2 class="h-5 w-5" />
        </div>
        <div class="min-w-0 flex-1">
          <p class="text-sm font-semibold text-foreground">Diagnóstico IA listo</p>
          <p class="mt-0.5 text-xs text-muted-foreground">MedGemma terminó el análisis de <strong>{{ aiAlert.patient }}</strong>.</p>
          <div class="mt-2 flex gap-2">
            <Button type="button" size="sm" variant="primary" @click="insertAnalysisText(aiAlert.text)">
              <FileEdit class="h-3.5 w-3.5" /> Insertar
            </Button>
            <Button type="button" size="sm" variant="secondary" @click="aiAlert = null">Cerrar</Button>
          </div>
        </div>
      </div>
    </div>

    <!-- Mensajes de éxito / error (flash de sesión: envío de correo, aprobaciones, etc.) -->
    <div
      v-if="successMessage"
      class="mb-4 flex items-start gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700"
      role="status"
    >
      <CheckCircle2 class="mt-0.5 h-4 w-4 shrink-0" />
      <span>{{ successMessage }}</span>
    </div>
    <div
      v-if="errorMessage"
      class="mb-4 flex items-start gap-2 rounded-md border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700"
      role="alert"
    >
      <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" />
      <span>{{ errorMessage }}</span>
    </div>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-12">
      <!-- Columna izquierda: Bandeja de Procedimientos (lista densa seleccionable) -->
      <Card class="lg:col-span-4">
        <CardHeader class="border-b border-border pb-4">
          <CardTitle class="flex items-center gap-2 text-base">
            <FolderOpen class="h-[18px] w-[18px] text-primary" />
            Bandeja de Procedimientos
          </CardTitle>
        </CardHeader>

        <CardContent class="space-y-4">
          <!-- Filtros -->
          <form @submit.prevent="applyFilters" class="space-y-3">
            <div class="relative">
              <Search class="pointer-events-none absolute left-2.5 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--text-subtle)]" />
              <Input
                v-model="filterForm.search"
                placeholder="Buscar paciente (nombre o apellidos, en cualquier orden)…"
                class="pl-8 pr-8"
                autocomplete="off"
                @input="onPatientInput"
                @focus="patientResults.length && (patientDropdownOpen = true)"
                @blur="closePatientDropdownSoon"
              />
              <button v-if="filterForm.search" type="button" class="absolute right-2 top-1/2 -translate-y-1/2 text-muted-foreground hover:text-foreground" @click="clearPatient">
                <X class="h-4 w-4" />
              </button>

              <!-- Lista de posibles pacientes (Meilisearch) -->
              <div v-if="patientDropdownOpen && (patientResults.length || patientLoading)"
                   class="absolute z-30 mt-1 max-h-72 w-full overflow-y-auto rounded-md border border-border bg-card shadow-lg">
                <div v-if="patientLoading && !patientResults.length" class="px-3 py-2 text-xs text-muted-foreground">Buscando…</div>
                <button v-for="p in patientResults" :key="p.id" type="button"
                        class="flex w-full flex-col items-start gap-0.5 border-b border-border/50 px-3 py-2 text-left last:border-0 hover:bg-muted"
                        @click="selectPatient(p)">
                  <span class="text-sm font-medium text-foreground">{{ p.paternal_last_name }} {{ p.maternal_last_name }}, {{ p.first_name }}</span>
                  <span class="text-[11px] text-muted-foreground">
                    {{ p.age != null ? p.age + ' años' : 's/edad' }} · {{ p.gender === 'F' ? 'Femenino' : (p.gender === 'M' ? 'Masculino' : '—') }}
                    · {{ p.studies_count }} {{ p.studies_count === 1 ? 'procedimiento' : 'procedimientos' }}
                  </span>
                </button>
                <div v-if="!patientLoading && !patientResults.length" class="px-3 py-2 text-xs text-muted-foreground">Sin coincidencias.</div>
              </div>
            </div>

            <!-- Chip del paciente seleccionado (muestra TODOS sus procedimientos, sin filtro de fecha) -->
            <div v-if="filterForm.patient_id" class="flex items-center justify-between gap-2 rounded-md border border-primary/30 bg-primary/5 px-3 py-1.5 text-xs text-primary">
              <span class="flex items-center gap-1.5 truncate"><User class="h-3.5 w-3.5 shrink-0" /> Paciente: <strong class="truncate">{{ selectedPatientLabel }}</strong> · todos sus procedimientos</span>
              <button type="button" class="shrink-0 hover:underline" @click="clearPatient">Quitar</button>
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1">
                <label class="text-xs font-medium text-muted-foreground">Desde</label>
                <Input v-model="filterForm.start_date" type="date" />
              </div>
              <div class="space-y-1">
                <label class="text-xs font-medium text-muted-foreground">Hasta</label>
                <Input v-model="filterForm.end_date" type="date" />
              </div>
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1">
                <label class="text-xs font-medium text-muted-foreground">Médico responsable</label>
                <Select v-model="filterForm.medico_id">
                  <option :value="null">Todos</option>
                  <option v-for="r in radiologists" :key="r.id" :value="r.id">{{ r.name }}</option>
                </Select>
              </div>
              <div class="space-y-1">
                <label class="text-xs font-medium text-muted-foreground">Estado</label>
                <Select v-model="filterForm.status">
                  <option :value="null">Todos</option>
                  <option v-for="s in statuses" :key="s.value" :value="s.value">{{ s.label }}</option>
                </Select>
              </div>
            </div>
            <div class="flex gap-2">
              <Button type="submit" size="default" class="flex-1">
                <Search class="h-4 w-4" />
                Buscar Procedimientos
              </Button>
              <Button type="button" variant="secondary" title="Limpiar fechas (buscar en todo el histórico)" @click="clearDates">
                <FilterX class="h-4 w-4" />
              </Button>
            </div>
          </form>

          <div class="h-px bg-border"></div>

          <!-- Lista de procedimientos -->
          <div v-if="studies.length > 0" class="max-h-[480px] space-y-1.5 overflow-y-auto pr-1">
            <button
              v-for="std in studies"
              :key="std.id"
              type="button"
              @click="selectStudy(std)"
              :class="cn(
                'w-full rounded-md border px-3 py-2.5 text-left transition-colors duration-150 ease-out',
                'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-1',
                selectedStudy?.id === std.id
                  ? 'border-primary bg-teal-50/60'
                  : 'border-border bg-card hover:bg-muted',
              )"
            >
              <div class="mb-1 flex items-center justify-between gap-2">
                <span class="truncate text-sm font-medium text-foreground">
                  {{ std.patient?.paternal_last_name }}, {{ std.patient?.first_name }}
                </span>
                <Badge :tone="statusTone(std.status)" class="shrink-0">
                  {{ statusLabel(std.status) }}
                </Badge>
              </div>
              <div class="truncate text-xs text-muted-foreground">
                {{ serviceName(std) || 'Procedimiento' }}
              </div>
              <div class="mt-1 flex items-center justify-between text-xs text-[var(--text-subtle)]">
                <span class="font-mono tabular-nums">Folio #{{ std.id }}</span>
                <span class="font-mono tabular-nums">{{ formatDate(std.study_date) }}</span>
              </div>
            </button>
          </div>
          <div v-else class="py-12 text-center text-sm text-[var(--text-subtle)]">
            No se encontraron procedimientos en este rango.
          </div>
        </CardContent>
      </Card>

      <!-- Columna derecha: Expediente del procedimiento (panel de diagnóstico y pestañas) -->
      <Card v-if="selectedStudy" class="lg:col-span-8">
        <CardContent class="space-y-6">
          <!-- Cabecera del paciente/procedimiento activo -->
          <div class="flex items-start justify-between gap-4">
            <div class="min-w-0">
              <h1 class="truncate text-xl font-semibold text-foreground">
                {{ selectedStudy.patient?.paternal_last_name }} {{ selectedStudy.patient?.maternal_last_name }}, {{ selectedStudy.patient?.first_name }}
              </h1>
              <p class="mt-1 text-sm text-muted-foreground">
                {{ serviceName(selectedStudy) }}
                <span class="text-[var(--text-subtle)]">•</span>
                <span class="font-mono tabular-nums">Folio #{{ selectedStudy.id }}</span>
              </p>
              <!-- Datos de referencia de la solicitud (ODT 22-ago-2026, captura 7): antes vivían
                   en la pestaña «Datos de Solicitud», escondidos tras un clic justo cuando se
                   consultan — mientras se captura en OTRA pestaña. Ahora van aquí, compactos y
                   siempre visibles junto al nombre, el folio y el servicio.
                   Las fechas se formatean en la vista: la captura 9 del ODT mostraba el crudo
                   `1977-02-26T06:00:00.000000Z`. -->
              <dl class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                <div class="flex gap-1"><dt class="font-medium">Edad:</dt><dd class="text-foreground">{{ selectedStudy.patient?.age != null ? `${selectedStudy.patient.age} años` : 'N/D' }}</dd></div>
                <span class="text-[var(--text-subtle)]">·</span>
                <div class="flex gap-1"><dt class="font-medium">Sexo:</dt><dd class="text-foreground">{{ patientGenderLabel }}</dd></div>
                <span class="text-[var(--text-subtle)]">·</span>
                <div class="flex gap-1"><dt class="font-medium">F. nac.:</dt><dd class="text-foreground">{{ selectedStudy.patient?.birth_date ? formatDate(selectedStudy.patient.birth_date) : 'N/D' }}</dd></div>
                <!-- La columna es `phone_primary`, no `phone`: el recuadro viejo leía `phone`
                     y el teléfono salía «N/A» siempre, igual que el sexo. -->
                <span v-if="patientPhone" class="text-[var(--text-subtle)]">·</span>
                <div v-if="patientPhone" class="flex gap-1"><dt class="font-medium">Tel.:</dt><dd class="font-mono tabular-nums text-foreground">{{ patientPhone }}</dd></div>
                <span v-if="selectedStudy.patient?.email" class="text-[var(--text-subtle)]">·</span>
                <div v-if="selectedStudy.patient?.email" class="flex min-w-0 gap-1"><dt class="font-medium">Correo:</dt><dd class="truncate text-foreground">{{ selectedStudy.patient.email }}</dd></div>
                <span class="text-[var(--text-subtle)]">·</span>
                <div class="flex min-w-0 gap-1"><dt class="font-medium">Envía:</dt><dd class="truncate text-foreground">{{ selectedStudy.doctor?.name || 'A QUIEN CORRESPONDA' }}</dd></div>
              </dl>
              <p v-if="selectedStudy.notes || selectedStudy.placeholder_reason" class="mt-1 text-xs text-muted-foreground">
                <span v-if="selectedStudy.notes"><span class="font-medium">Indicaciones:</span> {{ selectedStudy.notes }}</span>
                <span v-if="selectedStudy.notes && selectedStudy.placeholder_reason" class="text-[var(--text-subtle)]"> · </span>
                <span v-if="selectedStudy.placeholder_reason"><span class="font-medium">Motivo omitido:</span> {{ selectedStudy.placeholder_reason }}</span>
              </p>
            </div>
            <div class="flex shrink-0 items-start gap-2">
              <!-- Informes para aseguradoras: dictado con pantalla dividida (PDF + voz) -->
              <button type="button" @click="router.visit(`/interpretations/${selectedStudy.id}/aseguradoras`)"
                class="inline-flex items-center gap-1.5 rounded-lg border border-border bg-card px-3 py-1.5 text-sm font-medium text-foreground transition-colors hover:bg-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                <FileText class="h-4 w-4 text-primary" /> Aseguradoras
              </button>
              <!-- Documentos firmados con e.firma (módulo encendido): ver/imprimir lo firmado y, si es médico, firmar. -->
              <button v-if="usePage().props.settings?.firma_electronica_enabled" type="button" @click="signedOpen = true"
                class="inline-flex items-center gap-1.5 rounded-lg border border-border bg-card px-3 py-1.5 text-sm font-medium text-foreground transition-colors hover:bg-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                <FileSignature class="h-4 w-4 text-primary" /> Firmados
              </button>
              <!-- Menú de impresión (membrete de la clínica) -->
              <div class="relative">
                <button type="button" @click="printMenuOpen = !printMenuOpen"
                  class="inline-flex items-center gap-1.5 rounded-lg border border-border bg-card px-3 py-1.5 text-sm font-medium text-foreground transition-colors hover:bg-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                  <Printer class="h-4 w-4 text-primary" /> Imprimir
                  <ChevronDown class="h-3.5 w-3.5 text-muted-foreground" />
                </button>
                <div v-if="printMenuOpen" class="absolute right-0 z-30 mt-1 w-60 overflow-hidden rounded-xl border border-border bg-card py-1 shadow-lg">
                  <button v-for="d in printDocs" :key="d.slug" type="button" @click="openPrint(d.slug)"
                    class="flex w-full items-center gap-2.5 px-3 py-2 text-left text-sm text-foreground transition-colors hover:bg-muted">
                    <FileText class="h-4 w-4 shrink-0 text-muted-foreground" /> {{ d.label }}
                  </button>
                </div>
              </div>
              <div class="text-right">
                <Badge tone="teal">{{ selectedStudy.branch?.name }}</Badge>
                <p class="mt-2 text-xs text-[var(--text-subtle)]">
                  Registrado: <span class="font-mono tabular-nums">{{ formatDate(selectedStudy.study_date) }}</span>
                </p>
              </div>
            </div>
          </div>

          <!-- ALERTAS clínicas siempre visibles: alergias del paciente + semáforo preoperatorio -->
          <div v-if="patientAllergies.length" class="flex flex-wrap items-center gap-2 rounded-md border border-rose-300 bg-rose-50 px-3 py-2 text-sm text-rose-800">
            <AlertTriangle class="h-4 w-4 shrink-0" />
            <span class="font-semibold">Alergias:</span>
            <span>{{ patientAllergies.map((a) => a.substance + (a.severity ? ` (${a.severity})` : '')).join(' · ') }}</span>
          </div>
          <div v-if="isSurgical && preopStatus.missing.length" class="flex flex-wrap items-center gap-2 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-800">
            <AlertTriangle class="h-4 w-4 shrink-0" />
            <span class="font-semibold">Preoperatorio incompleto:</span>
            <span>{{ preopStatus.missing.join(' · ') }}</span>
          </div>
          <div v-else-if="isSurgical" class="flex items-center gap-2 rounded-md border border-emerald-300 bg-emerald-50 px-3 py-2 text-xs text-emerald-800">
            <CheckCircle2 class="h-4 w-4 shrink-0" /> <span class="font-semibold">Preoperatorio completo</span> — laboratorios, consentimiento, valoración preanestésica y ayuno verificados.
          </div>

          <!-- Pestañas con navegador de flechas (la barra puede desbordarse). El perfil
               (Configuración → App Procedimientos) decide qué tabs se muestran. -->
          <Tabs v-model="activeTab">
            <div class="flex items-center gap-1 border-b border-border">
              <button type="button" @click="navTab(-1)" title="Anterior"
                class="flex h-8 w-7 shrink-0 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-muted hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                <ChevronLeft class="h-4 w-4" />
              </button>
              <div ref="tabScroller" class="flex-1 overflow-x-auto [&::-webkit-scrollbar]:hidden" style="scrollbar-width:none">
                <TabsList class="w-max flex-nowrap border-b-0">
                  <TabsTrigger v-if="isTab('interpretacion')" value="interpretacion">
                    <FileEdit class="h-4 w-4" />
                    Diagnóstico
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('residente')" value="residente">
                    <Bot class="h-4 w-4" />
                    Residente IA
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('imagenes')" value="imagenes">
                    <ImageIcon class="h-4 w-4" />
                    Imágenes
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('materiales')" value="materiales">
                    <Stethoscope class="h-4 w-4" />
                    Insumos Consumidos
                  </TabsTrigger>
                  <!-- El rótulo dejó de ser «Datos de Solicitud»: esos datos ya viven en la
                       cabecera. Lo que queda aquí es captura real (plan de controles + NPS). -->
                  <TabsTrigger v-if="isTab('solicitud')" value="solicitud">
                    <ClipboardList class="h-4 w-4" />
                    Seguimiento
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('anestesia')" value="anestesia">
                    <Syringe class="h-4 w-4" />
                    Anestesia
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('checklist')" value="checklist">
                    <ShieldCheck class="h-4 w-4" />
                    Cirugía segura
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('consentimientos')" value="consentimientos">
                    <FileSignature class="h-4 w-4" />
                    Consentimientos
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('notasqx')" value="notasqx">
                    <Scissors class="h-4 w-4" />
                    Notas Qx
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('enfermeria')" value="enfermeria">
                    <HeartPulse class="h-4 w-4" />
                    Enfermería
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('admision')" value="admision">
                    <ClipboardCheck class="h-4 w-4" />
                    Hoja de ingreso
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('laboratorios')" value="laboratorios">
                    <FlaskConical class="h-4 w-4" />
                    Laboratorios
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('archivos')" value="archivos">
                    <FolderOpen class="h-4 w-4" />
                    Archivos
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('ingreso')" value="ingreso">
                    <LogIn class="h-4 w-4" />
                    Nota de ingreso
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('preoperatoria')" value="preoperatoria">
                    <ClipboardList class="h-4 w-4" />
                    Preoperatoria
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('evoluciones')" value="evoluciones">
                    <Activity class="h-4 w-4" />
                    Evoluciones
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('egreso')" value="egreso">
                    <LogOut class="h-4 w-4" />
                    Nota de egreso
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('kardex')" value="kardex">
                    <ClipboardList class="h-4 w-4" />
                    Kárdex
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('recetas')" value="recetas">
                    <Pill class="h-4 w-4" />
                    Indicaciones
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('fotografias')" value="fotografias">
                    <ImageIcon class="h-4 w-4" />
                    Fotografías
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('antes_despues')" value="antes_despues">
                    <Columns2 class="h-4 w-4" />
                    Antes / Después
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('implantes')" value="implantes">
                    <Package class="h-4 w-4" />
                    Implantes
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('histopatologia')" value="histopatologia">
                    <FlaskConical class="h-4 w-4" />
                    Histopatología
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('terapias')" value="terapias">
                    <Activity class="h-4 w-4" />
                    Terapias
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('dieta')" value="dieta">
                    <Utensils class="h-4 w-4" />
                    Dieta
                  </TabsTrigger>
                </TabsList>
              </div>
              <button type="button" @click="navTab(1)" title="Siguiente"
                class="flex h-8 w-7 shrink-0 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-muted hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                <ChevronRight class="h-4 w-4" />
              </button>
            </div>

            <!-- Pestaña: Diagnóstico -->
            <TabsContent value="interpretacion">
              <form @submit.prevent="saveDraft" class="space-y-4">
                <!-- Borrador recuperable (autoguardado): el médico no pierde texto -->
                <div
                  v-if="editorDraft.restoreAvailable.value"
                  class="flex items-center justify-between gap-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-700"
                >
                  <span class="flex items-center gap-1.5">
                    <History class="h-3.5 w-3.5" /> Hay un diagnóstico sin guardar de una sesión anterior.
                  </span>
                  <span class="flex gap-2">
                    <button type="button" class="font-medium underline" @click="editorDraft.restore()">Recuperar</button>
                    <button type="button" class="text-amber-600/80" @click="editorDraft.discard()">Descartar</button>
                  </span>
                </div>

                <!-- Hospital Escuela: barra de modo práctica (residente) + cronómetro no invasivo -->
                <div v-if="isResident" class="flex items-center justify-between gap-2 rounded-md border border-sky-200 bg-sky-50 px-3 py-2 text-xs text-sky-700">
                  <span class="flex items-center gap-1.5">
                    <GraduationCap class="h-3.5 w-3.5" /> Modo práctica — tu diagnóstico se enviará a tu maestro para calificación (no es el reporte oficial).
                  </span>
                  <span class="flex items-center gap-1 font-mono text-sky-600/80" title="Tiempo de redacción (no afecta tu calificación)">
                    <Clock class="h-3.5 w-3.5" /> {{ fmtTimer }}
                  </span>
                </div>

                <!-- Plantillas (global + personal) -->
                <div class="flex flex-wrap items-center gap-2 rounded-md border border-border bg-muted/20 p-2">
                  <span class="text-xs font-medium text-muted-foreground">Plantilla:</span>
                  <Select v-model="selectedTemplateId" class="h-8 w-64 text-xs">
                    <option value="">— Elegir plantilla —</option>
                    <optgroup label="Institucionales">
                      <option v-for="t in reportTemplates.filter(x => x.scope === 'global')" :key="t.id" :value="t.id">{{ t.name }}</option>
                    </optgroup>
                    <optgroup label="Mis plantillas">
                      <option v-for="t in reportTemplates.filter(x => x.scope === 'personal')" :key="t.id" :value="t.id">{{ t.name }}</option>
                    </optgroup>
                  </Select>
                  <Button type="button" variant="secondary" size="sm" :disabled="!selectedTemplateId" @click="applyTemplate">Cargar</Button>
                  <Button type="button" variant="ghost" size="sm" class="ml-auto" @click="saveTplModal = true"><Save class="h-3.5 w-3.5" /> Guardar como plantilla</Button>
                </div>

                <!-- Técnica -->
                <div class="space-y-1.5">
                  <label class="text-sm font-medium text-muted-foreground">Técnica / Procedimiento</label>
                  <Textarea v-model="editorForm.tecnica" rows="2" placeholder="Técnica del procedimiento…" class="text-sm" />
                </div>

                <div class="space-y-1.5">
                  <div class="flex items-center justify-between">
                    <label class="text-sm font-medium text-muted-foreground">
                      Hallazgos (escriba o dicte aquí)
                    </label>
                    <div class="flex items-center gap-2">
                      <span v-if="editorDraft.lastSavedAt.value" class="text-[11px] text-muted-foreground">
                        Autoguardado {{ editorDraft.lastSavedAt.value.toLocaleTimeString('es-MX', { hour: '2-digit', minute: '2-digit' }) }}
                      </span>
                      <!-- Dictado por voz (IA): graba y transcribe al campo de diagnóstico -->
                      <Button
                        type="button"
                        size="sm"
                        :variant="dictating ? 'destructive' : 'secondary'"
                        :disabled="transcribing"
                        :title="dictating ? 'Detener y transcribir' : 'Dictar el diagnóstico por voz'"
                        @click="toggleDictation"
                      >
                        <Loader2 v-if="transcribing" class="h-3.5 w-3.5 animate-spin" />
                        <Square v-else-if="dictating" class="h-3.5 w-3.5" />
                        <Mic v-else class="h-3.5 w-3.5" />
                        {{ transcribing ? 'Procesando…' : (dictating ? `Detener (${dictationSeconds}s)` : 'Dictar') }}
                      </Button>
                    </div>
                  </div>

                  <!-- Aviso de grabación en curso -->
                  <div v-if="dictating" class="flex items-center gap-2 rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">
                    <span class="relative flex h-2.5 w-2.5"><span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-rose-400 opacity-75"></span><span class="relative inline-flex h-2.5 w-2.5 rounded-full bg-rose-500"></span></span>
                    Grabando… dicta Técnica, Hallazgos, Impresión y diagnósticos. Pulsa <strong>Detener</strong> al terminar. ({{ dictationSeconds }}s)
                  </div>

                  <!-- Aviso de PROCESAMIENTO con IA (transcripción + separación en secciones) -->
                  <div v-if="transcribing" class="flex items-start gap-3 rounded-md border border-sky-200 bg-sky-50 px-3 py-2.5 text-sm text-sky-800">
                    <Loader2 class="mt-0.5 h-5 w-5 shrink-0 animate-spin text-sky-600" />
                    <div>
                      <p class="font-medium">Procesando tu dictado con IA… <span class="font-mono">{{ processMMSS }}</span></p>
                      <p class="text-xs text-sky-700/80">
                        Estamos transcribiendo y separándolo en Técnica / Hallazgos / Impresión / Diagnósticos.
                        Puede tardar según la <strong>duración del dictado</strong> y tu <strong>conexión a internet</strong>.
                        No cierres ni recargues la página.
                      </p>
                    </div>
                  </div>

                  <Textarea
                    v-model="editorForm.text"
                    rows="14"
                    required
                    placeholder="Hallazgos del procedimiento…"
                    class="min-h-[300px] font-mono text-sm leading-relaxed"
                  />
                </div>

                <!-- Impresión diagnóstica -->
                <div class="space-y-1.5">
                  <label class="text-sm font-medium text-muted-foreground">Impresión diagnóstica</label>
                  <Textarea v-model="editorForm.impresion" rows="3" placeholder="Conclusión / impresión diagnóstica…" class="text-sm" />
                </div>

                <!-- Diagnósticos CIE-10 / CIE-11 (ilimitados) -->
                <div class="space-y-1.5">
                  <label class="text-sm font-medium text-muted-foreground">Diagnósticos (CIE-10 / CIE-11)</label>
                  <DiagnosisManager v-model="editorForm.diagnoses" />
                </div>

                <!-- Hospital Escuela: prácticas de residentes para calificar (maestro) -->
                <div v-if="isTeacher && practiceInterps.length" class="space-y-2 rounded-md border border-sky-200 bg-sky-50/50 p-3">
                  <p class="flex items-center gap-1.5 text-sm font-medium text-sky-800">
                    <GraduationCap class="h-4 w-4" /> Prácticas de residentes ({{ practiceInterps.length }})
                  </p>
                  <div v-for="p in practiceInterps" :key="p.id"
                       class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-border bg-card px-3 py-2 text-sm">
                    <div>
                      <span class="font-medium text-foreground">{{ p.user?.name || 'Residente' }}</span>
                      <span class="ml-2 text-xs text-muted-foreground">v{{ p.version }}</span>
                      <span v-if="p.draft_seconds" class="ml-2 inline-flex items-center gap-0.5 text-xs text-muted-foreground">
                        <Clock class="h-3 w-3" />{{ Math.floor(p.draft_seconds / 60) }}m
                      </span>
                    </div>
                    <div class="flex items-center gap-2">
                      <span v-if="p.grade !== null && p.grade !== undefined"
                            :class="['inline-flex items-center gap-1 rounded-md px-2 py-0.5 text-xs font-semibold',
                                     p.grade >= 90 ? 'bg-emerald-100 text-emerald-700' : p.grade >= 60 ? 'bg-amber-100 text-amber-700' : 'bg-rose-100 text-rose-700']">
                        <Star class="h-3 w-3" /> {{ p.grade }}/100
                      </span>
                      <span v-else class="text-xs text-muted-foreground">Sin calificar</span>
                      <Button type="button" size="sm" variant="default" @click="adoptPractice(p)" title="Cargar este diagnóstico al editor oficial para editarlo y finalizarlo">
                        <FileEdit class="h-3.5 w-3.5" /> Adoptar
                      </Button>
                      <Button type="button" size="sm" variant="outline" @click="openGrade(p)">
                        {{ p.grade !== null && p.grade !== undefined ? 'Recalificar' : 'Calificar' }}
                      </Button>
                    </div>
                  </div>
                </div>

                <!-- Aviso: el maestro adoptó la práctica del residente como base de la oficial -->
                <div v-if="adoptedPractice" class="flex items-center justify-between gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs text-emerald-700">
                  <span class="flex items-center gap-1.5">
                    <GraduationCap class="h-3.5 w-3.5" /> Diagnóstico del residente adoptado — ajusta los valores y finaliza el reporte oficial.
                  </span>
                  <button type="button" class="text-emerald-600/70 hover:text-emerald-800 underline" @click="adoptedPractice = null; editorForm.practice_source_id = null">Descartar</button>
                </div>

                <!-- Acciones -->
                <div class="flex flex-wrap gap-3">
                  <Button v-if="adoptedPractice" type="button" :disabled="editorSaving" @click="finalizeAndGrade">
                    <CheckCircle2 class="h-4 w-4" />
                    {{ editorSaving ? 'Guardando…' : 'Finalizar y calificar' }}
                  </Button>
                  <Button type="submit" :disabled="editorSaving" :variant="adoptedPractice ? 'secondary' : 'default'">
                    <Save class="h-4 w-4" />
                    {{ editorSaving ? 'Guardando…' : (isResident ? 'Guardar Práctica' : 'Guardar Borrador') }}
                  </Button>

                  <Button
                    v-if="selectedStudyInterpretation && !isResident"
                    type="button"
                    variant="secondary"
                    @click="approveInterpretation"
                  >
                    <CheckCircle2 class="h-4 w-4 text-[var(--success)]" />
                    Aprobar Reporte
                  </Button>

                  <Button
                    v-if="selectedStudyInterpretation?.id"
                    type="button"
                    variant="secondary"
                    @click="viewPdf"
                  >
                    <FileText class="h-4 w-4" />
                    Ver PDF de Reporte
                  </Button>

                  <!-- Entrega de resultados al paciente (solo reportes aprobados; quien entrega o firma) -->
                  <Button
                    v-if="isApproved && puedeEnviarResultados"
                    type="button"
                    variant="secondary"
                    :disabled="emailSending || !selectedStudy.patient?.email"
                    :title="selectedStudy.patient?.email
                      ? `Enviar el PDF del reporte a ${selectedStudy.patient.email}`
                      : 'El paciente no tiene correo electrónico registrado'"
                    @click="sendEmail"
                  >
                    <Mail class="h-4 w-4" />
                    {{ emailSending ? 'Enviando…' : 'Enviar por correo' }}
                  </Button>

                  <Button
                    v-if="isApproved && puedeEnviarResultados"
                    type="button"
                    variant="secondary"
                    :disabled="whatsappSending"
                    title="Compartir enlace tokenizado de resultados por WhatsApp"
                    @click="shareWhatsApp"
                  >
                    <MessageCircle class="h-4 w-4" />
                    Compartir WhatsApp
                  </Button>

                  <!-- Cancelar procedimiento (personal admin/operativo; no médicos) -->
                  <Button
                    v-if="canCancel && selectedStudy && ![4, 6].includes(selectedStudy.status)"
                    type="button"
                    variant="ghost"
                    class="ml-auto text-rose-600 hover:bg-rose-50 hover:text-rose-700"
                    title="Cancelar el procedimiento con un motivo"
                    @click="openCancel"
                  >
                    <Ban class="h-4 w-4" />
                    Cancelar procedimiento
                  </Button>
                </div>
              </form>
            </TabsContent>

            <!-- Pestaña: Residente (asistente clínico que revisa el histórico del paciente) -->
            <TabsContent value="residente">
              <div class="flex h-[560px] flex-col overflow-hidden rounded-lg border border-border">
                <div class="flex items-center gap-2 border-b border-border bg-muted/40 px-4 py-2.5">
                  <Bot class="h-4 w-4 text-primary" />
                  <span class="text-sm font-semibold text-foreground">El Residente</span>
                  <span class="text-xs text-muted-foreground">· revisa el histórico de este paciente</span>
                </div>
                <div ref="residentScroll" class="flex-1 space-y-3 overflow-y-auto p-4">
                  <div v-if="!residentMessages.length" class="space-y-2 text-sm text-muted-foreground">
                    <p>Pregúntame sobre el histórico de este paciente: procedimientos previos, evolución, antecedentes relevantes.</p>
                    <div class="flex flex-wrap gap-1.5 pt-1">
                      <button
                        v-for="q in residentSuggestions" :key="q" type="button"
                        class="rounded-full border border-border px-3 py-1 text-xs text-foreground transition-colors hover:bg-muted"
                        @click="residentInput = q; sendResident()"
                      >{{ q }}</button>
                    </div>
                  </div>
                  <div v-for="(m, i) in residentMessages" :key="i" :class="m.role === 'user' ? 'flex justify-end' : 'flex justify-start'">
                    <div :class="['max-w-[85%] whitespace-pre-wrap rounded-lg px-3 py-2 text-sm', m.role === 'user' ? 'bg-primary text-primary-foreground' : 'bg-muted text-foreground']">{{ m.text }}</div>
                  </div>
                  <div v-if="residentSending" class="flex items-center gap-2 text-xs text-muted-foreground">
                    <Loader2 class="h-3.5 w-3.5 animate-spin" /> El Residente está revisando…
                  </div>
                </div>
                <div class="flex items-center gap-2 border-t border-border p-3">
                  <Input
                    v-model="residentInput" placeholder="Escríbele al Residente…"
                    :disabled="residentSending" @keyup.enter="sendResident"
                  />
                  <Button type="button" :disabled="residentSending || !residentInput.trim()" @click="sendResident">
                    <Send class="h-4 w-4" />
                  </Button>
                </div>
              </div>
            </TabsContent>

            <!-- Pestaña: Imágenes DICOM + Apoyo IA (MedGemma) -->
            <TabsContent value="imagenes">
              <div class="space-y-4">
                <div class="flex items-center justify-between">
                  <h3 class="text-sm font-semibold text-foreground">Imágenes DICOM</h3>
                  <div class="flex items-center gap-2">
                    <input ref="dicomInput" type="file" accept=".zip,application/zip" class="hidden" @change="uploadDicom" />
                    <Button type="button" size="sm" variant="secondary" :disabled="dicomUploading" @click="$refs.dicomInput.click()">
                      <Loader2 v-if="dicomUploading" class="h-3.5 w-3.5 animate-spin" />
                      <Upload v-else class="h-3.5 w-3.5" />
                      {{ dicomProcessing ? 'Procesando…' : (dicomUploading ? `Subiendo ${dicomProgress}%` : 'Subir DICOM (.zip)') }}
                    </Button>
                  </div>
                </div>

                <!-- Aviso de arranque del modelo IA: pone la expectativa de tiempo ANTES de pedir el
                     análisis, para que el médico no espere a ciegas (el endpoint escala desde cero). -->
                <div
                  v-if="hasLocalDicom"
                  class="flex items-start gap-2 rounded-md border px-3 py-2 text-xs"
                  :class="medgemmaWarm
                    ? 'border-emerald-300 bg-emerald-50 text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950/30 dark:text-emerald-200'
                    : 'border-sky-300 bg-sky-50 text-sky-800 dark:border-sky-900 dark:bg-sky-950/30 dark:text-sky-200'"
                >
                  <CheckCircle2 v-if="medgemmaWarm" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                  <Loader2 v-else class="mt-0.5 h-3.5 w-3.5 shrink-0 animate-spin" />
                  <span v-if="medgemmaWarm"><strong>Apoyo IA listo.</strong> El modelo está despierto: tu análisis responderá en segundos.</span>
                  <span v-else><strong>Preparando el Apoyo IA…</strong> El modelo se enciende solo al usarse (para ahorrar costo), así que el <strong>primer análisis tras un rato sin uso puede tardar 2–3 min</strong>. Puedes pedirlo y seguir trabajando: te avisamos al terminar.</span>
                </div>

                <!-- Importar desde un PACS en línea: guarda el enlace al visor externo -->
                <div class="rounded-lg border border-border bg-muted/30 p-3">
                  <Label class="text-xs font-medium text-foreground">Importar desde un PACS en línea</Label>
                  <div class="mt-2 flex flex-col gap-2 sm:flex-row">
                    <Input
                      v-model="pacsUrl"
                      type="url"
                      placeholder="https://pacs.evacenter.com/v2/mobile_viewer/..."
                      class="flex-1"
                      @keyup.enter="importPacs"
                    />
                    <Button type="button" size="sm" variant="secondary" :disabled="pacsImporting || !pacsUrl" @click="importPacs">
                      <Loader2 v-if="pacsImporting" class="h-3.5 w-3.5 animate-spin" />
                      <LinkIcon v-else class="h-3.5 w-3.5" />
                      Importar enlace
                    </Button>
                  </div>
                  <p class="mt-1.5 text-[11px] text-muted-foreground">Vincula el enlace del visor PACS a este procedimiento. Se abre en pestaña nueva (no descarga las imágenes).</p>
                </div>

                <p v-if="!studyImages.length && !dicomUploading" class="rounded-md border border-dashed border-border px-4 py-10 text-center text-sm text-muted-foreground">
                  No hay imágenes DICOM para este procedimiento. Sube un ZIP DICOM o importa un enlace PACS para verlas aquí y usar el Apoyo IA.
                </p>

                <div v-for="img in studyImages" :key="img.id" class="space-y-2 rounded-lg border border-border p-3">
                  <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-muted-foreground">
                    <span>{{ img.modality || 'DICOM' }}<span v-if="img.image_count"> · {{ img.image_count }} corte(s) preview</span></span>
                    <!-- Enlace PACS externo: abrir en pestaña nueva -->
                    <span v-if="img.pacs_url" class="flex items-center gap-2">
                      <Button type="button" size="sm" variant="primary" as="a" :href="img.pacs_url" target="_blank" rel="noopener noreferrer">
                        <ExternalLink class="h-3.5 w-3.5" /> Abrir enlace
                      </Button>
                      <Button v-if="isAdmin" type="button" size="sm" variant="destructive" :disabled="deletingImage === img.id" @click="deleteStudyImage(img)">
                        <Loader2 v-if="deletingImage === img.id" class="h-3.5 w-3.5 animate-spin" />
                        <Trash2 v-else class="h-3.5 w-3.5" />
                        Eliminar
                      </Button>
                    </span>
                    <!-- Estudio DICOM cargado: visor OHIF + Apoyo IA -->
                    <span v-else class="flex items-center gap-2">
                      <Button type="button" size="sm" variant="primary" @click="openViewer(img)">
                        <ImageIcon class="h-3.5 w-3.5" /> Ver en visor
                      </Button>
                      <Button type="button" size="sm" variant="secondary" :disabled="medgemmaLoading === img.id || !!statusAnalysisFor(img.id)" @click="runMedgemma(img)">
                        <Loader2 v-if="medgemmaLoading === img.id || statusAnalysisFor(img.id)" class="h-3.5 w-3.5 animate-spin" />
                        <Sparkles v-else class="h-3.5 w-3.5" />
                        {{ statusAnalysisFor(img.id) ? 'En análisis…' : (medgemmaLoading === img.id ? 'Iniciando…' : (readyAnalysisFor(img.id) ? 'Reanalizar' : 'Apoyo IA')) }}
                      </Button>
                      <Button v-if="isAdmin" type="button" size="sm" variant="destructive" :disabled="deletingImage === img.id" @click="deleteStudyImage(img)">
                        <Loader2 v-if="deletingImage === img.id" class="h-3.5 w-3.5 animate-spin" />
                        <Trash2 v-else class="h-3.5 w-3.5" />
                        Eliminar
                      </Button>
                    </span>
                  </div>
                  <p v-if="img.pacs_url" class="break-all text-xs text-muted-foreground">
                    <strong>Enlace PACS:</strong> {{ img.pacs_url }}
                  </p>
                  <div v-else-if="img.urls?.length" class="grid grid-cols-3 gap-2 sm:grid-cols-4 md:grid-cols-6">
                    <a v-for="(u, i) in img.urls" :key="i" :href="u" target="_blank" class="block overflow-hidden rounded border border-border bg-black">
                      <img :src="u" class="h-24 w-full object-contain" loading="lazy" alt="Corte DICOM" />
                    </a>
                  </div>
                  <p v-else class="text-xs text-muted-foreground">
                    Estudio DICOM cargado. Ábrelo con <strong>"Ver en visor"</strong> (OHIF).
                  </p>

                  <!-- Estado del Apoyo IA por imagen (no bloqueante, persistido) -->
                  <template v-if="!img.pacs_url">
                    <div v-if="statusAnalysisFor(img.id)" class="flex items-start gap-2 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-800 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-200">
                      <Loader2 class="mt-0.5 h-3.5 w-3.5 shrink-0 animate-spin" />
                      <span><strong>Análisis IA en proceso.</strong> Puedes seguir trabajando o cerrar esta pestaña; el análisis continúa y te avisaremos al terminar. MedGemma puede tardar <strong>2–5 min</strong> en arrancar (escala desde cero).</span>
                    </div>
                    <div v-else-if="readyAnalysisFor(img.id)" class="space-y-2 rounded-md border border-emerald-300 bg-emerald-50 px-3 py-2 dark:border-emerald-900 dark:bg-emerald-950/30">
                      <div class="flex items-center justify-between gap-2">
                        <span class="flex items-center gap-1.5 text-xs font-semibold text-emerald-700 dark:text-emerald-300">
                          <CheckCircle2 class="h-3.5 w-3.5" /> Diagnóstico IA listo (borrador)
                        </span>
                        <Button type="button" size="sm" variant="primary" @click="insertAnalysisText(readyAnalysisFor(img.id).result_text)">
                          <FileEdit class="h-3.5 w-3.5" /> Insertar en el diagnóstico
                        </Button>
                      </div>
                      <p class="max-h-48 overflow-auto whitespace-pre-wrap text-xs text-foreground">{{ readyAnalysisFor(img.id).result_text }}</p>
                    </div>
                  </template>
                </div>
              </div>
            </TabsContent>

            <!-- Pestaña: Insumos consumidos -->
            <TabsContent value="materiales">
              <h3 class="mb-4 text-sm font-semibold text-foreground">Insumos y Consumibles Utilizados</h3>

              <!-- Estado del consumo (19-oct): abierto con avance / cerrado al terminar. -->
              <div v-if="materialsClosed" class="mb-4 flex flex-wrap items-center justify-between gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-800">
                <span>Procedimiento terminado: consumo cerrado el {{ formatDate(selectedStudy.materials_closed_at) }}. El inventario ya se descontó.</span>
                <Button v-if="!reopenOpen" type="button" variant="secondary" size="sm" @click="reopenOpen = true">Reabrir consumo</Button>
                <div v-else class="flex w-full flex-wrap items-center gap-2">
                  <Input v-model="reopenReason" class="min-w-0 flex-1" maxlength="255" placeholder="¿Por qué se reabre? (queda en bitácora)" />
                  <Button type="button" size="sm" :disabled="reopenReason.trim().length < 3" @click="reopenMaterials">Reabrir</Button>
                  <Button type="button" variant="ghost" size="sm" @click="reopenOpen = false">Cancelar</Button>
                </div>
              </div>
              <p v-else-if="selectedStudy?.materials_draft?.length" class="mb-4 rounded-md border border-sky-200 bg-sky-50 px-3 py-2 text-xs text-sky-800">
                Hay un avance guardado. Todavía no se descuenta del inventario: se descuenta al marcar «Procedimiento terminado».
              </p>

              <!-- Charolas (19-oct): se liga la charola completa; sus consumibles entran como renglones editables. -->
              <div class="mb-6 rounded-md border border-border p-3">
                <p class="mb-2 text-xs font-medium uppercase tracking-wide text-muted-foreground">Charolas</p>
                <div v-if="studyTrays.length" class="mb-2 flex flex-wrap gap-2">
                  <span v-for="t in studyTrays" :key="t.id" class="inline-flex items-center gap-2 rounded-md border border-border bg-muted/40 px-2 py-1 text-xs">
                    <strong class="font-mono">{{ t.code }}</strong> {{ t.name }}
                    <span class="text-muted-foreground">{{ t.pivot?.sterilization_load_id ? `· carga #${t.pivot.sterilization_load_id}` : '· sin carga registrada' }}</span>
                    <button v-if="!materialsClosed" type="button" class="text-muted-foreground hover:text-rose-600" title="Quitar charola" @click="detachTray(t)">✕</button>
                  </span>
                </div>
                <div v-if="!materialsClosed" class="flex flex-wrap items-center gap-2">
                  <Select v-model="trayToAdd" class="w-72">
                    <option :value="null">{{ availableTrays.length ? 'Elegir charola estéril…' : 'No hay charolas disponibles' }}</option>
                    <option v-for="t in availableTrays" :key="t.id" :value="t.id">{{ t.code }} · {{ t.name }} ({{ t.consumibles.length }} consumibles)</option>
                  </Select>
                  <Button type="button" variant="secondary" size="sm" :disabled="!trayToAdd" @click="attachTray"><Plus class="h-4 w-4" /> Agregar charola</Button>
                </div>
              </div>

              <div v-if="!materialsClosed" class="mb-6 grid grid-cols-1 gap-3 sm:grid-cols-12">
                <div class="space-y-1.5 sm:col-span-6">
                  <label class="text-xs font-medium text-muted-foreground">Insumo / Material</label>
                  <MaterialPicker v-model="materialForm.material_id" :materials="materials" />
                </div>
                <div class="space-y-1.5 sm:col-span-3">
                  <label class="text-xs font-medium text-muted-foreground">Cantidad</label>
                  <Input v-model.number="materialForm.quantity" type="number" class="font-mono tabular-nums" />
                </div>
                <div class="flex items-end sm:col-span-3">
                  <Button type="button" variant="secondary" class="w-full" @click="addMaterial">
                    <Plus class="h-4 w-4" />
                    Agregar
                  </Button>
                </div>
              </div>

              <!-- Tabla de insumos seleccionados -->
              <div class="overflow-hidden rounded-md border border-border">
                <table class="w-full">
                  <thead>
                    <tr class="border-b border-border bg-muted/50">
                      <th class="px-3 py-2 text-left text-xs font-medium uppercase tracking-wide text-[var(--text-subtle)]">Insumo</th>
                      <th class="px-3 py-2 text-center text-xs font-medium uppercase tracking-wide text-[var(--text-subtle)]">Cantidad</th>
                      <th class="px-3 py-2 text-right text-xs font-medium uppercase tracking-wide text-[var(--text-subtle)]">Acción</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr
                      v-for="(mat, idx) in selectedMaterials"
                      :key="idx"
                      class="border-b border-border last:border-0"
                    >
                      <td class="px-3 py-2 text-sm text-foreground">{{ mat.name }}</td>
                      <td class="px-3 py-2 text-center">
                        <!-- Editable en el renglón (19-oct): antes había que borrar y volver a agregar. -->
                        <Input v-model.number="mat.quantity" type="number" min="0" step="1" :disabled="materialsClosed"
                               class="mx-auto h-8 w-24 text-center font-mono tabular-nums" />
                      </td>
                      <td class="px-3 py-2 text-right">
                        <Button v-if="!materialsClosed" type="button" variant="ghost" size="icon" class="ml-auto" @click="removeMaterial(idx)">
                          <Trash2 class="h-4 w-4 text-[var(--danger)]" />
                        </Button>
                      </td>
                    </tr>
                    <tr v-if="selectedMaterials.length === 0">
                      <td colspan="3" class="px-3 py-6 text-center text-sm text-[var(--text-subtle)]">
                        No se han cargado insumos a este procedimiento.
                      </td>
                    </tr>
                  </tbody>
                </table>
              </div>
              <div v-if="materialsError" class="mt-3 flex items-start gap-2 rounded-md border border-[var(--danger)] bg-[var(--danger)]/10 px-3 py-2">
                <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0 text-[var(--danger)]" />
                <div class="text-sm text-foreground">
                  <p class="font-medium text-[var(--danger)]">No se guardó el consumo.</p>
                  <p class="mt-0.5">{{ materialsError }}</p>
                </div>
              </div>
              <div class="mt-3 flex items-center justify-between">
                <p class="text-xs text-muted-foreground">«Guardar avance» no descuenta. «Procedimiento terminado» descuenta lo usado de la unidad (queda en bitácora de inventario).</p>
                <Button v-if="!materialsClosed" type="button" :disabled="materialsSaving" @click="saveChoice = true">
                  <Save class="h-4 w-4" /> {{ materialsSaving ? 'Guardando…' : 'Guardar consumo' }}
                </Button>
              </div>
              <!-- La pregunta al guardar -->
              <div v-if="saveChoice" class="mt-3 space-y-3 rounded-md border border-primary/40 bg-primary/5 p-4">
                <p class="text-sm font-medium text-foreground">¿Cómo quieres guardar?</p>
                <div class="grid gap-2 sm:grid-cols-2">
                  <button type="button" class="rounded-md border border-border bg-card p-3 text-left hover:border-primary" @click="saveMaterials('avance')">
                    <span class="block text-sm font-semibold text-foreground">Guardar avance</span>
                    <span class="block text-xs text-muted-foreground">El procedimiento sigue. No se descuenta nada todavía; puedes seguir ajustando cantidades.</span>
                  </button>
                  <button type="button" class="rounded-md border border-border bg-card p-3 text-left hover:border-primary" @click="saveMaterials('terminado')">
                    <span class="block text-sm font-semibold text-foreground">Procedimiento terminado</span>
                    <span class="block text-xs text-muted-foreground">Se descuenta del inventario lo realmente usado, se carga a la cuenta y las charolas pasan a esterilizar.</span>
                  </button>
                </div>
                <Button type="button" variant="ghost" size="sm" @click="saveChoice = false">Cancelar</Button>
              </div>
            </TabsContent>

            <!-- Antes «Datos de Solicitud». Los dos recuadros de referencia (expediente del
                 paciente / información médica) SE ELIMINARON: eran redundantes y se consultan
                 mientras se captura en otra pestaña, así que subieron a la CABECERA del panel
                 (ODT 22-ago-2026). La hoja de datos membretada NO se pierde: sigue en el menú
                 Imprimir como «Hoja de datos del procedimiento» (slug `solicitud`).
                 La llave de permiso `proc.solicitud` NO se renombra: vive en la matriz de
                 permisos de producción y renombrarla apagaría la pestaña a los roles que hoy
                 la tienen. Solo cambia el rótulo. -->
            <TabsContent value="solicitud">
              <div class="grid grid-cols-1 gap-4">
                <!-- Plan de seguimiento postoperatorio (controles + NPS) -->
                <div class="rounded-lg border border-border p-4">
                  <div class="mb-3 flex items-center justify-between">
                    <h4 class="text-sm font-semibold text-foreground">Plan de seguimiento postoperatorio</h4>
                    <Button v-if="!followups.length" variant="secondary" size="sm" @click="generateFollowups">
                      <Plus class="h-3.5 w-3.5" /> Generar plan del servicio
                    </Button>
                  </div>
                  <table v-if="followups.length" class="w-full text-sm">
                    <thead><tr class="border-b border-border text-left text-xs text-muted-foreground">
                      <th class="py-1.5">Control</th><th>Fecha</th><th>Estado</th><th>NPS</th><th></th>
                    </tr></thead>
                    <tbody>
                      <tr v-for="f in followups" :key="f.id" class="border-b border-border/60">
                        <td class="py-2 text-foreground">{{ f.label }}<div v-if="f.feedback" class="text-xs italic text-muted-foreground">“{{ f.feedback }}”</div></td>
                        <td class="font-mono text-xs tabular-nums">{{ (f.due_date || '').slice(0, 10) }}</td>
                        <td>
                          <Badge v-if="f.done_at" tone="emerald">Realizado</Badge>
                          <Badge v-else-if="(f.due_date || '').slice(0, 10) < today" tone="rose">Vencido</Badge>
                          <Badge v-else tone="amber">Programado</Badge>
                        </td>
                        <td class="font-mono tabular-nums">{{ f.score ?? '—' }}</td>
                        <td class="text-right whitespace-nowrap">
                          <template v-if="!f.done_at">
                            <Select v-model.number="followupDraft[f.id]" class="mr-1 inline-block w-20 align-middle" title="NPS 0-10 (opcional)">
                              <option :value="undefined">NPS…</option>
                              <option v-for="n in 11" :key="n" :value="n - 1">{{ n - 1 }}</option>
                            </Select>
                            <Button variant="ghost" size="sm" class="text-xs" @click="completeFollowup(f)">Registrar</Button>
                          </template>
                          <Button variant="ghost" size="icon" class="h-7 w-7 text-destructive" @click="deleteFollowup(f.id)"><Trash2 class="h-3.5 w-3.5" /></Button>
                        </td>
                      </tr>
                    </tbody>
                  </table>
                  <p v-else class="text-xs text-muted-foreground">
                    Sin controles programados. El plan se define por servicio en Catálogos y se genera aquí con un clic
                    (ej. llamada 24 h, retiro de puntos día 7, control 1/3/6/12 meses con fotos).
                  </p>
                </div>
              </div>
            </TabsContent>

            <!-- Pestaña: Anestesia (NOM-006: pre / trans / post + Aldrete) -->
            <TabsContent value="anestesia">
              <div v-if="anesthesiaFinalized" class="mb-3 flex items-center gap-2 rounded-md border border-border bg-muted/40 px-3 py-2 text-xs text-muted-foreground">
                <Lock class="h-3.5 w-3.5" /> Registro finalizado: inmutable (NOM-006/NOM-004).
              </div>
              <div v-if="!anesthesiaFinalized" class="mb-3 flex justify-end">
                <SmartDictateButton
                  :fields="ANESTHESIA_DICTATION_FIELDS"
                  :context="`Valoración anestésica. ${dictationPatientCtx}`"
                  @apply="(vals) => applyDictationToStructured(anesthesiaForm, vals)"
                />
              </div>
              <div class="grid grid-cols-1 gap-5 lg:grid-cols-2">
                <!-- Valoración pre-anestésica -->
                <div class="space-y-3 rounded-md border border-border p-4">
                  <h4 class="text-sm font-semibold text-foreground">Valoración pre-anestésica</h4>
                  <div class="grid grid-cols-3 gap-3">
                    <div class="space-y-1">
                      <label class="text-xs font-medium text-muted-foreground">ASA</label>
                      <Select v-model="anesthesiaForm.asa" :disabled="anesthesiaFinalized">
                        <option value="">—</option>
                        <option v-for="v in ['I','II','III','IV','V','VI']" :key="v" :value="v">{{ v }}</option>
                      </Select>
                      <!-- Si el ASA registrado difiere del que se planeó al programar,
                           se dice. Un cambio entre la programación y el quirófano es información
                           clínica, no un error de captura que haya que esconder. -->
                      <p v-if="asaDifiere" class="text-[11px] text-amber-700">
                        Planeado al programar: <strong>{{ asaPlaneado }}</strong>
                      </p>
                      <p v-else-if="asaPlaneado" class="text-[11px] text-muted-foreground">
                        Planeado al programar: {{ asaPlaneado }}
                      </p>
                    </div>
                    <div class="space-y-1">
                      <label class="text-xs font-medium text-muted-foreground">Mallampati</label>
                      <Select v-model="anesthesiaForm.mallampati" :disabled="anesthesiaFinalized">
                        <option value="">—</option>
                        <option v-for="v in ['I','II','III','IV']" :key="v" :value="v">{{ v }}</option>
                      </Select>
                    </div>
                    <div class="space-y-1">
                      <label class="text-xs font-medium text-muted-foreground">Ayuno (hrs)</label>
                      <Input v-model.number="anesthesiaForm.fasting_hours" type="number" step="0.5" min="0" :disabled="anesthesiaFinalized" class="font-mono tabular-nums" />
                    </div>
                    <div class="space-y-1">
                      <label class="text-xs font-medium text-muted-foreground">Caprini (riesgo TVP)</label>
                      <Input v-model.number="anesthesiaForm.caprini_score" type="number" min="0" max="40" :disabled="anesthesiaFinalized" class="font-mono tabular-nums" />
                      <p v-if="capriniAdvice" class="text-[11px]" :class="anesthesiaForm.caprini_score >= 7 ? 'text-rose-600' : 'text-amber-600'">{{ capriniAdvice }}</p>
                    </div>
                  </div>
                  <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div class="space-y-1">
                      <label class="text-xs font-medium text-muted-foreground">Técnica anestésica (NOM-006)</label>
                      <Select v-model="anesthesiaForm.technique" :disabled="anesthesiaFinalized">
                        <option value="">—</option>
                        <option v-for="(label, val) in anesthesiaTechniques" :key="val" :value="val">{{ label }}</option>
                      </Select>
                    </div>
                    <div class="space-y-1">
                      <label class="text-xs font-medium text-muted-foreground">Medicación preanestésica</label>
                      <Input v-model="anesthesiaForm.premedication" :disabled="anesthesiaFinalized" placeholder="ej. Midazolam 2 mg IV" />
                    </div>
                  </div>
                  <div class="space-y-1">
                    <label class="text-xs font-medium text-muted-foreground">Riesgos y plan anestésico</label>
                    <Textarea v-model="anesthesiaForm.pre_assessment" rows="4" :disabled="anesthesiaFinalized" />
                  </div>
                  <div class="grid grid-cols-3 gap-3">
                    <div class="space-y-1">
                      <label class="text-xs font-medium text-muted-foreground">Líquidos (ml)</label>
                      <Input v-model.number="anesthesiaForm.fluids_ml" type="number" min="0" :disabled="anesthesiaFinalized" class="font-mono tabular-nums" />
                    </div>
                    <div class="space-y-1">
                      <label class="text-xs font-medium text-muted-foreground">Sangrado (ml)</label>
                      <Input v-model.number="anesthesiaForm.blood_loss_ml" type="number" min="0" :disabled="anesthesiaFinalized" class="font-mono tabular-nums" />
                    </div>
                    <div class="space-y-1">
                      <label class="text-xs font-medium text-muted-foreground">Uresis (ml)</label>
                      <Input v-model.number="anesthesiaForm.urine_ml" type="number" min="0" :disabled="anesthesiaFinalized" class="font-mono tabular-nums" />
                    </div>
                  </div>
                  <div class="space-y-1">
                    <label class="text-xs font-medium text-muted-foreground">Notas post-anestésicas</label>
                    <Textarea v-model="anesthesiaForm.post_notes" rows="3" :disabled="anesthesiaFinalized" />
                  </div>
                  <div class="space-y-1">
                    <label class="text-xs font-medium text-muted-foreground">Complicaciones postanestésicas</label>
                    <Textarea v-model="anesthesiaForm.complications" rows="2" :disabled="anesthesiaFinalized" placeholder="Sin complicaciones / describir…" />
                  </div>
                </div>

                <!-- Recuperación: escala de Aldrete. La serie por intervalos vive en la tarjeta
                     «Recuperación (UCPA)»; el Aldrete único solo se muestra en registros anteriores. -->
                <div class="space-y-3 rounded-md border border-border p-4">
                  <template v-if="aldreteTotal !== null">
                  <h4 class="text-sm font-semibold text-foreground">Escala de Aldrete (registro anterior)</h4>
                  <div v-for="(label, key) in aldreteRubros" :key="key" class="flex items-center justify-between gap-3">
                    <span class="text-sm text-foreground">{{ label }}</span>
                    <Select v-model.number="anesthesiaForm.aldrete[key]" class="w-20" :disabled="anesthesiaFinalized">
                      <option :value="null">—</option>
                      <option :value="0">0</option>
                      <option :value="1">1</option>
                      <option :value="2">2</option>
                    </Select>
                  </div>
                  <div class="flex items-center justify-between border-t border-border pt-3">
                    <span class="text-sm font-semibold text-foreground">Total</span>
                    <span class="flex items-center gap-2">
                      <span class="font-mono text-2xl font-semibold tabular-nums" :class="aldreteTotal >= (recoveryCatalog.min_score ?? 8) ? 'text-emerald-600' : 'text-amber-600'">{{ aldreteTotal ?? '—' }}</span>
                      <Badge v-if="aldreteTotal !== null" :tone="aldreteTotal >= (recoveryCatalog.min_score ?? 8) ? 'emerald' : 'amber'">
                        {{ aldreteTotal >= (recoveryCatalog.min_score ?? 8) ? 'Apto para egreso' : 'En recuperación' }}
                      </Badge>
                    </span>
                  </div>
                  <p class="text-xs text-muted-foreground">Captura anterior a la serie por intervalos. El total lo recalcula el servidor.</p>
                  </template>

                  <h4 class="text-sm font-semibold text-foreground" :class="aldreteTotal !== null ? 'border-t border-border pt-3' : ''">PADSS · Alta a domicilio</h4>
                  <div v-for="(label, key) in padssRubros" :key="key" class="flex items-center justify-between gap-3">
                    <span class="text-sm text-foreground">{{ label }}</span>
                    <Select v-model.number="anesthesiaForm.padss[key]" class="w-20" :disabled="anesthesiaFinalized">
                      <option :value="null">—</option>
                      <option :value="0">0</option>
                      <option :value="1">1</option>
                      <option :value="2">2</option>
                    </Select>
                  </div>
                  <div class="flex items-center justify-between border-t border-border pt-3">
                    <span class="text-sm font-semibold text-foreground">Total PADSS</span>
                    <span class="flex items-center gap-2">
                      <span class="font-mono text-2xl font-semibold tabular-nums" :class="padssTotal >= 9 ? 'text-emerald-600' : 'text-amber-600'">{{ padssTotal ?? '—' }}</span>
                      <Badge v-if="padssTotal !== null" :tone="padssTotal >= 9 && !padssHasZero ? 'emerald' : 'amber'">
                        {{ padssTotal >= 9 && !padssHasZero ? 'Apta para alta a domicilio' : 'Aún no' }}
                      </Badge>
                    </span>
                  </div>
                  <p class="text-xs text-muted-foreground">PADSS ≥ 9 y ningún rubro en 0 = lista para irse a casa (ambulatoria). El total lo recalcula el servidor.</p>
                </div>

                <!-- Eventos transanestésicos sueltos (captura anterior a la rejilla de 5 min):
                     solo se muestran en registros que los tienen. -->
                <div v-if="anesthesiaForm.trans_events?.length" class="space-y-2 rounded-md border border-border p-4 lg:col-span-2">
                  <h4 class="text-sm font-semibold text-foreground">Eventos transanestésicos (registro anterior)</h4>
                  <div v-if="!anesthesiaFinalized" class="grid grid-cols-2 gap-2 sm:grid-cols-8">
                    <Input v-model="transDraft.t" placeholder="Hora *" class="font-mono tabular-nums" />
                    <Input v-model="transDraft.ta" placeholder="TA" class="font-mono tabular-nums" />
                    <Input v-model.number="transDraft.fc" type="number" placeholder="FC" class="font-mono tabular-nums" />
                    <Input v-model.number="transDraft.spo2" type="number" placeholder="SpO₂" class="font-mono tabular-nums" />
                    <Input v-model="transDraft.farmaco" placeholder="Fármaco" class="sm:col-span-2" />
                    <Input v-model="transDraft.dosis" placeholder="Dosis" />
                    <Button type="button" variant="secondary" @click="addTransEvent">+</Button>
                  </div>
                  <table v-if="anesthesiaForm.trans_events?.length" class="w-full text-sm">
                    <thead><tr class="border-b border-border text-left text-xs uppercase text-muted-foreground">
                      <th class="py-1">Hora</th><th>TA</th><th>FC</th><th>SpO₂</th><th>Fármaco</th><th>Dosis</th><th></th>
                    </tr></thead>
                    <tbody>
                      <tr v-for="(ev, i) in anesthesiaForm.trans_events" :key="i" class="border-b border-border/60">
                        <td class="py-1 font-mono tabular-nums">{{ ev.t }}</td>
                        <td class="font-mono tabular-nums">{{ ev.ta }}</td>
                        <td class="font-mono tabular-nums">{{ ev.fc }}</td>
                        <td class="font-mono tabular-nums">{{ ev.spo2 }}</td>
                        <td>{{ ev.farmaco }}</td>
                        <td>{{ ev.dosis }}</td>
                        <td class="text-right">
                          <button v-if="!anesthesiaFinalized" type="button" class="text-muted-foreground hover:text-rose-600" @click="removeTransEvent(i)">✕</button>
                        </td>
                      </tr>
                    </tbody>
                  </table>
                  <p v-else class="text-xs text-muted-foreground">Sin eventos registrados. Se guardan junto con el registro de anestesia.</p>
                </div>
              </div>

              <!-- F3b · Formatos de la clínica (NOM-006): valoración p.10 y hoja trans-operatoria p.19.
                   Se guardan con los botones de abajo, junto con el resto del registro. -->
              <details open class="mt-5 rounded-md border border-border p-4">
                <summary class="cursor-pointer text-sm font-semibold text-foreground">Valoración pre-anestésica (formato de la clínica)</summary>
                <PreAnesthesiaForm class="mt-3" :form="anesthesiaForm" :catalog="anesthesiaCatalog" :study="selectedStudy" :disabled="anesthesiaFinalized" />
              </details>
              <details open class="mt-3 rounded-md border border-border p-4">
                <summary class="cursor-pointer text-sm font-semibold text-foreground">Hoja de anestesia trans-operatoria</summary>
                <TransAnesthesiaForm class="mt-3" :form="anesthesiaForm" :catalog="anesthesiaCatalog" :disabled="anesthesiaFinalized" />
              </details>

              <div v-if="!anesthesiaFinalized" class="mt-4 flex gap-3">
                <Button type="button" :disabled="anesthesiaSaving" @click="saveAnesthesia(false)">
                  <Save class="h-4 w-4" /> {{ anesthesiaSaving ? 'Guardando…' : 'Guardar registro' }}
                </Button>
                <Button type="button" variant="secondary" :disabled="anesthesiaSaving" @click="saveAnesthesia(true)">
                  <Lock class="h-4 w-4" /> Guardar y finalizar
                </Button>
              </div>

              <!-- Recuperación (UCPA): registro propio, con su firma por nota y su egreso. -->
              <div class="mt-6 rounded-md border border-border p-4">
                <h4 class="mb-3 text-sm font-semibold text-foreground">Recuperación post-anestésica (UCPA)</h4>
                <RecoveryPanel :study="selectedStudy" :catalog="recoveryCatalog" @refresh="refreshSelected" />
              </div>
            </TabsContent>

            <!-- Pestaña: Checklist de cirugía segura (OMS / AESP) -->
            <TabsContent value="checklist">
              <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <div v-for="(phase, phaseKey) in checklistPhases" :key="phaseKey" class="rounded-md border border-border p-4">
                  <h4 class="mb-3 text-sm font-semibold text-foreground">{{ phase.title }}</h4>
                  <div
                    v-for="(label, itemKey) in checklistItems[phaseKey]"
                    :key="itemKey"
                    class="mb-3 text-sm text-foreground"
                  >
                    <p class="mb-1">{{ label }}</p>
                    <div class="flex items-center gap-1">
                      <button
                        v-for="(alabel, aval) in checklistAnswers" :key="aval" type="button"
                        class="rounded-md border px-2 py-0.5 text-xs font-medium transition-colors"
                        :class="checklistAnswer(phaseKey, itemKey) === aval
                          ? (aval === 'no' ? 'border-rose-300 bg-rose-50 text-rose-700' : 'border-emerald-300 bg-emerald-50 text-emerald-700')
                          : 'border-border text-muted-foreground hover:bg-muted/40'"
                        @click="toggleChecklist(phaseKey, itemKey, aval)"
                      >{{ alabel }}</button>
                      <span v-if="checklistGuardando(phaseKey, itemKey)" class="ml-1 text-[11px] text-muted-foreground">guardando…</span>
                      <span v-else-if="checklistAnswer(phaseKey, itemKey) && checkMeta(phaseKey, itemKey)?.at" class="ml-1 text-[11px] text-muted-foreground">
                        {{ checkMeta(phaseKey, itemKey).by }} · {{ new Date(checkMeta(phaseKey, itemKey).at).toLocaleTimeString('es-MX', { hour: '2-digit', minute: '2-digit' }) }}
                      </span>
                    </div>
                    <!-- Constancia de las correcciones (NOM-004). Antes desaparecían. -->
                    <div v-for="(previo, i) in checkHistoria(phaseKey, itemKey)" :key="i"
                         class="mt-1 text-[11px] text-amber-700">
                      Antes: {{ checklistAnswers[previo.answer] || '—' }}
                      <template v-if="previo.by"> · {{ previo.by }}</template>
                      <template v-if="previo.at"> · {{ new Date(previo.at).toLocaleTimeString('es-MX', { hour: '2-digit', minute: '2-digit' }) }}</template>
                    </div>
                  </div>
                </div>
              </div>
              <!-- HARD-STOP NOM-004/OMS: alarma de oblitos si el conteo (Fase 3) no cuadra -->
              <div v-if="selectedStudy.surgery?.incision_at && !isChecked('sign_out', 'conteo')" class="mt-3 flex items-center gap-2 rounded-md border-2 border-rose-300 bg-rose-50 px-3 py-2 text-sm font-medium text-rose-700">
                <AlertTriangle class="h-4 w-4" /> ALARMA: el conteo de gasas, compresas e instrumental NO está validado. No concluir la cirugía hasta que cuadre (prevención de oblitos).
              </div>
              <div v-if="selectedStudy.surgical_checklist?.completed_at" class="mt-3 flex items-center gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-700">
                <CheckCircle2 class="h-4 w-4" /> Checklist completo ·
                <span class="font-mono tabular-nums">{{ formatDate(selectedStudy.surgical_checklist.completed_at) }}</span>
              </div>
            </TabsContent>

            <!-- Pestaña: Consentimientos informados (NOM-004 §10) -->
            <TabsContent value="consentimientos">
              <div class="grid grid-cols-1 gap-5 lg:grid-cols-2">
                <div class="space-y-2">
                  <div class="flex flex-wrap items-center justify-between gap-2">
                    <h4 class="text-sm font-semibold text-foreground">Consentimientos del procedimiento</h4>
                    <!-- El consentimiento SALIÓ del menú Imprimir (22-ago-2026: «en el menú no
                         pongas los consentimientos porque sería un menú muy extenso»). Se imprime
                         desde aquí, que es donde se elige plantilla y se registra la firma. -->
                    <Button type="button" variant="secondary" size="sm" @click="openPrint('consentimiento')">
                      <Printer class="h-3.5 w-3.5" /> Imprimir consentimientos
                    </Button>
                  </div>
                  <div
                    v-for="c in selectedStudy.consent_forms"
                    :key="c.id"
                    class="rounded-md border border-border bg-card p-3"
                  >
                    <div class="flex items-center justify-between gap-2">
                      <span class="text-sm font-medium text-foreground">{{ consentTypes[c.type] ?? c.type }}</span>
                      <Badge v-if="c.signed_at" tone="emerald" class="gap-1"><CheckCircle2 class="h-3 w-3" /> Firmado</Badge>
                      <Badge v-else tone="amber">Pendiente de firma</Badge>
                    </div>
                    <p class="mt-1 text-xs text-muted-foreground" style="max-height: 3rem; overflow: hidden;">{{ c.content }}</p>
                    <div class="mt-2 flex items-center justify-between border-t border-border/60 pt-2 text-xs text-muted-foreground">
                      <span v-if="c.signed_at" class="font-mono tabular-nums">
                        {{ formatDate(c.signed_at) }}<span v-if="c.witness"> · testigos: {{ c.witness }}</span><span v-if="c.witness2">, {{ c.witness2 }}</span>
                      </span>
                      <span v-else></span>
                      <button v-if="!c.signed_at" type="button" class="font-medium text-primary hover:underline" @click="signConsent(c)">
                        Marcar firmado
                      </button>
                    </div>
                  </div>
                  <p v-if="!selectedStudy.consent_forms?.length" class="py-4 text-center text-xs text-muted-foreground">
                    Sin consentimientos generados para este procedimiento.
                  </p>
                </div>

                <div class="space-y-3 rounded-md border border-border p-4">
                  <div class="flex items-center justify-between gap-2">
                    <h4 class="text-sm font-semibold text-foreground">Generar consentimiento</h4>
                    <SmartDictateButton
                      :fields="[{ key: 'content', label: 'Texto del consentimiento informado', type: 'textarea' }]"
                      :context="`Consentimiento informado (${consentTypes[consentForm.type] ?? consentForm.type}). ${dictationPatientCtx}`"
                      @apply="(vals) => { if (vals.content) consentForm.content = vals.content; }"
                    />
                  </div>
                  <Select v-model="consentForm.type">
                    <option v-for="(label, type) in consentTypes" :key="type" :value="type">{{ label }}</option>
                  </Select>
                  <Textarea v-model="consentForm.content" rows="8" placeholder="Texto del consentimiento informado (riesgos específicos del procedimiento, alternativas, autorización)…" />
                  <p v-if="consentTemplates[consentForm.type]" class="text-xs text-muted-foreground">
                    Texto precargado de la plantilla de la clínica (Doc. Legales). Se copia al generar: cambiar la plantilla después no altera este consentimiento.
                  </p>
                  <!-- Campos del formato «procedimientos invasivos y/o intervenciones quirúrgicas» de la clínica. -->
                  <div v-if="consentForm.type === 'procedimiento'" class="space-y-2 rounded-md border border-border/60 p-3">
                    <div class="space-y-1.5">
                      <Label class="text-xs">Yo (nombre de quien otorga el consentimiento)</Label>
                      <Input v-model="consentForm.details.granted_by" />
                    </div>
                    <div class="flex flex-wrap items-center gap-4 text-sm">
                      <span class="text-xs text-muted-foreground">Procedimiento:</span>
                      <label v-for="(label, key) in { electiva: 'Electiva', urgente: 'Urgente' }" :key="key" class="flex items-center gap-1.5">
                        <input v-model="consentForm.details.urgency" type="radio" :value="key" class="cr-check" /> {{ label }}
                      </label>
                    </div>
                    <div class="space-y-1.5">
                      <Label class="text-xs">Diagnóstico previo</Label>
                      <Input v-model="consentForm.details.previous_diagnosis" />
                    </div>
                    <div class="space-y-1.5">
                      <Label class="text-xs">Procedimiento proyectado</Label>
                      <Input v-model="consentForm.details.planned_procedure" />
                    </div>
                    <div class="space-y-1.5">
                      <Label class="text-xs">Riesgos más frecuentes (del procedimiento y de las condiciones del paciente)</Label>
                      <Textarea v-model="consentForm.details.risks" rows="2" />
                    </div>
                    <div class="space-y-1.5">
                      <Label class="text-xs">Beneficios</Label>
                      <Textarea v-model="consentForm.details.benefits" rows="2" />
                    </div>
                    <div class="space-y-1.5">
                      <Label class="text-xs">Alternativas</Label>
                      <Textarea v-model="consentForm.details.alternatives" rows="2" />
                    </div>
                  </div>
                  <Button type="button" :disabled="!consentForm.content || consentSaving" @click="saveConsent">
                    <FileSignature class="h-4 w-4" /> {{ consentSaving ? 'Generando…' : 'Generar (pendiente de firma)' }}
                  </Button>
                  <p class="text-xs text-muted-foreground">
                    En fotografía clínica: el consentimiento de uso en expediente es distinto al de uso publicitario.
                  </p>
                </div>
              </div>
            </TabsContent>

            <!-- Pestaña: Nota quirúrgica ESTRUCTURADA (patrón Exclie + NOM-004 §8.8) -->
            <TabsContent value="notasqx">
              <div v-if="!canWriteNotes" class="rounded-md border border-border p-6 text-center text-sm text-muted-foreground">
                La nota quirúrgica solo puede ser escrita por el personal médico.
              </div>
              <div v-else class="space-y-4">
                <div class="flex items-center justify-between">
                  <div v-if="surgicalFinalized" class="flex items-center gap-2 rounded-md border border-border bg-muted/40 px-3 py-2 text-xs text-muted-foreground">
                    <Lock class="h-3.5 w-3.5" /> Nota finalizada: inmutable (NOM-004).
                    <span v-if="selectedStudy.surgical_note?.author">· {{ selectedStudy.surgical_note.author.name }}</span>
                  </div>
                  <span v-else></span>
                  <div class="flex items-center gap-2">
                    <SmartDictateButton
                      v-if="!surgicalFinalized"
                      :fields="SURGICAL_DICTATION_FIELDS"
                      :context="`Nota quirúrgica postoperatoria. ${dictationPatientCtx}`"
                      @apply="(vals) => applyDictationToStructured(surgicalForm, vals)"
                    />
                    <span v-if="qxDraft.lastSavedAt.value" class="text-[11px] text-muted-foreground">
                      Autoguardado {{ qxDraft.lastSavedAt.value.toLocaleTimeString('es-MX', { hour: '2-digit', minute: '2-digit' }) }}
                    </span>
                  </div>
                </div>

                <div
                  v-if="qxDraft.restoreAvailable.value"
                  class="flex items-center justify-between gap-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-700"
                >
                  <span class="flex items-center gap-1.5"><History class="h-3.5 w-3.5" /> Hay una nota quirúrgica sin guardar.</span>
                  <span class="flex gap-2">
                    <button type="button" class="font-medium underline" @click="qxDraft.restore()">Recuperar</button>
                    <button type="button" class="text-amber-600/80" @click="qxDraft.discard()">Descartar</button>
                  </span>
                </div>

                <!-- Equipo quirúrgico (catálogos; hereda de la programación de AgendaQX) -->
                <div class="rounded-md border border-border p-4">
                  <div class="mb-3 flex items-center justify-between">
                    <h4 class="text-sm font-semibold text-foreground">Equipo Quirúrgico</h4>
                    <span class="text-[11px] text-muted-foreground">Heredado de AgendaQX · editable si cambió</span>
                  </div>
                  <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                    <div class="space-y-1">
                      <label class="text-xs font-medium text-muted-foreground">Cirujano *</label>
                      <Select v-model="surgicalForm.surgeon_id" :disabled="surgicalFinalized">
                        <option :value="null">—</option>
                        <option v-for="s in surgeonsCat" :key="s.id" :value="s.id">{{ s.name }}</option>
                      </Select>
                    </div>
                    <div class="space-y-1">
                      <label class="text-xs font-medium text-muted-foreground">1er Cirujano ayudante</label>
                      <Select v-model="surgicalForm.assistant_surgeon_id" :disabled="surgicalFinalized">
                        <option :value="null">—</option>
                        <option v-for="s in surgeonsCat" :key="s.id" :value="s.id">{{ s.name }}</option>
                      </Select>
                    </div>
                    <div class="space-y-1">
                      <label class="text-xs font-medium text-muted-foreground">2do Ayudante</label>
                      <Select v-model="surgicalForm.second_assistant_surgeon_id" :disabled="surgicalFinalized">
                        <option :value="null">—</option>
                        <option v-for="s in surgeonsCat" :key="s.id" :value="s.id">{{ s.name }}</option>
                      </Select>
                    </div>
                    <div class="space-y-1">
                      <label class="text-xs font-medium text-muted-foreground">Anestesiólogo</label>
                      <Select v-model="surgicalForm.anesthesiologist_id" :disabled="surgicalFinalized">
                        <option :value="null">—</option>
                        <option v-for="a in anesthesiologistsCat" :key="a.id" :value="a.id">{{ a.name }}</option>
                      </Select>
                    </div>
                    <div class="space-y-1">
                      <label class="text-xs font-medium text-muted-foreground">Instrumentista</label>
                      <Select v-model="surgicalForm.instrumentista_id" :disabled="surgicalFinalized">
                        <option :value="null">—</option>
                        <option v-for="n in nursesCat" :key="n.id" :value="n.id">{{ n.name }}</option>
                      </Select>
                    </div>
                    <div class="space-y-1">
                      <label class="text-xs font-medium text-muted-foreground">Circulante</label>
                      <Select v-model="surgicalForm.circulante_id" :disabled="surgicalFinalized">
                        <option :value="null">—</option>
                        <option v-for="n in nursesCat" :key="n.id" :value="n.id">{{ n.name }}</option>
                      </Select>
                    </div>
                  </div>
                </div>

                <!-- Diagnósticos + operación -->
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                  <div class="space-y-1">
                    <label class="text-xs font-medium text-muted-foreground">Diagnóstico Preoperatorio</label>
                    <Input v-model="surgicalForm.diagnosis_pre_op" :disabled="surgicalFinalized" />
                  </div>
                  <div class="space-y-1">
                    <label class="text-xs font-medium text-muted-foreground">Diagnóstico Postoperatorio</label>
                    <Input v-model="surgicalForm.diagnosis_post_op" :disabled="surgicalFinalized" />
                  </div>
                  <div class="space-y-1">
                    <label class="text-xs font-medium text-muted-foreground">Operación planeada</label>
                    <Input v-model="surgicalForm.operacion_planeada" :disabled="surgicalFinalized" />
                  </div>
                  <div class="space-y-1">
                    <label class="text-xs font-medium text-muted-foreground">Operación realizada</label>
                    <Input v-model="surgicalForm.operacion_realizada" :disabled="surgicalFinalized" />
                  </div>
                </div>

                <!-- Tiempo quirúrgico DERIVADO (incisión → cierre); override solo justificado -->
                <div class="flex flex-wrap items-center gap-3 rounded-md border border-border bg-muted/20 px-4 py-3 text-sm">
                  <span class="text-muted-foreground">Tiempo quirúrgico:</span>
                  <span v-if="derivedSurgeryMinutes !== null" class="font-mono font-semibold tabular-nums text-foreground">{{ derivedSurgeryMinutes }} min</span>
                  <span v-else class="text-xs text-muted-foreground">Se calcula de incisión → cierre del control transoperatorio (faltan timestamps).</span>
                  <span class="ml-auto flex items-center gap-1.5">
                    <label class="text-xs text-muted-foreground">Override (min):</label>
                    <Input v-model.number="surgicalForm.surgery_time" type="number" min="0" :disabled="surgicalFinalized" class="w-24 font-mono tabular-nums" placeholder="—" />
                  </span>
                </div>

                <!-- Hoja Médica Quirúrgica A/B: clasificación de herida, factores de riesgo, tipo de paciente -->
                <div class="rounded-md border border-border p-4">
                  <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                    <div class="space-y-1">
                      <label class="text-xs font-medium text-muted-foreground">Clasificación de la herida</label>
                      <Select v-model="surgicalForm.wound_classification" :disabled="surgicalFinalized">
                        <option :value="null">—</option>
                        <option v-for="(label, k) in woundClassifications" :key="k" :value="k">{{ label }}</option>
                      </Select>
                    </div>
                    <div class="space-y-1">
                      <label class="text-xs font-medium text-muted-foreground">Tipo de paciente</label>
                      <div class="flex h-9 items-center rounded-md border border-border bg-muted/40 px-3 text-sm text-foreground">
                        {{ payerCategoryLabel }}
                      </div>
                    </div>
                    <div class="space-y-1">
                      <label class="text-xs font-medium text-muted-foreground">Atención a factores de riesgo</label>
                      <div class="flex h-9 items-center gap-4">
                        <label class="flex items-center gap-1.5 text-sm text-foreground">
                          <input type="checkbox" v-model="surgicalForm.smoking" :disabled="surgicalFinalized" class="h-4 w-4 rounded border-border text-primary focus-visible:ring-2 focus-visible:ring-ring" />
                          Tabaquismo
                        </label>
                        <label class="flex items-center gap-1.5 text-sm text-foreground">
                          <input type="checkbox" v-model="surgicalForm.alcoholism" :disabled="surgicalFinalized" class="h-4 w-4 rounded border-border text-primary focus-visible:ring-2 focus-visible:ring-ring" />
                          Alcoholismo
                        </label>
                      </div>
                    </div>
                  </div>
                </div>

                <!-- Diagnósticos codificados CIE (catálogo buscable; texto libre permitido) -->
                <div class="rounded-md border border-border p-4">
                  <h4 class="mb-3 text-sm font-semibold text-foreground">Diagnósticos codificados (CIE)</h4>
                  <div class="flex flex-wrap gap-2">
                    <Select v-model="cieKind" class="w-40">
                      <option v-for="(label, k) in diagnosisKinds" :key="k" :value="k">{{ label }}</option>
                    </Select>
                    <div class="relative min-w-64 flex-1">
                      <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                      <Input v-model="cieQuery" class="pl-9" placeholder="Buscar código o nombre (ej. ptosis)…" />
                      <div v-if="cieResults.length" class="absolute z-20 mt-1 w-full overflow-hidden rounded-md border border-border bg-card shadow-[0_8px_24px_rgba(15,23,42,0.12)]">
                        <button
                          v-for="c in cieResults" :key="c.code" type="button"
                          class="flex w-full items-center justify-between px-3 py-1.5 text-left text-sm hover:bg-muted"
                          @click="addDiagnosis(c)"
                        >
                          <span class="text-foreground">{{ c.title }}</span>
                          <span class="font-mono text-xs tabular-nums text-muted-foreground">{{ c.code }}</span>
                        </button>
                      </div>
                    </div>
                    <Button type="button" variant="secondary" :disabled="cieQuery.length < 3" title="Agregar como texto libre (sin código)" @click="addFreeDiagnosis">+ libre</Button>
                  </div>
                  <div v-if="selectedStudy.diagnoses?.length" class="mt-3 flex flex-wrap gap-1.5">
                    <span
                      v-for="d in selectedStudy.diagnoses" :key="d.id"
                      class="inline-flex items-center gap-1.5 rounded-md border border-teal-100 bg-teal-50/60 px-2 py-1 text-xs text-teal-800"
                    >
                      <span v-if="d.cie_code" class="font-mono font-semibold tabular-nums">{{ d.cie_code }}</span>
                      {{ d.cie_title }}
                      <span class="text-teal-600/70">· {{ diagnosisKinds[d.kind] ?? d.kind }}</span>
                      <button type="button" class="text-teal-600 hover:text-rose-600" @click="removeDiagnosis(d)">✕</button>
                    </span>
                  </div>
                  <p v-else class="mt-2 text-xs text-muted-foreground">Sin diagnósticos codificados.</p>
                </div>

                <!-- Hallazgos y descripción -->
                <div class="space-y-1">
                  <label class="text-xs font-medium text-muted-foreground">Hallazgos Quirúrgicos</label>
                  <Textarea v-model="surgicalForm.findings" rows="4" :disabled="surgicalFinalized" />
                </div>
                <div class="space-y-1">
                  <label class="text-xs font-medium text-muted-foreground">Descripción del Procedimiento (técnica)</label>
                  <Textarea v-model="surgicalForm.procedure_description" rows="5" :disabled="surgicalFinalized" />
                </div>

                <!-- Extras NOM-004 §8.4/§8.8 -->
                <div class="rounded-md border border-border p-4">
                  <h4 class="mb-3 text-sm font-semibold text-foreground">Seguridad y patología (NOM-004)</h4>
                  <div class="grid grid-cols-1 gap-3 sm:grid-cols-4">
                    <div class="space-y-1">
                      <label class="text-xs font-medium text-muted-foreground">Conteo de gasas e instrumental</label>
                      <div class="flex h-9 items-center rounded-md border border-border bg-muted/40 px-3 text-sm">
                        <span v-if="checklistConteoOk" class="flex items-center gap-1.5 font-medium text-emerald-600"><CheckCircle2 class="h-3.5 w-3.5" /> Correcto</span>
                        <span v-else class="flex items-center gap-1.5 font-medium text-rose-600"><AlertTriangle class="h-3.5 w-3.5" /> Pendiente / no cuadra</span>
                      </div>
                      <p class="text-[11px] text-muted-foreground">Se toma del checklist (Fase 3 / salida).</p>
                    </div>
                    <div class="space-y-1">
                      <label class="text-xs font-medium text-muted-foreground">Sangrado estimado (ml)</label>
                      <Input v-model.number="surgicalForm.bleeding_ml" type="number" min="0" :disabled="surgicalFinalized" class="font-mono tabular-nums" />
                    </div>
                    <div class="space-y-1">
                      <label class="text-xs font-medium text-muted-foreground">Piezas a patología</label>
                      <Input v-model="surgicalForm.pathology_specimens" :disabled="surgicalFinalized" />
                    </div>
                    <div class="space-y-1">
                      <label class="text-xs font-medium text-muted-foreground">Incidentes / accidentes</label>
                      <Input v-model="surgicalForm.incidents" :disabled="surgicalFinalized" />
                    </div>
                  </div>
                  <p v-if="!checklistConteoOk" class="mt-2 flex items-center gap-1 text-xs font-medium text-rose-600">
                    <AlertTriangle class="h-3.5 w-3.5" /> El conteo de gasas/instrumental no está validado en el checklist de cirugía segura (Fase 3).
                  </p>
                </div>

                <!-- F3c: nota postquirúrgica (p. 21) — programada/urgencia, signos, instrumental, estudios trans -->
                <SurgicalNoteExtras :form="surgicalForm" :vitals-fields="vitalsFields" :disabled="surgicalFinalized" />

                <!-- Plan postoperatorio y pronóstico (§8.4) -->
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                  <div class="space-y-1 sm:col-span-2">
                    <label class="text-xs font-medium text-muted-foreground">Plan de manejo postoperatorio</label>
                    <Textarea v-model="surgicalForm.plan_postoperatorio" rows="2" :disabled="surgicalFinalized" />
                  </div>
                  <div class="space-y-1">
                    <label class="text-xs font-medium text-muted-foreground">Pronóstico</label>
                    <Input v-model="surgicalForm.pronostico" :disabled="surgicalFinalized" />
                  </div>
                </div>

                <div v-if="!surgicalFinalized" class="flex gap-3">
                  <Button type="button" :disabled="surgicalSaving" @click="saveSurgicalNote(false)">
                    <Save class="h-4 w-4" /> {{ surgicalSaving ? 'Guardando…' : 'Guardar nota' }}
                  </Button>
                  <Button type="button" variant="secondary" :disabled="surgicalSaving || !surgicalForm.surgeon_id" @click="saveSurgicalNote(true)">
                    <Lock class="h-4 w-4" /> Guardar y finalizar
                  </Button>
                </div>
              </div>
            </TabsContent>

            <!-- Pestaña: Enfermería (hoja por turno: signos, MAR, balance, escalas) -->
            <TabsContent value="enfermeria">
              <!-- Cama del paciente (recuperación / observación) -->
              <div class="mb-4 flex flex-wrap items-center gap-3 rounded-md border border-border bg-muted/40 px-4 py-3">
                <BedDouble class="h-4 w-4 text-primary" />
                <template v-if="selectedStudy.current_bed_assignment">
                  <span class="text-sm text-foreground">
                    Cama: <strong>{{ selectedStudy.current_bed_assignment.bed?.name }}</strong>
                    <span class="text-xs text-muted-foreground">({{ selectedStudy.current_bed_assignment.bed?.area }})</span>
                  </span>
                  <Button variant="secondary" size="sm" @click="releaseBed">Liberar cama (alta)</Button>
                </template>
                <template v-else>
                  <span class="text-sm text-muted-foreground">Sin cama asignada.</span>
                  <Select v-model="bedDraft" class="w-56">
                    <option :value="null">Seleccione cama disponible…</option>
                    <option v-for="b in availableBeds" :key="b.id" :value="b.id">{{ b.branch?.name }} · {{ b.name }} ({{ b.area }})</option>
                  </Select>
                  <Button variant="primary" size="sm" :disabled="!bedDraft" @click="assignBed">Asignar</Button>
                </template>
              </div>
              <!-- Encabezado del formato trans-operatorio (equipo + horas), pedido el 19-oct. -->
              <TransopTimesPanel
                v-if="selectedStudy.surgery" class="mb-5"
                :study-id="selectedStudy.id" :surgery="selectedStudy.surgery"
                :surgeons="surgeonsCat" :anesthesiologists="anesthesiologistsCat" :nurses="nursesCat"
                @saved="refreshSelected"
              />
              <div class="grid grid-cols-1 gap-5 lg:grid-cols-2">
                <div class="space-y-3 rounded-md border border-border p-4">
                  <div class="flex flex-wrap items-center justify-between gap-2">
                    <h4 class="text-sm font-semibold text-foreground">Nueva hoja de enfermería</h4>
                    <div class="flex items-center gap-2">
                      <SmartDictateButton
                        :fields="NURSING_DICTATION_FIELDS"
                        :context="`Hoja de enfermería por turno. ${dictationPatientCtx}`"
                        @apply="(vals) => applyDictationToStructured(nursingForm, vals)"
                      />
                      <Select v-model="nursingForm.shift" class="w-36">
                        <option value="matutino">Matutino</option>
                        <option value="vespertino">Vespertino</option>
                        <option value="nocturno">Nocturno</option>
                      </Select>
                    </div>
                  </div>
                  <div>
                    <p class="mb-1 text-xs font-medium uppercase tracking-wide text-muted-foreground">Signos vitales</p>
                    <div class="grid grid-cols-5 gap-2">
                      <Input v-model="nursingForm.vitals.ta" placeholder="TA" class="font-mono tabular-nums" />
                      <Input v-model.number="nursingForm.vitals.fc" type="number" placeholder="FC" class="font-mono tabular-nums" />
                      <Input v-model.number="nursingForm.vitals.fr" type="number" placeholder="FR" class="font-mono tabular-nums" />
                      <Input v-model.number="nursingForm.vitals.temp" type="number" step="0.1" placeholder="T°" class="font-mono tabular-nums" />
                      <Input v-model.number="nursingForm.vitals.spo2" type="number" placeholder="SpO₂" class="font-mono tabular-nums" />
                    </div>
                  </div>
                  <div>
                    <p class="mb-1 text-xs font-medium uppercase tracking-wide text-muted-foreground">Medicamentos administrados (MAR)</p>
                    <div class="grid grid-cols-2 gap-2 sm:grid-cols-5">
                      <Input v-model="medDraft.farmaco" placeholder="Fármaco *" class="sm:col-span-2" />
                      <Input v-model="medDraft.dosis" placeholder="Dosis" />
                      <Input v-model="medDraft.via" placeholder="Vía" />
                      <div class="flex gap-1">
                        <Input v-model="medDraft.hora" placeholder="Hora" class="font-mono tabular-nums" />
                        <Button type="button" variant="secondary" @click="addMed">+</Button>
                      </div>
                    </div>
                    <div v-for="(m, i) in nursingForm.meds_administered" :key="i" class="mt-1 flex items-center justify-between rounded-md border border-border bg-muted/40 px-2 py-1 text-xs">
                      <span>{{ m.farmaco }} {{ m.dosis }} {{ m.via }} <span class="font-mono tabular-nums">{{ m.hora }}</span></span>
                      <button type="button" class="text-muted-foreground hover:text-rose-600" @click="nursingForm.meds_administered.splice(i, 1)">✕</button>
                    </div>
                  </div>
                  <div class="grid grid-cols-2 gap-2 sm:grid-cols-5">
                    <div><p class="mb-1 text-xs text-muted-foreground">Ingresos ml</p><Input v-model.number="nursingForm.liquids.ingresos" type="number" class="font-mono tabular-nums" /></div>
                    <div><p class="mb-1 text-xs text-muted-foreground">Egresos ml</p><Input v-model.number="nursingForm.liquids.egresos" type="number" class="font-mono tabular-nums" /></div>
                    <div><p class="mb-1 text-xs text-muted-foreground">EVA (0-10)</p><Input v-model.number="nursingForm.scales.eva" type="number" min="0" max="10" class="font-mono tabular-nums" /></div>
                    <div><p class="mb-1 text-xs text-muted-foreground">Caprini</p><Input v-model.number="nursingForm.scales.caprini" type="number" min="0" class="font-mono tabular-nums" /></div>
                    <div>
                      <p class="mb-1 text-xs text-muted-foreground">Riesgo caídas</p>
                      <Select v-model="nursingForm.scales.caidas">
                        <option value="">—</option><option value="bajo">Bajo</option><option value="medio">Medio</option><option value="alto">Alto</option>
                      </Select>
                    </div>
                  </div>
                  <button type="button" class="text-xs font-medium text-primary hover:underline" @click="showIntraop = !showIntraop">
                    {{ showIntraop ? '− Ocultar' : '+ Agregar' }} registro trans-operatorio (cuenta de materiales, medicamentos, muestras, incidentes)
                  </button>
                  <!-- F3c: registro trans-operatorio (p. 14) y corta estancia + time-out (p. 18) -->
                  <div v-if="showIntraop" class="rounded-md border border-border bg-muted/20 p-3">
                    <NursingIntraopFields :intraop="nursingForm.intraop" :pathologists="pathologistsCat" />
                  </div>
                  <button type="button" class="text-xs font-medium text-primary hover:underline" @click="showShortStay = !showShortStay">
                    {{ showShortStay ? '− Ocultar' : '+ Agregar' }} registro de corta estancia (riesgo de caída, preparación, signos por fase, time-out)
                  </button>
                  <div v-if="showShortStay" class="rounded-md border border-border bg-muted/20 p-3">
                    <NursingShortStayFields :ss="nursingForm.short_stay" />
                  </div>
                  <Textarea v-model="nursingForm.observations" rows="2" placeholder="Observaciones de enfermería…" />
                  <Button type="button" :disabled="nursingSaving" @click="saveNursing">
                    <Save class="h-4 w-4" /> {{ nursingSaving ? 'Guardando…' : 'Registrar hoja' }}
                  </Button>
                </div>

                <div class="space-y-2">
                  <h4 class="text-sm font-semibold text-foreground">Hojas registradas</h4>
                  <div v-for="rec in selectedStudy.nursing_records" :key="rec.id" class="rounded-md border border-border bg-card p-3 text-sm">
                    <div class="flex items-center justify-between">
                      <Badge tone="teal">{{ rec.shift ?? 'turno' }}</Badge>
                      <span class="text-xs text-muted-foreground">{{ rec.nurse?.name ?? '—' }} · <span class="font-mono tabular-nums">{{ formatDate(rec.created_at) }}</span></span>
                    </div>
                    <p v-if="rec.vitals" class="mt-1 font-mono text-xs tabular-nums text-muted-foreground">
                      TA {{ rec.vitals.ta || '—' }} · FC {{ rec.vitals.fc ?? '—' }} · FR {{ rec.vitals.fr ?? '—' }} · T° {{ rec.vitals.temp ?? '—' }} · SpO₂ {{ rec.vitals.spo2 ?? '—' }}
                    </p>
                    <p v-if="rec.meds_administered?.length" class="mt-1 text-xs text-foreground">
                      MAR: {{ rec.meds_administered.map(m => `${m.farmaco} ${m.dosis ?? ''} ${m.hora ?? ''}`).join(' · ') }}
                    </p>
                    <p v-if="rec.observations" class="mt-1 text-xs italic text-muted-foreground">"{{ rec.observations }}"</p>
                    <p v-if="rec.intraop?.sterilization_validation" class="mt-1 text-xs text-foreground">
                      Esterilización: <span :class="rec.intraop.sterilization_validation === 'positivo' ? 'font-medium text-rose-600' : 'font-medium text-emerald-600'">{{ rec.intraop.sterilization_validation === 'positivo' ? 'Positivo' : 'Negativo' }}</span>
                    </p>
                    <p v-if="rec.intraop?.adverse_events" class="mt-1 text-xs text-rose-600">⚠ {{ rec.intraop.adverse_events }}</p>
                  </div>
                  <p v-if="!selectedStudy.nursing_records?.length" class="py-4 text-center text-xs text-muted-foreground">Sin hojas de enfermería.</p>
                </div>
              </div>
              <!-- F3c: Registro Clínico de Enfermería (p. 12) — gráfica horaria, líquidos, sondas, soluciones -->
              <NursingChartPanel class="mt-5" :study="selectedStudy" :format-date="formatDate" />
              <MedicalOrdersPanel class="mt-5" :study="selectedStudy" :can-order="false" :format-date="formatDate" />
            </TabsContent>

            <!-- Laboratorios / estudios preoperatorios (NOM-026): solicitud + resultados externos -->
            <TabsContent value="laboratorios">
              <div class="space-y-4 py-4">
                <!-- Semáforo preoperatorio -->
                <div class="rounded-md border border-border p-3">
                  <h4 class="mb-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Checklist preoperatorio (NOM-026)</h4>
                  <div class="flex flex-wrap gap-2">
                    <Badge v-for="c in preopChecklist" :key="c.label" :tone="c.ok ? 'emerald' : 'amber'">
                      <CheckCircle2 v-if="c.ok" class="h-3 w-3" /><AlertTriangle v-else class="h-3 w-3" /> {{ c.label }}
                    </Badge>
                  </div>
                </div>

                <!-- Nueva solicitud -->
                <div class="space-y-3 rounded-md border border-border bg-muted/20 p-3">
                  <h4 class="text-sm font-semibold text-foreground">Nueva solicitud de estudios</h4>
                  <div class="grid grid-cols-1 gap-1.5 sm:grid-cols-2 lg:grid-cols-3">
                    <label v-for="(t, key) in labTests" :key="key" class="flex items-center gap-2 text-xs text-foreground">
                      <input type="checkbox" class="h-4 w-4 rounded border-border" :value="key" v-model="labForm.tests" />
                      {{ t.name }} <span v-if="requiredPreop.includes(key)" class="text-[10px] font-semibold text-primary">(preop)</span>
                    </label>
                  </div>
                  <Input v-if="labForm.tests.includes('otro')" v-model="labForm.other_name" placeholder="Nombre del otro estudio" />
                  <Textarea v-model="labForm.notes" rows="2" placeholder="Indicaciones para el paciente/laboratorio (opcional)" />
                  <Button type="button" :disabled="!labForm.tests.length || labSaving" @click="saveLabOrder">
                    <Plus class="h-4 w-4" /> Crear solicitud
                  </Button>
                </div>

                <!-- Solicitudes existentes -->
                <div v-for="o in labOrders" :key="o.id" class="rounded-md border border-border bg-card p-3">
                  <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                    <span class="text-xs text-muted-foreground">
                      Solicitud <span class="font-mono tabular-nums">LAB-{{ o.id }}</span> · {{ o.orderer?.name ?? '—' }} · <span class="font-mono tabular-nums">{{ formatDate(o.created_at) }}</span>
                    </span>
                    <span class="flex items-center gap-2">
                      <Badge :tone="o.status === 'completo' ? 'emerald' : (o.status === 'parcial' ? 'amber' : 'neutral')">{{ o.status }}</Badge>
                      <button type="button" class="flex items-center gap-1 text-xs font-medium text-primary hover:underline" @click="openLabPrint(o)">
                        <Printer class="h-3 w-3" /> Imprimir
                      </button>
                      <button v-if="o.status === 'solicitado'" type="button" class="text-xs font-medium text-rose-600 hover:underline" @click="deleteLabOrder(o)">Eliminar</button>
                    </span>
                  </div>
                  <div v-for="item in o.items" :key="item.id" class="border-t border-border/60 py-2">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                      <span class="text-sm text-foreground">
                        {{ item.test_name }}
                        <span v-if="item.loinc" class="font-mono text-[10px] text-muted-foreground">LOINC {{ item.loinc }}</span>
                      </span>
                      <span class="flex items-center gap-2">
                        <Badge v-if="item.has_abnormal" tone="rose"><AlertTriangle class="h-3 w-3" /> Valores anormales</Badge>
                        <Badge :tone="item.status === 'cargado' ? 'emerald' : 'amber'">{{ item.status === 'cargado' ? 'Resultado cargado' : 'Pendiente' }}</Badge>
                        <a v-if="item.clinical_file_id" :href="`/clinical-files/${item.clinical_file_id}`" target="_blank" class="text-xs font-medium text-primary hover:underline">Ver documento</a>
                        <button type="button" class="text-xs font-medium text-primary hover:underline" @click="toggleResultEditor(item)">
                          {{ resultEditor.itemId === item.id ? 'Cerrar' : (item.status === 'cargado' ? 'Actualizar' : 'Cargar resultado') }}
                        </button>
                      </span>
                    </div>
                    <!-- Valores capturados -->
                    <div v-if="(item.values || []).length" class="mt-1 flex flex-wrap gap-x-4 gap-y-0.5 text-xs">
                      <span v-for="(v, i) in item.values" :key="i" :class="v.abnormal ? 'font-semibold text-rose-600' : 'text-muted-foreground'">
                        {{ v.label }}: <span class="font-mono tabular-nums">{{ v.value }}</span> {{ v.unit }}
                        <template v-if="v.ref_low != null || v.ref_high != null">(ref {{ v.ref_low ?? '' }}–{{ v.ref_high ?? '' }})</template>
                      </span>
                    </div>
                    <!-- Editor de resultado -->
                    <div v-if="resultEditor.itemId === item.id" class="mt-2 space-y-2 rounded-md border border-border bg-muted/20 p-2">
                      <div class="flex items-center gap-2">
                        <input type="file" accept=".pdf,image/*" class="text-xs" @change="(e) => (resultEditor.file = e.target.files[0] ?? null)" />
                        <span class="text-[10px] text-muted-foreground">PDF/imagen del resultado (laboratorio externo)</span>
                      </div>
                      <div v-for="(v, i) in resultEditor.values" :key="i" class="grid grid-cols-2 items-center gap-1 sm:grid-cols-6">
                        <Input v-model="v.label" placeholder="Analito (ej. Hb)" class="text-xs" />
                        <Input v-model="v.value" placeholder="Valor" class="font-mono text-xs tabular-nums" />
                        <Input v-model="v.unit" placeholder="Unidad" class="text-xs" />
                        <Input v-model="v.ref_low" type="number" step="any" placeholder="Ref. mín" class="text-xs" />
                        <Input v-model="v.ref_high" type="number" step="any" placeholder="Ref. máx" class="text-xs" />
                        <button type="button" class="justify-self-start text-muted-foreground hover:text-rose-600" @click="resultEditor.values.splice(i, 1)"><Trash2 class="h-3.5 w-3.5" /></button>
                      </div>
                      <div class="flex flex-wrap gap-2">
                        <Button type="button" variant="secondary" size="sm" @click="resultEditor.values.push({ label: '', value: '', unit: '', ref_low: null, ref_high: null })">
                          <Plus class="h-3.5 w-3.5" /> Agregar valor
                        </Button>
                        <Button type="button" size="sm" :disabled="labResultSaving || (!resultEditor.file && !resultEditor.values.some((v) => v.label && v.value))" @click="submitLabResult(item)">
                          <Upload class="h-3.5 w-3.5" /> Guardar resultado
                        </Button>
                      </div>
                    </div>
                  </div>
                </div>
                <p v-if="!labOrders.length" class="py-4 text-center text-xs text-muted-foreground">Sin solicitudes de estudios para este procedimiento.</p>

                <!-- Repositorio documental del procedimiento: cualquier PDF/imagen (labs externos,
                     valoraciones, interconsultas) sin necesidad de LIS/RIS/PACS. -->
                <div class="space-y-3 rounded-md border border-border p-3">
                  <h4 class="text-sm font-semibold text-foreground">Documentos del procedimiento (PDF)</h4>
                  <div class="flex flex-wrap items-end gap-2">
                    <div class="min-w-48 flex-1"><Label class="text-xs">Título</Label>
                      <Input v-model="docForm.title" placeholder="ej. Valoración cardiológica" /></div>
                    <div><Label class="text-xs">Tipo</Label>
                      <Select v-model="docForm.kind" class="w-36">
                        <option value="laboratorio">Laboratorio</option>
                        <option value="imagen">Imagen</option>
                        <option value="otro">Otro</option>
                      </Select></div>
                    <input type="file" accept=".pdf,image/*" class="text-xs" @change="(e) => (docForm.file = e.target.files[0] ?? null)" />
                    <Button type="button" size="sm" :disabled="!docForm.title || !docForm.file || docSaving" @click="uploadStudyDoc">
                      <Upload class="h-3.5 w-3.5" /> Subir
                    </Button>
                  </div>
                  <div v-for="f in studyFiles" :key="f.id" class="flex items-center justify-between border-t border-border/60 py-1.5 text-sm">
                    <span class="text-foreground">{{ f.title }} <span class="text-xs text-muted-foreground">· {{ f.kind }} · {{ f.uploader?.name ?? '—' }}</span></span>
                    <a :href="`/clinical-files/${f.id}`" target="_blank" class="text-xs font-medium text-primary hover:underline">Ver / descargar</a>
                  </div>
                  <p v-if="!studyFiles.length" class="text-center text-xs text-muted-foreground">Sin documentos adjuntos.</p>
                </div>
              </div>
            </TabsContent>

            <!-- Hoja de Ingreso / Admisión (NOM-004 + NOM-026): la captura recepción/admisión -->
            <TabsContent value="admision">
              <div class="space-y-4 py-4">
                <div class="flex flex-wrap items-center justify-between gap-2">
                  <h3 class="text-sm font-semibold text-foreground">Hoja de ingreso hospitalario</h3>
                  <div class="flex items-center gap-2">
                    <SmartDictateButton
                      v-if="!admissionFinalized"
                      :fields="ADMISSION_DICTATION_FIELDS"
                      :context="`Hoja de ingreso/admisión hospitalaria. ${dictationPatientCtx}`"
                      @apply="(vals) => Object.assign(admissionForm, vals)"
                    />
                    <Badge v-if="admissionFinalized" tone="emerald"><Lock class="h-3 w-3" /> Finalizada (inmutable)</Badge>
                  </div>
                </div>

                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                  <div class="space-y-1.5">
                    <Label class="text-xs">Fecha y hora de ingreso</Label>
                    <Input v-model="admissionForm.admitted_at" type="datetime-local" :disabled="admissionFinalized" />
                  </div>
                  <div class="space-y-1.5">
                    <Label class="text-xs">Tipo de ingreso</Label>
                    <Select v-model="admissionForm.admission_type" :disabled="admissionFinalized">
                      <option value="">—</option>
                      <option v-for="(label, val) in admissionTypes" :key="val" :value="val">{{ label }}</option>
                    </Select>
                  </div>
                  <div class="space-y-1.5">
                    <Label class="text-xs">Servicio</Label>
                    <Input v-model="admissionForm.service" placeholder="Cirugía ambulatoria" :disabled="admissionFinalized" />
                  </div>
                  <div class="space-y-1.5">
                    <Label class="text-xs">Médico que refiere (si aplica)</Label>
                    <Input v-model="admissionForm.referring_doctor" :disabled="admissionFinalized" />
                  </div>
                </div>

                <div class="rounded-md border border-border p-3">
                  <h4 class="mb-2 text-xs font-semibold text-foreground">Responsable legal / representante</h4>
                  <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                    <div class="space-y-1.5"><Label class="text-xs">Nombre</Label>
                      <Input v-model="admissionForm.responsible_name" :disabled="admissionFinalized" /></div>
                    <div class="space-y-1.5"><Label class="text-xs">Parentesco</Label>
                      <Input v-model="admissionForm.responsible_relationship" :disabled="admissionFinalized" /></div>
                    <div class="space-y-1.5"><Label class="text-xs">Teléfono</Label>
                      <Input v-model="admissionForm.responsible_phone" :disabled="admissionFinalized" /></div>
                    <!-- La Ficha de Identificación de la clínica pide el domicilio del responsable. -->
                    <div class="space-y-1.5 sm:col-span-3"><Label class="text-xs">Domicilio (calle, número, colonia, ciudad y estado)</Label>
                      <Input v-model="admissionForm.responsible_address" :disabled="admissionFinalized" /></div>
                  </div>
                </div>

                <div class="rounded-md border border-border p-3">
                  <h4 class="mb-2 text-xs font-semibold text-foreground">Adulto responsable que acompañará el egreso (NOM-026) y contacto de emergencia</h4>
                  <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div class="space-y-1.5"><Label class="text-xs">Acompañante (nombre)</Label>
                      <Input v-model="admissionForm.companion_name" :disabled="admissionFinalized" /></div>
                    <div class="space-y-1.5"><Label class="text-xs">Acompañante (teléfono)</Label>
                      <Input v-model="admissionForm.companion_phone" :disabled="admissionFinalized" /></div>
                    <div class="space-y-1.5"><Label class="text-xs">Contacto de emergencia (nombre)</Label>
                      <Input v-model="admissionForm.emergency_contact_name" :disabled="admissionFinalized" /></div>
                    <div class="space-y-1.5"><Label class="text-xs">Contacto de emergencia (teléfono)</Label>
                      <Input v-model="admissionForm.emergency_contact_phone" :disabled="admissionFinalized" /></div>
                  </div>
                </div>

                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                  <div class="space-y-1.5"><Label class="text-xs">Pertenencias / objetos de valor</Label>
                    <Textarea v-model="admissionForm.belongings" rows="2" :disabled="admissionFinalized" /></div>
                  <div class="space-y-1.5"><Label class="text-xs">Observaciones</Label>
                    <Textarea v-model="admissionForm.observations" rows="2" :disabled="admissionFinalized" /></div>
                </div>

                <div class="flex flex-wrap items-center gap-5">
                  <label class="flex items-center gap-2 text-xs text-foreground">
                    <input v-model="admissionForm.rights_card_given" type="checkbox" class="h-4 w-4 rounded border-border" :disabled="admissionFinalized" />
                    Carta de Derechos de los Pacientes entregada
                  </label>
                  <label class="flex items-center gap-2 text-xs text-foreground">
                    <input v-model="admissionForm.privacy_notice_given" type="checkbox" class="h-4 w-4 rounded border-border" :disabled="admissionFinalized" />
                    Aviso de Privacidad entregado
                  </label>
                </div>

                <div class="flex flex-wrap items-center gap-2 border-t border-border pt-3">
                  <Button type="button" :disabled="admissionFinalized || admissionSaving" @click="saveAdmission(false)">
                    <Save class="h-4 w-4" /> Guardar
                  </Button>
                  <Button v-if="!admissionFinalized && selectedStudy?.admission_record" type="button" variant="primary" :disabled="admissionSaving" @click="saveAdmission(true)">
                    <ShieldCheck class="h-4 w-4" /> Finalizar (inmutable)
                  </Button>
                  <span v-if="admissionFinalized" class="text-xs text-muted-foreground">Hoja finalizada (NOM-004): inmutable.</span>
                </div>
              </div>
            </TabsContent>

            <!-- Expediente Quirúrgico: notas únicas estructuradas NOM-004 (ingreso / preop / postop) -->
            <TabsContent v-for="t in SINGLE_NOTE_TABS" :key="t.key" :value="t.key">
              <div class="space-y-3 py-4">
                <!-- F3c: Historia clínica estructurada (p. 8-9), junto a la nota de ingreso -->
                <ClinicalHistoryForm
                  v-if="t.key === 'ingreso'"
                  :study="selectedStudy"
                  :fields="noteSchemas['historia_clinica'] || []"
                  :vitals-fields="vitalsFields"
                  :can-write="canWriteNotes"
                  @saved="refreshSelected"
                />
                <div class="flex flex-wrap items-center justify-between gap-2">
                  <h3 class="text-sm font-semibold text-foreground">{{ t.label }}</h3>
                  <div class="flex items-center gap-2">
                    <SmartDictateButton
                      v-if="canWriteNotes && !noteForms[t.key].finalized_at"
                      :fields="noteDictationFields(t.type)"
                      :context="`${t.label}. ${dictationPatientCtx}`"
                      @apply="(vals) => applyDictationToStructured(noteForms[t.key].structured, vals)"
                    />
                    <Badge v-if="noteForms[t.key].finalized_at" tone="emerald">
                      <Lock class="h-3 w-3" /> Finalizada · v{{ noteForms[t.key].version }}
                    </Badge>
                  </div>
                </div>

                <div class="space-y-3" :class="noteForms[t.key].finalized_at ? 'opacity-90' : ''">
                  <template v-for="field in (noteSchemas[t.type] || [])" :key="field.key">
                    <NoteSchemaField :field="field" :model="noteForms[t.key].structured" :vitals-fields="vitalsFields" />
                  </template>
                  <p v-if="t.type === 'post_operatoria'" class="text-[11px] text-muted-foreground">
                    La descripción técnica detallada (equipo, conteo de gasas, etc.) también puede capturarse en la pestaña <strong>Notas Qx</strong>.
                  </p>
                </div>

                <div class="flex flex-wrap items-center gap-2 border-t border-border pt-3">
                  <!-- M3 (NOM-004): la nota de otro médico no se reescribe, no se versiona ni se finaliza aquí. -->
                  <Button type="button" :disabled="!canWriteNotes || !noteFilled(t.key) || !noteIsMine(noteForms[t.key])" @click="saveClinicalNote(t.key)">
                    <Save class="h-4 w-4" /> Guardar
                  </Button>
                  <Button v-if="noteForms[t.key].note_id && !noteForms[t.key].finalized_at && noteIsMine(noteForms[t.key])" type="button" variant="primary" @click="finalizeClinicalNote(noteForms[t.key].note_id)">
                    <ShieldCheck class="h-4 w-4" /> Finalizar (inmutable)
                  </Button>
                  <span v-if="!noteIsMine(noteForms[t.key])" class="text-xs text-muted-foreground">
                    Esta nota es de otro médico: solo su autor la modifica o la finaliza.
                  </span>
                  <span v-else-if="noteForms[t.key].finalized_at" class="text-xs text-muted-foreground">
                    Nota finalizada (NOM-004): al guardar se crea una nueva versión.
                  </span>
                  <span v-else-if="!canWriteNotes" class="text-xs text-muted-foreground">Solo lectura (sin permiso para escribir notas).</span>
                </div>
              </div>
            </TabsContent>

            <!-- Expediente Quirúrgico: Evoluciones médicas (NOM-004 §7.2) -->
            <TabsContent value="evoluciones">
              <div class="space-y-4 py-4">
                <div v-if="canWriteNotes" class="space-y-3 rounded-md border border-border bg-muted/20 p-3">
                  <div class="flex flex-wrap items-center justify-between gap-2">
                    <h4 class="text-sm font-semibold text-foreground">Nueva nota de evolución</h4>
                    <SmartDictateButton
                      :fields="noteDictationFields('evolucion')"
                      :context="`Nota de evolución. ${dictationPatientCtx}`"
                      @apply="(vals) => applyDictationToStructured(evolucionDraft, vals)"
                    />
                  </div>
                  <template v-for="field in (noteSchemas['evolucion'] || [])" :key="field.key">
                    <NoteSchemaField :field="field" :model="evolucionDraft" :vitals-fields="vitalsFields" />
                  </template>
                  <Button type="button" :disabled="!evolucionFilled" @click="addEvolucion">
                    <Plus class="h-4 w-4" /> Agregar evolución
                  </Button>
                </div>
                <div class="space-y-2">
                  <h4 class="text-sm font-semibold text-foreground">Evoluciones registradas</h4>
                  <div v-for="n in evoluciones" :key="n.id" class="rounded-md border border-border bg-card p-3 text-sm">
                    <div class="flex items-center justify-between gap-2">
                      <span class="text-xs text-muted-foreground">{{ n.author?.name ?? '—' }} · <span class="font-mono tabular-nums">{{ formatDate(n.created_at) }}</span></span>
                      <Badge v-if="n.finalized_at" tone="emerald"><Lock class="h-3 w-3" /> Finalizada · v{{ n.version }}</Badge>
                      <Badge v-else tone="amber">Borrador</Badge>
                    </div>
                    <p class="mt-1 whitespace-pre-wrap text-foreground">{{ n.content }}</p>
                    <Button v-if="!n.finalized_at && canWriteNotes && noteIsMine(n)" type="button" variant="primary" size="sm" class="mt-2" @click="finalizeClinicalNote(n.id)">
                      <ShieldCheck class="h-3.5 w-3.5" /> Finalizar
                    </Button>
                  </div>
                  <p v-if="!evoluciones.length" class="py-4 text-center text-xs text-muted-foreground">Sin evoluciones.</p>
                </div>
                <!-- F3c: Hoja de indicaciones médicas (p. 25) — aquí el médico indica y suspende -->
                <MedicalOrdersPanel :study="selectedStudy" :can-order="canWriteNotes" :format-date="formatDate" />
              </div>
            </TabsContent>

            <!-- Expediente Quirúrgico: Kárdex de Enfermería (MAR, formato ISEM) -->
            <TabsContent value="kardex">
              <div class="space-y-4 py-4">
                <!-- Encabezado: derivado del expediente + dieta/fórmula editables -->
                <div class="grid gap-2 rounded-md border border-border bg-muted/20 p-3 text-sm sm:grid-cols-3">
                  <div><span class="text-muted-foreground">Paciente:</span> <span class="font-medium">{{ selectedStudy.patient?.paternal_last_name }} {{ selectedStudy.patient?.maternal_last_name }} {{ selectedStudy.patient?.first_name }}</span></div>
                  <div><span class="text-muted-foreground">Edad:</span> {{ selectedStudy.patient?.age ?? '—' }} · {{ selectedStudy.patient?.gender ?? '—' }}</div>
                  <div><span class="text-muted-foreground">Servicio:</span> {{ selectedStudy.study_types?.[0]?.name ?? '—' }}</div>
                  <div><span class="text-muted-foreground">Cama:</span> {{ selectedStudy.current_bed_assignment?.bed?.name ?? '—' }}</div>
                  <div class="sm:col-span-2"><span class="text-muted-foreground">Diagnóstico:</span> {{ (selectedStudy.diagnoses || []).map(d => d.cie_title).join(', ') || '—' }}</div>
                  <div class="sm:col-span-3">
                    <span class="text-muted-foreground">Alergias:</span>
                    <span :class="(selectedStudy.patient?.allergies || []).length ? 'font-medium text-rose-600' : ''">
                      {{ (selectedStudy.patient?.allergies || []).map(a => a.substance).join(', ') || 'Negadas / sin registro' }}
                    </span>
                  </div>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-2">
                  <h4 class="text-sm font-semibold text-foreground">Encabezado e indicaciones</h4>
                  <!-- Dictado del kárdex: llena dieta/fórmula y PROPONE los medicamentos abajo. -->
                  <SmartDictateButton
                    v-if="canWriteNotes"
                    :fields="KARDEX_DICTATION_FIELDS"
                    :context="`Kárdex de enfermería (dieta, fórmula y medicamentos indicados). ${dictationPatientCtx}`"
                    label="Dictar kárdex"
                    @apply="applyKardexDictation"
                  />
                </div>

                <div class="grid gap-3 sm:grid-cols-3">
                  <div class="space-y-1.5"><Label class="text-xs">Dieta</Label><Input v-model="kardexHeader.diet" placeholder="Ej. blanda, líquidos, ayuno…" /></div>
                  <div class="space-y-1.5"><Label class="text-xs">Fórmula</Label><Input v-model="kardexHeader.formula" placeholder="Ej. soluciones / fórmula" /></div>
                  <!-- F3c: signos vitales del encabezado del kárdex (p. 13) -->
                  <div class="grid grid-cols-3 gap-2 sm:col-span-3 sm:grid-cols-6">
                    <div v-for="(vl, vk) in KARDEX_VITALS" :key="vk" class="space-y-1"><Label class="text-[11px]">{{ vl }}</Label><Input v-model="kardexHeader.vitals[vk]" class="h-8 font-mono text-xs tabular-nums" /></div>
                  </div>
                  <div class="flex items-end">
                    <Button type="button" variant="secondary" :disabled="!canWriteNotes" @click="saveKardexHeader"><Save class="h-4 w-4" /> Guardar encabezado</Button>
                  </div>
                </div>

                <!-- Propuestas del dictado: NO están en el kárdex todavía. Enfermería revisa,
                     corrige y confirma renglón por renglón. El dictado propone, no ministra. -->
                <div v-if="canWriteNotes && kardexProposals.length" class="space-y-2 rounded-md border-2 border-dashed border-amber-300 bg-amber-50/50 p-3">
                  <div class="flex items-center gap-2">
                    <Sparkles class="h-4 w-4 text-amber-600" />
                    <h4 class="text-sm font-semibold text-amber-800">Propuestas del dictado ({{ kardexProposals.length }}) — sin confirmar</h4>
                  </div>
                  <p class="text-[11px] text-amber-700">
                    Ninguna de estas líneas está en el kárdex. Revisa dosis, vía y turnos, corrige lo que haga
                    falta y confirma una por una. Lo que no confirmes no se ministra.
                  </p>
                  <div v-for="(p, i) in kardexProposals" :key="`kp-${i}`" class="space-y-2 rounded-md border border-amber-200 bg-card p-2">
                    <div class="grid grid-cols-2 gap-2 sm:grid-cols-7">
                      <Input v-model="p.administered_on" type="date" class="text-xs" />
                      <Input v-model="p.medication" placeholder="Medicamento" class="sm:col-span-2" />
                      <Input v-model="p.dose" placeholder="Dosis" />
                      <Input v-model="p.frequency" placeholder="Frecuencia (c/8h)" />
                      <Select v-model="p.route">
                        <option value="">Vía…</option>
                        <option v-for="r in kardexRoutes" :key="r" :value="r">{{ r }}</option>
                      </Select>
                      <Input v-model="p.schedule" placeholder="Horario" />
                    </div>
                    <div class="flex flex-wrap items-center gap-3">
                      <span class="text-xs text-muted-foreground">Ministración por turno:</span>
                      <label class="flex items-center gap-1.5 text-xs"><input v-model="p.shift_morning" type="checkbox" class="h-3.5 w-3.5 accent-emerald-600" /> Matutino</label>
                      <label class="flex items-center gap-1.5 text-xs"><input v-model="p.shift_evening" type="checkbox" class="h-3.5 w-3.5 accent-emerald-600" /> Vespertino</label>
                      <label class="flex items-center gap-1.5 text-xs"><input v-model="p.shift_night" type="checkbox" class="h-3.5 w-3.5 accent-emerald-600" /> Nocturno</label>
                    </div>
                    <div class="flex items-center gap-2">
                      <Input v-model="p.observations" placeholder="Observaciones" class="flex-1" />
                      <Button type="button" size="sm" :disabled="!p.medication.trim()" @click="confirmKardexProposal(i)">
                        <CheckCircle2 class="h-4 w-4" /> Confirmar al kárdex
                      </Button>
                      <Button type="button" variant="ghost" size="icon" class="h-8 w-8 text-destructive" title="Descartar propuesta" @click="discardKardexProposal(i)">
                        <Trash2 class="h-4 w-4" />
                      </Button>
                    </div>
                  </div>
                </div>

                <!-- Alta de medicamento -->
                <div v-if="canWriteNotes" class="space-y-2 rounded-md border border-border p-3">
                  <h4 class="text-sm font-semibold text-foreground">Agregar medicamento</h4>
                  <div class="grid grid-cols-2 gap-2 sm:grid-cols-7">
                    <Input v-model="kardexMedDraft.administered_on" type="date" class="text-xs" />
                    <Input v-model="kardexMedDraft.medication" placeholder="Medicamento" class="sm:col-span-2" />
                    <Input v-model="kardexMedDraft.dose" placeholder="Dosis" />
                    <Input v-model="kardexMedDraft.frequency" placeholder="Frecuencia (c/8h)" />
                    <Select v-model="kardexMedDraft.route">
                      <option value="">Vía…</option>
                      <option v-for="r in kardexRoutes" :key="r" :value="r">{{ r }}</option>
                    </Select>
                    <Input v-model="kardexMedDraft.schedule" placeholder="Horario" />
                  </div>
                  <div class="flex flex-wrap items-center gap-3">
                    <span class="text-xs text-muted-foreground">Ministración por turno:</span>
                    <label class="flex items-center gap-1.5 text-xs"><input v-model="kardexMedDraft.shift_morning" type="checkbox" class="h-3.5 w-3.5 accent-emerald-600" /> Matutino</label>
                    <label class="flex items-center gap-1.5 text-xs"><input v-model="kardexMedDraft.shift_evening" type="checkbox" class="h-3.5 w-3.5 accent-emerald-600" /> Vespertino</label>
                    <label class="flex items-center gap-1.5 text-xs"><input v-model="kardexMedDraft.shift_night" type="checkbox" class="h-3.5 w-3.5 accent-emerald-600" /> Nocturno</label>
                  </div>
                  <div class="flex items-center gap-2">
                    <Input v-model="kardexMedDraft.observations" placeholder="Observaciones" class="flex-1" />
                    <Button type="button" :disabled="!kardexMedDraft.medication.trim()" @click="addKardexMed"><Plus class="h-4 w-4" /> Agregar</Button>
                  </div>
                </div>

                <!-- Tabla del kárdex -->
                <div class="overflow-x-auto rounded-md border border-border">
                  <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-xs text-muted-foreground">
                      <tr>
                        <th class="px-3 py-2 text-left font-medium">Fecha</th>
                        <th class="px-3 py-2 text-left font-medium">Medicamento</th>
                        <th class="px-3 py-2 text-left font-medium">Dosis</th>
                        <th class="px-3 py-2 text-left font-medium">Frecuencia</th>
                        <th class="px-3 py-2 text-left font-medium">Vía</th>
                        <th class="px-3 py-2 text-left font-medium">Horario</th>
                        <th class="px-3 py-2 text-center font-medium">Turnos (M/V/N)</th>
                        <th class="px-3 py-2 text-left font-medium">Observaciones</th>
                        <th class="px-3 py-2"></th>
                      </tr>
                    </thead>
                    <tbody>
                      <tr v-for="m in kardexMeds" :key="m.id" class="border-t border-border" :class="m.suspended ? 'text-muted-foreground line-through opacity-60' : ''">
                        <td class="px-3 py-2 font-mono text-xs tabular-nums">{{ m.administered_on ?? '—' }}</td>
                        <td class="px-3 py-2 font-medium">{{ m.medication }}</td>
                        <td class="px-3 py-2">{{ m.dose || '—' }}</td>
                        <td class="px-3 py-2">{{ m.frequency || '—' }}</td>
                        <td class="px-3 py-2">{{ m.route || '—' }}</td>
                        <td class="px-3 py-2">{{ m.schedule || '—' }}</td>
                        <td class="px-3 py-2 text-center font-mono text-xs">
                          <span :class="m.shift_morning ? 'text-emerald-600 font-semibold' : 'text-muted-foreground/40'">M</span>
                          <span :class="m.shift_evening ? 'text-emerald-600 font-semibold' : 'text-muted-foreground/40'"> V</span>
                          <span :class="m.shift_night ? 'text-emerald-600 font-semibold' : 'text-muted-foreground/40'"> N</span>
                        </td>
                        <td class="px-3 py-2">{{ m.observations || '—' }}</td>
                        <td class="px-3 py-2">
                          <div v-if="canWriteNotes" class="flex items-center justify-end gap-1">
                            <button type="button" class="text-xs text-muted-foreground hover:text-amber-600" :title="m.suspended ? 'Reactivar' : 'Suspender'" @click="toggleKardexMed(m)">{{ m.suspended ? 'Reactivar' : 'Suspender' }}</button>
                            <button type="button" class="text-muted-foreground hover:text-rose-600" title="Eliminar" @click="removeKardexMed(m)"><Trash2 class="h-3.5 w-3.5" /></button>
                          </div>
                        </td>
                      </tr>
                      <tr v-if="!kardexMeds.length"><td colspan="9" class="px-3 py-4 text-center text-xs text-muted-foreground">Sin medicamentos en el kárdex.</td></tr>
                    </tbody>
                  </table>
                </div>
                <!-- F3c: Hoja de indicaciones (p. 25) — enfermería se da por enterada y aplica -->
                <MedicalOrdersPanel :study="selectedStudy" :can-order="false" :format-date="formatDate" />
              </div>
            </TabsContent>

            <!-- Expediente Quirúrgico: Recetas médicas -->
            <TabsContent value="recetas">
              <div class="grid gap-5 py-4 lg:grid-cols-2">
                <!-- Constructor de receta -->
                <div v-if="canWriteNotes" class="space-y-3">
                  <div class="flex items-center justify-between gap-2">
                    <h3 class="text-sm font-semibold text-foreground">{{ prescriptionForm.prescription_id ? 'Editar hoja de indicaciones' : 'Nueva hoja de indicaciones' }}</h3>
                    <div class="flex items-center gap-2">
                      <SmartDictateButton
                        :fields="prescriptionDictationFields"
                        :context="`Hoja de indicaciones médicas (soluciones IV y medicamentos)${prescriptionForm.is_discharge ? ' e indicaciones al alta' : ' durante el internamiento'}. ${dictationPatientCtx}`"
                        @apply="applyPrescriptionDictation"
                      />
                      <!-- La Hoja de Indicaciones al Alta solo aplica si el médico presiona "Alta". -->
                      <Button type="button" size="sm" :variant="prescriptionForm.is_discharge ? 'default' : 'outline'" @click="prescriptionForm.is_discharge = !prescriptionForm.is_discharge">
                        <LogOut class="h-3.5 w-3.5" /> Alta
                      </Button>
                    </div>
                  </div>
                  <!-- Soluciones parenterales: lo que el médico indica para los sueros -->
                  <div class="space-y-2">
                    <Label class="text-xs">Soluciones</Label>
                    <div v-for="(sol, i) in prescriptionForm.solutions" :key="`sol-${i}`" class="space-y-1 rounded-md border border-border bg-muted/30 p-2">
                      <div class="flex items-center justify-between">
                        <span class="text-[11px] font-medium uppercase tracking-wide text-muted-foreground">Solución {{ i + 1 }}</span>
                        <button v-if="prescriptionForm.solutions.length > 1" type="button" class="text-muted-foreground hover:text-rose-600" @click="prescriptionForm.solutions.splice(i, 1)"><Trash2 class="h-3.5 w-3.5" /></button>
                      </div>
                      <Input v-model="sol.solution" placeholder="Solución (ej. Hartmann, Fisiológica 0.9%, Glucosada 5%)" />
                      <div class="grid grid-cols-2 gap-1">
                        <Input v-model="sol.volume" placeholder="Volumen (ej. 1000 ml)" />
                        <Input v-model="sol.duration" placeholder="Tiempo (ej. para 8 horas)" />
                        <Input v-model="sol.rate" placeholder="Velocidad (ml/h o gotas/min)" />
                        <Input v-model="sol.additives" placeholder="Aditivos (ej. KCl 20 mEq)" />
                      </div>
                      <Input v-model="sol.instructions" placeholder="Indicaciones de la solución" />
                    </div>
                    <Button type="button" variant="secondary" size="sm" @click="prescriptionForm.solutions.push(emptySolutionItem())">
                      <Plus class="h-3.5 w-3.5" /> Agregar solución
                    </Button>
                  </div>
                  <div class="space-y-2">
                    <Label class="text-xs">Medicamentos</Label>
                    <div v-for="(it, i) in prescriptionForm.items" :key="i" class="space-y-1 rounded-md border border-border bg-muted/30 p-2">
                      <div class="flex items-center justify-between">
                        <span class="text-[11px] font-medium uppercase tracking-wide text-muted-foreground">Renglón {{ i + 1 }}</span>
                        <button v-if="prescriptionForm.items.length > 1" type="button" class="text-muted-foreground hover:text-rose-600" @click="prescriptionForm.items.splice(i, 1)"><Trash2 class="h-3.5 w-3.5" /></button>
                      </div>
                      <Input v-model="it.medication" placeholder="Medicamento (DCI / nombre)" />
                      <!-- Enlace al CATÁLOGO de productos: es lo único que permite saber la
                           fracción COFEPRIS del medicamento. Sin él, el sistema no puede
                           distinguir un antibiótico de un estupefaciente. -->
                      <MaterialPicker v-model="it.material_id" :materials="materials"
                                      placeholder="Producto del catálogo (requerido si es controlado)"
                                      @update:modelValue="rxPickMaterial(it)" />
                      <p v-if="rxItemIsControlled(it)" class="rounded bg-rose-50 px-2 py-1 text-[11px] font-medium text-rose-700">
                        {{ rxFractionLabel(it) }} — cantidad numérica obligatoria; se imprime con letra y deja asiento.
                      </p>
                      <div class="grid grid-cols-2 gap-1">
                        <Input v-model="it.presentation" placeholder="Presentación" />
                        <Input v-model="it.dose" placeholder="Dosis" />
                        <Input v-model="it.route" placeholder="Vía" />
                        <Input v-model="it.frequency" placeholder="Frecuencia" />
                        <Input v-model="it.duration" placeholder="Duración" />
                        <Input v-model="it.quantity" placeholder="Cantidad (texto, ej. 1 caja c/20)" />
                      </div>
                      <Input
                        v-if="rxItemIsControlled(it)"
                        v-model="it.quantity_num"
                        type="number"
                        min="0"
                        step="0.5"
                        placeholder="Cantidad numérica (para el libro de control y la cantidad con letra)"
                      />
                      <Input v-model="it.instructions" placeholder="Indicaciones del renglón" />
                    </div>
                    <Button type="button" variant="secondary" size="sm" @click="prescriptionForm.items.push(emptyRxItem())">
                      <Plus class="h-3.5 w-3.5" /> Agregar medicamento
                    </Button>
                  </div>

                  <!-- RECETA CONTROLADA (COFEPRIS). El bloque aparece solo cuando alguno de
                       los renglones es fracción I–III: para una receta normal no estorba. -->
                  <div v-if="rxHasControlled" class="space-y-2 rounded-md border border-rose-200 bg-rose-50/60 p-3">
                    <h4 class="text-xs font-semibold uppercase tracking-wide text-rose-700">
                      Receta de medicamento controlado (art. 226 LGS, fracc. I–III)
                    </h4>
                    <div>
                      <Label class="text-xs">Médico que prescribe (con cédula profesional)</Label>
                      <Select v-model="prescriptionForm.doctor_id">
                        <option value="">Seleccione al médico…</option>
                        <option v-for="d in doctorsCat" :key="d.id" :value="d.id">
                          {{ d.name }}{{ d.professional_id ? ' · Céd. ' + d.professional_id : ' · SIN CÉDULA' }}
                        </option>
                      </Select>
                    </div>
                    <div>
                      <Label class="text-xs">Folio del recetario especial COFEPRIS (si aplica)</Label>
                      <Input v-model="prescriptionForm.special_recipe_folio" placeholder="Se captura del talonario oficial; el sistema no lo genera" />
                    </div>
                    <ul v-if="rxControlledFaltantes.length" class="space-y-0.5 text-[11px] text-rose-700">
                      <li v-for="(f, i) in rxControlledFaltantes" :key="i">• {{ f }}</li>
                    </ul>
                  </div>

                  <div>
                    <Label class="text-xs">Indicaciones generales y Cuidados</Label>
                    <Textarea v-model="prescriptionForm.indications" rows="3" placeholder="Recomendaciones, cuidados, signos de alarma…" />
                  </div>

                  <!-- Solo aplica cuando el médico presionó "Alta" (arriba); internado no se captura. -->
                  <div v-if="prescriptionForm.is_discharge" class="rounded-md border border-border bg-muted/30 p-3">
                    <h4 class="mb-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Hoja de Indicaciones al alta</h4>
                    <div class="space-y-2">
                      <div><Label class="text-xs">Dieta</Label><Textarea v-model="prescriptionForm.discharge_instructions.diet" rows="2" placeholder="ej. Dieta blanda por 48h, evitar irritantes…" /></div>
                      <div><Label class="text-xs">Actividad física</Label><Textarea v-model="prescriptionForm.discharge_instructions.activity" rows="2" placeholder="ej. Reposo relativo, evitar esfuerzo por 2 semanas…" /></div>
                      <div><Label class="text-xs">Cuidado de la herida</Label><Textarea v-model="prescriptionForm.discharge_instructions.wound_care" rows="2" placeholder="ej. Mantener herida seca y limpia, curación cada 24h…" /></div>
                      <div><Label class="text-xs">Signos de alarma (acudir a Urgencias)</Label><Textarea v-model="prescriptionForm.discharge_instructions.warning_signs" rows="2" placeholder="ej. Fiebre >38°C, sangrado activo, dolor no controlado…" /></div>
                      <div class="grid grid-cols-2 gap-2">
                        <div><Label class="text-xs">Próxima cita</Label><Input v-model="prescriptionForm.discharge_instructions.follow_up" placeholder="ej. 7 días, consultorio" /></div>
                        <div><Label class="text-xs">Contacto de urgencia</Label><Input v-model="prescriptionForm.discharge_instructions.emergency_contact" placeholder="Tel. / nombre" /></div>
                      </div>
                    </div>
                  </div>

                  <div class="flex flex-wrap gap-2">
                    <!-- Con un renglón controlado incompleto los dos botones se apagan: el
                         servidor va a rechazar igual (`exigirRequisitosDeControlados`), y
                         ofrecer un botón que rebota es peor que no ofrecerlo. -->
                    <Button type="button" :disabled="rxSaving || !rxValid || rxControlledFaltantes.length > 0" @click="savePrescription(false)"><Save class="h-4 w-4" /> Guardar</Button>
                    <Button type="button" variant="primary" :disabled="rxSaving || !rxValid || rxControlledFaltantes.length > 0" @click="savePrescription(true)"><ShieldCheck class="h-4 w-4" /> Finalizar</Button>
                    <Button v-if="prescriptionForm.prescription_id" type="button" variant="ghost" @click="resetPrescription">Nueva hoja</Button>
                  </div>
                </div>

                <!-- Hojas de indicaciones del estudio -->
                <div class="space-y-2">
                  <h3 class="text-sm font-semibold text-foreground">Hojas de indicaciones del estudio</h3>
                  <div v-for="rx in (selectedStudy.prescriptions || [])" :key="rx.id" class="rounded-md border border-border bg-card p-3 text-sm">
                    <div class="flex items-center justify-between gap-2">
                      <span class="text-xs text-muted-foreground">{{ rx.prescriber?.name ?? '—' }} · <span class="font-mono tabular-nums">{{ formatDate(rx.created_at) }}</span></span>
                      <span class="flex items-center gap-1">
                        <Badge v-if="rx.is_discharge" tone="sky"><LogOut class="h-3 w-3" /> Alta</Badge>
                        <Badge v-if="rx.finalized_at" tone="emerald"><Lock class="h-3 w-3" /> Finalizada · v{{ rx.version }}</Badge>
                        <Badge v-else tone="amber">Borrador</Badge>
                      </span>
                    </div>
                    <!-- El FOLIO es el número que el libro de control cita: sin verlo aquí no
                         hay forma de amarrar el renglón del libro con el papel del expediente. -->
                    <p v-if="rx.folio" class="mt-1 font-mono text-[11px] tabular-nums text-muted-foreground">Folio {{ rx.folio }}</p>
                    <ul class="mt-1 space-y-0.5">
                      <li v-for="(sol, i) in (rx.solutions || [])" :key="`s-${i}`" class="text-foreground">
                        ◦ <span class="font-medium">{{ sol.solution }}</span>
                        <span class="text-muted-foreground">{{ [sol.volume, sol.duration, sol.rate, sol.additives].filter(Boolean).join(' · ') }}</span>
                      </li>
                      <li v-for="(it, i) in rx.items" :key="i" class="text-foreground">
                        <!-- Los dos <span> quedaban pegados y el resumen leía
                             «Paracetamol1 g» o «MidazolamTabletas 7.5 mg». El separador va DENTRO
                             del segundo, para que no aparezca cuando no hay nada que separar. -->
                        • <span class="font-medium">{{ it.medication }}</span>
                        <span class="text-muted-foreground">{{ detalleDelMedicamento(it) }}</span>
                      </li>
                    </ul>
                    <p v-if="rx.indications" class="mt-1 text-xs italic text-muted-foreground">{{ rx.indications }}</p>
                    <p v-if="rx.discharge_instructions?.warning_signs" class="mt-1 text-xs text-amber-700">⚠ {{ rx.discharge_instructions.warning_signs }}</p>
                    <p v-if="rx.discharge_instructions?.follow_up" class="mt-0.5 text-xs text-muted-foreground">Próxima cita: {{ rx.discharge_instructions.follow_up }}</p>
                    <Button v-if="canWriteNotes" type="button" variant="ghost" size="sm" class="mt-2" @click="loadPrescriptionInto(rx)">
                      <FileEdit class="h-3.5 w-3.5" /> {{ rx.finalized_at ? 'Nueva versión' : 'Editar' }}
                    </Button>
                  </div>
                  <p v-if="!selectedStudy.prescriptions?.length" class="py-4 text-center text-xs text-muted-foreground">Sin hojas de indicaciones.</p>
                </div>
              </div>
            </TabsContent>

            <!-- Pestaña: Fotografías clínicas (Pre-QX / Post-QX inmediato / Seguimiento) -->
            <!-- Pestaña: Archivos del paciente (adjuntos del expediente: labs en PDF, documentos externos) -->
            <TabsContent value="archivos">
              <div class="space-y-5">
                <div class="rounded-lg border border-border bg-card p-4">
                  <div class="mb-3 text-sm font-semibold text-foreground">Anexar archivo al expediente</div>
                  <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div>
                      <Label class="mb-1 block text-xs">Tipo</Label>
                      <Select v-model="fileKind">
                        <option value="laboratorio">Laboratorio</option>
                        <option value="imagen">Imagen</option>
                        <option value="otro">Otro documento</option>
                      </Select>
                    </div>
                    <div>
                      <Label class="mb-1 block text-xs">Título *</Label>
                      <Input v-model="fileTitle" placeholder="Ej. Biometría hemática 14/07/2026" />
                    </div>
                  </div>
                  <div class="mt-3">
                    <Label class="mb-1 block text-xs">Archivo (PDF, JPG/PNG/WebP o DICOM; máx. {{ $page.props.subidas?.maxTexto || '1 GB' }})</Label>
                    <input id="clinical-file-input" type="file" accept="application/pdf,image/jpeg,image/png,image/webp,.dcm,.dicom" @change="onClinicalFile"
                      class="block w-full text-sm text-muted-foreground file:mr-3 file:rounded-md file:border-0 file:bg-primary file:px-3 file:py-2 file:text-sm file:font-medium file:text-white hover:file:opacity-90" />
                  </div>
                  <div class="mt-3 flex justify-end">
                    <Button variant="primary" size="sm" :disabled="!clinicalFile || !fileTitle.trim() || fileUploading" @click="uploadClinicalFile">
                      <Upload class="h-4 w-4" /> {{ fileUploading ? 'Subiendo…' : 'Anexar archivo' }}
                    </Button>
                  </div>
                </div>

                <div>
                  <div class="mb-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Archivos del paciente (todo el expediente)</div>
                  <table v-if="clinicalFiles.length" class="w-full text-sm">
                    <thead>
                      <tr class="border-b border-border text-left text-xs text-muted-foreground">
                        <th class="py-1.5 pr-2 font-medium">Título</th>
                        <th class="py-1.5 pr-2 font-medium">Tipo</th>
                        <th class="py-1.5 pr-2 font-medium">Folio</th>
                        <th class="py-1.5 pr-2 font-medium">Subió</th>
                        <th class="py-1.5 pr-2 font-medium">Fecha</th>
                        <th class="py-1.5 pr-2 font-medium">Tamaño</th>
                        <th class="py-1.5 text-right font-medium">Acciones</th>
                      </tr>
                    </thead>
                    <tbody>
                      <tr v-for="f in clinicalFiles" :key="f.id" class="border-b border-border/60">
                        <td class="py-1.5 pr-2 text-foreground"><span class="inline-flex items-center gap-1.5"><FileText class="h-3.5 w-3.5 shrink-0 text-muted-foreground" /> {{ f.title }}</span></td>
                        <td class="py-1.5 pr-2">{{ f.kind_label }}</td>
                        <td class="py-1.5 pr-2 font-mono text-xs tabular-nums">{{ f.study_id ? `#${f.study_id}` : '—' }}</td>
                        <td class="py-1.5 pr-2 text-muted-foreground">{{ f.uploaded_by || '—' }}</td>
                        <td class="py-1.5 pr-2 font-mono text-xs tabular-nums">{{ formatDate(f.created_at) }}</td>
                        <td class="py-1.5 pr-2 font-mono text-xs tabular-nums">{{ fileSize(f.size) }}</td>
                        <td class="py-1.5 text-right">
                          <a :href="`/clinical-files/${f.id}/view`" target="_blank" title="Ver / descargar" class="inline-flex h-7 w-7 items-center justify-center rounded-md text-muted-foreground hover:bg-muted hover:text-foreground">
                            <ExternalLink class="h-4 w-4" />
                          </a>
                          <button type="button" @click="deleteClinicalFile(f)" title="Eliminar" class="inline-flex h-7 w-7 items-center justify-center rounded-md text-muted-foreground hover:bg-muted hover:text-rose-600">
                            <Trash2 class="h-4 w-4" />
                          </button>
                        </td>
                      </tr>
                    </tbody>
                  </table>
                  <p v-else class="py-2 text-xs text-muted-foreground">Sin archivos anexados en el expediente de este paciente.</p>
                </div>
              </div>
            </TabsContent>

            <TabsContent value="fotografias">
              <div v-if="recommendedViews.length" class="mb-3 rounded-lg border border-sky-200 bg-sky-50 p-3 text-xs text-sky-900">
                <span class="font-semibold">Protocolo fotográfico del servicio:</span>
                <span v-for="(v, i) in recommendedViews" :key="i" class="ml-1 inline-block rounded bg-white/80 px-1.5 py-0.5">{{ v }}</span>
                <span class="ml-2 text-sky-700">Serie estándar: preoperatorio, 7 días, 1 / 3 / 6 / 12 meses (misma distancia, fondo y exposición).</span>
              </div>
              <div class="space-y-5">
                <div class="flex items-start gap-2.5 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2.5 text-xs text-amber-800">
                  <ShieldCheck class="mt-0.5 h-4 w-4 shrink-0" />
                  <span>Las fotografías clínicas son <strong>datos personales sensibles</strong>. Requieren consentimiento fotográfico del paciente; su acceso queda en la bitácora y no deben usarse para fines distintos al expediente.</span>
                </div>

                <div class="rounded-lg border border-border bg-card p-4">
                  <div class="mb-3 text-sm font-semibold text-foreground">Agregar fotografía</div>
                  <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div>
                      <Label class="mb-1 block text-xs">Etapa</Label>
                      <Select v-model="photoCategory">
                        <option value="pre_qx">Pre-QX</option>
                        <option value="post_qx_inmediato">Post-QX inmediato</option>
                        <option value="seguimiento">Seguimiento</option>
                      </Select>
                    </div>
                    <div>
                      <Label class="mb-1 block text-xs">Fecha de captura</Label>
                      <Input v-model="photoCapturedAt" type="datetime-local" />
                    </div>
                  </div>
                  <div class="mt-3">
                    <Label class="mb-1 block text-xs">Imagen (JPG/PNG/WebP, máx. 15 MB)</Label>
                    <input id="photo-file-input" type="file" accept="image/jpeg,image/png,image/webp" @change="onPhotoFile"
                      class="block w-full text-sm text-muted-foreground file:mr-3 file:rounded-md file:border-0 file:bg-primary file:px-3 file:py-2 file:text-sm file:font-medium file:text-white hover:file:opacity-90" />
                  </div>
                  <div class="mt-3">
                    <Label class="mb-1 block text-xs">Nota (opcional)</Label>
                    <Input v-model="photoNotes" placeholder="Ej. proyección frontal, ángulo derecho…" />
                  </div>
                  <div class="mt-3 flex justify-end">
                    <Button variant="primary" size="sm" :disabled="!photoFile || photoUploading" @click="uploadPhoto">
                      <Upload class="h-4 w-4" /> {{ photoUploading ? 'Subiendo…' : 'Subir fotografía' }}
                    </Button>
                  </div>
                </div>

                <div v-for="(label, cat) in photoCategories" :key="cat">
                  <div class="mb-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">{{ label }}</div>
                  <div v-if="photosByCategory[cat]?.length" class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
                    <div v-for="p in photosByCategory[cat]" :key="p.id" class="group relative overflow-hidden rounded-lg border border-border bg-muted">
                      <img :src="p.url" :alt="label" class="aspect-square w-full object-cover" loading="lazy" />
                      <button type="button" @click="deletePhoto(p.id)" title="Eliminar"
                        class="absolute right-1.5 top-1.5 hidden h-7 w-7 items-center justify-center rounded-md bg-white/90 text-rose-600 shadow group-hover:flex hover:bg-white">
                        <Trash2 class="h-4 w-4" />
                      </button>
                      <div class="px-2 py-1.5 text-[11px] text-muted-foreground">
                        <div v-if="p.captured_at">{{ p.captured_at }}</div>
                        <div v-if="p.notes" class="truncate" :title="p.notes">{{ p.notes }}</div>
                      </div>
                    </div>
                  </div>
                  <p v-else class="py-2 text-xs text-muted-foreground">Sin fotografías en esta etapa.</p>
                </div>
              </div>
            </TabsContent>

            <!-- Pestaña: Antes / Después (set fotográfico protocolizado, NO imprimible) -->
            <TabsContent value="antes_despues">
              <BeforeAfterTab
                :study="selectedStudy"
                :views="photoViews"
                :body-areas="photoBodyAreas"
                :can-write="canWriteNotes"
                :format-date="formatDate"
                :csrf-token="xsrfToken"
              />
            </TabsContent>

            <!-- Implantes / prótesis (trazabilidad) -->
            <TabsContent value="implantes">
              <div class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-xs text-amber-800">
                <ShieldCheck class="mr-1 inline h-3.5 w-3.5" /> Registro de <strong>tecnovigilancia (COFEPRIS)</strong>: anote número de serie, lote y caducidad de cada dispositivo. Queda vinculado al expediente y en la bitácora.
              </div>

              <div v-if="implants.length" class="mt-3 flex justify-end">
                <Button variant="secondary" size="sm" @click="openPrint('tarjeta-implante')"><Printer class="h-3.5 w-3.5" /> Imprimir tarjeta(s) de implante</Button>
              </div>

              <div class="mt-4 rounded-lg border border-border bg-muted/30 p-4">
                <h3 class="mb-3 text-sm font-semibold text-foreground">Registrar implante / prótesis</h3>
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                  <div class="space-y-1.5 sm:col-span-2 lg:col-span-1">
                    <Label>Implante / prótesis *</Label>
                    <Input v-model="implantForm.description" placeholder="ej. Implante mamario de silicón" />
                  </div>
                  <div class="space-y-1.5"><Label>Marca / fabricante</Label><Input v-model="implantForm.brand" placeholder="ej. Mentor" /></div>
                  <div class="space-y-1.5"><Label>Modelo / referencia</Label><Input v-model="implantForm.model" placeholder="ej. MemoryGel 350cc" /></div>
                  <div class="space-y-1.5"><Label>Número de serie</Label><Input v-model="implantForm.serial_number" placeholder="ej. SN-00123" /></div>
                  <div class="space-y-1.5"><Label>Lote</Label><Input v-model="implantForm.lot_number" placeholder="ej. L-2026-08" /></div>
                  <div class="space-y-1.5 sm:col-span-2"><Label>UDI (código único del dispositivo)</Label><Input v-model="implantForm.udi" placeholder="escanee o copie el UDI de la caja" class="font-mono" /></div>
                  <div class="space-y-1.5">
                    <Label>Superficie</Label>
                    <Select v-model="implantForm.surface"><option value="">—</option><option value="lisa">Lisa</option><option value="microtexturizada">Microtexturizada</option><option value="texturizada">Texturizada</option></Select>
                  </div>
                  <div class="space-y-1.5">
                    <Label>Plano</Label>
                    <Select v-model="implantForm.plane"><option value="">—</option><option value="subglandular">Subglandular</option><option value="subfascial">Subfascial</option><option value="dual">Dual</option><option value="submuscular">Submuscular</option><option value="na">N/A</option></Select>
                  </div>
                  <div class="space-y-1.5"><Label>Volumen (cc)</Label><Input v-model.number="implantForm.volume_cc" type="number" min="1" class="font-mono tabular-nums" /></div>
                  <div class="space-y-1.5">
                    <Label>Vía de acceso</Label>
                    <Select v-model="implantForm.access_route"><option value="">—</option><option value="surco">Surco submamario</option><option value="periareolar">Periareolar</option><option value="axilar">Axilar</option><option value="na">N/A</option></Select>
                  </div>
                  <div class="space-y-1.5"><Label>Garantía del fabricante</Label><Input v-model="implantForm.warranty_ref" placeholder="programa/póliza y vigencia" /></div>
                  <div class="space-y-1.5"><Label>Caducidad</Label><Input v-model="implantForm.expiry_date" type="date" /></div>
                  <div class="space-y-1.5">
                    <Label>Lateralidad</Label>
                    <Select v-model="implantForm.laterality">
                      <option value="na">N/A</option>
                      <option value="izquierdo">Izquierdo</option>
                      <option value="derecho">Derecho</option>
                      <option value="bilateral">Bilateral</option>
                    </Select>
                  </div>
                  <div class="space-y-1.5"><Label>Cantidad</Label><Input v-model.number="implantForm.quantity" type="number" min="1" /></div>
                  <div class="space-y-1.5 sm:col-span-2 lg:col-span-3"><Label>Nota (opcional)</Label><Input v-model="implantForm.notes" placeholder="Observaciones" /></div>
                </div>
                <div class="mt-3 flex justify-end">
                  <Button variant="primary" size="sm" :disabled="!implantForm.description || implantSaving" @click="addImplant">
                    <Plus class="h-4 w-4" /> {{ implantSaving ? 'Guardando…' : 'Registrar implante' }}
                  </Button>
                </div>
              </div>

              <div class="mt-4">
                <table class="w-full text-sm">
                  <thead>
                    <tr class="border-b border-border text-left text-xs text-muted-foreground">
                      <th class="py-2">Implante</th><th>Marca / Modelo</th><th>No. serie</th><th>Lote</th><th>Caducidad</th><th>Lat.</th><th class="text-center">Cant.</th><th></th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="i in implants" :key="i.id" class="border-b border-border/60">
                      <td class="py-2 text-foreground">{{ i.description }}<div v-if="i.notes" class="text-xs text-muted-foreground">{{ i.notes }}</div></td>
                      <td class="text-muted-foreground">{{ [i.brand, i.model].filter(Boolean).join(' · ') || '—' }}</td>
                      <td class="font-mono tabular-nums">{{ i.serial_number || '—' }}</td>
                      <td class="font-mono tabular-nums">{{ i.lot_number || '—' }}</td>
                      <td class="font-mono tabular-nums">{{ i.expiry_date || '—' }}</td>
                      <td>{{ implantLaterality[i.laterality] || '—' }}</td>
                      <td class="text-center">{{ i.quantity }}</td>
                      <td class="text-right whitespace-nowrap">
                        <Badge v-if="i.card_delivered_at" tone="emerald" class="mr-1">Tarjeta entregada</Badge>
                        <Button v-else variant="ghost" size="sm" class="mr-1 text-xs" title="Marcar tarjeta entregada a la paciente" @click="markImplantCard(i.id)">Entregar tarjeta</Button>
                        <Button variant="ghost" size="icon" class="h-8 w-8 text-destructive" @click="deleteImplant(i.id)"><Trash2 class="h-4 w-4" /></Button>
                      </td>
                    </tr>
                    <tr v-if="!implants.length"><td colspan="8" class="py-4 text-center text-xs text-muted-foreground">Sin implantes registrados.</td></tr>
                  </tbody>
                </table>
              </div>
            </TabsContent>

            <!-- Histopatología: solicitud de estudio + etiqueta de muestra -->
            <TabsContent value="histopatologia">
              <div class="rounded-lg border border-border bg-muted/30 p-4">
                <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                  <h3 class="text-sm font-semibold text-foreground">Solicitud de Estudio Histopatológico</h3>
                  <SmartDictateButton
                    :fields="PATHOLOGY_DICTATION_FIELDS"
                    :context="`Solicitud de estudio histopatológico (espécimen, diagnóstico clínico y observaciones para el patólogo). ${dictationPatientCtx}`"
                    @apply="(vals) => applyDictationToStructured(pathologyForm, vals)"
                  />
                </div>
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                  <div class="space-y-1.5"><Label>Médico Patólogo</Label><Input v-model="pathologyForm.pathologist_name" list="patologos-catalogo" placeholder="Elige del directorio o escribe el nombre" /><datalist id="patologos-catalogo"><option v-for="n in pathologistsCat" :key="n" :value="n" /></datalist></div>
                  <div class="space-y-1.5"><Label>Espécimen / Pieza</Label><Input v-model="pathologyForm.specimen" placeholder="ej. Tejido mamario, cuadrante superior" /></div>
                  <div class="space-y-1.5">
                    <Label>Tipo</Label>
                    <Select v-model="pathologyForm.type">
                      <option value="transoperatorio">Trans-operatorio</option>
                      <option value="definitivo">Definitivo</option>
                    </Select>
                  </div>
                  <div class="space-y-1.5"><Label>Fecha de toma de muestra</Label><Input v-model="pathologyForm.sample_date" type="date" /></div>
                  <div class="space-y-1.5 sm:col-span-2 lg:col-span-2"><Label>Diagnóstico</Label><Input v-model="pathologyForm.diagnosis" placeholder="Diagnóstico clínico" /></div>
                  <div class="space-y-1.5 sm:col-span-2 lg:col-span-3"><Label>Observaciones</Label><Textarea v-model="pathologyForm.observations" rows="2" /></div>
                </div>
                <div class="mt-3 flex justify-end">
                  <Button variant="primary" size="sm" :disabled="pathologySaving" @click="savePathology">
                    <Plus class="h-4 w-4" /> {{ pathologySaving ? 'Guardando…' : 'Registrar solicitud' }}
                  </Button>
                </div>
              </div>

              <div class="mt-4 space-y-2">
                <div v-for="p in selectedStudy.pathology_studies" :key="p.id" class="rounded-md border border-border bg-card p-3 text-sm">
                  <div class="flex flex-wrap items-center justify-between gap-2">
                    <span class="font-mono text-xs font-semibold tabular-nums text-primary">{{ p.folio }}</span>
                    <Select :model-value="p.status" class="h-7 w-44 text-xs" @update:model-value="(v) => updatePathologyStatus(p, v)">
                      <option v-for="(label, k) in pathologyStatuses" :key="k" :value="k">{{ label }}</option>
                    </Select>
                  </div>
                  <p class="mt-1 text-foreground">{{ p.specimen || '—' }} <span class="text-xs text-muted-foreground">· {{ pathologyTypes[p.type] || '—' }}</span></p>
                  <p v-if="p.diagnosis" class="mt-0.5 text-xs text-muted-foreground">Dx: {{ p.diagnosis }}</p>
                  <div class="mt-2 flex items-center gap-2">
                    <Button variant="secondary" size="sm" @click="openPrintPathology(p.id, 'solicitud')"><Printer class="h-3.5 w-3.5" /> Solicitud</Button>
                    <Button variant="secondary" size="sm" @click="openPrintPathology(p.id, 'etiqueta')"><Printer class="h-3.5 w-3.5" /> Etiqueta de muestra</Button>
                    <Button variant="ghost" size="icon" class="ml-auto h-8 w-8 text-destructive" @click="deletePathology(p.id)"><Trash2 class="h-4 w-4" /></Button>
                  </div>
                </div>
                <p v-if="!selectedStudy.pathology_studies?.length" class="py-4 text-center text-xs text-muted-foreground">Sin solicitudes de histopatología.</p>
              </div>
            </TabsContent>

            <!-- Pestaña: Terapias de rehabilitación (SPEC §3).
                 La paciente de rehabilitación es la MISMA paciente post-quirúrgica: la sesión
                 se liga al expediente abierto, no se crea un padrón paralelo. -->
            <TabsContent value="terapias">
              <div class="rounded-lg border border-border bg-muted/30 p-3 text-xs text-muted-foreground">
                <Activity class="mr-1 inline h-3.5 w-3.5" /> Rehabilitación posquirúrgica de
                <strong class="text-foreground">{{ selectedStudy.patient?.paternal_last_name }} {{ selectedStudy.patient?.maternal_last_name }}, {{ selectedStudy.patient?.first_name }}</strong>.
                Las sesiones quedan en su expediente y alimentan el <strong class="text-foreground">reporte semanal</strong>.
              </div>

              <div class="mt-3 flex justify-end">
                <Button variant="secondary" size="sm" @click="openPrint('terapias')">
                  <Printer class="h-3.5 w-3.5" /> Imprimir hoja de terapias
                </Button>
              </div>

              <div class="mt-3 rounded-lg border border-border bg-muted/30 p-4">
                <h3 class="mb-3 text-sm font-semibold text-foreground">Registrar sesión de terapia</h3>
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                  <div class="space-y-1.5">
                    <Label>Tipo de terapia *</Label>
                    <Select v-model="therapyForm.therapy_type_id">
                      <option value="">Seleccione…</option>
                      <option v-for="t in therapyTypes" :key="t.id" :value="t.id">{{ t.name }}</option>
                    </Select>
                  </div>
                  <div class="space-y-1.5">
                    <Label>Fecha y hora *</Label>
                    <Input v-model="therapyForm.scheduled_at" type="datetime-local" />
                  </div>
                  <div class="space-y-1.5">
                    <Label>No. de sesión</Label>
                    <Input v-model.number="therapyForm.session_number" type="number" min="1"
                           placeholder="automático" class="font-mono tabular-nums" />
                  </div>
                  <div class="flex items-end pb-1">
                    <label class="flex items-center gap-2 text-sm text-foreground">
                      <input v-model="therapyForm.attended" type="checkbox" class="h-4 w-4 rounded border-input" />
                      La sesión ya se dio (asistió)
                    </label>
                  </div>
                  <div class="space-y-1.5 sm:col-span-2 lg:col-span-4">
                    <Label>Notas de la sesión</Label>
                    <Textarea v-model="therapyForm.notes" rows="2" placeholder="Evolución, tolerancia, indicaciones…" />
                  </div>
                </div>
                <div class="mt-3 flex justify-end">
                  <Button variant="primary" size="sm"
                          :disabled="!therapyForm.therapy_type_id || !therapyForm.scheduled_at || therapySaving"
                          @click="addTherapySession">
                    <Plus class="h-4 w-4" /> {{ therapySaving ? 'Guardando…' : 'Registrar sesión' }}
                  </Button>
                </div>
                <p v-if="!therapyTypes.length" class="mt-2 text-xs text-amber-700">
                  No hay tipos de terapia dados de alta. Se capturan en Catálogos → Terapias de rehabilitación.
                </p>
              </div>

              <div class="mt-4">
                <table class="w-full text-sm">
                  <thead>
                    <tr class="border-b border-border text-left text-xs text-muted-foreground">
                      <th class="py-2 text-center">Sesión</th><th>Fecha</th><th>Hora</th><th>Terapia</th>
                      <th>Terapeuta</th><th class="text-center">Asistió</th><th></th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="s in therapySessions" :key="s.id" class="border-b border-border/60">
                      <td class="py-2 text-center font-mono tabular-nums">{{ s.session_number }}</td>
                      <td class="font-mono tabular-nums">{{ s.date }}</td>
                      <!-- La hora viene YA formateada del servidor: aquí no se reinterpreta. -->
                      <td class="font-mono tabular-nums">{{ s.time }}</td>
                      <td class="text-foreground">
                        {{ s.therapy }}
                        <div v-if="s.notes" class="text-xs text-muted-foreground">{{ s.notes }}</div>
                      </td>
                      <td class="text-muted-foreground">{{ s.therapist }}</td>
                      <td class="text-center">
                        <Badge v-if="s.attended" tone="emerald">Asistió</Badge>
                        <span v-else class="text-xs text-muted-foreground">Citada</span>
                      </td>
                      <td class="whitespace-nowrap text-right">
                        <Button variant="ghost" size="sm" class="mr-1 text-xs" @click="toggleTherapyAttendance(s)">
                          {{ s.attended ? 'Quitar asistencia' : 'Marcar asistencia' }}
                        </Button>
                        <Button variant="ghost" size="icon" class="mr-1 h-8 w-8" title="Imprimir esta sesión"
                                @click="openPrint(`terapias?session=${s.id}`)">
                          <Printer class="h-4 w-4" />
                        </Button>
                        <Button variant="ghost" size="icon" class="h-8 w-8 text-destructive" @click="deleteTherapySession(s.id)">
                          <Trash2 class="h-4 w-4" />
                        </Button>
                      </td>
                    </tr>
                    <tr v-if="!therapySessions.length">
                      <td colspan="7" class="py-4 text-center text-xs text-muted-foreground">Sin sesiones de terapia registradas.</td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </TabsContent>

            <!-- DIETA: orden de dieta del episodio (porte del módulo de Nutrición del EMR).
                 Cambio de dieta = orden nueva; la previa se finaliza (historial NOM-004). -->
            <TabsContent value="dieta">
              <div v-if="activeDietOrder" class="mb-4 rounded-lg border p-4" :class="activeDietOrder.is_npo ? 'border-rose-200 bg-rose-50/60' : 'border-emerald-200 bg-emerald-50/60'">
                <div class="flex flex-wrap items-center justify-between gap-2">
                  <div>
                    <p class="text-xs uppercase text-muted-foreground">Dieta activa</p>
                    <p class="text-base font-semibold text-foreground">
                      {{ activeDietOrder.diet_type }}
                      <span v-if="activeDietOrder.is_npo" class="ml-1 text-sm font-semibold text-rose-700">— AYUNO (NPO)</span>
                    </p>
                    <p class="mt-0.5 text-xs text-muted-foreground">
                      <span class="font-mono tabular-nums">{{ activeDietOrder.folio }}</span>
                      · desde {{ activeDietOrder.starts_at }} · indicó {{ activeDietOrder.ordered_by ?? '—' }}
                    </p>
                    <p v-if="activeDietOrder.restrictions" class="mt-1 text-xs text-foreground">Restricciones: {{ activeDietOrder.restrictions }}</p>
                  </div>
                  <div class="flex gap-2">
                    <Button variant="secondary" size="sm" @click="openPrintWindow(`/diet-orders/${activeDietOrder.id}/print`)"><Printer class="h-3.5 w-3.5" /> Orden</Button>
                    <Button variant="ghost" size="sm" @click="suspendDietOrder(activeDietOrder)">Suspender</Button>
                  </div>
                </div>
              </div>

              <!-- Seguridad alimentaria: alergias del expediente en el punto donde se decide la dieta. -->
              <div v-if="dietAllergies.length" class="mb-4 rounded-lg border border-rose-200 bg-rose-500/10 p-3">
                <p class="text-xs font-semibold uppercase tracking-wide text-rose-700">Alergias del paciente</p>
                <p class="mt-0.5 text-sm text-foreground">
                  <template v-for="(a, i) in dietAllergies" :key="a.id">{{ a.substance }}<span v-if="a.severity" class="text-xs text-rose-700"> ({{ a.severity }})</span><template v-if="i < dietAllergies.length - 1">, </template></template>
                </p>
              </div>

              <div class="rounded-lg border border-border bg-muted/30 p-4">
                <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                  <h3 class="text-sm font-semibold text-foreground">
                    {{ activeDietOrder ? 'Cambiar dieta (orden nueva)' : 'Indicar dieta del episodio' }}
                  </h3>
                  <SmartDictateButton
                    :fields="DIET_DICTATION_FIELDS"
                    :context="`Orden de dieta hospitalaria. ${dictationPatientCtx}${dietAllergies.length ? ' Alergias del paciente: ' + dietAllergies.map((a) => a.substance).join(', ') + '.' : ''}`"
                    @apply="applyDietDictation"
                  />
                </div>
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                  <div class="space-y-1.5">
                    <Label>Dieta</Label>
                    <Select v-model="dietForm.diet_type_id" @update:model-value="applyDietDefaults">
                      <option :value="null" disabled>Selecciona la dieta…</option>
                      <option v-for="t in dietTypesCatalog" :key="t.id" :value="t.id">{{ t.name }}</option>
                    </Select>
                  </div>
                  <div class="space-y-1.5">
                    <Label>Restricciones</Label>
                    <Input v-model="dietForm.restrictions" placeholder="ej. sin irritantes, sin lácteos" />
                  </div>
                  <div class="space-y-1.5 sm:col-span-2">
                    <Label>Indicaciones a cocina / paciente</Label>
                    <Textarea v-model="dietForm.indications" rows="2" placeholder="Se precargan las indicaciones sugeridas de la dieta" />
                  </div>
                </div>
                <div class="mt-3 flex justify-end">
                  <Button variant="primary" size="sm" :disabled="dietSaving || !dietForm.diet_type_id" @click="saveDietOrder">
                    <Plus class="h-4 w-4" /> {{ dietSaving ? 'Guardando…' : 'Registrar orden de dieta' }}
                  </Button>
                </div>
              </div>

              <div class="mt-4 space-y-2">
                <div v-for="o in dietOrders" :key="o.id" class="rounded-md border border-border bg-card p-3 text-sm">
                  <div class="flex flex-wrap items-center justify-between gap-2">
                    <span class="font-mono text-xs font-semibold tabular-nums text-primary">{{ o.folio }}</span>
                    <span class="rounded-md px-2 py-0.5 text-xs font-medium" :class="dietStatusClass(o.status)">{{ o.status_label }}</span>
                  </div>
                  <p class="mt-1 text-foreground">
                    {{ o.diet_type }}
                    <span class="text-xs text-muted-foreground">· {{ o.starts_at }}<template v-if="o.ends_at"> → {{ o.ends_at }}</template></span>
                  </p>
                  <p v-if="o.restrictions" class="mt-0.5 text-xs text-muted-foreground">Restricciones: {{ o.restrictions }}</p>
                  <p v-if="o.suspend_reason" class="mt-0.5 text-xs text-amber-700">Suspendida: {{ o.suspend_reason }}</p>
                  <div class="mt-2 flex items-center gap-2">
                    <Button variant="secondary" size="sm" @click="openPrintWindow(`/diet-orders/${o.id}/print`)"><Printer class="h-3.5 w-3.5" /> Imprimir</Button>
                    <Button v-if="o.status === 'suspendida'" variant="ghost" size="sm" @click="setDietStatus(o, 'activa')">Reanudar</Button>
                  </div>
                </div>
                <p v-if="!dietOrders.length" class="py-4 text-center text-xs text-muted-foreground">Sin órdenes de dieta en este episodio.</p>
              </div>
            </TabsContent>
          </Tabs>
        </CardContent>
      </Card>

      <!-- Estado vacío -->
      <Card v-else class="lg:col-span-8">
        <CardContent class="flex min-h-[480px] flex-col items-center justify-center p-12 text-center">
          <div class="mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-muted">
            <ClipboardCheck class="h-8 w-8 text-[var(--text-subtle)]" />
          </div>
          <h2 class="mb-2 text-lg font-semibold text-foreground">Expediente del procedimiento</h2>
          <p class="max-w-md text-sm text-muted-foreground">
            Seleccione un procedimiento de la Bandeja de Procedimientos para ver los antecedentes clínicos,
            capturar el diagnóstico del reporte o registrar insumos.
          </p>
        </CardContent>
      </Card>
    </div>

    <!-- Modal: guardar plantilla -->
    <div v-if="saveTplModal" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" @click.self="saveTplModal = false">
      <div class="w-full max-w-md rounded-lg border border-border bg-card shadow-xl">
        <div class="border-b border-border px-5 py-3"><h3 class="text-sm font-semibold text-foreground">Guardar como plantilla</h3></div>
        <div class="space-y-3 px-5 py-4">
          <p class="text-xs text-muted-foreground">Se guarda el contenido actual (técnica, hallazgos e impresión) como tu plantilla personal. Tip: generaliza valores específicos (ej. "XX ml").</p>
          <div class="space-y-1.5">
            <label class="text-xs font-medium text-muted-foreground">Nombre de la plantilla</label>
            <Input v-model="newTplName" placeholder="Ej. Tórax normal — mi versión" />
          </div>
        </div>
        <div class="flex justify-end gap-2 border-t border-border px-5 py-3">
          <Button variant="secondary" size="sm" @click="saveTplModal = false">Cancelar</Button>
          <Button size="sm" :disabled="!newTplName.trim()" @click="saveAsTemplate"><Save class="h-4 w-4" /> Guardar</Button>
        </div>
      </div>
    </div>

    <!-- Hospital Escuela: modal de calificación de práctica (maestro) -->
    <div v-if="gradeModal" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" @click.self="gradeModal = false">
      <div class="w-full max-w-2xl rounded-lg border border-border bg-card shadow-xl">
        <div class="border-b border-border px-5 py-3">
          <h3 class="text-sm font-semibold text-foreground">Calificar práctica — {{ gradeTarget?.user?.name }}</h3>
        </div>
        <div class="max-h-[70vh] space-y-4 overflow-y-auto px-5 py-4">
          <!-- Práctica del residente (lectura) -->
          <div class="rounded-md border border-border bg-muted/20 p-3">
            <p class="mb-1 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Diagnóstico del residente</p>
            <p v-if="gradeTarget?.tecnica" class="text-xs"><span class="font-medium">Técnica:</span> {{ gradeTarget.tecnica }}</p>
            <p class="mt-1 whitespace-pre-wrap text-sm text-foreground">{{ gradeTarget?.text }}</p>
            <p v-if="gradeTarget?.impresion" class="mt-1 text-sm"><span class="font-medium">Impresión:</span> {{ gradeTarget.impresion }}</p>
          </div>

          <!-- Aviso cuando se llega desde "Finalizar": la oficial ya se guardó -->
          <div v-if="gradeFromFinalize" class="rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs text-emerald-700">
            Reporte oficial guardado. Calificación <strong>sugerida por concordancia</strong> con lo que escribió el residente — ajústala si quieres.
          </div>

          <!-- Calificación -->
          <div>
            <label class="text-sm font-medium text-muted-foreground">Calificación: <span class="font-bold text-primary">{{ gradeForm.grade }}/100</span>
              <span v-if="gradeFromFinalize" class="ml-1 text-xs font-normal text-muted-foreground">(sugerida)</span>
            </label>
            <input v-model.number="gradeForm.grade" type="range" min="0" max="100" class="mt-1 w-full accent-[var(--primary)]" />
          </div>
          <div class="space-y-1.5">
            <label class="text-sm font-medium text-muted-foreground">Retroalimentación / nota correctiva</label>
            <Textarea v-model="gradeForm.corrective_note" rows="3" placeholder="Qué hizo bien, qué corregir…" class="text-sm" />
          </div>
          <!-- La "versión oficial corregida" solo aplica cuando NO se finalizó desde el editor -->
          <details v-if="!gradeFromFinalize">
            <summary class="cursor-pointer text-xs font-medium text-muted-foreground">Escribir versión oficial corregida (opcional — doble diagnóstico)</summary>
            <div class="mt-2 space-y-2">
              <Textarea v-model="gradeForm.corrected_text" rows="6" placeholder="Texto del reporte oficial corregido (se firma aparte)…" class="text-sm" />
              <p class="text-xs text-muted-foreground">Si lo dejas vacío, solo se registra la calificación; la práctica del residente se conserva intacta.</p>
            </div>
          </details>
        </div>
        <div class="flex justify-end gap-2 border-t border-border px-5 py-3">
          <Button variant="secondary" size="sm" @click="gradeModal = false">Cancelar</Button>
          <Button size="sm" :disabled="gradeSaving" @click="submitGrade"><Star class="h-4 w-4" /> {{ gradeSaving ? 'Guardando…' : 'Calificar' }}</Button>
        </div>
      </div>
    </div>

    <!-- Dictado estructurado (Opus): preview para revisar y aplicar a los campos -->
    <div v-if="dictationPreview" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" @click.self="dictationPreview = null">
      <div class="flex max-h-[85vh] w-full max-w-2xl flex-col rounded-lg border border-border bg-card shadow-xl">
        <div class="flex items-center gap-2 border-b border-border px-5 py-3">
          <Mic class="h-4 w-4 text-primary" />
          <h3 class="text-sm font-semibold text-foreground">Dictado separado en secciones</h3>
          <span class="ml-auto text-[11px] text-muted-foreground">Revisa y aplica</span>
        </div>
        <div class="space-y-3 overflow-y-auto px-5 py-4">
          <div>
            <div class="flex items-center gap-2"><span class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Técnica / Procedimiento</span>
              <span v-if="dictationPreview.tecnica_sugerida" class="rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-medium text-amber-700">sugerido por IA</span>
            </div>
            <p class="mt-1 whitespace-pre-wrap rounded-md border border-border bg-muted/20 px-3 py-2 text-sm">{{ dictationPreview.tecnica || '—' }}</p>
          </div>
          <div>
            <span class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Hallazgos</span>
            <p class="mt-1 whitespace-pre-wrap rounded-md border border-border bg-muted/20 px-3 py-2 text-sm">{{ dictationPreview.hallazgos || '—' }}</p>
          </div>
          <div>
            <div class="flex items-center gap-2"><span class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Impresión diagnóstica</span>
              <span v-if="dictationPreview.impresion_sugerida" class="rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-medium text-amber-700">sugerido por IA</span>
            </div>
            <p class="mt-1 whitespace-pre-wrap rounded-md border border-border bg-muted/20 px-3 py-2 text-sm">{{ dictationPreview.impresion || '—' }}</p>
          </div>
          <div v-if="(dictationPreview.diagnoses || []).length">
            <span class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Diagnósticos (CIE-10 / CIE-11)</span>
            <div class="mt-1 flex flex-wrap gap-1.5">
              <span v-for="(d, i) in dictationPreview.diagnoses" :key="i"
                    class="inline-flex items-center gap-1 rounded-md border px-2 py-1 text-xs"
                    :class="d.unmatched ? 'border-amber-200 bg-amber-50 text-amber-700' : 'border-sky-200 bg-sky-50 text-sky-700'">
                <span class="font-mono font-semibold">{{ d.code }}</span>
                <span class="max-w-[16rem] truncate">{{ d.description }}</span>
                <span v-if="d.ai_suggested" class="text-[10px] opacity-70">· IA</span>
                <span v-if="d.unmatched" class="text-[10px]">· sin match</span>
              </span>
            </div>
          </div>
        </div>
        <div class="flex flex-wrap justify-end gap-2 border-t border-border px-5 py-3">
          <Button variant="ghost" size="sm" @click="dictationPreview = null">Descartar</Button>
          <Button variant="secondary" size="sm" @click="applyDictation({ append: true })">Agregar a lo existente</Button>
          <Button size="sm" @click="applyDictation()"><CheckCircle2 class="h-4 w-4" /> Aplicar</Button>
        </div>
      </div>
    </div>

    <!-- Cancelar procedimiento: motivo obligatorio -->
    <div v-if="cancelModal" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" @click.self="cancelModal = false">
      <div class="w-full max-w-md rounded-lg border border-border bg-card shadow-xl">
        <div class="border-b border-border px-5 py-3"><h3 class="text-sm font-semibold text-rose-700">Cancelar procedimiento</h3></div>
        <div class="space-y-3 px-5 py-4">
          <p class="text-xs text-muted-foreground">El procedimiento quedará <strong>cancelado</strong>. Indica el motivo (p. ej. el paciente no toleró el procedimiento). El cobro se conserva en el registro.</p>
          <div class="space-y-1.5">
            <label class="text-xs font-medium text-muted-foreground">Motivo de cancelación</label>
            <Textarea v-model="cancelReason" rows="3" placeholder="Motivo…" class="text-sm" />
          </div>
        </div>
        <div class="flex justify-end gap-2 border-t border-border px-5 py-3">
          <Button variant="secondary" size="sm" @click="cancelModal = false">Cerrar</Button>
          <Button size="sm" variant="destructive" :disabled="cancelSaving || !cancelReason.trim()" @click="submitCancel">
            <Ban class="h-4 w-4" /> {{ cancelSaving ? 'Cancelando…' : 'Cancelar procedimiento' }}
          </Button>
        </div>
      </div>
    </div>

    <!-- Hospital Escuela: tarjeta de logro desbloqueado (con confeti) -->
    <transition name="achv-pop">
      <div v-if="achievementToast.length" class="pointer-events-none fixed inset-x-0 top-20 z-[60] flex flex-col items-center gap-2 px-4">
        <div v-for="(a, i) in achievementToast" :key="i"
             class="pointer-events-auto flex items-center gap-3 rounded-xl border border-amber-300 bg-card px-5 py-3 shadow-2xl ring-1 ring-amber-200">
          <div class="flex h-11 w-11 items-center justify-center rounded-full bg-gradient-to-br from-amber-400 to-amber-600 text-white">
            <Trophy class="h-6 w-6" />
          </div>
          <div>
            <p class="text-[11px] font-semibold uppercase tracking-wider text-amber-600">¡Logro desbloqueado!</p>
            <p class="text-sm font-semibold text-foreground">{{ a.name }}</p>
            <p v-if="a.points" class="text-xs text-muted-foreground">+{{ a.points }} XP</p>
          </div>
        </div>
      </div>
    </transition>

    <SignedDocumentsDialog v-model:open="signedOpen" :study-id="selectedStudy?.id ?? null" />
  </AppLayout>

    <!-- Quitar una respuesta del checklist de cirugía segura se confirma y se registra. -->
    <Dialog :open="!!desmarcarPendiente" title="Quitar respuesta"
            @update:open="v => { if (!v) desmarcarPendiente = null; }">
      <div class="space-y-4 p-5">
        <h2 class="text-base font-semibold text-foreground">¿Quitar esta respuesta?</h2>
        <p class="text-sm text-muted-foreground">{{ desmarcarPendiente?.label }}</p>
        <p class="text-sm text-muted-foreground">
          El ítem vuelve a «sin responder», pero <span class="font-medium text-foreground">no se
          borra el rastro</span>: queda escrito qué decía antes, quién lo había marcado y a qué
          hora. El checklist de cirugía segura es el documento que una revisión pide ver, y la
          NOM-004 exige que las correcciones dejen constancia.
        </p>
        <div class="flex justify-end gap-2">
          <Button variant="ghost" @click="desmarcarPendiente = null">Cancelar</Button>
          <Button variant="destructive" @click="confirmarDesmarcar">Quitar respuesta</Button>
        </div>
      </div>
    </Dialog>

</template>

<script setup>
import { useForm, router, usePage } from '@inertiajs/vue3';
import { ref, computed, watch, nextTick, onBeforeUnmount, onMounted } from 'vue';
import { confettiBurst } from '@/lib/confetti';
import AppLayout from '@/Layouts/AppLayout.vue';
import DiagnosisManager from '@/Components/DiagnosisManager.vue';
import SmartDictateButton from '@/Components/SmartDictateButton.vue';
import BeforeAfterTab from '@/Components/clinical/BeforeAfterTab.vue';
import PreAnesthesiaForm from '@/Components/anesthesia/PreAnesthesiaForm.vue';
import TransAnesthesiaForm from '@/Components/anesthesia/TransAnesthesiaForm.vue';
import RecoveryPanel from '@/Components/anesthesia/RecoveryPanel.vue';
import { blankPreEval, blankTransSetup, blankBalance, mergeDeep } from '@/Components/anesthesia/shapes';
// F3c — enfermería, notas médicas, historia clínica e indicaciones (formatos de la clínica p. 8-26).
import NoteSchemaField from '@/Components/clinical/NoteSchemaField.vue';
import ClinicalHistoryForm from '@/Components/clinical/ClinicalHistoryForm.vue';
import MedicalOrdersPanel from '@/Components/clinical/MedicalOrdersPanel.vue';
import SurgicalNoteExtras from '@/Components/clinical/SurgicalNoteExtras.vue';
import NursingChartPanel from '@/Components/nursing/NursingChartPanel.vue';
import NursingIntraopFields from '@/Components/nursing/NursingIntraopFields.vue';
import TransopTimesPanel from '@/Components/nursing/TransopTimesPanel.vue';
import NursingShortStayFields from '@/Components/nursing/NursingShortStayFields.vue';
import { emptyStructured as emptyStructuredFor, mergeStructured, hasContent } from '@/lib/noteSchema';
import { emptyIntraop, emptyShortStay } from '@/lib/nursingForms';
import SignedDocumentsDialog from '@/Components/Signing/SignedDocumentsDialog.vue';
import { useAutosave } from '@/composables/useAutosave';
import { cn } from '@/lib/utils';
import { Card, CardHeader, CardTitle, CardContent } from '@/Components/ui/card';
import MaterialPicker from '@/Components/MaterialPicker.vue';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Textarea } from '@/Components/ui/textarea';
import { Tabs, TabsList, TabsTrigger, TabsContent } from '@/Components/ui/tabs';
import { Select } from '@/Components/ui/select';
import { Dialog } from '@/Components/ui/dialog';
import {
  FolderOpen, Search, FileEdit, Stethoscope, ClipboardList, ClipboardCheck,
  Save, CheckCircle2, FileText, Plus, Trash2, Mail, MessageCircle, AlertTriangle,
  History, FilterX, Syringe, ShieldCheck, FileSignature, Lock, HeartPulse, Scissors, BedDouble,
  Mic, Square, Loader2, Bot, Send, Image as ImageIcon, Upload, Sparkles, Package,
  Link as LinkIcon, ExternalLink, ChevronLeft, ChevronRight,
  LogIn, LogOut, FileCheck, Activity, Pill, GraduationCap, Clock, Star, Trophy, Ban, X, User,
  Printer, ChevronDown, FlaskConical, Columns2, Utensils,
} from 'lucide-vue-next';

const props = defineProps({
  // Patólogos del directorio (Catálogos → Patólogos): sugerencias, no restricción.
  pathologistsCat: { type: Array, default: () => [] },
  studies: Array,
  materials: Array,
  radiologists: { type: Array, default: () => [] },
  statuses: { type: Array, default: () => [] },
  checklistItems: { type: Object, default: () => ({}) },
  consentTypes: { type: Object, default: () => ({}) },
  // Texto vigente de las plantillas de consentimiento de la clínica, por tipo (Doc. Legales).
  consentTemplates: { type: Object, default: () => ({}) },
  admissionTypes: { type: Object, default: () => ({}) },
  labTests: { type: Object, default: () => ({}) },
  requiredPreop: { type: Array, default: () => [] },
  anesthesiaTechniques: { type: Object, default: () => ({}) },
  availableTrays: { type: Array, default: () => [] },
  anesthesiaCatalog: { type: Object, default: () => ({}) },
  recoveryCatalog: { type: Object, default: () => ({}) },
  surgicalNoteTypes: { type: Object, default: () => ({}) },
  expedienteNoteTypes: { type: Object, default: () => ({}) },
  expedienteNoteSchemas: { type: Object, default: () => ({}) },
  vitalsFields: { type: Object, default: () => ({}) },
  kardexRoutes: { type: Array, default: () => [] },
  surgeonsCat: { type: Array, default: () => [] },
  anesthesiologistsCat: { type: Array, default: () => [] },
  nursesCat: { type: Array, default: () => [] },
  // Médicos credencializados con su cédula profesional (receta controlada COFEPRIS).
  doctorsCat: { type: Array, default: () => [] },
  canWriteNotes: { type: Boolean, default: false },
  diagnosisKinds: { type: Object, default: () => ({}) },
  // Catálogos del set fotográfico protocolizado (pestaña «Antes / Después»).
  photoViews: { type: Object, default: () => ({}) },
  photoBodyAreas: { type: Object, default: () => ({}) },
  woundClassifications: { type: Object, default: () => ({}) },
  availableBeds: { type: Array, default: () => [] },
  filters: Object,
  successMessage: String,
  errorMessage: String,
  unlockedAchievements: { type: Array, default: () => [] },
  canCancel: { type: Boolean, default: false },
  decisionImplantesTemplate: { type: String, default: '' },
});

const filterForm = useForm({
  search: props.filters.search || '',
  start_date: props.filters.start_date || '',
  end_date: props.filters.end_date || '',
  medico_id: props.filters.medico_id || null,
  status: props.filters.status || null,
  patient_id: props.filters.patient_id || null,
});

// ── Autocomplete de pacientes (Meilisearch): lista de posibles + click = todos sus procedimientos ──
const patientResults = ref([]);
const patientDropdownOpen = ref(false);
const patientLoading = ref(false);
const selectedPatientLabel = ref(props.filters.patient_label || '');
let patientTimer = null;

function onPatientInput() {
  // Si el usuario edita el texto, deja de estar "fijado" a un paciente.
  if (filterForm.patient_id) { filterForm.patient_id = null; selectedPatientLabel.value = ''; }
  clearTimeout(patientTimer);
  const q = (filterForm.search || '').trim();
  if (q.length < 2) { patientResults.value = []; patientDropdownOpen.value = false; return; }
  patientLoading.value = true;
  patientTimer = setTimeout(async () => {
    try {
      const res = await fetch(`/interpretations/patients/search?q=${encodeURIComponent(q)}`, {
        headers: { Accept: 'application/json' }, credentials: 'same-origin',
      });
      patientResults.value = await res.json();
      patientDropdownOpen.value = true;
    } catch { patientResults.value = []; } finally { patientLoading.value = false; }
  }, 280);
}

function selectPatient(p) {
  filterForm.patient_id = p.id;
  filterForm.search = p.full_name;
  selectedPatientLabel.value = p.full_name;
  filterForm.start_date = ''; // un paciente tiene procedimientos de varias fechas → sin filtro de fecha
  filterForm.end_date = '';
  patientDropdownOpen.value = false;
  applyFilters();
}

function clearPatient() {
  filterForm.patient_id = null;
  filterForm.search = '';
  selectedPatientLabel.value = '';
  patientResults.value = [];
  applyFilters();
}
function closePatientDropdownSoon() {
  setTimeout(() => { patientDropdownOpen.value = false; }, 200);
}

// "Limpiar fechas" (paridad v1): manda fechas vacías explícitas → histórico completo.
const clearDates = () => {
  filterForm.start_date = '';
  filterForm.end_date = '';
  applyFilters();
};

const selectedStudy = ref(null);

// El servicio serializa la relación en snake_case (`study_types`): la cabecera y la bandeja
// leían `studyTypes` y por eso el nombre del procedimiento salía VACÍO en la cabecera y la
// bandeja se quedaba siempre en el genérico «Procedimiento». Se aceptan ambas formas.
const serviceName = (study) => study?.study_types?.[0]?.name ?? study?.studyTypes?.[0]?.name ?? '';

// `patients` NO tiene columna `sex`: la columna es `gender` y es texto libre. La cabecera
// leía `patient.sex`, que llegaba undefined, y el ternario imprimía «Femenino» para TODOS
// los pacientes (trampa ya pagada en la familia, ODT 22-ago-2026).
const patientGenderLabel = computed(() => {
  const g = `${selectedStudy.value?.patient?.gender ?? ''}`.trim();
  if (!g) return 'N/D';
  const initial = g[0].toUpperCase();
  if (initial === 'M') return 'Masculino';
  if (initial === 'F') return 'Femenino';
  return g.charAt(0).toUpperCase() + g.slice(1);
});
// Misma familia de bug: `patients.phone` no existe (la columna es `phone_primary`).
const patientPhone = computed(() => {
  const p = selectedStudy.value?.patient;
  return p?.phone_primary || p?.phone || '';
});

// Menú de impresión de documentos del procedimiento (PDF con membrete de la clínica).
const printMenuOpen = ref(false);
const signedOpen = ref(false);
// Un impreso por cada pestaña de la estación. Los formatos que acumulan registros
// (notas, evoluciones, enfermería, kárdex) imprimen la lista completa en orden
// cronológico: son documentos evolutivos del expediente, no una foto del último dato.
// Las notas clínicas se capturan en cuatro pestañas y su impreso las recorre todas: el
// backend las gatea con `view:proc.ingreso,proc.preoperatoria,proc.evoluciones,proc.egreso`.
const NOTE_TABS = ['ingreso', 'preoperatoria', 'evoluciones', 'egreso'];
//
// `tabs` es el ESPEJO EXACTO del `view:` que lleva la ruta del impreso en routes/web.php
// (grupo `proc.print.*`). El backend devuelve 404 a quien no ve la pestaña; listar aquí lo
// que el usuario no puede abrir solo produce clics que terminan en «no encontrado».
// `tabs: []` = impreso sin guardia de pestaña (ficha de identificación, documentos legales):
// se lista siempre. Basta ver UNA de las pestañas listadas (mismo criterio variádico que
// EnsureViewAllowed). Si cambias el `view:` de una ruta, cambia aquí también — el test
// ProcedureDocumentPrintTest verifica que ambos lados no se separen.
const PRINT_DOCS = [
  { slug: 'ficha-identificacion', label: 'Ficha de identificación', tabs: [] },
  { slug: 'solicitud', label: 'Hoja de datos del procedimiento', tabs: ['solicitud'] },
  { slug: 'hoja-ingreso', label: 'Hoja de ingreso (admisión)', tabs: ['admision'] },
  // Historia clínica (NOM-004 §6.1): es el formato que abre el expediente y faltaba en el menú
  // aunque el modelo siempre soportó el tipo. Igual que interconsulta, postoperatoria y traslado.
  // F3c: con formato propio (p. 8-9); se captura estructurada en la pestaña Nota de ingreso.
  { slug: 'historia-clinica', label: 'Historia clínica', tabs: NOTE_TABS },
  { slug: 'notas-clinicas?type=ingreso', label: 'Nota de ingreso', tabs: NOTE_TABS },
  { slug: 'notas-clinicas?type=pre_operatoria', label: 'Nota preoperatoria', tabs: NOTE_TABS },
  { slug: 'nota-quirurgica', label: 'Nota quirúrgica', tabs: ['notasqx'] },
  { slug: 'notas-clinicas?type=post_operatoria', label: 'Nota postoperatoria', tabs: NOTE_TABS },
  { slug: 'valoracion-preanestesica', label: 'Valoración pre-anestésica', tabs: ['anestesia'] },
  { slug: 'anestesia', label: 'Hoja de anestesia (trans-operatoria)', tabs: ['anestesia'] },
  { slug: 'notas-clinicas?type=evolucion', label: 'Notas de evolución', tabs: NOTE_TABS },
  // F3c: hoja de indicaciones médicas (p. 25) — la escribe el médico, la atiende enfermería.
  { slug: 'indicaciones', label: 'Hoja de indicaciones', tabs: ['evoluciones', 'kardex', 'enfermeria'] },
  { slug: 'notas-clinicas?type=interconsulta', label: 'Nota de interconsulta', tabs: NOTE_TABS },
  { slug: 'nota-egreso', label: 'Nota de egreso / alta', tabs: ['egreso'] },
  { slug: 'notas-clinicas?type=referencia_traslado', label: 'Referencia / traslado', tabs: NOTE_TABS },
  // Cirugía segura: es el formato que una revisión normativa pide primero (la lista de
  // verificación se firma y se archiva). No se saca del menú por ningún motivo.
  { slug: 'cirugia-segura', label: 'Cirugía segura (checklist)', tabs: ['checklist'] },
  // Los CONSENTIMIENTOS no entran al menú (petición explícita del 22-ago-2026: «en el menú no
  // pongas los consentimientos porque sería un menú muy extenso»). Se imprimen desde su propia
  // pestaña, que es donde se elige la plantilla y se registra la firma.
  { slug: 'notas-clinicas', label: 'Notas clínicas (todas)', tabs: NOTE_TABS },
  { slug: 'kardex', label: 'Kárdex de enfermería', tabs: ['kardex'] },
  { slug: 'enfermeria', label: 'Notas de enfermería', tabs: ['enfermeria'] },
  // F3c: formatos de enfermería del establecimiento (p. 12, 14 y 18).
  { slug: 'registro-enfermeria', label: 'Registro clínico de enfermería (gráfica)', tabs: ['enfermeria'] },
  { slug: 'registro-transoperatorio', label: 'Registro trans-operatorio', tabs: ['enfermeria'] },
  { slug: 'corta-estancia', label: 'Enfermería en corta estancia + time-out', tabs: ['enfermeria'] },
  { slug: 'valoracion-enfermeria', label: 'Valoración de enfermería (necesidades)', tabs: ['enfermeria'] },
  { slug: 'enfermeria-quirurgica', label: 'Enfermería — proceso quirúrgico', tabs: ['enfermeria'] },
  { slug: 'ucpa', label: 'Recuperación posanestésica (UCPA)', tabs: ['enfermeria', 'anestesia'] },
  { slug: 'receta', label: 'Hoja de indicaciones (receta)', tabs: ['recetas'] },
  // Receta de medicamento controlado (COFEPRIS): la misma receta, en el formato que exige un
  // medicamento de fracción I–III del art. 226 LGS — cantidad con letra, cédula del médico y
  // asiento en el libro de control. Se imprime «para registro» (decisión del 29-ago-2026).
  { slug: 'receta-controlada', label: 'Receta de medicamento controlado', tabs: ['recetas'] },
  { slug: 'laboratorios', label: 'Laboratorios y preoperatorios', tabs: ['laboratorios'] },
  { slug: 'insumos', label: 'Insumos consumidos', tabs: ['materiales'] },
  // CEYE por paciente/cirugía (formatos de la clínica p. 22-23).
  { slug: 'material-esteril', label: 'Comprobación de material estéril', tabs: ['materiales', 'enfermeria'] },
  { slug: 'indicadores-esterilizacion', label: 'Registro de indicadores de esterilización', tabs: ['materiales', 'enfermeria'] },
  // Terapias de rehabilitación (SPEC §3): la hoja completa de sesiones del expediente. La
  // sesión SUELTA se imprime desde la pestaña con `?session=`, sobre esta misma ruta.
  { slug: 'terapias', label: 'Hoja de terapias de rehabilitación', tabs: ['terapias'] },
  { slug: 'fotografias', label: 'Fotografías clínicas', tabs: ['fotografias'] },
  { slug: 'implantes', label: 'Implantes / trazabilidad', tabs: ['implantes'] },
  { slug: 'tarjeta-implante', label: 'Tarjeta de implante (paciente)', tabs: ['implantes'] },
  { slug: 'archivos', label: 'Índice del expediente (archivos)', tabs: ['archivos'] },
  // Documentos que se entregan y firman en admisión (la Hoja de Ingreso registra su entrega).
  { slug: 'legal/privacy_notice', label: 'Aviso de Privacidad (LFPDPPP)', tabs: [] },
  { slug: 'legal/patient_rights', label: 'Carta de Derechos de los Pacientes', tabs: [] },
];
// El menú lista UN formato por cada pestaña que el perfil ve, y nada más.
const printDocs = computed(() => PRINT_DOCS.filter((d) => !d.tabs.length || d.tabs.some(isTab)));
const openPrint = (slug) => {
  if (!selectedStudy.value) return;
  window.open(`/studies/${selectedStudy.value.id}/print/${slug}`, '_blank');
  printMenuOpen.value = false;
};
const activeTab = ref('interpretacion');
const selectedMaterials = ref([]);

// --- Pestañas visibles: control por usuario/rol (registro de vistas proc.*) ---
// El resolver del backend ya incorpora el flag global (ej. Expediente Quirúrgico) y el rol;
// aquí cada pestaña se muestra si su llave proc.<tab> está activa para el usuario.
const userViews = computed(() => usePage().props.auth?.views ?? {});
const ALL_PROC_TABS = [
  'interpretacion', 'residente', 'imagenes', 'materiales', 'solicitud', 'anestesia',
  'checklist', 'consentimientos', 'notasqx', 'enfermeria',
  'admision', 'laboratorios', 'archivos', 'ingreso', 'preoperatoria', 'evoluciones', 'egreso', 'kardex', 'recetas',
  // 'terapias' (rehabilitación posquirúrgica) va aquí y no en un módulo aparte: decisión de
  // el responsable del producto (2026-08-28). La paciente de rehabilitación es la MISMA paciente de la clínica.
  // 'antes_despues' es OTRA VISTA sobre las mismas `clinical_photos`, no otro
  // módulo: la separa `purpose` (comparativa vs expediente), y su set NO se imprime.
  'fotografias', 'antes_despues', 'implantes', 'histopatologia', 'terapias', 'dieta',
];
const visibleTabs = computed(() => ALL_PROC_TABS.filter((t) => userViews.value[`proc.${t}`] === true));
const isTab = (v) => visibleTabs.value.includes(v);

// --- Fotografías clínicas (Pre-QX / Post-QX inmediato / Seguimiento) ---
const photoCategories = { pre_qx: 'Pre-QX', post_qx_inmediato: 'Post-QX inmediato', seguimiento: 'Seguimiento' };
const recommendedViews = computed(() => selectedStudy.value?.study_types?.[0]?.photo_views ?? []);
const photos = ref([]);
const photoCategory = ref('pre_qx');
const photoFile = ref(null);
const photoCapturedAt = ref('');
const photoNotes = ref('');
const photoUploading = ref(false);
const photosByCategory = computed(() => {
  const g = { pre_qx: [], post_qx_inmediato: [], seguimiento: [] };
  for (const p of photos.value) (g[p.category] ||= []).push(p);
  return g;
});
const xsrfToken = () =>
  decodeURIComponent((document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN=')) || '=').split('=')[1] || '');
const loadPhotos = async () => {
  if (!selectedStudy.value) { photos.value = []; return; }
  try {
    const r = await fetch(`/studies/${selectedStudy.value.id}/photos`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    photos.value = (await r.json()).photos || [];
  } catch { photos.value = []; }
};
const onPhotoFile = (e) => { photoFile.value = e.target.files?.[0] || null; };
const uploadPhoto = async () => {
  if (!photoFile.value || !selectedStudy.value) return;
  photoUploading.value = true;
  try {
    const fd = new FormData();
    fd.append('category', photoCategory.value);
    fd.append('file', photoFile.value);
    if (photoCapturedAt.value) fd.append('captured_at', photoCapturedAt.value);
    if (photoNotes.value) fd.append('notes', photoNotes.value);
    const r = await fetch(`/studies/${selectedStudy.value.id}/photos`, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'X-XSRF-TOKEN': xsrfToken(), Accept: 'application/json' }, body: fd,
    });
    if (!r.ok && r.status !== 302) { alert('No se pudo subir la fotografía.'); return; }
    photoFile.value = null; photoNotes.value = ''; photoCapturedAt.value = '';
    const inp = document.getElementById('photo-file-input'); if (inp) inp.value = '';
    await loadPhotos();
  } finally { photoUploading.value = false; }
};
const deletePhoto = async (id) => {
  if (!confirm('¿Eliminar esta fotografía?')) return;
  await fetch(`/photos/${id}`, { method: 'DELETE', credentials: 'same-origin', headers: { 'X-XSRF-TOKEN': xsrfToken(), Accept: 'application/json' } });
  await loadPhotos();
};
// Carga las fotos al abrir la pestaña o cambiar de procedimiento estando en ella.
watch([activeTab, selectedStudy], ([tab]) => { if (tab === 'fotografias') loadPhotos(); });

// --- Archivos del paciente (adjuntos del expediente: labs en PDF, documentos externos) ---
const clinicalFiles = ref([]);
const fileKind = ref('laboratorio');
const fileTitle = ref('');
const clinicalFile = ref(null);
const fileUploading = ref(false);
const onClinicalFile = (e) => {
  clinicalFile.value = e.target.files?.[0] || null;
  // Prellenar el título con el nombre del archivo (editable) para agilizar a enfermería.
  if (clinicalFile.value && !fileTitle.value.trim()) fileTitle.value = clinicalFile.value.name.replace(/\.[^.]+$/, '');
};
const fileSize = (bytes) => {
  if (bytes == null) return '—';
  const kb = bytes / 1024;
  return kb >= 1024 ? `${(kb / 1024).toFixed(1)} MB` : `${Math.max(1, Math.round(kb))} KB`;
};
const loadClinicalFiles = async () => {
  if (!selectedStudy.value) { clinicalFiles.value = []; return; }
  try {
    const r = await fetch(`/studies/${selectedStudy.value.id}/files`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    clinicalFiles.value = (await r.json()).files || [];
  } catch { clinicalFiles.value = []; }
};
const uploadClinicalFile = async () => {
  if (!clinicalFile.value || !fileTitle.value.trim() || !selectedStudy.value) return;
  fileUploading.value = true;
  try {
    const fd = new FormData();
    fd.append('kind', fileKind.value);
    fd.append('title', fileTitle.value.trim());
    fd.append('file', clinicalFile.value);
    const r = await fetch(`/studies/${selectedStudy.value.id}/files`, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'X-XSRF-TOKEN': xsrfToken(), Accept: 'application/json' }, body: fd,
    });
    if (!r.ok) { alert('No se pudo anexar el archivo.'); return; }
    clinicalFile.value = null; fileTitle.value = '';
    const inp = document.getElementById('clinical-file-input'); if (inp) inp.value = '';
    await loadClinicalFiles();
  } finally { fileUploading.value = false; }
};
const deleteClinicalFile = async (f) => {
  if (!confirm(`¿Eliminar "${f.title}" del expediente? El borrado queda en la bitácora.`)) return;
  await fetch(`/clinical-files/${f.id}`, { method: 'DELETE', credentials: 'same-origin', headers: { 'X-XSRF-TOKEN': xsrfToken(), Accept: 'application/json' } });
  await loadClinicalFiles();
};
// Carga los archivos al abrir la pestaña o cambiar de procedimiento estando en ella.
watch([activeTab, selectedStudy], ([tab]) => { if (tab === 'archivos') loadClinicalFiles(); });

// --- Plan de seguimiento postoperatorio (controles + NPS) ---
const followups = ref([]);
const followupDraft = ref({});
const today = new Date().toISOString().slice(0, 10);
const loadFollowups = async () => {
  if (!selectedStudy.value) { followups.value = []; return; }
  try {
    const r = await fetch(`/studies/${selectedStudy.value.id}/followups`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
    followups.value = r.ok ? await r.json() : [];
  } catch { followups.value = []; }
};
const generateFollowups = () => {
  router.post(`/studies/${selectedStudy.value.id}/followups/generate`, {}, { preserveScroll: true, onSuccess: () => loadFollowups() });
};
const completeFollowup = (f) => {
  const score = followupDraft.value[f.id];
  router.post(`/followups/${f.id}/done`, { score: score ?? null }, { preserveScroll: true, onSuccess: () => loadFollowups() });
};
const deleteFollowup = (id) => {
  if (!confirm('¿Eliminar este control del plan?')) return;
  router.delete(`/followups/${id}`, { preserveScroll: true, onSuccess: () => loadFollowups() });
};
watch([activeTab, selectedStudy], ([tab]) => { if (tab === 'solicitud') loadFollowups(); });

// --- Implantes / prótesis (trazabilidad serie/lote/caducidad) ---
const markImplantCard = (id) => {
  router.post(`/implants/${id}/card-delivered`, {}, { preserveScroll: true, onSuccess: () => loadImplants() });
};
const implants = ref([]);
const implantLaterality = { izquierdo: 'Izquierdo', derecho: 'Derecho', bilateral: 'Bilateral', na: 'N/A' };
const blankImplant = () => ({ description: '', brand: '', model: '', serial_number: '', lot_number: '', udi: '', surface: '', plane: '', volume_cc: null, access_route: '', warranty_ref: '', expiry_date: '', laterality: 'na', quantity: 1, notes: '' });
const implantForm = ref(blankImplant());
const implantSaving = ref(false);
const loadImplants = async () => {
  if (!selectedStudy.value) { implants.value = []; return; }
  try {
    const r = await fetch(`/studies/${selectedStudy.value.id}/implants`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    implants.value = (await r.json()).implants || [];
  } catch { implants.value = []; }
};
const addImplant = () => {
  if (!implantForm.value.description || !selectedStudy.value) return;
  implantSaving.value = true;
  router.post(`/studies/${selectedStudy.value.id}/implants`, implantForm.value, {
    preserveScroll: true,
    onSuccess: () => { implantForm.value = blankImplant(); loadImplants(); },
    onFinish: () => { implantSaving.value = false; },
  });
};
const deleteImplant = (id) => {
  if (!confirm('¿Eliminar este implante del registro?')) return;
  router.delete(`/implants/${id}`, { preserveScroll: true, onSuccess: () => loadImplants() });
};
watch([activeTab, selectedStudy], ([tab]) => { if (tab === 'implantes') loadImplants(); });

// --- Terapias de rehabilitación (SPEC §3) ---
// La sesión cuelga del PROCEDIMIENTO abierto: no se elige paciente aquí, porque la paciente
// de rehabilitación es la MISMA del expediente (decisión de producto, 2026-08-28). El catálogo
// de tipos viaja en la misma respuesta que las sesiones: una llamada, no dos.
const therapySessions = ref([]);
const therapyTypes = ref([]);
const blankTherapy = () => ({ therapy_type_id: '', scheduled_at: '', session_number: null, notes: '', attended: true });
const therapyForm = ref(blankTherapy());
const therapySaving = ref(false);
const loadTherapies = async () => {
  if (!selectedStudy.value) { therapySessions.value = []; therapyTypes.value = []; return; }
  try {
    const r = await fetch(`/studies/${selectedStudy.value.id}/therapies`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    const data = await r.json();
    therapySessions.value = data.sessions || [];
    therapyTypes.value = data.types || [];
  } catch { therapySessions.value = []; therapyTypes.value = []; }
};
const addTherapySession = () => {
  if (!therapyForm.value.therapy_type_id || !therapyForm.value.scheduled_at || !selectedStudy.value) return;
  therapySaving.value = true;
  router.post(`/studies/${selectedStudy.value.id}/therapies`, therapyForm.value, {
    preserveScroll: true,
    onSuccess: () => { therapyForm.value = blankTherapy(); loadTherapies(); },
    onFinish: () => { therapySaving.value = false; },
  });
};
// Citada ≠ asistió: este gesto es el que alimenta el reporte semanal.
const toggleTherapyAttendance = (s) => {
  router.post(`/therapy-sessions/${s.id}/attend`, { attended: !s.attended }, {
    preserveScroll: true, onSuccess: () => loadTherapies(),
  });
};
const deleteTherapySession = (id) => {
  if (!confirm('¿Eliminar esta sesión de terapia del expediente?')) return;
  router.delete(`/therapy-sessions/${id}`, { preserveScroll: true, onSuccess: () => loadTherapies() });
};
watch([activeTab, selectedStudy], ([tab]) => { if (tab === 'terapias') loadTherapies(); });

// --- Histopatología (solicitud de estudio + trazabilidad de resultado) ---
const pathologyTypes = { transoperatorio: 'Trans-operatorio', definitivo: 'Definitivo' };
const pathologyStatuses = { solicitado: 'Solicitado', en_proceso: 'En proceso', resultado_recibido: 'Resultado recibido' };
const blankPathology = () => ({ pathologist_name: '', specimen: '', type: 'definitivo', sample_date: '', diagnosis: '', observations: '' });
const pathologyForm = ref(blankPathology());
const pathologySaving = ref(false);
const savePathology = () => {
  if (!pathologyForm.value.specimen || !selectedStudy.value) return;
  pathologySaving.value = true;
  router.post(`/studies/${selectedStudy.value.id}/pathology`, pathologyForm.value, {
    preserveScroll: true,
    onSuccess: () => { pathologyForm.value = blankPathology(); refreshSelected(); },
    onFinish: () => { pathologySaving.value = false; },
  });
};
const updatePathologyStatus = (p, status) => {
  router.post(`/pathology/${p.id}/status`, { status, result: p.result }, { preserveScroll: true, onSuccess: () => refreshSelected() });
};
const deletePathology = (id) => {
  if (!confirm('¿Eliminar esta solicitud de histopatología?')) return;
  router.delete(`/pathology/${id}`, { preserveScroll: true, onSuccess: () => refreshSelected() });
};
const openPrintPathology = (pathologyStudyId, variant = 'solicitud') => {
  if (!selectedStudy.value) return;
  const suffix = variant === 'etiqueta' ? '/etiqueta' : '';
  window.open(`/studies/${selectedStudy.value.id}/print/histopatologia/${pathologyStudyId}${suffix}`, '_blank');
};

// --- Dieta del episodio (porte del módulo de Nutrición del EMR) ---
const openPrintWindow = (url) => window.open(url, '_blank');
const dietOrders = ref([]);
const dietTypesCatalog = ref([]);
const dietSaving = ref(false);
const blankDietForm = () => ({ diet_type_id: null, restrictions: '', indications: '' });
const dietForm = ref(blankDietForm());
const activeDietOrder = computed(() => dietOrders.value.find((o) => o.status === 'activa') ?? null);
const dietStatusClass = (s) => ({
  activa: 'bg-emerald-500/10 text-emerald-700',
  suspendida: 'bg-amber-500/10 text-amber-700',
  finalizada: 'bg-slate-500/10 text-slate-600',
}[s] ?? 'bg-slate-500/10 text-slate-600');
const dietAllergies = ref([]);
const loadDietOrders = async () => {
  if (!selectedStudy.value) { dietOrders.value = []; dietAllergies.value = []; return; }
  try {
    const r = await fetch(`/studies/${selectedStudy.value.id}/diet-orders`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    const data = await r.json();
    dietOrders.value = data.orders || [];
    dietTypesCatalog.value = data.dietTypes || [];
    dietAllergies.value = data.allergies || [];
  } catch { dietOrders.value = []; dietAllergies.value = []; }
};
const applyDietDefaults = () => {
  const t = dietTypesCatalog.value.find((x) => x.id === dietForm.value.diet_type_id);
  if (t?.default_indications && !dietForm.value.indications) dietForm.value.indications = t.default_indications;
};
// Dictado de la orden de dieta (PRINCIPIOS_UX regla 5): el médico dicta libre
// («dieta blanda hiposódica, sin lácteos, por 3 días») y la IA reparte en campos;
// el nombre dictado se resuelve contra el catálogo sin acentos/mayúsculas.
const DIET_DICTATION_FIELDS = [
  { key: 'dieta', label: 'Dieta indicada (nombre del catálogo)', hint: 'ej. Blanda, Hiposódica, Líquidos claros, Ayuno' },
  { key: 'restrictions', label: 'Restricciones', hint: 'ej. sin lácteos, sin irritantes' },
  { key: 'indications', label: 'Indicaciones a cocina / paciente' },
];
const normalizeDietTxt = (s) => (s || '').toString().toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').trim();
const applyDietDictation = (vals) => {
  const dictated = normalizeDietTxt(vals.dieta);
  if (dictated) {
    const match = dietTypesCatalog.value.find((t) => {
      const name = normalizeDietTxt(t.name);
      return name.includes(dictated) || dictated.includes(name);
    });
    if (match) { dietForm.value.diet_type_id = match.id; applyDietDefaults(); }
  }
  if (vals.restrictions) dietForm.value.restrictions = vals.restrictions;
  if (vals.indications) dietForm.value.indications = vals.indications;
};
const saveDietOrder = () => {
  if (!dietForm.value.diet_type_id || !selectedStudy.value) return;
  dietSaving.value = true;
  router.post(`/studies/${selectedStudy.value.id}/diet-orders`, dietForm.value, {
    preserveScroll: true,
    onSuccess: () => { dietForm.value = blankDietForm(); loadDietOrders(); },
    onFinish: () => { dietSaving.value = false; },
  });
};
const setDietStatus = (o, status, reason = '') => {
  router.post(`/diet-orders/${o.id}/estado`, { status, reason }, { preserveScroll: true, onSuccess: () => loadDietOrders() });
};
const suspendDietOrder = (o) => {
  const reason = prompt('Motivo de la suspensión (ej. preparación para procedimiento):') ?? '';
  setDietStatus(o, 'suspendida', reason);
};
watch([activeTab, selectedStudy], ([tab]) => { if (tab === 'dieta') loadDietOrders(); });

// Navegación de tabs con flechas (la barra puede desbordarse).
const tabScroller = ref(null);
function scrollActiveIntoView() {
  nextTick(() => {
    const el = tabScroller.value?.querySelector('[data-state="active"]');
    el?.scrollIntoView({ behavior: 'smooth', inline: 'center', block: 'nearest' });
  });
}
function navTab(dir) {
  const tabs = visibleTabs.value;
  const i = tabs.indexOf(activeTab.value);
  const ni = Math.min(Math.max((i < 0 ? 0 : i) + dir, 0), tabs.length - 1);
  activeTab.value = tabs[ni];
  scrollActiveIntoView();
}
// Si el tab activo deja de estar visible (cambió el perfil), volver al primero visible.
watch(visibleTabs, (tabs) => {
  if (!tabs.includes(activeTab.value)) activeTab.value = tabs[0] ?? 'interpretacion';
}, { immediate: true });

const materialForm = ref({
  material_id: '',
  quantity: 1,
});

// Editor con AUTOGUARDADO (healthcare: el médico no debe perder texto por cierre
// de ventana o logout). Doble respaldo server (form_drafts) + localStorage.
// NOM-004: el borrador SOLO rellena el editor; al guardar, el server versiona y
// jamás pisa un diagnóstico aprobado.
const editorForm = ref({
  study_id: '',
  study_type_id: '',
  text: '',
  tecnica: '',
  impresion: '',
  diagnoses: [],
  draft_seconds: 0,
  used_template: false,
  practice_source_id: null,
});
const editorSaving = ref(false);
// Práctica del residente adoptada por el maestro (base + texto original para la concordancia).
const adoptedPractice = ref(null);
const editorDraft = useAutosave('interpretacion', editorForm);

// ── Hospital Escuela (Fase 2): rol docente + cronómetro NO invasivo ──────────
const authUser = computed(() => usePage().props.auth?.user ?? {});
// role enum: 10 = Radiólogo Maestro, 11 = Radiólogo Residente.
const isResident = computed(() => authUser.value.role === 11);
const isTeacher = computed(() => authUser.value.role === 10 || !!usePage().props.auth?.can?.es_admin);
// Cronómetro discreto: cuenta segundos mientras el editor está activo en un procedimiento.
const draftSeconds = ref(0);
let draftTimer = null;
const startDraftTimer = () => {
  clearInterval(draftTimer);
  draftSeconds.value = 0;
  draftTimer = setInterval(() => { draftSeconds.value += 1; }, 1000);
};
const stopDraftTimer = () => { clearInterval(draftTimer); draftTimer = null; };
onBeforeUnmount(stopDraftTimer);
const fmtTimer = computed(() => {
  const s = draftSeconds.value; const m = Math.floor(s / 60);
  return `${String(m).padStart(2, '0')}:${String(s % 60).padStart(2, '0')}`;
});

// Celebración de logros: confeti + tarjeta animada al desbloquear (Hospital Escuela).
const achievementToast = ref([]);
function celebrate(list) {
  if (!Array.isArray(list) || !list.length) return;
  achievementToast.value = list;
  confettiBurst();
  setTimeout(() => { achievementToast.value = []; }, 6500);
}
onMounted(() => celebrate(props.unlockedAchievements));
watch(() => props.unlockedAchievements, (v) => celebrate(v));

// ── Plantillas de reporte (global + personal) ────────────────────────────────
const reportTemplates = ref([]);
const selectedTemplateId = ref('');
const saveTplModal = ref(false);
const newTplName = ref('');
async function loadTemplates(studyTypeId) {
  try {
    const res = await fetch(`/report-templates?study_type_id=${studyTypeId ?? ''}`);
    const data = await res.json();
    reportTemplates.value = data.templates ?? [];
  } catch { reportTemplates.value = []; }
}
function applyTemplate() {
  // El <option> entrega el id como string; comparar laxo para no fallar el match.
  const t = reportTemplates.value.find((x) => String(x.id) === String(selectedTemplateId.value));
  if (!t) return;
  // Sustituye (con confirmación implícita: solo si hay texto previo preguntamos).
  const hasContent = (editorForm.value.text || editorForm.value.tecnica || editorForm.value.impresion);
  if (hasContent && !window.confirm('¿Reemplazar el contenido actual con la plantilla?')) return;
  editorForm.value.tecnica = t.tecnica || editorForm.value.tecnica || '';
  editorForm.value.text = t.body || '';
  editorForm.value.impresion = t.impresion || editorForm.value.impresion || '';
  editorForm.value.used_template = true; // para los logros de eficiencia por plantilla
}
function saveAsTemplate() {
  router.post('/report-templates', {
    name: newTplName.value,
    study_type_id: editorForm.value.study_type_id || null,
    tecnica: editorForm.value.tecnica, body: editorForm.value.text, impresion: editorForm.value.impresion,
  }, {
    preserveScroll: true,
    onSuccess: () => { saveTplModal.value = false; newTplName.value = ''; loadTemplates(editorForm.value.study_type_id); },
  });
}

// ── Dictado por voz (IA) ─────────────────────────────────────────────────────
// Graba audio con MediaRecorder, lo manda a /interpretations/dictate (Gemini lo
// transcribe), y agrega el texto al campo de diagnóstico. El médico edita y guarda.
const dictating = ref(false);
const transcribing = ref(false);
const dictationSeconds = ref(0);
let mediaRecorder = null;
let audioChunks = [];
let dictationStream = null;
let dictationTimer = null;
// Cronómetro de PROCESAMIENTO (transcripción + estructura) para dar feedback de actividad al médico.
const processSeconds = ref(0);
let processTimer = null;
function startProcessTimer() {
  clearInterval(processTimer);
  processSeconds.value = 0;
  processTimer = setInterval(() => { processSeconds.value += 1; }, 1000);
}
function stopProcessTimer() { clearInterval(processTimer); processTimer = null; }
onBeforeUnmount(stopProcessTimer);
const processMMSS = computed(() => {
  const s = processSeconds.value; const m = Math.floor(s / 60);
  return `${String(m).padStart(2, '0')}:${String(s % 60).padStart(2, '0')}`;
});

function csrfToken() {
  return decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || '');
}

async function toggleDictation() {
  if (dictating.value) {
    // Detener: dispara onstop → transcribe.
    if (mediaRecorder && mediaRecorder.state !== 'inactive') mediaRecorder.stop();
    return;
  }
  try {
    dictationStream = await navigator.mediaDevices.getUserMedia({ audio: true });
  } catch {
    alert('No se pudo acceder al micrófono. Revisa los permisos del navegador.');
    return;
  }
  audioChunks = [];
  const mime = MediaRecorder.isTypeSupported('audio/webm') ? 'audio/webm' : '';
  mediaRecorder = new MediaRecorder(dictationStream, mime ? { mimeType: mime } : undefined);
  mediaRecorder.ondataavailable = (e) => { if (e.data.size > 0) audioChunks.push(e.data); };
  mediaRecorder.onstop = async () => {
    clearInterval(dictationTimer);
    dictating.value = false;
    if (dictationStream) { dictationStream.getTracks().forEach((t) => t.stop()); dictationStream = null; }
    const blob = new Blob(audioChunks, { type: mediaRecorder.mimeType || 'audio/webm' });
    if (blob.size < 1000) return; // grabación vacía
    await sendDictation(blob);
  };
  mediaRecorder.start();
  dictating.value = true;
  dictationSeconds.value = 0;
  dictationTimer = setInterval(() => { dictationSeconds.value += 1; }, 1000);
}

async function sendDictation(blob) {
  transcribing.value = true;
  startProcessTimer();
  try {
    const fd = new FormData();
    fd.append('audio', blob, 'dictado.webm');
    const res = await fetch('/interpretations/dictate', {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': csrfToken(), Accept: 'application/json' },
      credentials: 'same-origin',
      body: fd,
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
      alert(data.error || 'No se pudo transcribir el dictado.');
      return;
    }
    // Si Opus separó el dictado en secciones → preview para aplicar; si no, vuelca el texto crudo.
    if (data.structured) {
      dictationPreview.value = { ...data.structured, _raw: (data.text || '').trim() };
    } else {
      const t = (data.text || '').trim();
      if (t) {
        editorForm.value.text = editorForm.value.text
          ? `${editorForm.value.text.replace(/\s*$/, '')} ${t}`
          : t;
      }
      if (data.structure_error) alert(data.structure_error);
    }
  } catch {
    alert('Error de red al transcribir el dictado.');
  } finally {
    transcribing.value = false;
    stopProcessTimer();
  }
}

// ── Preview del dictado estructurado (Opus): el médico revisa y aplica a los campos ──
const dictationPreview = ref(null);
function applyDictation({ append = false } = {}) {
  const p = dictationPreview.value;
  if (!p) return;
  const put = (cur, val) => append && cur ? `${cur.replace(/\s*$/, '')} ${val}` : val;
  if (p.tecnica) editorForm.value.tecnica = put(editorForm.value.tecnica, p.tecnica);
  if (p.hallazgos) editorForm.value.text = put(editorForm.value.text, p.hallazgos);
  if (p.impresion) editorForm.value.impresion = put(editorForm.value.impresion, p.impresion);
  // Diagnósticos CIE: agrega los que no estén ya.
  const cur = editorForm.value.diagnoses || [];
  (p.diagnoses || []).forEach((d) => {
    const dup = cur.some((x) => (d.medical_catalog_id && x.medical_catalog_id === d.medical_catalog_id)
      || (x.code && d.code && x.code === d.code));
    if (!dup) cur.push({ ...d, is_primary: d.is_primary && !cur.some((x) => x.is_primary) });
  });
  editorForm.value.diagnoses = [...cur];
  dictationPreview.value = null;
}

// ── Residente (asistente clínico / chatbot) ──────────────────────────────────
const residentMessages = ref([]); // {role:'user'|'assistant', text}
const residentInput = ref('');
const residentSending = ref(false);
const residentScroll = ref(null);
const residentSuggestions = [
  '¿Tiene procedimientos previos?',
  'Resume los antecedentes del paciente',
  '¿Hay cambios respecto al procedimiento anterior?',
];

function scrollResident() {
  if (residentScroll.value) residentScroll.value.scrollTop = residentScroll.value.scrollHeight;
}

async function sendResident() {
  const msg = residentInput.value.trim();
  if (!msg || !selectedStudy.value || residentSending.value) return;
  residentMessages.value.push({ role: 'user', text: msg });
  residentInput.value = '';
  residentSending.value = true;
  await nextTick(); scrollResident();
  try {
    const res = await fetch('/interpretations/resident-chat', {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': csrfToken(), 'Content-Type': 'application/json', Accept: 'application/json' },
      credentials: 'same-origin',
      body: JSON.stringify({
        study_id: selectedStudy.value.id,
        message: msg,
        history: residentMessages.value.slice(0, -1).map((m) => ({ role: m.role, text: m.text })),
      }),
    });
    const data = await res.json().catch(() => ({}));
    residentMessages.value.push({
      role: 'assistant',
      text: res.ok ? (data.reply || '(sin respuesta)') : (data.error || 'No pude responder.'),
    });
  } catch {
    residentMessages.value.push({ role: 'assistant', text: 'Error de red al consultar al Residente.' });
  } finally {
    residentSending.value = false;
    await nextTick(); scrollResident();
  }
}

// ── Imágenes DICOM + Apoyo IA (MedGemma) ─────────────────────────────────────
const studyImages = ref([]);
const dicomUploading = ref(false);
const dicomProcessing = ref(false);
const dicomProgress = ref(0);
const medgemmaLoading = ref(null); // id de la carga DICOM en análisis
const aiAnalyses = ref([]);        // análisis IA del procedimiento (persistidos)
const aiAlert = ref(null);         // aviso visual cuando un análisis queda listo {id,text,patient}
const aiPollTimers = {};           // timers de polling por análisis

// Pre-calentamiento de MedGemma: el endpoint escala a cero para ahorrar GPU, así que el primer
// análisis tras inactividad arranca en frío (~2-3 min). Al abrir Imágenes disparamos un ping para
// que despierte ANTES de que el médico pida el análisis, y reflejamos el estado en un aviso.
const medgemmaWarm = ref(null);    // null=desconocido · true=caliente · false=encendiéndose
let medgemmaWarmTimer = null;
let medgemmaWarmTries = 0;

const aiProcessing = computed(() => aiAnalyses.value.filter((a) => a.status === 'processing'));

// Hay al menos una carga DICOM local (no enlace PACS externo) sobre la que aplica el Apoyo IA.
const hasLocalDicom = computed(() => studyImages.value.some((img) => !img.pacs_url));

async function warmMedgemma(initial = false) {
  if (initial) { medgemmaWarmTries = 0; if (medgemmaWarm.value === null) medgemmaWarm.value = false; }
  try {
    const res = await fetch('/interpretations/ai-warmup', {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': csrfToken(), Accept: 'application/json' },
      credentials: 'same-origin',
    });
    if (res.ok) {
      const d = await res.json().catch(() => ({}));
      medgemmaWarm.value = !!d.warm;
      clearTimeout(medgemmaWarmTimer);
      // Sigue sondeando ~3 min para avisar cuándo queda listo; luego para (no mantenemos la GPU viva
      // a propósito — eso reactivaría el costo que el escalado a cero busca evitar).
      if (!d.warm && medgemmaWarmTries < 6) {
        medgemmaWarmTries++;
        medgemmaWarmTimer = setTimeout(() => warmMedgemma(false), 30000);
      }
    }
  } catch { /* best-effort: el runner cubre el arranque en frío de todos modos */ }
}
function stopWarmMedgemma() { clearTimeout(medgemmaWarmTimer); medgemmaWarmTimer = null; }

// Al entrar a la pestaña Imágenes con DICOM local, despierta el modelo (una vez por apertura).
watch([activeTab, hasLocalDicom], ([tab, hasDicom]) => {
  if (tab === 'imagenes' && hasDicom) warmMedgemma(true);
  else if (tab !== 'imagenes') stopWarmMedgemma();
});
onBeforeUnmount(stopWarmMedgemma);

function readyAnalysisFor(imgId) {
  return aiAnalyses.value.find((a) => a.study_image_id === imgId && a.status === 'ready');
}
function statusAnalysisFor(imgId) {
  return aiAnalyses.value.find((a) => a.study_image_id === imgId && a.status === 'processing');
}
const DICOM_CHUNK_SIZE = 8 * 1024 * 1024; // 8 MB (bajo el tope de 32 MB de Cloud Run)
const pacsUrl = ref('');
const pacsImporting = ref(false);
const deletingImage = ref(null); // id de la carga en borrado
const isAdmin = computed(() => !!usePage().props.auth?.can?.es_admin);

// Eliminar una carga DICOM / enlace PACS (solo admin). Borra registro + archivos.
async function deleteStudyImage(img) {
  if (!selectedStudy.value) return;
  if (!confirm('¿Eliminar esta carga DICOM/enlace? Esta acción no se puede deshacer.')) return;
  deletingImage.value = img.id;
  try {
    const res = await fetch(`/studies/${selectedStudy.value.id}/dicom/${img.id}`, {
      method: 'DELETE',
      headers: { 'X-XSRF-TOKEN': csrfToken(), Accept: 'application/json' },
      credentials: 'same-origin',
    });
    if (!res.ok) {
      const d = await res.json().catch(() => ({}));
      alert(d.message || d.error || 'No se pudo eliminar.');
      return;
    }
    studyImages.value = studyImages.value.filter((x) => x.id !== img.id);
  } catch {
    alert('Error de red al eliminar.');
  } finally {
    deletingImage.value = null;
  }
}

// Importar desde un PACS en línea: solo guarda el enlace al visor externo.
async function importPacs() {
  const url = pacsUrl.value.trim();
  if (!url || !selectedStudy.value) return;
  pacsImporting.value = true;
  try {
    const res = await fetch(`/studies/${selectedStudy.value.id}/dicom/pacs`, {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': csrfToken(), 'Content-Type': 'application/json', Accept: 'application/json' },
      credentials: 'same-origin',
      body: JSON.stringify({ pacs_url: url }),
    });
    const d = await res.json().catch(() => ({}));
    if (!res.ok) { alert(d.message || d.error || 'No se pudo importar el enlace PACS.'); return; }
    if (d.image) studyImages.value.unshift(d.image);
    pacsUrl.value = '';
  } catch {
    alert('Error de red al importar el enlace PACS.');
  } finally {
    pacsImporting.value = false;
  }
}

// ¿Este sistema tiene el módulo de radiología (imágenes DICOM + análisis de IA sobre ellas)?
//
// En la clínica NO: el refactor que quitó el RIS retiró las rutas y el expediente aquí es
// quirúrgico. La bandera se mira antes de pedir nada; la pantalla es la misma que la de los
// sistemas de la familia que sí lo tienen, y allá sigue funcionando igual.
const RADIOLOGIA_DISPONIBLE = false;

async function loadStudyImages(studyId) {
  try {
    const res = await fetch(`/studies/${studyId}/dicom`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    if (res.ok) { const d = await res.json(); studyImages.value = d.images || []; }
  } catch { /* silencioso */ }
}

// Subida por partes: el ZIP se parte en chunks (Cloud Run topa en ~32 MB/petición),
// se sube cada uno y el servidor los ensambla en GCS. Soporta hasta 2 GB.
async function uploadDicom(e) {
  const file = e.target.files?.[0];
  e.target.value = '';
  if (!file || !selectedStudy.value) return;
  if (file.size > 2 * 1024 * 1024 * 1024) { alert('El archivo supera el límite de 2 GB.'); return; }

  const sid = selectedStudy.value.id;
  dicomUploading.value = true;
  dicomProcessing.value = false;
  dicomProgress.value = 0;
  try {
    const total = Math.ceil(file.size / DICOM_CHUNK_SIZE);
    // 1. init
    const initRes = await fetch(`/studies/${sid}/dicom/init`, {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': csrfToken(), 'Content-Type': 'application/json', Accept: 'application/json' },
      credentials: 'same-origin',
      body: JSON.stringify({ file_name: file.name, size_bytes: file.size, total_chunks: total }),
    });
    const initData = await initRes.json().catch(() => ({}));
    if (!initRes.ok) { alert(initData.error || 'No se pudo iniciar la subida.'); return; }
    const uuid = initData.upload_uuid;
    const chunkSize = initData.chunk_size || DICOM_CHUNK_SIZE;
    const chunks = Math.ceil(file.size / chunkSize);

    // 2. chunks (secuencial, con progreso)
    for (let i = 0; i < chunks; i++) {
      const fd = new FormData();
      fd.append('upload_uuid', uuid);
      fd.append('chunk_index', i);
      fd.append('chunk', file.slice(i * chunkSize, (i + 1) * chunkSize), 'chunk');
      const cRes = await fetch(`/studies/${sid}/dicom/chunk`, {
        method: 'POST',
        headers: { 'X-XSRF-TOKEN': csrfToken(), Accept: 'application/json' },
        credentials: 'same-origin',
        body: fd,
      });
      if (!cRes.ok) {
        const d = await cRes.json().catch(() => ({}));
        alert(d.error || `Falló la subida en la parte ${i + 1}.`);
        return;
      }
      dicomProgress.value = Math.round(((i + 1) / chunks) * 100);
    }

    // 3. complete (ensambla + procesa)
    dicomProcessing.value = true;
    const compRes = await fetch(`/studies/${sid}/dicom/complete`, {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': csrfToken(), 'Content-Type': 'application/json', Accept: 'application/json' },
      credentials: 'same-origin',
      body: JSON.stringify({ upload_uuid: uuid }),
    });
    const compData = await compRes.json().catch(() => ({}));
    if (!compRes.ok) { alert(compData.error || 'No se pudo procesar el DICOM.'); return; }
    if (compData.image) studyImages.value.unshift(compData.image);
  } catch (err) {
    alert('Error al subir el DICOM. ' + (err?.message || ''));
  } finally {
    dicomUploading.value = false;
    dicomProcessing.value = false;
    dicomProgress.value = 0;
  }
}

// Abre el estudio en el visor OHIF: resuelve el StudyInstanceUID real (launch) y
// abre /ohif/viewer. La ventana se abre ANTES del await para no toparse con el popup-blocker.
async function openViewer(img) {
  const w = window.open('about:blank', '_blank');
  if (w) {
    w.document.write('<html><head><meta charset="utf-8"><title>Visor DICOM</title></head><body style="margin:0;background:#0b0b0b;color:#cbd5e1;font-family:system-ui,sans-serif;display:flex;align-items:center;justify-content:center;height:100vh">Cargando visor DICOM…</body></html>');
    w.document.close();
  }
  try {
    const res = await fetch(`/api/dicomweb/launch/${img.id}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    const d = await res.json().catch(() => ({}));
    if (!res.ok) { if (w && !w.closed) w.close(); alert(d.error || 'No se pudo abrir el visor.'); return; }
    const url = d.viewer_url || `/ohif/viewer?StudyInstanceUIDs=${encodeURIComponent(d.study_instance_uid || '')}`;
    if (w && !w.closed) w.location.href = url; else window.location.href = url;
  } catch {
    if (w && !w.closed) w.close();
    alert('Error de red al abrir el visor.');
  }
}

// Carga los análisis IA persistidos del procedimiento (al seleccionar y para reflejar estado).
async function loadAiAnalyses(studyId) {
  try {
    const res = await fetch(`/interpretations/${studyId}/ai-analyses`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    if (res.ok) {
      const d = await res.json();
      aiAnalyses.value = d.analyses || [];
      // Reanudar polling de los que sigan en proceso (ej. tras recargar la página).
      aiAnalyses.value.filter((a) => a.status === 'processing').forEach((a) => pollAiAnalysis(studyId, a.id));
    }
  } catch { /* silencioso */ }
}

function upsertAnalysis(a) {
  const i = aiAnalyses.value.findIndex((x) => x.id === a.id);
  if (i >= 0) aiAnalyses.value.splice(i, 1, a);
  else aiAnalyses.value.unshift(a);
}

// Avisa al médico que un análisis quedó listo: banner + toast + notificación + bip.
function notifyAiReady(a) {
  const patient = selectedStudy.value?.patient_name || selectedStudy.value?.patient?.name || 'el procedimiento';
  aiAlert.value = { id: a.id, text: a.result_text || '', patient };
  try {
    if ('Notification' in window && Notification.permission === 'granted') {
      new Notification('Diagnóstico IA listo', { body: `MedGemma terminó el análisis de ${patient}.` });
    }
  } catch { /* noop */ }
  try {
    const ctx = new (window.AudioContext || window.webkitAudioContext)();
    const o = ctx.createOscillator(); const g = ctx.createGain();
    o.connect(g); g.connect(ctx.destination); o.type = 'sine'; o.frequency.value = 880;
    g.gain.setValueAtTime(0.001, ctx.currentTime);
    g.gain.exponentialRampToValueAtTime(0.2, ctx.currentTime + 0.05);
    g.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + 0.5);
    o.start(); o.stop(ctx.currentTime + 0.5);
  } catch { /* noop */ }
}

// Polling de estado de un análisis hasta que quede 'ready' o 'error'.
function pollAiAnalysis(studyId, analysisId) {
  if (aiPollTimers[analysisId]) return; // ya hay un timer
  let tries = 0;
  aiPollTimers[analysisId] = setInterval(async () => {
    tries++;
    if (tries > 60) { clearInterval(aiPollTimers[analysisId]); delete aiPollTimers[analysisId]; return; } // ~8 min tope
    try {
      const res = await fetch(`/interpretations/${studyId}/ai-analyses`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
      if (!res.ok) return;
      const d = await res.json();
      const fresh = (d.analyses || []).find((x) => x.id === analysisId);
      if (!fresh) return;
      upsertAnalysis(fresh);
      if (fresh.status === 'ready' || fresh.status === 'error') {
        clearInterval(aiPollTimers[analysisId]); delete aiPollTimers[analysisId];
        if (fresh.status === 'ready') notifyAiReady(fresh);
      }
    } catch { /* reintenta en el próximo tick */ }
  }, 8000);
}

// Lanza el Apoyo IA: encola (no bloquea), dispara el runner y arranca el polling.
async function runMedgemma(img) {
  if (!selectedStudy.value) return;
  const sid = selectedStudy.value.id;
  medgemmaLoading.value = img.id;
  try {
    if ('Notification' in window && Notification.permission === 'default') {
      try { await Notification.requestPermission(); } catch { /* noop */ }
    }
    // 1) Encolar el análisis.
    const res = await fetch(`/interpretations/${sid}/ai-assist`, {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': csrfToken(), 'Content-Type': 'application/json', Accept: 'application/json' },
      credentials: 'same-origin',
      body: JSON.stringify({ study_image_id: img.id }),
    });
    const d = await res.json().catch(() => ({}));
    if (!res.ok) { alert(d.error || d.message || 'No se pudo iniciar el análisis IA.'); return; }
    const analysis = d.analysis;
    upsertAnalysis(analysis);
    // 2) Disparar el runner SIN esperar (el servidor termina aunque cierres la pestaña).
    fetch(`/interpretations/${sid}/ai-assist/${analysis.id}/run`, {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': csrfToken(), Accept: 'application/json' },
      credentials: 'same-origin',
    }).then(async (r) => {
      const rd = await r.json().catch(() => ({}));
      if (rd.analysis) {
        upsertAnalysis(rd.analysis);
        if (rd.analysis.status === 'ready') notifyAiReady(rd.analysis);
      }
    }).catch(() => { /* el polling lo recoge */ });
    // 3) Polling de respaldo.
    pollAiAnalysis(sid, analysis.id);
  } catch {
    alert('Error de red al iniciar el análisis IA.');
  } finally {
    medgemmaLoading.value = null;
  }
}

// Inserta el texto de un análisis en el editor de diagnóstico.
function insertAnalysisText(text) {
  const draft = (text || '').trim();
  if (!draft) return;
  const tag = '\n\n--- BORRADOR IA (MedGemma) · revisar y editar ---\n';
  editorForm.value.text = (editorForm.value.text || '').replace(/\s*$/, '') + tag + draft;
  activeTab.value = 'interpretacion';
  aiAlert.value = null;
}

// Máquina de estados: cuando un MÉDICO abre un procedimiento AGENDADO/EN_ESPERA → EN_PROCESO (silencioso).
const DOCTOR_ROLES = [3, 4, 10, 11]; // MEDICO, DOCTOR, MAESTRO, RESIDENTE
function maybeMarkOpened(study) {
  if (!DOCTOR_ROLES.includes(authUser.value.role)) return;
  if (![7, 8].includes(study.status)) return; // EN_ESPERA(7) / AGENDADO(8)
  fetch(`/studies/${study.id}/open`, {
    method: 'POST',
    headers: { 'X-XSRF-TOKEN': csrfToken(), Accept: 'application/json' },
    credentials: 'same-origin',
  }).then(() => { study.status = 1; }).catch(() => { /* no bloquea */ });
}

const selectStudy = async (study) => {
  selectedStudy.value = study;
  maybeMarkOpened(study);
  // Nuevo paciente → reiniciar el chat del Residente y cargar sus imágenes DICOM.
  residentMessages.value = [];
  residentInput.value = '';
  studyImages.value = [];
  aiAnalyses.value = [];
  aiAlert.value = null;
  // NO se piden imágenes DICOM ni análisis de IA: este sistema no tiene esos endpoints.
  //
  // El expediente de la clínica es quirúrgico, no radiológico. Las funciones de abajo son
  // herencia del RIS de origen y se conservan porque el módulo puede volver, pero llamarlas
  // aquí producía DOS peticiones 404 en cada clic sobre un procedimiento: ruido en
  // los registros, dos viajes al servidor por nada, y el día que alguien mire los 404 del
  // servidor no sabrá cuáles importan. Se llaman sólo donde el módulo existe.
  if (RADIOLOGIA_DISPONIBLE) {
    loadStudyImages(study.id);
    loadAiAnalyses(study.id);
  }
  // Consumo persistido si existe; si no, pre-llenar con el BOM del servicio
  // (paridad CR v1: material necesario por procedimiento).
  const nombreInsumo = (id) => props.materials.find((m) => String(m.id) === String(id))?.name
    ?? study.material_consumptions?.find((c) => c.material_id === id)?.material?.name ?? `Insumo #${id}`;
  if (study.materials_draft?.length && !study.materials_closed_at) {
    // Avance guardado (19-oct): lo capturado durante el procedimiento, aún sin descontar.
    selectedMaterials.value = study.materials_draft.map((d) => ({
      material_id: d.material_id, name: nombreInsumo(d.material_id), quantity: parseFloat(d.quantity),
    }));
  } else if (study.material_consumptions?.length) {
    selectedMaterials.value = study.material_consumptions.map((c) => ({
      material_id: c.material_id,
      name: c.material?.name ?? `Insumo #${c.material_id}`,
      quantity: parseFloat(c.quantity),
    }));
  } else {
    const bom = (study.study_types ?? []).flatMap((st) =>
      (st.materials ?? []).map((m) => ({
        material_id: m.id,
        name: m.name,
        quantity: parseFloat(m.pivot?.quantity ?? 1),
      })),
    );
    const merged = new Map();
    bom.forEach((i) => {
      const prev = merged.get(i.material_id);
      merged.set(i.material_id, prev ? { ...i, quantity: prev.quantity + i.quantity } : i);
    });
    selectedMaterials.value = [...merged.values()];
  }
  editorDraft.stop();

  // El residente edita su PROPIA práctica (no la oficial); los demás, la versión vigente.
  const currentInterp = isResident.value
    ? study.interpretations?.find(i => i.kind === 'practica' && Number(i.user_id) === Number(authUser.value.id) && !i.reviewed_at)
    : study.interpretations?.find(i => i.is_current);
  editorForm.value = {
    study_id: study.id,
    study_type_id: study.study_types?.[0]?.id || '',
    text: currentInterp ? currentInterp.text : '',
    tecnica: currentInterp?.tecnica || '',
    impresion: currentInterp?.impresion || '',
    diagnoses: currentInterp?.diagnoses ? [...currentInterp.diagnoses] : [],
    draft_seconds: 0,
    used_template: !!currentInterp?.used_template,
    practice_source_id: null,
  };
  adoptedPractice.value = null;
  startDraftTimer();
  selectedTemplateId.value = '';
  loadTemplates(editorForm.value.study_type_id);
  loadAnesthesia(study);
  loadAdmission(study);
  loadExpediente(study);
  // Las propuestas del dictado del kárdex son de ESTE folio: cambiar de folio las descarta.
  // (No se limpian en loadExpediente porque refreshSelected lo llama tras confirmar un
  // renglón, y eso borraría las propuestas que enfermería todavía no ha revisado.)
  kardexProposals.value = [];
  // Nota quirúrgica estructurada + recuperación de borrador propio.
  qxDraft.stop();
  loadSurgicalNote(study);
  await qxDraft.check((p) => p.study_id === study.id
    && (p.findings || p.procedure_description || p.diagnosis_pre_op || '').length > 0);
  qxDraft.start();
  // Ofrecer recuperación solo si el borrador es de ESTE procedimiento y trae texto.
  await editorDraft.check((p) => p.study_id === study.id && (p.text || '').length > 0);
  editorDraft.start();
};

const selectedStudyInterpretation = computed(() => {
  return selectedStudy.value?.interpretations?.find(i => i.is_current) || null;
});

const saveDraft = () => {
  editorSaving.value = true;
  editorForm.value.draft_seconds = draftSeconds.value;
  const keepStudyId = selectedStudy.value?.id;
  // preserveState para NO perder el procedimiento seleccionado (antes la recarga lo deseleccionaba).
  // Los props (studies + unlockedAchievements) sí se refrescan del servidor.
  router.post('/interpretations', editorForm.value, {
    preserveState: true,
    preserveScroll: true,
    onSuccess: () => {
      editorDraft.clear();
      const updatedStudy = props.studies.find(s => s.id === keepStudyId);
      if (updatedStudy) selectStudy(updatedStudy);
    },
    onFinish: () => { editorSaving.value = false; },
  });
};

// ── Hospital Escuela (Fase 2): calificación de prácticas (doble diagnóstico) ──
const practiceInterps = computed(() =>
  (selectedStudy.value?.interpretations || []).filter(i => i.kind === 'practica'));
const gradeModal = ref(false);
const gradeTarget = ref(null);
const gradeFromFinalize = ref(false); // abierto desde "Finalizar" → la oficial ya se guardó aparte
const gradeForm = ref({ grade: 90, corrective_note: '', corrected_text: '', corrected_tecnica: '', corrected_impresion: '' });
const openGrade = (interp) => {
  gradeTarget.value = interp;
  gradeFromFinalize.value = false;
  gradeForm.value = {
    grade: interp.grade ?? 90,
    corrective_note: interp.corrective_note ?? '',
    corrected_text: '', corrected_tecnica: '', corrected_impresion: '',
  };
  gradeModal.value = true;
};
const gradeSaving = ref(false);
const submitGrade = () => {
  gradeSaving.value = true;
  router.post(`/interpretations/${gradeTarget.value.id}/grade`, gradeForm.value, {
    preserveScroll: true,
    preserveState: false,
    onSuccess: () => {
      gradeModal.value = false;
      const u = props.studies.find(s => s.id === selectedStudy.value?.id);
      if (u) selectStudy(u);
    },
    onFinish: () => { gradeSaving.value = false; },
  });
};

// ── Cancelar procedimiento con motivo (admin/administrativo/recepción/técnico) ──
const cancelModal = ref(false);
const cancelReason = ref('');
const cancelSaving = ref(false);
const openCancel = () => { cancelReason.value = ''; cancelModal.value = true; };
const submitCancel = () => {
  if (!cancelReason.value.trim() || !selectedStudy.value) return;
  cancelSaving.value = true;
  router.post(`/studies/${selectedStudy.value.id}/cancel`, { cancel_reason: cancelReason.value.trim() }, {
    preserveScroll: true,
    preserveState: false,
    onSuccess: () => { cancelModal.value = false; selectedStudy.value = null; },
    onFinish: () => { cancelSaving.value = false; },
  });
};

// ── Adoptar la práctica del residente como base del diagnóstico oficial (maestro) ──
const combinedText = (o) => [o?.tecnica, o?.text, o?.impresion].filter(Boolean).join('\n');
// Concordancia (Jaccard de palabras) entre el texto del residente y el final del maestro → 0..1.
function concordance(a, b) {
  const norm = (s) => (s || '').toLowerCase()
    .normalize('NFD').replace(/[̀-ͯ]/g, '')
    .replace(/[^a-z0-9\s]/g, ' ').split(/\s+/).filter((w) => w.length > 2);
  const A = new Set(norm(a)); const B = new Set(norm(b));
  if (!A.size && !B.size) return 1;
  let inter = 0; A.forEach((w) => B.has(w) && inter++);
  const union = new Set([...A, ...B]).size;
  return union ? inter / union : 1;
}
function adoptPractice(p) {
  // Carga el diagnóstico del residente al editor oficial; el maestro ajusta valores.
  editorForm.value = {
    study_id: selectedStudy.value.id,
    study_type_id: editorForm.value.study_type_id || selectedStudy.value.study_types?.[0]?.id || '',
    text: p.text || '',
    tecnica: p.tecnica || '',
    impresion: p.impresion || '',
    diagnoses: p.diagnoses ? [...p.diagnoses] : [],
    draft_seconds: 0,
    used_template: false,
    practice_source_id: p.id,
  };
  adoptedPractice.value = { id: p.id, baseText: combinedText(p) };
  // Llevar al editor al inicio para editar.
  nextTick(() => window.scrollTo({ top: 0, behavior: 'smooth' }));
}
// Finalizar: guarda la oficial (ligada a la práctica) y abre la calificación con sugerencia.
const finalizeAndGrade = () => {
  editorSaving.value = true;
  editorForm.value.draft_seconds = draftSeconds.value;
  const keepStudyId = selectedStudy.value?.id;
  const sourceId = editorForm.value.practice_source_id;
  router.post('/interpretations', editorForm.value, {
    preserveState: true,
    preserveScroll: true,
    onSuccess: () => {
      editorDraft.clear();
      // Capturar ANTES de selectStudy (que resetea editorForm + adoptedPractice).
      const finalText = combinedText(editorForm.value);
      const baseText = adoptedPractice.value?.baseText;
      const u = props.studies.find(s => s.id === keepStudyId);
      if (u) {
        selectStudy(u);
        // Abrir calificación de la práctica adoptada con calificación SUGERIDA por concordancia.
        const practice = (u.interpretations || []).find(i => i.id === sourceId);
        if (practice && sourceId) {
          const sim = concordance(baseText, finalText);
          gradeTarget.value = practice;
          gradeFromFinalize.value = true;
          gradeForm.value = {
            grade: Math.round(sim * 100),
            corrective_note: '',
            corrected_text: '', corrected_tecnica: '', corrected_impresion: '',
          };
          gradeModal.value = true;
        }
      }
    },
    onFinish: () => { editorSaving.value = false; },
  });
};

// ── Anestesia (NOM-006): form upsert con Aldrete calculado ───────────────────
const padssRubros = {
  signos_vitales: 'Signos vitales estables',
  deambulacion: 'Deambulación',
  nausea_vomito: 'Náusea / vómito',
  dolor: 'Dolor controlado',
  sangrado: 'Sangrado quirúrgico',
  miccion: 'Micción',
};
const aldreteRubros = {
  actividad: 'Actividad motora',
  respiracion: 'Respiración',
  circulacion: 'Circulación (TA)',
  conciencia: 'Estado de conciencia',
  saturacion: 'Saturación O₂',
};
const emptyAnesthesia = () => ({
  asa: '', mallampati: '', fasting_hours: null, pre_assessment: '', post_notes: '',
  technique: '', premedication: '', fluids_ml: null, blood_loss_ml: null, urine_ml: null, complications: '',
  trans_events: [],
  aldrete: { actividad: null, respiracion: null, circulacion: null, conciencia: null, saturacion: null },
  caprini_score: null,
  padss: { signos_vitales: null, deambulacion: null, nausea_vomito: null, dolor: null, sangrado: null, miccion: null },
  // Captura estructurada (formatos de la clínica p.10 / p.19): forma armada desde el catálogo.
  pre_eval: blankPreEval(props.anesthesiaCatalog),
  trans_setup: blankTransSetup(props.anesthesiaCatalog),
  vitals: [], agents: [],
  balance: blankBalance(props.anesthesiaCatalog),
});
const anesthesiaForm = ref(emptyAnesthesia());
const anesthesiaSaving = ref(false);
const anesthesiaFinalized = computed(() => !!selectedStudy.value?.anesthesia_record?.finalized_at);
const aldreteTotal = computed(() => {
  const a = anesthesiaForm.value.aldrete || {};
  const vals = Object.values(a).filter((v) => v !== null && v !== '' && v !== undefined);
  if (!vals.length) return null;
  return vals.reduce((s, v) => s + Math.max(0, Math.min(2, Number(v))), 0);
});
const padssTotal = computed(() => {
  const a = anesthesiaForm.value.padss || {};
  const vals = Object.values(a).filter((v) => v !== null && v !== '' && v !== undefined);
  if (!vals.length) return null;
  return vals.reduce((s, v) => s + Math.max(0, Math.min(2, Number(v))), 0);
});
const padssHasZero = computed(() => Object.values(anesthesiaForm.value.padss || {}).some((v) => Number(v) === 0));
// Recomendación ASPS de tromboprofilaxis según Caprini (informativa, no prescriptiva).
const capriniAdvice = computed(() => {
  const c = anesthesiaForm.value.caprini_score;
  if (c === null || c === '' || c === undefined) return '';
  if (c >= 7) return 'Caprini ≥ 7: se recomienda tromboprofilaxis farmacológica (ASPS).';
  if (c >= 3) return 'Caprini 3-6: considerar HBPM postoperatoria si cirugía > 60 min (ASPS).';
  return '';
});
// EL ASA SE PIDE DOS VECES Y LA SEGUNDA NACÍA VACÍA.
//
// Se captura al programar la cirugía (AgendaQX) y se vuelve a pedir en la hoja de anestesia, que
// abría en «—». Quien llena la hoja no veía lo que se decidió al programar, y podían quedar dos
// ASA distintos para la misma cirugía sin que nadie lo notara.
//
// Se precarga lo planeado, editable. Y si al final difieren, la pantalla lo DICE en vez de
// escoger uno: un cambio de ASA entre la programación y el quirófano es información clínica,
// no un error de captura que haya que ocultar.
const asaPlaneado = computed(() => selectedStudy.value?.surgery?.asa || '');
const anestesiaPlaneada = computed(() => selectedStudy.value?.surgery?.anesthesia_type || '');
const asaDifiere = computed(() =>
  !!asaPlaneado.value && !!anesthesiaForm.value.asa && anesthesiaForm.value.asa !== asaPlaneado.value);

const loadAnesthesia = (study) => {
  const r = study?.anesthesia_record;
  const planeadoAsa = study?.surgery?.asa || '';
  // La programación guarda etiquetas («General + Local»); la técnica del registro es una llave
  // del catálogo NOM-006. Solo se precarga si coincide: si no, el servidor rechazaba el guardado.
  const planeadaTecnica = Object.hasOwn(props.anesthesiaTechniques || {}, study?.surgery?.anesthesia_type || '')
    ? study.surgery.anesthesia_type : '';
  anesthesiaForm.value = r ? {
    asa: r.asa ?? planeadoAsa, mallampati: r.mallampati ?? '',
    fasting_hours: r.fasting_hours != null ? parseFloat(r.fasting_hours) : null,
    pre_assessment: r.pre_assessment ?? '', post_notes: r.post_notes ?? '',
    technique: r.technique ?? planeadaTecnica, premedication: r.premedication ?? '',
    fluids_ml: r.fluids_ml ?? null, blood_loss_ml: r.blood_loss_ml ?? null, urine_ml: r.urine_ml ?? null,
    complications: r.complications ?? '',
    trans_events: r.trans_events ?? [],
    aldrete: { ...emptyAnesthesia().aldrete, ...(r.aldrete || {}) },
    caprini_score: r.caprini_score ?? null,
    padss: { ...emptyAnesthesia().padss, ...(r.padss || {}) },
    pre_eval: mergeDeep(blankPreEval(props.anesthesiaCatalog), r.pre_eval),
    trans_setup: mergeDeep(blankTransSetup(props.anesthesiaCatalog), r.trans_setup),
    vitals: (r.vitals ?? []).map((row) => ({ ...row })),
    agents: (r.agents ?? []).map((row) => ({ ...row })),
    balance: mergeDeep(blankBalance(props.anesthesiaCatalog), r.balance),
  } : { ...emptyAnesthesia(), asa: planeadoAsa, technique: planeadaTecnica };
};
const saveAnesthesia = (finalize = false) => {
  anesthesiaSaving.value = true;
  router.put(`/studies/${selectedStudy.value.id}/anesthesia`, {
    ...anesthesiaForm.value, finalize,
  }, {
    preserveScroll: true,
    onSuccess: () => refreshSelected(),
    onFinish: () => { anesthesiaSaving.value = false; },
  });
};

// ── Laboratorios / preoperatorios (NOM-026) + alertas clínicas ──────────────
const patientAllergies = computed(() => selectedStudy.value?.patient?.allergies ?? []);
const isSurgical = computed(() => !!selectedStudy.value?.surgery);
const labOrders = computed(() => selectedStudy.value?.lab_orders ?? []);
// Estudios preop cargados (por llave de catálogo) en cualquier solicitud del estudio.
const loadedTestKeys = computed(() => new Set(
  labOrders.value.flatMap((o) => (o.items ?? []).filter((i) => i.status === 'cargado').map((i) => i.test_key)),
));
const preopChecklist = computed(() => {
  const labs = (props.requiredPreop ?? []).map((key) => ({
    label: props.labTests?.[key]?.name ?? key,
    ok: loadedTestKeys.value.has(key),
  }));
  const s = selectedStudy.value ?? {};
  return [
    ...labs,
    { label: 'Consentimiento firmado', ok: (s.consent_forms ?? []).some((c) => c.type === 'procedimiento' && c.signed_at) },
    { label: 'Valoración preanestésica', ok: !!s.anesthesia_record?.pre_assessment },
    { label: 'Ayuno confirmado', ok: !!s.surgery?.fasting_confirmed },
  ];
});
const preopStatus = computed(() => ({
  missing: preopChecklist.value.filter((c) => !c.ok).map((c) => c.label),
}));

const labForm = ref({ tests: [], other_name: '', notes: '' });
const labSaving = ref(false);
const saveLabOrder = () => {
  labSaving.value = true;
  router.post(`/studies/${selectedStudy.value.id}/lab-orders`, labForm.value, {
    preserveScroll: true,
    onSuccess: () => { labForm.value = { tests: [], other_name: '', notes: '' }; refreshSelected(); },
    onFinish: () => { labSaving.value = false; },
  });
};
const deleteLabOrder = (o) => {
  if (!window.confirm('¿Eliminar esta solicitud de estudios?')) return;
  router.delete(`/lab-orders/${o.id}`, { preserveScroll: true, onSuccess: () => refreshSelected() });
};
const openLabPrint = (o) => window.open(`/lab-orders/${o.id}/print`, '_blank');

// Editor de resultado por renglón: documento PDF y/o valores clave con rango de referencia.
const resultEditor = ref({ itemId: null, file: null, values: [] });
const labResultSaving = ref(false);
const toggleResultEditor = (item) => {
  resultEditor.value = resultEditor.value.itemId === item.id
    ? { itemId: null, file: null, values: [] }
    : { itemId: item.id, file: null, values: (item.values ?? []).map((v) => ({ ...v })) };
};
const submitLabResult = (item) => {
  labResultSaving.value = true;
  const values = resultEditor.value.values.filter((v) => v.label && `${v.value ?? ''}`.trim());
  router.post(`/lab-items/${item.id}/result`, {
    file: resultEditor.value.file,
    values,
  }, {
    forceFormData: true,
    preserveScroll: true,
    onSuccess: () => { resultEditor.value = { itemId: null, file: null, values: [] }; refreshSelected(); },
    onFinish: () => { labResultSaving.value = false; },
  });
};

// Repositorio documental del procedimiento (adjuntos clinical_files del procedimiento).
const studyFiles = computed(() => selectedStudy.value?.clinical_files ?? []);
const docForm = ref({ title: '', kind: 'laboratorio', file: null });
const docSaving = ref(false);
const uploadStudyDoc = () => {
  docSaving.value = true;
  router.post(`/patients/${selectedStudy.value.patient_id}/files`, {
    ...docForm.value, study_id: selectedStudy.value.id,
  }, {
    forceFormData: true,
    preserveScroll: true,
    onSuccess: () => { docForm.value = { title: '', kind: 'laboratorio', file: null }; refreshSelected(); },
    onFinish: () => { docSaving.value = false; },
  });
};

// ── Hoja de Ingreso / Admisión (NOM-004 + NOM-026) ──────────────────────────
const emptyAdmission = () => ({
  admitted_at: '', admission_type: '', service: '', referring_doctor: '',
  responsible_name: '', responsible_relationship: '', responsible_phone: '', responsible_address: '',
  companion_name: '', companion_phone: '',
  emergency_contact_name: '', emergency_contact_phone: '',
  belongings: '', observations: '',
  rights_card_given: false, privacy_notice_given: false,
});
const admissionForm = ref(emptyAdmission());
const admissionSaving = ref(false);
const admissionFinalized = computed(() => !!selectedStudy.value?.admission_record?.finalized_at);
const loadAdmission = (study) => {
  const r = study?.admission_record;
  admissionForm.value = r ? {
    ...emptyAdmission(),
    ...Object.fromEntries(Object.keys(emptyAdmission()).map((k) => [k, r[k] ?? emptyAdmission()[k]])),
    // datetime-local espera "YYYY-MM-DDTHH:mm" (sin zona).
    admitted_at: r.admitted_at ? r.admitted_at.substring(0, 16) : '',
  } : emptyAdmission();
};
const saveAdmission = (finalize = false) => {
  admissionSaving.value = true;
  router.put(`/studies/${selectedStudy.value.id}/admission`, {
    ...admissionForm.value, admitted_at: admissionForm.value.admitted_at || null, finalize,
  }, {
    preserveScroll: true,
    onSuccess: () => refreshSelected(),
    onFinish: () => { admissionSaving.value = false; },
  });
};

// Dictado de la hoja de ingreso: campos de texto del formulario de admisión.
const ADMISSION_DICTATION_FIELDS = [
  { key: 'service', label: 'Servicio', type: 'text' },
  { key: 'referring_doctor', label: 'Médico que refiere', type: 'text' },
  { key: 'responsible_name', label: 'Nombre del responsable legal', type: 'text' },
  { key: 'responsible_relationship', label: 'Parentesco del responsable', type: 'text' },
  { key: 'responsible_phone', label: 'Teléfono del responsable', type: 'text' },
  { key: 'responsible_address', label: 'Domicilio del responsable', type: 'text' },
  { key: 'companion_name', label: 'Nombre del acompañante adulto responsable', type: 'text' },
  { key: 'companion_phone', label: 'Teléfono del acompañante', type: 'text' },
  { key: 'emergency_contact_name', label: 'Nombre del contacto de emergencia', type: 'text' },
  { key: 'emergency_contact_phone', label: 'Teléfono del contacto de emergencia', type: 'text' },
  { key: 'belongings', label: 'Pertenencias u objetos de valor', type: 'textarea' },
  { key: 'observations', label: 'Observaciones', type: 'textarea' },
];

// Dictado de la hoja de indicaciones: soluciones y medicamentos como LISTAS (el médico dicta
// varios renglones de corrido, sin picarle a "+ Agregar"); los campos de alta solo entran al
// esquema cuando el médico presionó "Alta".
const prescriptionDictationFields = computed(() => {
  const base = [
    {
      key: 'solutions', label: 'Soluciones parenterales (sueros IV)', type: 'list',
      hint: 'Un renglón por cada solución dictada',
      item_fields: [
        { key: 'solution', label: 'Solución (ej. Hartmann, Fisiológica 0.9%, Glucosada 5%)', type: 'text' },
        { key: 'volume', label: 'Volumen (ej. 1000 ml)', type: 'text' },
        { key: 'duration', label: 'Tiempo de infusión (ej. para 8 horas)', type: 'text' },
        { key: 'rate', label: 'Velocidad (ml/h o gotas/min)', type: 'text' },
        { key: 'additives', label: 'Aditivos (ej. KCl 20 mEq)', type: 'text' },
        { key: 'instructions', label: 'Indicaciones de la solución', type: 'text' },
      ],
    },
    {
      key: 'items', label: 'Medicamentos', type: 'list',
      hint: 'Un renglón por cada medicamento dictado',
      item_fields: [
        { key: 'medication', label: 'Medicamento (DCI / nombre)', type: 'text' },
        { key: 'presentation', label: 'Presentación', type: 'text' },
        { key: 'dose', label: 'Dosis', type: 'text' },
        { key: 'route', label: 'Vía de administración', type: 'text' },
        { key: 'frequency', label: 'Frecuencia', type: 'text' },
        { key: 'duration', label: 'Duración del tratamiento', type: 'text' },
        { key: 'quantity', label: 'Cantidad a surtir', type: 'text' },
        { key: 'instructions', label: 'Indicaciones del medicamento', type: 'text' },
      ],
    },
    { key: 'indications', label: 'Indicaciones generales y cuidados', type: 'textarea' },
  ];
  if (prescriptionForm.value.is_discharge) {
    base.push(
      { key: 'di:diet', label: 'Indicaciones al alta — dieta', type: 'textarea' },
      { key: 'di:activity', label: 'Indicaciones al alta — actividad física', type: 'textarea' },
      { key: 'di:wound_care', label: 'Indicaciones al alta — cuidado de la herida', type: 'textarea' },
      { key: 'di:warning_signs', label: 'Indicaciones al alta — signos de alarma', type: 'textarea' },
      { key: 'di:follow_up', label: 'Próxima cita', type: 'text' },
    );
  }
  return base;
});
const applyPrescriptionDictation = (vals) => {
  Object.entries(vals || {}).forEach(([key, val]) => {
    if (key === 'solutions' && Array.isArray(val)) {
      // Renglones dictados: reemplazan los vacíos y se suman a los ya capturados.
      const kept = prescriptionForm.value.solutions.filter((s) => s.solution.trim());
      prescriptionForm.value.solutions = [...kept, ...val.map((r) => ({ ...emptySolutionItem(), ...r }))];
    } else if (key === 'items' && Array.isArray(val)) {
      const kept = prescriptionForm.value.items.filter((i) => i.medication.trim());
      prescriptionForm.value.items = [...kept, ...val.map((r) => ({ ...emptyRxItem(), ...r }))];
    } else if (key.startsWith('di:')) {
      prescriptionForm.value.discharge_instructions[key.slice(3)] = val;
    } else {
      prescriptionForm.value[key] = val;
    }
  });
  if (!prescriptionForm.value.solutions.length) prescriptionForm.value.solutions = [emptySolutionItem()];
  if (!prescriptionForm.value.items.length) prescriptionForm.value.items = [emptyRxItem()];
};

// ── Checklist de cirugía segura ──────────────────────────────────────────────
const checklistPhases = {
  sign_in: { title: 'Entrada (antes de la anestesia)' },
  time_out: { title: 'Tiempo fuera (antes de la incisión)' },
  sign_out: { title: 'Salida (antes de salir de quirófano)' },
};
const checklistAnswers = { si: 'Sí', no: 'No', na: 'N/A' };
const checkMeta = (phase, key) => selectedStudy.value?.surgical_checklist?.[phase]?.[key] ?? null;
// Respuesta que la pantalla enseña: la que se acaba de pulsar (aún en camino) o la guardada.
const checklistLocal = ref({});
const claveLocal = (phase, key) => `${selectedStudy.value?.id}.${phase}.${key}`;
const checklistGuardando = (phase, key) => claveLocal(phase, key) in checklistLocal.value;
const checklistAnswer = (phase, key) => (checklistGuardando(phase, key)
  ? checklistLocal.value[claveLocal(phase, key)]
  : checkMeta(phase, key)?.answer ?? null);
// "done" (para el hard-stop de conteo de gasas) = respondido con Sí o N/A, no con No ni sin responder.
const isChecked = (phase, key) => !!checkMeta(phase, key)?.done;
// La historia de correcciones del ítem. Antes, desmarcar borraba autor y hora como si
// nunca hubiera pasado; el checklist de la OMS es justo el documento que una revisión de cirugía
// segura pide ver, y la NOM-004 exige que las correcciones dejen constancia.
// El detalle del medicamento, ya separado del nombre.
const detalleDelMedicamento = (it) => {
  const partes = [it.presentation, it.dose, it.route, it.frequency, it.duration].filter(Boolean);
  return partes.length ? ` · ${partes.join(' · ')}` : '';
};

const checkHistoria = (phase, key) => checkMeta(phase, key)?.history ?? [];

// Quitar una respuesta se confirma. No para estorbar: para que quede claro que el cambio se
// registra con nombre, y no es una goma de borrar.
const desmarcarPendiente = ref(null);
// Se manda SOLO el ítem que cambió, los envíos van en fila y la pantalla se refresca una
// vez al vaciarse la fila.
// Antes cada clic mandaba la fase completa armada con el estado que la pantalla tenía en ese
// momento: si la enfermera marcaba varios «Sí» seguidos, la visita nueva cancelaba la
// anterior y llevaba en `null` los ítems que aún no se refrescaban; el servidor los
// registraba como respuestas RETIRADAS (con historia) y el Time Out nunca quedaba completo,
// así que la incisión seguía bloqueada. El servidor sólo toca las claves que recibe, y en
// fila no hay dos escrituras pisándose la misma fase.
let filaChecklist = Promise.resolve();
let enFila = 0;
const enviarChecklist = (phase, key, next) => {
  const studyId = selectedStudy.value.id;
  checklistLocal.value = { ...checklistLocal.value, [claveLocal(phase, key)]: next };
  enFila += 1;
  filaChecklist = filaChecklist
    .then(async () => {
      const r = await fetch(`/studies/${studyId}/checklist`, {
        method: 'PUT', credentials: 'same-origin', redirect: 'manual',
        headers: { 'X-XSRF-TOKEN': xsrfToken(), Accept: 'application/json', 'Content-Type': 'application/json' },
        body: JSON.stringify({ phase, items: { [key]: next } }),
      });
      // 303 → 'opaqueredirect' (status 0): guardado. Cualquier 4xx/5xx es un rechazo.
      if (r.type !== 'opaqueredirect' && !r.ok) throw new Error(String(r.status));
    })
    .catch(() => alert('No se guardó una respuesta del checklist. Revise la conexión y vuelva a marcarla.'))
    .finally(() => {
      enFila -= 1;
      if (enFila === 0) {
        router.reload({
          only: ['studies'],
          preserveScroll: true,
          onFinish: () => { checklistLocal.value = {}; refreshSelected(); },
        });
      }
    });
};
const toggleChecklist = (phase, key, answer) => {
  // Click sobre la misma respuesta ya marcada → la quita (vuelve a "sin responder").
  if (checklistAnswer(phase, key) === answer) {
    desmarcarPendiente.value = { phase, key, label: props.checklistItems[phase]?.[key] || '' };
    return;
  }
  enviarChecklist(phase, key, answer);
};
const confirmarDesmarcar = () => {
  const { phase, key } = desmarcarPendiente.value;
  desmarcarPendiente.value = null;
  enviarChecklist(phase, key, null);
};

// ── Consentimientos ──────────────────────────────────────────────────────────
const emptyConsentDetails = () => ({
  granted_by: '', urgency: '', previous_diagnosis: '', planned_procedure: '', risks: '', benefits: '', alternatives: '',
});
const consentForm = ref({ type: 'procedimiento', content: '', details: emptyConsentDetails() });
// Prellenado del texto (editable siempre):
//  · anestesia / ingreso hospitalario / procedimiento → plantilla de la clínica (Doc. Legales);
//    en 'procedimiento' se le añade la plantilla del SERVICIO (catálogo) si la tiene.
//  · 'decision_implantes' → checklist de decisión (FDA-style).
// Solo se reemplaza el texto que vino de una precarga y nadie editó.
const consentPrefill = ref('');
const consentTemplateFor = (t) => {
  if (t === 'decision_implantes') return props.decisionImplantesTemplate || '';
  const base = props.consentTemplates?.[t] ?? '';
  if (t !== 'procedimiento') return base;
  const svc = selectedStudy.value?.study_types?.[0]?.consent_template ?? '';
  return [base, svc].filter((x) => x?.trim()).join('\n\n');
};
const prefillConsent = () => {
  const cur = consentForm.value.content ?? '';
  if (cur.trim() && cur !== consentPrefill.value) return; // no pisar texto ya escrito
  consentPrefill.value = consentTemplateFor(consentForm.value.type);
  consentForm.value.content = consentPrefill.value;
  if (consentForm.value.type === 'procedimiento') {
    const st = selectedStudy.value;
    const d = consentForm.value.details;
    const dx = (st?.diagnoses ?? []).find((x) => x.is_primary) ?? st?.diagnoses?.[0];
    if (!d.previous_diagnosis && dx) d.previous_diagnosis = [dx.cie_code, dx.cie_title].filter(Boolean).join(' · ');
    if (!d.planned_procedure) {
      d.planned_procedure = st?.surgery?.procedure_planned || (st?.study_types ?? []).map((x) => x.name).join(', ');
    }
  }
};
watch(() => consentForm.value.type, prefillConsent);
// Otro procedimiento: los campos de su formato no se arrastran del anterior.
watch(() => selectedStudy.value?.id, () => { consentForm.value.details = emptyConsentDetails(); });
watch(selectedStudy, prefillConsent, { immediate: true });
const consentSaving = ref(false);
const saveConsent = () => {
  consentSaving.value = true;
  router.post(`/studies/${selectedStudy.value.id}/consents`, consentForm.value, {
    preserveScroll: true,
    onSuccess: () => {
      consentForm.value.content = '';
      consentForm.value.details = emptyConsentDetails();
      consentPrefill.value = '';
      refreshSelected();
    },
    onFinish: () => { consentSaving.value = false; },
  });
};
const signConsent = (c) => {
  // NOM-004 §10.1.1: las cartas de consentimiento llevan DOS testigos.
  const witness = window.prompt('Testigo 1 (nombre completo):', '');
  if (witness === null) return;
  const witness2 = window.prompt('Testigo 2 (nombre completo):', '');
  if (witness2 === null) return;
  router.post(`/consents/${c.id}/sign`, { witness: witness || null, witness2: witness2 || null }, {
    preserveScroll: true,
    onSuccess: () => refreshSelected(),
  });
};

// ── Nota quirúrgica ESTRUCTURADA — fuente única del acto quirúrgico (NOM-004 §8.8) ──
const emptySurgicalNote = () => ({
  // Equipo por catálogo (FK), hereda de la cirugía de AgendaQX.
  surgeon_id: null, assistant_surgeon_id: null, second_assistant_surgeon_id: null, anesthesiologist_id: null,
  instrumentista_id: null, circulante_id: null,
  diagnosis_pre_op: '', diagnosis_post_op: '', operacion_planeada: '', operacion_realizada: '',
  surgery_time: null, findings: '', procedure_description: '',
  wound_classification: null, smoking: false, alcoholism: false,
  bleeding_ml: null, pathology_specimens: '', incidents: '',
  plan_postoperatorio: '', pronostico: '',
  // Nota postquirúrgica (p. 21).
  surgery_urgency: null, vitals: {}, instrument_count_complete: null, instrument_count_detail: '',
  trans_studies: null, trans_studies_detail: '',
  study_id: null,
});
const surgicalForm = ref(emptySurgicalNote());
const surgicalSaving = ref(false);
const surgicalFinalized = computed(() => !!selectedStudy.value?.surgical_note?.finalized_at);
const qxDraft = useAutosave('procedimiento.notaqx', surgicalForm);

// Evita que un refresco disparado por OTRA acción (agregar diagnóstico CIE, asignar cama, firmar
// consentimiento, etc.) pise texto sin guardar en Notas Qx. `surgicalLoading` ignora el watcher
// mientras `loadSurgicalNote` asigna el formulario programáticamente.
const surgicalDirty = ref(false);
let surgicalLoading = false;
watch(surgicalForm, () => { if (!surgicalLoading) surgicalDirty.value = true; }, { deep: true });

// Tiempo Qx DERIVADO de los timestamps del control transoperatorio (incisión → cierre).
const derivedSurgeryMinutes = computed(() => {
  const s = selectedStudy.value?.surgery;
  if (!s?.incision_at || !s?.closure_at) return null;
  return Math.max(0, Math.round((new Date(s.closure_at) - new Date(s.incision_at)) / 60000));
});
// Conteo de gasas/instrumental DERIVADO del checklist (Fase 3 / salida) — fuente única.
const checklistConteoOk = computed(() => {
  const so = selectedStudy.value?.surgical_checklist?.sign_out ?? {};
  return Object.prototype.hasOwnProperty.call(so, 'conteo');
});
// Tipo de paciente DERIVADO del convenio/dependencia del estudio (Hoja Médica Quirúrgica A) — no
// se repite por nota, una sola fuente de verdad en el catálogo de Convenios y Dependencias.
const PAYER_CATEGORY_LABELS = { particular: 'Particular', convenio: 'Convenio', aseguradora: 'Aseguradora' };
const payerCategoryLabel = computed(() => PAYER_CATEGORY_LABELS[selectedStudy.value?.payer?.category] ?? '—');

const loadSurgicalNote = (study) => {
  surgicalLoading = true;
  const n = study?.surgical_note;
  const sx = study?.surgery; // equipo asignado en la programación
  surgicalForm.value = n ? {
    surgeon_id: n.surgeon_id ?? sx?.surgeon_id ?? null,
    assistant_surgeon_id: n.assistant_surgeon_id ?? sx?.assistant_surgeon_id ?? null,
    second_assistant_surgeon_id: n.second_assistant_surgeon_id ?? sx?.second_assistant_surgeon_id ?? null,
    anesthesiologist_id: n.anesthesiologist_id ?? sx?.anesthesiologist_id ?? null,
    instrumentista_id: n.instrumentista_id ?? sx?.instrumentista_id ?? null,
    circulante_id: n.circulante_id ?? sx?.circulante_id ?? null,
    diagnosis_pre_op: n.diagnosis_pre_op ?? '', diagnosis_post_op: n.diagnosis_post_op ?? '',
    operacion_planeada: n.operacion_planeada ?? sx?.procedure_planned ?? '',
    operacion_realizada: n.operacion_realizada ?? '',
    surgery_time: n.surgery_time, findings: n.findings ?? '',
    procedure_description: n.procedure_description ?? '',
    wound_classification: n.wound_classification ?? null,
    smoking: !!n.smoking, alcoholism: !!n.alcoholism,
    bleeding_ml: n.bleeding_ml, pathology_specimens: n.pathology_specimens ?? '', incidents: n.incidents ?? '',
    plan_postoperatorio: n.plan_postoperatorio ?? '', pronostico: n.pronostico ?? '',
    surgery_urgency: n.surgery_urgency ?? null, vitals: { ...(n.vitals ?? {}) },
    instrument_count_complete: n.instrument_count_complete ?? null, instrument_count_detail: n.instrument_count_detail ?? '',
    trans_studies: n.trans_studies ?? null, trans_studies_detail: n.trans_studies_detail ?? '',
    study_id: study.id,
  } : {
    // Sin nota aún: prellenar equipo + operación planeada desde la cirugía.
    ...emptySurgicalNote(),
    surgeon_id: sx?.surgeon_id ?? null, assistant_surgeon_id: sx?.assistant_surgeon_id ?? null,
    second_assistant_surgeon_id: sx?.second_assistant_surgeon_id ?? null,
    anesthesiologist_id: sx?.anesthesiologist_id ?? null, instrumentista_id: sx?.instrumentista_id ?? null,
    circulante_id: sx?.circulante_id ?? null, operacion_planeada: sx?.procedure_planned ?? '',
    study_id: study?.id ?? null,
  };
  surgicalDirty.value = false;
  nextTick(() => { surgicalLoading = false; });
};
const saveSurgicalNote = (finalize = false) => {
  surgicalSaving.value = true;
  router.put(`/studies/${selectedStudy.value.id}/surgical-note`, {
    ...surgicalForm.value, finalize,
  }, {
    preserveScroll: true,
    onSuccess: () => { qxDraft.clear(); surgicalDirty.value = false; refreshSelected(); },
    onFinish: () => { surgicalSaving.value = false; },
  });
};

// ── Diagnósticos CIE (patrón Exclie: buscar → código+título) ─────────────────
const cieQuery = ref('');
const cieResults = ref([]);
const cieKind = ref('preoperatorio');
let cieTimer = null;
watch(cieQuery, (val) => {
  clearTimeout(cieTimer);
  if (!val || val.length < 2) { cieResults.value = []; return; }
  cieTimer = setTimeout(async () => {
    try {
      // Catálogo CIE completo (CIE-10 + CIE-11 + personales), no el subset de 21.
      const res = await fetch(`/medical-catalogs/search?q=${encodeURIComponent(val)}&limit=25`);
      const data = await res.json();
      cieResults.value = (data.results ?? []).map((r) => ({ code: r.code, title: r.description, type: r.type }));
    } catch { cieResults.value = []; }
  }, 250);
});
const addDiagnosis = (c) => {
  router.post(`/studies/${selectedStudy.value.id}/diagnoses`, {
    cie_code: c.code ?? null,
    cie_title: c.title,
    kind: cieKind.value,
  }, { preserveScroll: true, onSuccess: () => { cieQuery.value = ''; cieResults.value = []; refreshSelected(); } });
};
const addFreeDiagnosis = () => {
  if (cieQuery.value.length < 3) return;
  addDiagnosis({ code: null, title: cieQuery.value });
};
const removeDiagnosis = (d) => router.delete(`/diagnoses/${d.id}`, { preserveScroll: true, onSuccess: () => refreshSelected() });

// ── Cama del paciente (recuperación/observación) ─────────────────────────────
const bedDraft = ref(null);
const assignBed = () => {
  if (!bedDraft.value) return;
  router.post(`/studies/${selectedStudy.value.id}/bed`, { bed_id: bedDraft.value }, {
    preserveScroll: true, onSuccess: () => { bedDraft.value = null; refreshSelected(); },
  });
};
const releaseBed = () => router.delete(`/studies/${selectedStudy.value.id}/bed`, {
  preserveScroll: true, onSuccess: () => refreshSelected(),
});

// Tras cada guardado, re-apuntar selectedStudy a la versión fresca de props.
const refreshSelected = () => {
  const updated = props.studies.find((s) => s.id === selectedStudy.value?.id);
  if (updated) {
    selectedStudy.value = updated;
    loadAnesthesia(updated);
    // No pisar texto sin guardar en Notas Qx cuando el refresco lo dispara una acción ajena
    // (diagnóstico CIE, cama, consentimiento, etc.) — ver BETA-TEST-SONNET5.md §2.3.
    if (!surgicalDirty.value) loadSurgicalNote(updated);
    loadExpediente(updated);
  }
};

const approveInterpretation = () => {
  if (!selectedStudyInterpretation.value?.id) return;
  router.post(`/interpretations/${selectedStudyInterpretation.value.id}/approve`, {}, {
    preserveState: false,
    onSuccess: () => {
      selectedStudy.value = null;
    }
  });
};

const viewPdf = () => {
  if (!selectedStudyInterpretation.value?.id) return;
  window.open(`/interpretations/${selectedStudyInterpretation.value.id}/pdf`, '_blank');
};

// El reporte vigente está aprobado (StudyStatus::APROBADO = 11): ya es entregable al paciente.
const isApproved = computed(() => Number(selectedStudyInterpretation.value?.status) === 11);
// Mandar resultados al paciente: quien entrega resultados o quien firma el diagnóstico
// (StudyPolicy::shareResults, revisión 2026-11-25). El servidor lo exige; esto solo esconde.
const puedeEnviarResultados = computed(() => {
  const can = usePage().props.auth?.can ?? {};
  return Boolean(can.entregar_resultados || can.aprobar_interpretacion);
});

// --- Entrega de resultados: correo con PDF adjunto + enlace tokenizado ---
const emailSending = ref(false);

const sendEmail = () => {
  if (!selectedStudyInterpretation.value?.id || emailSending.value) return;
  emailSending.value = true;
  router.post(`/interpretations/${selectedStudyInterpretation.value.id}/email`, {}, {
    preserveScroll: true,
    onFinish: () => { emailSending.value = false; },
  });
};

// --- Compartir por WhatsApp: enlace tokenizado de result_tokens (paridad con el
// enviarMagicLinkWhatsApp del legacy, pero sin exponer usuario/contraseña) ---
const whatsappSending = ref(false);

const shareWhatsApp = async () => {
  if (!selectedStudy.value?.id || whatsappSending.value) return;

  const defaultPhone = selectedStudy.value.patient?.phone || '+52';
  const phone = window.prompt('Número de WhatsApp del paciente (con código de país):', defaultPhone);
  if (phone === null || phone.trim() === '') return;

  whatsappSending.value = true;
  try {
    // `GET /studies/{id}/result-link` — reutiliza el token vigente o emite uno nuevo (72 h) y
    // comprueba que el reporte esté aprobado.
    //
    // Antes se llamaba a `POST /studies/{id}/token`, que NO EXISTE: la ruta se retiró en el
    // refactor que quitó el RIS (258bd47) y el portal se reconstruyó con otro nombre sin que
    // nadie repusiera el endpoint que este botón usa. El botón pedía el teléfono, fallaba en
    // silencio y no hacía nada visible.
    const res = await fetch(`/studies/${selectedStudy.value.id}/result-link`, {
      headers: { Accept: 'application/json' },
      credentials: 'same-origin',
    });
    const data = await res.json();
    if (!res.ok || !data.url) {
      window.alert(data.error || 'No se pudo generar el enlace temporal de resultados.');
      return;
    }

    // La clínica que firma el mensaje sale de la identidad configurada, no de una constante:
    // este texto iba firmado con el nombre del sistema de origen, que es otra clínica.
    const clinica = usePage().props.settings?.clinic_name || 'Su clínica';
    const patientName = `${selectedStudy.value.patient?.first_name || ''} ${selectedStudy.value.patient?.paternal_last_name || ''}`.trim();
    const expira = data.expires_at
      ? new Date(data.expires_at).toLocaleString('es-MX', { dateStyle: 'long', timeStyle: 'short' })
      : null;
    const message = `— ${clinica.toUpperCase()} —\n` +
      `${patientName}, es un gusto saludarle.\n\n` +
      `Dé clic en la siguiente liga para consultar y descargar sus resultados de forma segura, sin necesidad de contraseña:\n` +
      `${data.url}\n\n` +
      (expira ? `Este enlace es personal y vence el ${expira}.\n\n` : `Este enlace es personal y temporal.\n\n`) +
      `Toda su información se maneja con estricta confidencialidad. Compartir este enlace es responsabilidad exclusiva del paciente o su tutor.\n\n` +
      `¡Saludos cordiales!\nEquipo de ${clinica}`;

    const digits = phone.replace(/\D/g, '');
    const waUrl = digits
      ? `https://wa.me/${digits}?text=${encodeURIComponent(message)}`
      : `https://wa.me/?text=${encodeURIComponent(message)}`;
    window.open(waUrl, '_blank', 'noopener');
  } catch (e) {
    window.alert('No se pudo generar el enlace temporal de resultados.');
  } finally {
    whatsappSending.value = false;
  }
};

const addMaterial = () => {
  if (!materialForm.value.material_id) return;
  const matObj = props.materials.find(m => String(m.id) === String(materialForm.value.material_id));
  if (!matObj) return;

  // Si ya está en la lista se suma (antes quedaba repetido y el servidor se quedaba con uno).
  const ya = selectedMaterials.value.find((m) => String(m.material_id) === String(matObj.id));
  if (ya) ya.quantity = Number(ya.quantity || 0) + Number(materialForm.value.quantity || 0);
  else selectedMaterials.value.push({ material_id: matObj.id, name: matObj.name, quantity: materialForm.value.quantity });

  materialForm.value.material_id = '';
  materialForm.value.quantity = 1;
};

const removeMaterial = (index) => {
  selectedMaterials.value.splice(index, 1);
};

// Persistir el consumo real (descuenta stock de la unidad por delta).
const materialsSaving = ref(false);

// El rechazo TIENE que verse.
//
// El servicio de consumo lanza `InsufficientStockException` cuando no hay existencia y el
// controlador responde con `withErrors(['items' => ...])`. Pero esta función sólo definía
// `onSuccess` y `onFinish`: el mensaje llegaba y nadie lo pintaba. En pantalla no pasaba nada
// —los renglones seguían ahí— y enfermería se quedaba convencida de que había registrado el
// consumo. En la clínica ése es el estado NORMAL del primer mes: 402 insumos sin
// existencia capturada. Cada cirugía habría «consumido» insumos que el sistema rechazaba en
// silencio: sin descuento de almacén, sin gasto quirúrgico en el expediente y sin costo en el
// cobro. Se descubre meses después, en una conciliación de inventario.
//
// El éxito ya avisaba en verde. Lo que faltaba era que el fracaso avisara en rojo.
const materialsError = ref('');
// 19-oct · «Guardar avance» (no descuenta) o «Procedimiento terminado» (descuenta lo
// realmente usado y cierra). Se pregunta al guardar: no todo lo de la charola se usa.
const saveChoice = ref(false);
const materialsClosed = computed(() => !!selectedStudy.value?.materials_closed_at);
const reopenReason = ref('');
const reopenOpen = ref(false);
const trayToAdd = ref(null);
const studyTrays = computed(() => selectedStudy.value?.trays ?? []);
const reopenMaterials = () => {
  router.post(`/studies/${selectedStudy.value.id}/materials/reabrir`, { reason: reopenReason.value }, {
    preserveScroll: true,
    onSuccess: () => { reopenOpen.value = false; reopenReason.value = ''; refreshSelected(); },
    onError: (e) => { materialsError.value = e.reason || 'No se pudo reabrir.'; },
  });
};
const attachTray = () => {
  const tray = props.availableTrays.find((t) => t.id === trayToAdd.value);
  if (!tray) return;
  materialsError.value = '';
  router.post(`/studies/${selectedStudy.value.id}/charolas`, { tray_id: tray.id }, {
    preserveScroll: true,
    onSuccess: () => {
      // Los consumibles de la charola entran como renglones editables y se guarda el avance.
      tray.consumibles.forEach((c) => {
        const ya = selectedMaterials.value.find((m) => String(m.material_id) === String(c.material_id));
        if (ya) ya.quantity = Number(ya.quantity || 0) + Number(c.quantity);
        else selectedMaterials.value.push({ material_id: c.material_id, name: c.name, quantity: c.quantity });
      });
      trayToAdd.value = null;
      saveMaterials('avance');
    },
    onError: (e) => { materialsError.value = e.items || 'No se pudo agregar la charola.'; },
  });
};
const detachTray = (t) => {
  router.delete(`/studies/${selectedStudy.value.id}/charolas/${t.id}`, {
    preserveScroll: true, onSuccess: () => refreshSelected(),
    onError: (e) => { materialsError.value = e.items || 'No se pudo quitar la charola.'; },
  });
};
const saveMaterials = (mode) => {
  saveChoice.value = false;
  materialsSaving.value = true;
  materialsError.value = '';
  router.put(`/studies/${selectedStudy.value.id}/materials`, {
    items: selectedMaterials.value
      .filter((m) => Number(m.quantity) > 0)
      .map((m) => ({ material_id: m.material_id, quantity: Number(m.quantity) })),
    mode,
  }, {
    preserveScroll: true,
    onSuccess: () => refreshSelected(),
    onError: (errors) => {
      materialsError.value = errors.items || errors.permiso
        || 'No se pudo guardar el consumo. Revisa la existencia de los insumos en Inventarios.';
    },
    onFinish: () => { materialsSaving.value = false; },
  });
};

// ── Enfermería: hoja por turno (signos, MAR, balance, escalas) ───────────────
const emptyNursing = () => ({
  shift: 'matutino',
  vitals: { ta: '', fc: null, fr: null, temp: null, spo2: null },
  meds_administered: [],
  liquids: { ingresos: null, egresos: null },
  scales: { eva: null, caprini: null, caidas: '' },
  // Registro trans-operatorio (p. 14) y corta estancia + time-out (p. 18) — opcionales.
  intraop: emptyIntraop(),
  short_stay: emptyShortStay(),
  observations: '',
});
const nursingForm = ref(emptyNursing());
const nursingSaving = ref(false);
const showIntraop = ref(false);
const showShortStay = ref(false);
const medDraft = ref({ farmaco: '', dosis: '', via: '', hora: '' });
const addMed = () => {
  if (!medDraft.value.farmaco) return;
  nursingForm.value.meds_administered.push({ ...medDraft.value });
  medDraft.value = { farmaco: '', dosis: '', via: '', hora: '' };
};
const saveNursing = () => {
  nursingSaving.value = true;
  router.post(`/studies/${selectedStudy.value.id}/nursing`, nursingForm.value, {
    preserveScroll: true,
    onSuccess: () => { nursingForm.value = emptyNursing(); refreshSelected(); },
    onFinish: () => { nursingSaving.value = false; },
  });
};

// ── Expediente Quirúrgico: notas NOM-004 (ingreso/preop/postop/evolución) + recetas ──
const SINGLE_NOTE_TABS = [
  { key: 'ingreso', type: 'ingreso', label: 'Nota de ingreso' },
  { key: 'preoperatoria', type: 'pre_operatoria', label: 'Nota preoperatoria' },
  // La nota postoperatoria canónica vive en "Notas Qx" (surgical_notes), no aquí.
  { key: 'egreso', type: 'egreso', label: 'Nota de egreso / alta (NOM-004 §8.9)' },
];
const noteSchemas = computed(() => props.expedienteNoteSchemas ?? {});
const vitalsFields = computed(() => props.vitalsFields ?? {});
function emptyStructured(type) {
  return emptyStructuredFor(noteSchemas.value[type] ?? []);
}
const emptyNoteForm = (type) => ({ structured: emptyStructured(type), note_id: null, finalized_at: null, version: 1, user_id: null, approved_by: null });
// M3 (NOM-004), espejo de `ClinicalNote::isAuthoredBy`: el borrador es de su autor; la finalizada,
// de su autor o de quien la aprobó. Una nota nueva (sin id) es de quien la escribe.
const noteIsMine = (n) => {
  const nid = n?.note_id ?? n?.id;
  if (!nid) return true;
  const me = Number(authUser.value.id);
  return Number(n.user_id) === me || (!!n.finalized_at && Number(n.approved_by) === me);
};
const noteForms = ref(Object.fromEntries(SINGLE_NOTE_TABS.map((t) => [t.key, emptyNoteForm(t.type)])));
function noteFilled(key) {
  return hasContent(noteForms.value[key]?.structured ?? {});
}
// ── Dictado inteligente por sección (SmartDictateButton) ─────────────────────
// Convierte un esquema de nota (noteSchemas[type]) en campos planos para el dictado;
// los "vitals" se expanden a un campo por signo con llave "v:<campo>:<vital>".
function noteDictationFields(type) {
  const out = [];
  (noteSchemas.value[type] ?? []).forEach((f) => {
    if (f.type === 'vitals') {
      Object.entries(vitalsFields.value).forEach(([vkey, vlabel]) => {
        out.push({ key: `v:${f.key}:${vkey}`, label: `Signo vital — ${vlabel}`, type: 'text' });
      });
    } else if (['text', 'textarea'].includes(f.type)) {
      // Las casillas/Sí-No/opciones se marcan a mano: el dictado solo llena texto.
      out.push({ key: f.key, label: f.label, type: f.type });
    }
  });
  return out;
}
// Aplica los valores devueltos por la IA a un objeto de formulario (respetando las llaves "v:" de
// signos vitales). Asigna el valor tal cual llega del backend (número/cadena ya casteados).
function applyDictationToStructured(target, values) {
  Object.entries(values || {}).forEach(([key, val]) => {
    if (key.startsWith('v:')) {
      const rest = key.slice(2);
      const idx = rest.indexOf(':');
      const fkey = rest.slice(0, idx);
      const vkey = rest.slice(idx + 1);
      if (!target[fkey] || typeof target[fkey] !== 'object') target[fkey] = {};
      target[fkey][vkey] = val;
    } else {
      target[key] = val;
    }
  });
}
// Campos de texto de la nota quirúrgica ofrecidos al dictado (el equipo/checkboxes se capturan aparte).
const SURGICAL_DICTATION_FIELDS = [
  { key: 'diagnosis_pre_op', label: 'Diagnóstico preoperatorio', type: 'text' },
  { key: 'diagnosis_post_op', label: 'Diagnóstico postoperatorio', type: 'text' },
  { key: 'operacion_planeada', label: 'Operación planeada', type: 'text' },
  { key: 'operacion_realizada', label: 'Operación realizada', type: 'text' },
  { key: 'findings', label: 'Hallazgos quirúrgicos', type: 'textarea' },
  { key: 'procedure_description', label: 'Descripción del procedimiento (técnica)', type: 'textarea' },
  { key: 'bleeding_ml', label: 'Sangrado estimado en mililitros', type: 'number' },
  { key: 'pathology_specimens', label: 'Piezas enviadas a patología', type: 'text' },
  { key: 'incidents', label: 'Incidentes o accidentes', type: 'text' },
  { key: 'plan_postoperatorio', label: 'Plan de manejo postoperatorio', type: 'textarea' },
  { key: 'pronostico', label: 'Pronóstico', type: 'text' },
];
// Campos de texto de la valoración anestésica.
const ANESTHESIA_DICTATION_FIELDS = [
  { key: 'fasting_hours', label: 'Horas de ayuno', type: 'number' },
  { key: 'premedication', label: 'Medicación preanestésica', type: 'text' },
  { key: 'pre_assessment', label: 'Riesgos y plan anestésico', type: 'textarea' },
  { key: 'fluids_ml', label: 'Líquidos administrados en mililitros', type: 'number' },
  { key: 'blood_loss_ml', label: 'Sangrado estimado en mililitros', type: 'number' },
  { key: 'urine_ml', label: 'Uresis en mililitros', type: 'number' },
  { key: 'post_notes', label: 'Notas post-anestésicas', type: 'textarea' },
  { key: 'complications', label: 'Complicaciones postanestésicas', type: 'textarea' },
];
// Signos vitales + observaciones de la hoja de enfermería (llaves "v:vitals:*" → nursingForm.vitals).
const NURSING_DICTATION_FIELDS = [
  { key: 'v:vitals:ta', label: 'Tensión arterial (TA)', type: 'text' },
  { key: 'v:vitals:fc', label: 'Frecuencia cardiaca (FC)', type: 'number' },
  { key: 'v:vitals:fr', label: 'Frecuencia respiratoria (FR)', type: 'number' },
  { key: 'v:vitals:temp', label: 'Temperatura corporal (T°)', type: 'number' },
  { key: 'v:vitals:spo2', label: 'Saturación de oxígeno (SpO₂)', type: 'number' },
  { key: 'observations', label: 'Observaciones de enfermería', type: 'textarea' },
];
const dictationPatientCtx = computed(() => {
  const p = selectedStudy.value?.patient;
  if (!p) return '';
  const name = [p.first_name, p.paternal_last_name, p.maternal_last_name].filter(Boolean).join(' ');
  return `Paciente ${name}${p.age != null ? `, ${p.age} años` : ''}${p.gender ? `, ${p.gender}` : ''}`;
});

const evolucionDraft = ref(emptyStructured('evolucion'));
const evolucionFilled = computed(() => hasContent(evolucionDraft.value ?? {}));
const evoluciones = computed(() =>
  (selectedStudy.value?.clinical_notes ?? []).filter((n) => n.type === 'evolucion'));

const loadExpediente = (study) => {
  const notes = study?.clinical_notes ?? [];
  SINGLE_NOTE_TABS.forEach((t) => {
    const n = notes.find((x) => x.type === t.type);
    noteForms.value[t.key] = n
      ? { structured: mergeStructured(noteSchemas.value[t.type] ?? [], n.structured ?? {}), note_id: n.id, finalized_at: n.finalized_at, version: n.version, user_id: n.user_id, approved_by: n.approved_by }
      : emptyNoteForm(t.type);
  });
  evolucionDraft.value = emptyStructured('evolucion');
  // Kárdex de Enfermería: encabezado editable (dieta/fórmula); el resto se deriva del expediente.
  const k = study?.kardex;
  kardexHeader.value = { diet: k?.diet ?? '', formula: k?.formula ?? '', notes: k?.notes ?? '', vitals: { ...(k?.vitals ?? {}) } };
  kardexMedDraft.value = emptyKardexMed();
  // Receta: si hay borrador vigente (no finalizado) lo carga para edición; si no, formulario vacío.
  const draftRx = (study?.prescriptions ?? []).find((r) => !r.finalized_at);
  if (draftRx) loadPrescriptionInto(draftRx);
  else resetPrescription();
};

const saveClinicalNote = (key) => {
  const t = SINGLE_NOTE_TABS.find((x) => x.key === key);
  const f = noteForms.value[key];
  if (!noteFilled(key)) return;
  router.post(`/studies/${selectedStudy.value.id}/clinical-note`, {
    type: t.type, structured: f.structured, note_id: f.note_id,
  }, { preserveScroll: true, onSuccess: () => refreshSelected() });
};
const finalizeClinicalNote = (noteId) => {
  if (!noteId) return;
  router.post(`/clinical-notes/${noteId}/finalize`, {}, {
    preserveScroll: true, onSuccess: () => refreshSelected(),
  });
};
const addEvolucion = () => {
  if (!evolucionFilled.value) return;
  router.post(`/studies/${selectedStudy.value.id}/clinical-note`, {
    type: 'evolucion', structured: evolucionDraft.value, note_id: null,
  }, { preserveScroll: true, onSuccess: () => { evolucionDraft.value = emptyStructured('evolucion'); refreshSelected(); } });
};

// Kárdex de Enfermería (MAR)
const kardexHeader = ref({ diet: '', formula: '', notes: '', vitals: {} });
// Signos del encabezado del kárdex (p. 13); espejo de NursingKardex::VITALS.
const KARDEX_VITALS = { fc: 'FC', fr: 'FR', temp: 'Temp', ta: 'T/A', spo2: 'Sat O₂', dextrostix: 'Dextrostix' };
const emptyKardexMed = () => ({
  administered_on: new Date().toISOString().substring(0, 10),
  medication: '', dose: '', frequency: '', route: '', schedule: '',
  shift_morning: false, shift_evening: false, shift_night: false, observations: '',
});
const kardexMedDraft = ref(emptyKardexMed());
const kardexMeds = computed(() => selectedStudy.value?.kardex?.meds ?? []);
const saveKardexHeader = () => {
  router.put(`/studies/${selectedStudy.value.id}/kardex`, kardexHeader.value, {
    preserveScroll: true, onSuccess: () => refreshSelected(),
  });
};
const addKardexMed = () => {
  if (!kardexMedDraft.value.medication.trim()) return;
  router.post(`/studies/${selectedStudy.value.id}/kardex/med`, kardexMedDraft.value, {
    preserveScroll: true, onSuccess: () => { kardexMedDraft.value = emptyKardexMed(); refreshSelected(); },
  });
};
const toggleKardexMed = (med) => router.post(`/kardex-meds/${med.id}/toggle`, {}, {
  preserveScroll: true, onSuccess: () => refreshSelected(),
});
const removeKardexMed = (med) => router.delete(`/kardex-meds/${med.id}`, {
  preserveScroll: true, onSuccess: () => refreshSelected(),
});

// ── Dictado del kárdex ───────────────────────────────────────────────────────
// El kárdex es la orden de ministración: lo que aquí queda escrito, alguien se lo pone al
// paciente. Por eso el dictado NO escribe en el kárdex: deja los medicamentos en una LISTA
// DE PROPUESTAS que enfermería revisa, corrige y confirma renglón por renglón. El dictado
// propone, no ministra (límite deliberado del paquete del 22-ago-2026, no una omisión).
// El encabezado (dieta / fórmula) sí llena el formulario directo: no es ministración y
// además se guarda con su propio botón.
const KARDEX_DICTATION_FIELDS = [
  { key: 'diet', label: 'Dieta indicada', type: 'text', hint: 'ej. blanda, líquidos claros, ayuno' },
  { key: 'formula', label: 'Fórmula / soluciones del encabezado', type: 'text' },
  {
    key: 'medications',
    label: 'Medicamentos indicados',
    type: 'list',
    hint: 'Un renglón por medicamento dictado. No agrupes dos fármacos en uno.',
    item_fields: [
      { key: 'medication', label: 'Medicamento', type: 'text' },
      { key: 'dose', label: 'Dosis', type: 'text' },
      { key: 'frequency', label: 'Frecuencia', type: 'text' },
      { key: 'route', label: 'Vía de administración', type: 'text' },
      { key: 'schedule', label: 'Horario', type: 'text' },
      { key: 'observations', label: 'Observaciones', type: 'text' },
    ],
  },
];
const kardexProposals = ref([]);
const applyKardexDictation = (vals) => {
  if (vals.diet) kardexHeader.value.diet = vals.diet;
  if (vals.formula) kardexHeader.value.formula = vals.formula;
  const rows = Array.isArray(vals.medications) ? vals.medications : [];
  // Cada propuesta nace como un renglón COMPLETO y editable: los turnos van apagados
  // (el horario de ministración lo decide enfermería, no el dictado).
  kardexProposals.value.push(...rows.map((r) => ({ ...emptyKardexMed(), ...r })));
};
const confirmKardexProposal = (index) => {
  const row = kardexProposals.value[index];
  if (!row?.medication?.trim()) return;
  router.post(`/studies/${selectedStudy.value.id}/kardex/med`, row, {
    preserveScroll: true,
    onSuccess: () => { kardexProposals.value.splice(index, 1); refreshSelected(); },
  });
};
const discardKardexProposal = (index) => kardexProposals.value.splice(index, 1);

// ── Dictado de la solicitud de histopatología ────────────────────────────────
// Solo campos de texto clínico. El TIPO (transoperatorio/definitivo) y la fecha de toma no
// se dictan: son metadatos del flujo que decide quien captura, y equivocarlos manda la
// muestra por el circuito incorrecto.
const PATHOLOGY_DICTATION_FIELDS = [
  { key: 'pathologist_name', label: 'Médico patólogo', type: 'text' },
  { key: 'specimen', label: 'Espécimen / pieza enviada', type: 'text' },
  { key: 'diagnosis', label: 'Diagnóstico clínico', type: 'text' },
  { key: 'observations', label: 'Observaciones para el patólogo', type: 'textarea' },
];

// Recetas médicas
//
// `material_id` y `quantity_num` son lo que convierte a esta misma receta en RECETA
// CONTROLADA cuando el producto es fracción I–III del art. 226 LGS (decisión del 29-ago-2026:
// «se deben de imprimir las recetas controladas para registro»). No hay un formulario de
// recetas aparte y no debe haberlo — dos formularios serían dos verdades sobre lo que se le
// prescribió al paciente, y la que no alimentara el libro de control es la que una revisión
// encontraría. `quantity` sigue siendo el texto libre que lee el paciente («1 caja c/20»);
// `quantity_num` es el número que el libro suma y que la receta imprime con letra.
// Hoja de indicaciones (soluciones + medicamentos). El diagnóstico ya no se captura aquí.
const emptyRxItem = () => ({
  medication: '', presentation: '', dose: '', route: '', frequency: '', duration: '', quantity: '', instructions: '',
  // Cadena vacía y no `null`: el <select> nativo no puede seleccionar `null` (queda con
  // selectedIndex -1 y se ve en blanco). Laravel convierte '' a null antes de validar
  // (`ConvertEmptyStringsToNull`), así que el servidor recibe null igual.
  material_id: '', quantity_num: '',
});
const emptySolutionItem = () => ({
  solution: '', volume: '', rate: '', duration: '', additives: '', instructions: '',
});
const emptyDischargeInstructions = () => ({
  diet: '', activity: '', wound_care: '', warning_signs: '', follow_up: '', emergency_contact: '',
});
const emptyPrescription = () => ({
  prescription_id: null, indications: '', is_discharge: false,
  discharge_instructions: emptyDischargeInstructions(), items: [emptyRxItem()], solutions: [emptySolutionItem()],
  // Médico que FIRMA (de él sale la cédula) y folio del recetario especial COFEPRIS.
  doctor_id: '', special_recipe_folio: '',
});
const prescriptionForm = ref(emptyPrescription());
const rxSaving = ref(false);
// Vale con al menos un renglón entre soluciones y medicamentos.
const rxValid = computed(() => prescriptionForm.value.items.some((i) => i.medication.trim())
  || prescriptionForm.value.solutions.some((s) => s.solution.trim()));
const resetPrescription = () => { prescriptionForm.value = emptyPrescription(); };
const loadPrescriptionInto = (rx) => {
  prescriptionForm.value = {
    prescription_id: rx.id,
    indications: rx.indications ?? '',
    is_discharge: !!rx.is_discharge,
    discharge_instructions: { ...emptyDischargeInstructions(), ...(rx.discharge_instructions ?? {}) },
    items: (rx.items ?? []).length ? rx.items.map((i) => ({ ...emptyRxItem(), ...i })) : [emptyRxItem()],
    doctor_id: rx.doctor_id ?? '',
    special_recipe_folio: rx.special_recipe_folio ?? '',
    solutions: (rx.solutions ?? []).length ? rx.solutions.map((s) => ({ ...emptySolutionItem(), ...s })) : [emptySolutionItem()],
  };
};

// ── Receta controlada (COFEPRIS): fracciones I, II y III ────────────────────
// La fracción se resuelve contra el CATÁLOGO de productos, nunca contra el texto que escribió
// el médico: el nombre de un medicamento no dice de qué fracción es.
const CONTROLLED_FRACTIONS = [1, 2, 3];
const rxMaterialsById = computed(() =>
  Object.fromEntries((props.materials ?? []).map((m) => [Number(m.id), m])));
const rxItemMaterial = (it) => (it.material_id ? rxMaterialsById.value[Number(it.material_id)] : null);
const rxItemIsControlled = (it) =>
  CONTROLLED_FRACTIONS.includes(Number(rxItemMaterial(it)?.cofepris_fraction));
const rxFractionLabel = (it) => {
  const f = Number(rxItemMaterial(it)?.cofepris_fraction);
  return CONTROLLED_FRACTIONS.includes(f) ? `Fracción ${['', 'I', 'II', 'III'][f]} · libro de control` : '';
};
// Al elegir el producto se copian nombre y presentación si el renglón viene vacío: el texto
// que se imprime lo sigue mandando el médico, pero no tiene que teclearlo dos veces.
const rxPickMaterial = (it) => {
  const m = rxItemMaterial(it);
  if (!m) return;
  if (!it.medication.trim()) it.medication = m.name ?? '';
  if (!it.presentation && m.presentation) it.presentation = m.presentation;
};
const rxHasControlled = computed(() => prescriptionForm.value.items.some(rxItemIsControlled));
// Lo que el SERVIDOR va a exigir; aquí solo se avisa antes para no ofrecer un botón que va a
// rebotar. El candado real está en `ProcedureClinicalController::exigirRequisitosDeControlados`.
const rxControlledFaltantes = computed(() => {
  if (!rxHasControlled.value) return [];
  const faltan = [];
  if (!prescriptionForm.value.doctor_id) {
    faltan.push('Falta el médico que prescribe (una receta controlada exige médico y cédula).');
  } else {
    const doc = (props.doctorsCat ?? []).find((d) => Number(d.id) === Number(prescriptionForm.value.doctor_id));
    if (doc && !String(doc.professional_id ?? '').trim()) {
      faltan.push(`${doc.name} no tiene cédula profesional capturada en Médicos.`);
    }
  }
  if (prescriptionForm.value.items.some((i) => rxItemIsControlled(i) && !(Number(i.quantity_num) > 0))) {
    faltan.push('Falta la cantidad numérica de algún medicamento controlado (va al libro y con letra en la receta).');
  }
  return faltan;
});
const savePrescription = (finalize) => {
  if (!rxValid.value) return;
  rxSaving.value = true;
  router.put(`/studies/${selectedStudy.value.id}/prescription`, {
    ...prescriptionForm.value,
    items: prescriptionForm.value.items.filter((i) => i.medication.trim()),
    solutions: prescriptionForm.value.solutions.filter((s) => s.solution.trim()),
    finalize,
  }, {
    preserveScroll: true,
    onSuccess: () => refreshSelected(),
    onFinish: () => { rxSaving.value = false; },
  });
};

// ── Eventos transanestésicos (tabla add-row) ─────────────────────────────────
const transDraft = ref({ t: '', ta: '', fc: null, spo2: null, farmaco: '', dosis: '', nota: '' });
const addTransEvent = () => {
  if (!transDraft.value.t) return;
  (anesthesiaForm.value.trans_events ||= []).push({ ...transDraft.value });
  transDraft.value = { t: '', ta: '', fc: null, spo2: null, farmaco: '', dosis: '', nota: '' };
};
const removeTransEvent = (i) => anesthesiaForm.value.trans_events.splice(i, 1);

const applyFilters = () => {
  filterForm.get('/interpretations', {
    preserveState: true,
  });
};



const formatDate = (dateString) => {
  if (!dateString) return '';
  const date = new Date(dateString);
  return date.toLocaleDateString('es-MX', { day: '2-digit', month: 'short', year: 'numeric' });
};

// Se eliminó `userRoleLabel`: era código muerto (no lo usaba ninguna plantilla) y además
// MENTÍA — mapeaba 3→«Técnico», 4→«Recepcionista», 5→«Secretaria», cuando en UserRole el 3
// es MEDICO, el 4 DOCTOR y el 5 TECNICO. La única fuente de verdad de los rótulos de rol es
// UserRole::label() en el backend.

// Etiquetas de estado desde el backend (StudyStatus es la única fuente de verdad;
// los mapas locales previos tenían nombres inexistentes tipo "Registrado").
const statusLabel = (status) => props.statuses.find((s) => s.value === status)?.label ?? `Estado ${status}`;

// Tono de badge por estado (mismo mapa que Worklist, DESIGN-SYSTEM §7).
const statusTone = (status) => ({
  1: 'sky',     // En proceso
  2: 'sky',     // Generado
  3: 'amber',   // Para entrega
  4: 'emerald', // Entregado
  5: 'rose',    // Retraso
  6: 'rose',    // Cancelado
  7: 'amber',   // En espera
  8: 'slate',   // Agendado
  9: 'amber',   // En revisión
  10: 'sky',    // Revisado
  11: 'emerald',// Aprobado
}[status] ?? 'neutral');
</script>

<style scoped>
/* Animación de la tarjeta de logro (Hospital Escuela) */
.achv-pop-enter-active { transition: all .45s cubic-bezier(.18,.89,.32,1.28); }
.achv-pop-leave-active { transition: all .3s ease; }
.achv-pop-enter-from { opacity: 0; transform: translateY(-24px) scale(.85); }
.achv-pop-leave-to { opacity: 0; transform: translateY(-12px) scale(.95); }
</style>
