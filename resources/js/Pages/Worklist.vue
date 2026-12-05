<template>
  <AppLayout>
    <div class="mx-auto max-w-[1400px] space-y-6">
      <!-- Mensajes de éxito / error -->
      <div
        v-if="$page.props.errors.error"
        class="flex items-start gap-2 rounded-md border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700"
        role="alert"
      >
        <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" />
        <span>{{ $page.props.errors.error }}</span>
      </div>
      <!-- M1: rechazo del servidor cuando se intenta registrar aquí un servicio de
           quirófano. Sin este banner el mensaje se perdía y parecía que no pasó nada. -->
      <div
        v-if="$page.props.errors.study_type_ids"
        class="flex items-start gap-2 rounded-md border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800"
        role="alert"
      >
        <Scissors class="mt-0.5 h-4 w-4 shrink-0" />
        <span>{{ $page.props.errors.study_type_ids }}</span>
      </div>
      <div
        v-if="successMessage"
        class="flex items-start gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700"
        role="status"
      >
        <CheckCircle2 class="mt-0.5 h-4 w-4 shrink-0" />
        <span>{{ successMessage }}</span>
      </div>

      <!-- KPIs -->
      <section class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <Card v-for="(k, i) in kpiCards" :key="k.label" :style="{ '--i': i }" class="cr-stagger">
          <CardContent>
            <div class="flex items-start justify-between">
              <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">{{ k.label }}</div>
              <span class="flex h-8 w-8 items-center justify-center rounded-md" :class="k.iconWrap">
                <component :is="k.icon" class="h-4 w-4" />
              </span>
            </div>
            <div :class="['mt-2 font-mono text-2xl font-semibold tabular-nums', k.tone]">{{ k.value }}</div>
            <div class="mt-1 text-xs text-muted-foreground">{{ k.hint }}</div>
          </CardContent>
        </Card>
      </section>

      <!-- Filtros + tabla (+ panel derecho de recepción al seleccionar una fila) -->
      <!-- Cuando hay estudio seleccionado, el panel es un DRAWER fijo a la derecha (ver abajo); el
           contenido recibe padding derecho en pantallas grandes para no quedar tapado. En pantallas
           chicas el drawer se sobrepone (la tabla sigue navegable a la izquierda). -->
      <div :class="[selectedStudy ? 'lg:pr-[35rem]' : '']">
      <Card class="cr-rise overflow-hidden">
        <!-- Barra de filtros -->
        <div class="border-b border-border bg-muted/40 p-4">
          <!-- 14 columnas: los 6 filtros (2 c/u) + el botón (1) caben en una sola fila. -->
          <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-[repeat(14,minmax(0,1fr))]">
            <div class="lg:col-span-2">
              <Label for="f-branch" class="mb-1 block text-xs">Unidad</Label>
              <Select
                id="f-branch"
                v-model="filterForm.branch_id"
                :disabled="$page.props.auth?.user?.role !== 1 && !!$page.props.auth?.user?.branch_id"
              >
                <option v-for="b in catalogs.branches" :key="b.id" :value="b.id">{{ b.name }}</option>
              </Select>
            </div>
            <div class="lg:col-span-2">
              <Label for="f-start" class="mb-1 block text-xs">Desde</Label>
              <Input id="f-start" v-model="filterForm.start_date" type="date" />
            </div>
            <div class="lg:col-span-2">
              <Label for="f-end" class="mb-1 block text-xs">Hasta</Label>
              <Input id="f-end" v-model="filterForm.end_date" type="date" />
            </div>
            <div class="lg:col-span-2">
              <Label for="f-status" class="mb-1 block text-xs">Estado</Label>
              <Select id="f-status" v-model="filterForm.status">
                <option :value="null">Todos</option>
                <option v-for="s in catalogs.statuses" :key="s.value" :value="s.value">{{ s.label }}</option>
              </Select>
            </div>
            <!-- Las dos agendas son UNA lista; esto solo la rebana. Al pedir Quirófano sin
                 fechas se muestra toda la programación quirúrgica: la cirugía electiva se
                 agenda con semanas de anticipación y una ventana de "hoy" la deja fuera. -->
            <div class="lg:col-span-2">
              <Label for="f-origin" class="mb-1 block text-xs">Agenda</Label>
              <Select id="f-origin" v-model="filterForm.origin" @change="applyFilters">
                <option :value="null">Ambas</option>
                <option value="consultorio">Consultorio</option>
                <option value="qx">Quirófano (QX)</option>
              </Select>
            </div>
            <div class="lg:col-span-3">
              <Label for="f-search" class="mb-1 block text-xs">Buscar</Label>
              <div class="relative">
                <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                <Input
                  id="f-search"
                  v-model="filterForm.search"
                  placeholder="Paciente o notas…"
                  class="pl-9"
                  @keyup.enter="applyFilters"
                />
              </div>
            </div>
            <div class="flex items-end lg:col-span-1">
              <Button variant="primary" class="w-full" @click="applyFilters">Filtrar</Button>
            </div>
          </div>
          <p v-if="filters.date_filter_applied === false" class="mt-2 text-xs text-muted-foreground">
            Mostrando <strong>todo el histórico</strong>: el rango de fechas no se aplica cuando se
            busca por texto o se pide la agenda de quirófano sin fechas. Fija Desde/Hasta para acotarlo.
          </p>
        </div>

        <!-- Cabecera de la tabla -->
        <div class="flex items-center justify-between border-b border-border px-4 py-3">
          <div class="flex flex-wrap items-center gap-2">
            <ClipboardList class="h-[18px] w-[18px] text-primary" />
            <h2 class="text-sm font-semibold text-foreground">Procedimientos y cirugías en lista de trabajo</h2>
            <!-- La cirugía electiva vive fuera de la ventana de "hoy": si hay programación
                 viva, se avisa aquí y se llega a ella de un clic. -->
            <button
              v-if="kpis?.qx_upcoming && filters.origin !== 'qx'"
              type="button"
              class="inline-flex items-center gap-1 rounded-md bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-700 transition-colors hover:bg-amber-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
              @click="showUpcomingSurgeries"
            >
              <Scissors class="h-3 w-3" />
              {{ kpis.qx_upcoming }} cirugía(s) programada(s) · ver
            </button>
          </div>
          <Button v-if="canCreateWorklist" variant="primary" size="sm" @click="openCreateDrawer">
            <Plus class="h-4 w-4" /> Nuevo Registro
          </Button>
        </div>

        <!-- Tabla densa -->
        <div class="overflow-x-auto">
          <table class="w-full border-collapse">
            <thead>
              <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                <th class="cursor-pointer select-none px-3 py-2 font-medium hover:text-foreground" @click="sortBy('id')">ID<span class="text-primary">{{ sortArrow('id') }}</span></th>
                <th class="cursor-pointer select-none px-3 py-2 font-medium hover:text-foreground" @click="sortBy('fecha')">Fecha<span class="text-primary">{{ sortArrow('fecha') }}</span></th>
                <th class="cursor-pointer select-none px-3 py-2 font-medium hover:text-foreground" @click="sortBy('paciente')">Paciente / Información<span class="text-primary">{{ sortArrow('paciente') }}</span></th>
                <th class="cursor-pointer select-none px-3 py-2 font-medium hover:text-foreground" @click="sortBy('unidad')">Unidad<span class="text-primary">{{ sortArrow('unidad') }}</span></th>
                <th class="cursor-pointer select-none px-3 py-2 font-medium hover:text-foreground" @click="sortBy('convenio')">Convenio<span class="text-primary">{{ sortArrow('convenio') }}</span></th>
                <th class="cursor-pointer select-none px-3 py-2 font-medium hover:text-foreground" @click="sortBy('procedimiento')">Procedimiento Solicitado<span class="text-primary">{{ sortArrow('procedimiento') }}</span></th>
                <th class="cursor-pointer select-none px-3 py-2 text-right font-medium hover:text-foreground" @click="sortBy('total')">Total s/IVA<span class="text-primary">{{ sortArrow('total') }}</span></th>
                <th class="cursor-pointer select-none px-3 py-2 text-center font-medium hover:text-foreground" @click="sortBy('estado')">Estado<span class="text-primary">{{ sortArrow('estado') }}</span></th>
                <th class="cursor-pointer select-none px-3 py-2 text-center font-medium hover:text-foreground" @click="sortBy('pago')">Pago<span class="text-primary">{{ sortArrow('pago') }}</span></th>
                <th class="px-3 py-2 text-center font-medium">Acciones</th>
              </tr>
            </thead>
            <tbody>
              <tr v-if="studies.length === 0">
                <td colspan="10" class="px-3 py-10 text-center text-sm text-muted-foreground">
                  No se encontraron estudios registrados para los filtros seleccionados.
                </td>
              </tr>
              <template v-for="study in sortedStudies" :key="study.id">
                <tr
                  class="cursor-pointer border-b border-border/60 align-top transition-colors hover:bg-muted/50"
                  :class="{
                    'bg-muted/60': isRowExpanded(study.id),
                    'bg-teal-50/60 ring-1 ring-inset ring-teal-200': selectedStudy?.id === study.id,
                  }"
                  @click="selectStudy(study)"
                >
                  <td class="px-3 py-2.5 font-mono text-xs font-medium text-muted-foreground tabular-nums">#{{ study.id }}</td>
                  <td class="px-3 py-2.5 font-mono text-xs text-muted-foreground tabular-nums">{{ formatDate(study.study_date) }}</td>
                  <td class="px-3 py-2.5">
                    <div class="text-sm font-medium text-foreground">
                      {{ study.patient.first_name }} {{ study.patient.paternal_last_name }} {{ study.patient.maternal_last_name }}
                    </div>
                    <div class="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-0.5 text-xs text-muted-foreground">
                      <span class="inline-flex items-center gap-1"><Cake class="h-3 w-3" />{{ calculateAge(study.patient.birth_date) }} años</span>
                      <span class="inline-flex items-center gap-1"><User class="h-3 w-3" />{{ study.patient.gender }}</span>
                      <span class="inline-flex items-center gap-1"><Phone class="h-3 w-3" />{{ study.patient.phone_primary }}</span>
                    </div>
                  </td>
                  <td class="px-3 py-2.5">
                    <Badge tone="teal">{{ study.branch.name }}</Badge>
                  </td>
                  <td class="px-3 py-2.5">
                    <Badge tone="neutral">{{ study.payer.name }}</Badge>
                  </td>
                  <td class="px-3 py-2.5">
                    <div class="flex max-w-[260px] flex-wrap gap-1">
                      <span
                        v-for="st in study.study_types"
                        :key="st.id"
                        class="inline-flex items-center rounded-md border border-border px-1.5 py-0.5 text-xs font-medium text-muted-foreground"
                      >{{ st.name }}</span>
                    </div>
                    <!-- Cirugía de AgendaQX: quirófano, cirujano y estatus quirúrgico. Sin
                         esto la fila no se distingue de un procedimiento de consultorio. -->
                    <div
                      v-if="study.surgery"
                      class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-0.5 text-xs text-amber-700"
                    >
                      <span class="inline-flex items-center gap-1 font-medium"><Scissors class="h-3 w-3" />QX</span>
                      <span v-if="study.surgery.operating_room">{{ study.surgery.operating_room.name }}</span>
                      <span v-if="study.surgery.surgeon">{{ study.surgery.surgeon.name }}</span>
                      <span>{{ surgeryStatusLabel(study.surgery.status) }}</span>
                    </div>
                  </td>
                  <td class="px-3 py-2.5 text-right font-mono text-sm font-medium text-foreground tabular-nums">
                    ${{ formatPrice(calculateStudyTotal(study)) }}
                  </td>
                  <td class="px-3 py-2.5 text-center">
                    <!-- Aprobado (11) o Retraso (5) = listo para entregar: clicable → entrega (mail/WhatsApp/persona) -->
                    <button
                      v-if="[11, 5].includes(study.status) && $page.props.auth?.can?.entregar_resultados"
                      type="button"
                      title="Entregar resultados (correo / WhatsApp / en persona)"
                      class="focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring rounded-md"
                      @click.stop="openDeliver(study)"
                    >
                      <Badge :tone="study.status === 5 ? 'rose' : 'amber'" class="cursor-pointer gap-1 hover:opacity-80">
                        <PackageCheck class="h-3 w-3" /> {{ study.status === 5 ? 'Retraso · entregar' : 'Para entrega' }}
                      </Badge>
                    </button>
                    <Badge v-else :tone="statusTone(study.status)">{{ getStatusLabel(study.status) }}</Badge>
                    <div v-if="study.delivered_to" class="mt-0.5 text-[11px] text-muted-foreground">
                      a {{ study.delivered_to }}
                    </div>
                  </td>
                  <td class="px-3 py-2.5 text-center">
                    <Badge :tone="pagoPill(study).tone">{{ pagoPill(study).label }}</Badge>
                    <Badge v-if="facturaPill(study)" tone="emerald" class="mt-1" :title="facturaPill(study).uuid">{{ facturaPill(study).label }}</Badge>
                  </td>
                  <td class="px-3 py-2.5">
                    <div class="flex items-center justify-center gap-1">
                      <!-- LIS: captura de resultados de laboratorio (solo órdenes con analitos) -->
                      <Link
                        v-if="study.has_lab"
                        :href="`/studies/${study.id}/capturar`"
                        title="Capturar resultados de laboratorio"
                        class="flex h-8 w-8 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-muted hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                        @click.stop
                      >
                        <FlaskConical class="h-4 w-4" />
                      </Link>
                      <button
                        type="button"
                        @click.stop="toggleRow(study.id)"
                        :title="isRowExpanded(study.id) ? 'Contraer detalle' : 'Ver desglose financiero'"
                        :aria-expanded="isRowExpanded(study.id)"
                        class="flex h-8 w-8 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-muted hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                      >
                        <ChevronUp v-if="isRowExpanded(study.id)" class="h-4 w-4" />
                        <ChevronDown v-else class="h-4 w-4" />
                      </button>
                      <Button
                        v-if="!isStudyPaid(study)"
                        variant="primary"
                        size="sm"
                        @click.stop="openCheckoutModal(study)"
                      >
                        <DollarSign class="h-3.5 w-3.5" /> Cobrar
                      </Button>
                      <Badge v-else tone="emerald" class="gap-1">
                        <CheckCircle2 class="h-3.5 w-3.5" /> Pagado
                      </Badge>
                    </div>
                  </td>
                </tr>

                <!-- Fila expandida: desglose -->
                <tr v-if="isRowExpanded(study.id)" class="border-b border-border bg-muted/40">
                  <td colspan="10" class="px-4 py-4">
                    <div class="grid grid-cols-1 gap-5 lg:grid-cols-12">
                      <!-- Desglose de costos -->
                      <div class="lg:col-span-7">
                        <div class="mb-2 flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                          <Receipt class="h-4 w-4 text-primary" />
                          Desglose de costos y honorarios (server-side)
                        </div>
                        <div class="overflow-hidden rounded-md border border-border bg-card">
                          <table class="w-full border-collapse">
                            <thead>
                              <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                                <th class="px-3 py-2 font-medium">Procedimiento</th>
                                <th class="px-3 py-2 text-right font-medium">Base s/IVA</th>
                                <th class="px-3 py-2 text-right font-medium">Hon. médico</th>
                                <th class="px-3 py-2 text-right font-medium">Hon. técnico</th>
                                <th class="px-3 py-2 text-right font-medium">Material</th>
                              </tr>
                            </thead>
                            <tbody>
                              <tr v-for="cost in study.costs" :key="cost.id" class="border-b border-border/60 last:border-0">
                                <td class="px-3 py-2 text-sm text-foreground">{{ cost.study_type.name }}</td>
                                <td class="px-3 py-2 text-right font-mono text-sm text-foreground tabular-nums">${{ formatPrice(precioDelServicio(study, cost)) }}</td>
                                <td class="px-3 py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">${{ formatPrice(cost.doctor_fee) }}</td>
                                <td class="px-3 py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">${{ formatPrice(cost.technician_fee) }}</td>
                                <td class="px-3 py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">${{ formatPrice(cost.material_cost) }}</td>
                              </tr>
                              <tr v-for="(l, li) in cargosDeCuenta(study)" :key="'cargo-' + li" class="border-b border-border/60 last:border-0">
                                <td class="px-3 py-2 text-sm text-foreground">
                                  {{ l.description }} <span class="text-xs text-muted-foreground">· {{ KIND_LABEL[l.kind] || l.kind }} · {{ l.quantity }} × ${{ formatPrice(l.unit_price) }}</span>
                                </td>
                                <td class="px-3 py-2 text-right font-mono text-sm text-foreground tabular-nums">${{ formatPrice(l.amount) }}</td>
                                <td colspan="3" class="px-3 py-2 text-right text-xs text-muted-foreground">—</td>
                              </tr>
                              <tr class="border-t border-border bg-muted/40 font-semibold">
                                <td class="px-3 py-2 text-xs uppercase tracking-wide text-foreground">Total s/IVA</td>
                                <td class="px-3 py-2 text-right font-mono text-sm text-foreground tabular-nums">${{ formatPrice(calculateStudyTotal(study)) }}</td>
                                <td class="px-3 py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">${{ formatPrice(sumStudyField(study, 'doctor_fee')) }}</td>
                                <td class="px-3 py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">${{ formatPrice(sumStudyField(study, 'technician_fee')) }}</td>
                                <td class="px-3 py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">${{ formatPrice(sumStudyField(study, 'material_cost')) }}</td>
                              </tr>
                            </tbody>
                          </table>
                        </div>
                      </div>

                      <!-- Historial de pagos -->
                      <div class="lg:col-span-5">
                        <div class="mb-2 flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                          <CreditCard class="h-4 w-4 text-primary" />
                          Historial de pagos registrados
                        </div>
                        <div
                          v-if="study.payments.length === 0"
                          class="rounded-md border border-border bg-card px-4 py-4 text-center text-xs text-muted-foreground"
                        >
                          No existen pagos vinculados a este estudio en base de datos.
                        </div>
                        <div v-else class="space-y-2">
                          <div v-for="pay in study.payments" :key="pay.id" class="rounded-md border border-border bg-card p-3">
                            <div class="mb-1 flex items-center justify-between text-xs">
                              <span class="font-mono font-semibold text-foreground tabular-nums">PAGO #{{ pay.id }}</span>
                              <span class="font-mono text-muted-foreground tabular-nums">{{ formatDate(pay.created_at) }}</span>
                            </div>
                            <div class="grid grid-cols-2 gap-x-3 gap-y-0.5 text-xs">
                              <span class="text-muted-foreground">Forma de pago:
                                <span class="font-medium text-foreground">{{ methodLabel(pay.payment_method) }}</span>
                                <span v-if="pay.card_last4" class="font-mono tabular-nums"> ·•••• {{ pay.card_last4 }} {{ pay.card_bank }}</span>
                                <span v-else-if="pay.reference" class="font-mono tabular-nums"> · ref {{ pay.reference }}</span>
                              </span>
                              <span class="text-right text-muted-foreground">Subtotal: <span class="font-mono font-medium text-foreground tabular-nums">${{ formatPrice(pay.subtotal) }}</span></span>
                              <span class="text-muted-foreground">Folio: <span class="font-medium text-foreground">{{ pay.billing_folio || 'N/A' }}</span></span>
                              <span class="text-right text-muted-foreground">Descuento: <span class="font-mono font-medium text-foreground tabular-nums">${{ formatPrice(pay.discount_amount) }}</span></span>
                              <span class="text-muted-foreground">Recaudó: <span class="font-medium text-foreground">{{ pay.collected_by }}</span></span>
                              <span class="text-right font-semibold text-primary">Total c/IVA: <span class="font-mono tabular-nums">${{ formatPrice(pay.total) }}</span></span>
                            </div>
                            <!-- Nota de venta imprimible: folio consecutivo (se asigna al primer recibo en pagos migrados) -->
                            <div class="mt-2 flex items-center justify-between border-t border-border/60 pt-2">
                              <span class="text-xs text-muted-foreground">
                                Nota de venta (folio propio):
                                <span class="font-mono font-medium text-foreground tabular-nums">{{ pay.receipt_folio ?? 'se asigna al imprimir (pago migrado)' }}</span>
                              </span>
                              <Button variant="secondary" size="sm" @click="openReceipt(pay.id)">
                                <Printer class="h-3.5 w-3.5" /> Recibo
                              </Button>
                            </div>
                          </div>
                        </div>
                        <div v-if="study.notes" class="mt-3 text-xs">
                          <span class="font-medium text-foreground">Notas clínicas:</span>
                          <span class="ml-1 italic text-muted-foreground">"{{ study.notes }}"</span>
                        </div>
                      </div>
                    </div>
                  </td>
                </tr>
              </template>
            </tbody>
          </table>
        </div>
      </Card>

      <!-- PANEL DERECHO DE RECEPCIÓN (paridad v1): Información / Solicitud / Cobro -->
      <Card v-if="selectedStudy" class="fixed right-3 top-20 bottom-3 z-40 flex w-[34rem] max-w-[calc(100vw-1.5rem)] flex-col overflow-y-auto shadow-2xl">
        <!-- Cabecera del panel -->
        <div class="flex items-center justify-between border-b border-border px-4 py-3">
          <div class="min-w-0">
            <div class="text-xs font-medium uppercase tracking-wide text-muted-foreground">
              Estudio seleccionado · <span class="font-mono tabular-nums">#{{ selectedStudy.id }}</span>
            </div>
            <div class="truncate text-sm font-semibold text-foreground">
              {{ selectedStudy.patient.first_name }} {{ selectedStudy.patient.paternal_last_name }} {{ selectedStudy.patient.maternal_last_name }}
            </div>
          </div>
          <button
            type="button"
            class="rounded-md p-1.5 text-muted-foreground transition-colors hover:bg-muted hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
            aria-label="Cerrar panel"
            @click="closePanel"
          >
            <X class="h-4 w-4" />
          </button>
        </div>

        <!-- Tabs -->
        <div class="flex border-b border-border">
          <button
            v-for="t in [
              { key: 'info', label: 'Información', icon: Info },
              { key: 'solicitud', label: 'Solicitud', icon: ListChecks },
              { key: 'cobro', label: 'Cobro', icon: Wallet },
              { key: 'laboratorios', label: 'Laboratorios', icon: FlaskConical },
              { key: 'archivos', label: 'Archivos', icon: FolderOpen },
            ]"
            :key="t.key"
            type="button"
            :class="['flex flex-1 items-center justify-center gap-1.5 px-2 py-2.5 text-xs font-medium transition-colors',
              panelTab === t.key
                ? 'border-b-2 border-primary text-primary'
                : 'text-muted-foreground hover:text-foreground']"
            @click="panelTab = t.key"
          >
            <component :is="t.icon" class="h-3.5 w-3.5" /> {{ t.label }}
          </button>
        </div>

        <CardContent class="space-y-4">
          <!-- Borrador recuperable (autoguardado) -->
          <div
            v-if="panelDraft.restoreAvailable.value"
            class="flex items-center justify-between gap-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-700"
          >
            <span class="flex items-center gap-1.5"><History class="h-3.5 w-3.5" /> Hay cambios sin guardar.</span>
            <span class="flex gap-2">
              <button type="button" class="font-medium underline" @click="panelDraft.restore()">Recuperar</button>
              <button type="button" class="text-amber-600/80" @click="panelDraft.discard()">Descartar</button>
            </span>
          </div>

          <!-- Envío del diagnóstico firmado (recepción lo manda manual por correo/WhatsApp) -->
          <div v-if="[11, 5, 4].includes(selectedStudy.status)" class="rounded-md border border-emerald-200 bg-emerald-50/60 p-3">
            <p class="mb-2 flex items-center gap-1.5 text-xs font-semibold text-emerald-800">
              <PackageCheck class="h-3.5 w-3.5" />
              {{ selectedStudy.status === 4 ? 'Resultados entregados · reenviar' : 'Enviar resultados al paciente' }}
            </p>
            <div class="flex flex-wrap gap-2">
              <Button variant="secondary" size="sm" :disabled="delivering" @click="sendSelectedByEmail">
                <Mail class="h-4 w-4" /> Enviar por correo
              </Button>
              <Button variant="secondary" size="sm" :disabled="delivering" @click="sendSelectedByWhatsApp">
                <MessageCircle class="h-4 w-4" /> WhatsApp
              </Button>
            </div>
            <p class="mt-1.5 text-[11px] text-emerald-700/80">Envía el enlace seguro del diagnóstico firmado.</p>
          </div>

          <!-- TAB: INFORMACIÓN (verificación de recepción + GUARDAR) -->
          <template v-if="panelTab === 'info'">
            <div
              v-if="selectedStudy.status === 8"
              class="rounded-md border border-sky-200 bg-sky-50 px-3 py-2 text-xs text-sky-700"
            >
              Cita <span class="font-semibold">Agendada</span>: al GUARDAR confirmas que el paciente
              <span class="font-semibold">está en el edificio</span> y el estudio pasa a "En proceso".
            </div>

            <div class="space-y-3">
              <div>
                <Label class="mb-1 block text-xs">Fecha del procedimiento</Label>
                <Input v-model="panelForm.study_date" type="datetime-local" />
              </div>
              <div>
                <Label class="mb-1 block text-xs">Dependencia / Convenio</Label>
                <Select v-model="panelForm.payer_id">
                  <option v-for="p in catalogs.payers" :key="p.id" :value="p.id">{{ p.name }}</option>
                </Select>
              </div>
              <!-- Datos quirúrgicos (estudios creados por AgendaQX), en LECTURA. Estudio legacy
                   radiológico (sin `surgery`) → ambas secciones se ocultan, nunca rompe. -->
              <template v-if="selectedStudy.surgery">
                <div class="rounded-lg border border-border bg-muted/40 p-3">
                  <div class="mb-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Equipo quirúrgico</div>
                  <dl class="space-y-1 text-sm">
                    <div class="flex items-center justify-between gap-3"><dt class="text-muted-foreground">Cirujano</dt><dd class="text-right font-medium text-foreground">{{ selectedStudy.surgery.surgeon?.name || '—' }}</dd></div>
                    <div class="flex items-center justify-between gap-3"><dt class="text-muted-foreground">Ayudante</dt><dd class="text-right text-foreground">{{ [selectedStudy.surgery.assistant_surgeon?.name, selectedStudy.surgery.second_assistant_surgeon?.name].filter(Boolean).join(' · ') || '—' }}</dd></div>
                    <div class="flex items-center justify-between gap-3"><dt class="text-muted-foreground">Anestesiólogo</dt><dd class="text-right text-foreground">{{ selectedStudy.surgery.anesthesiologist?.name || '—' }}</dd></div>
                    <div class="flex items-center justify-between gap-3"><dt class="text-muted-foreground">Instrumentista</dt><dd class="text-right text-foreground">{{ selectedStudy.surgery.instrumentista?.name || '—' }}</dd></div>
                    <div class="flex items-center justify-between gap-3"><dt class="text-muted-foreground">Circulante</dt><dd class="text-right text-foreground">{{ selectedStudy.surgery.circulante?.name || '—' }}</dd></div>
                  </dl>
                </div>
                <div class="rounded-lg border border-border bg-muted/40 p-3">
                  <div class="mb-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Detalle del procedimiento</div>
                  <dl class="space-y-1.5 text-sm">
                    <div class="flex items-center justify-between gap-3"><dt class="text-muted-foreground">Quirófano</dt><dd class="text-right text-foreground">{{ selectedStudy.surgery.operating_room?.name || '—' }}</dd></div>
                    <div class="flex items-center justify-between gap-3"><dt class="text-muted-foreground">Prioridad</dt><dd class="text-right text-foreground">{{ selectedStudy.surgery.priority || '—' }}</dd></div>
                    <div class="flex items-center justify-between gap-3"><dt class="text-muted-foreground">ASA</dt><dd class="text-right text-foreground">{{ selectedStudy.surgery.asa || '—' }}</dd></div>
                    <div class="flex items-center justify-between gap-3"><dt class="text-muted-foreground">Duración estimada</dt><dd class="text-right text-foreground">{{ selectedStudy.surgery.estimated_minutes ? selectedStudy.surgery.estimated_minutes + ' min' : '—' }}</dd></div>
                    <div><dt class="text-muted-foreground">Diagnóstico preoperatorio</dt><dd class="mt-0.5 text-foreground">{{ selectedStudy.surgery.diagnosis_pre || '—' }}</dd></div>
                    <div><dt class="text-muted-foreground">Procedimiento planeado</dt><dd class="mt-0.5 text-foreground">{{ selectedStudy.surgery.procedure_planned || '—' }}</dd></div>
                  </dl>
                </div>
              </template>
              <div>
                <Label class="mb-1 block text-xs">Procedimiento(s) a realizar</Label>
                <!-- Misma UX que la agenda: escribir → filtrar con precio (Meili/Scout) -->
                <div class="relative">
                  <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                  <Input v-model="panelStudyQuery" class="pl-9" placeholder="Escriba para buscar estudios…" />
                </div>
                <div v-if="panelStudyResults.length" class="mt-1 max-h-40 overflow-y-auto rounded-md border border-border">
                  <button
                    v-for="st in panelStudyResults"
                    :key="st.id"
                    type="button"
                    class="flex w-full items-center justify-between gap-2 px-3 py-1.5 text-left text-sm text-foreground transition-colors hover:bg-muted focus-visible:bg-muted focus-visible:outline-none"
                    @click="addPanelStudy(st)"
                  >
                    <span>{{ st.name }} <span class="text-xs text-muted-foreground">{{ st.modalityCode }}</span></span>
                    <span class="font-mono text-xs tabular-nums text-muted-foreground">
                      {{ st.price != null ? '$' + formatPrice(st.price) : 's/precio' }}
                    </span>
                  </button>
                </div>
                <p v-else-if="panelStudyQuery.length >= 2" class="mt-1 text-xs text-muted-foreground">Sin coincidencias.</p>

                <!-- Seleccionados -->
                <div v-if="panelSelectedStudies.length" class="mt-2 space-y-1">
                  <div
                    v-for="st in panelSelectedStudies"
                    :key="st.id"
                    class="flex items-center justify-between gap-2 rounded-md border border-teal-100 bg-teal-50/60 px-3 py-1.5 text-sm text-teal-800"
                  >
                    <span>{{ st.name }}</span>
                    <span class="flex items-center gap-2">
                      <span class="font-mono text-xs tabular-nums">${{ formatPrice(st.price) }}</span>
                      <button type="button" class="rounded p-0.5 text-teal-600 hover:bg-teal-100" @click="removePanelStudy(st.id)">
                        <X class="h-3.5 w-3.5" />
                      </button>
                    </span>
                  </div>
                </div>
                <p class="mt-1 text-right text-xs text-muted-foreground">
                  Subtotal s/IVA:
                  <span class="font-mono font-semibold tabular-nums text-foreground">${{ formatPrice(panelSubtotal) }}</span>
                </p>
              </div>
              <div>
                <Label class="mb-1 block text-xs">Notas / indicaciones</Label>
                <textarea
                  v-model="panelForm.notes"
                  rows="2"
                  class="w-full rounded-md border border-input bg-card px-3 py-2 text-sm text-foreground placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                ></textarea>
              </div>

              <Button variant="primary" class="w-full" :disabled="panelSaving" @click="savePanel">
                <Save class="h-4 w-4" />
                {{ panelSaving ? 'Guardando…' : (selectedStudy.status === 8 ? 'Guardar · paciente en el edificio' : 'Guardar') }}
              </Button>
            </div>
          </template>

          <!-- TAB: SOLICITUD DE ESTUDIOS (desglose de costos + órdenes adjuntas) -->
          <template v-else-if="panelTab === 'solicitud'">
            <div class="space-y-2">
              <div
                v-for="cost in selectedStudy.costs"
                :key="cost.id"
                class="rounded-md border border-border bg-card p-3 text-sm"
              >
                <div class="flex items-center justify-between">
                  <span class="font-medium text-foreground">{{ cost.study_type.name }}</span>
                  <span class="font-mono tabular-nums text-foreground">${{ formatPrice(precioDelServicio(selectedStudy, cost)) }}</span>
                </div>
                <div class="mt-1 grid grid-cols-3 gap-1 text-xs text-muted-foreground">
                  <span>Hon. méd: <span class="font-mono tabular-nums">${{ formatPrice(cost.doctor_fee) }}</span></span>
                  <span>Hon. téc: <span class="font-mono tabular-nums">${{ formatPrice(cost.technician_fee) }}</span></span>
                  <span>Material: <span class="font-mono tabular-nums">${{ formatPrice(cost.material_cost) }}</span></span>
                </div>
              </div>
              <div v-if="cargosDeCuenta(selectedStudy).length" class="rounded-md border border-border bg-card p-3 text-sm">
                <div class="mb-1 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Cuenta desglosada</div>
                <div v-for="(l, li) in cargosDeCuenta(selectedStudy)" :key="'pcargo-' + li" class="flex items-center justify-between gap-2">
                  <span class="min-w-0 truncate text-foreground">{{ l.description }} <span class="text-xs text-muted-foreground">· {{ l.quantity }} × ${{ formatPrice(l.unit_price) }}</span></span>
                  <span class="shrink-0 font-mono tabular-nums text-foreground">${{ formatPrice(l.amount) }}</span>
                </div>
              </div>
              <div class="flex items-center justify-between rounded-md border border-teal-200 bg-teal-50 px-3 py-2">
                <span class="text-xs font-semibold uppercase tracking-wide text-teal-700">Total s/IVA</span>
                <span class="font-mono text-lg font-semibold tabular-nums text-teal-700">${{ formatPrice(calculateStudyTotal(selectedStudy)) }}</span>
              </div>
            </div>

            <!-- Órdenes de solicitud adjuntas: la hoja con la que llega el paciente (IMSS,
                 aseguradora, envío de otro médico) queda archivada en el EXPEDIENTE. -->
            <div class="mt-4 space-y-2 border-t border-border pt-4">
              <div class="flex items-center gap-1.5">
                <Paperclip class="h-3.5 w-3.5 text-muted-foreground" />
                <span class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                  Órdenes de solicitud adjuntas
                </span>
              </div>

              <p
                v-if="!(selectedStudy.request_files || []).length"
                class="rounded-md border border-border bg-muted/40 px-3 py-3 text-center text-xs text-muted-foreground"
              >
                Sin órdenes adjuntas.
              </p>
              <div v-else class="space-y-1.5">
                <div
                  v-for="f in selectedStudy.request_files"
                  :key="f.id"
                  class="flex items-center justify-between gap-2 rounded-md border border-border bg-card px-3 py-2 text-xs"
                >
                  <div class="min-w-0">
                    <div class="truncate font-medium text-foreground">{{ f.title }}</div>
                    <div class="text-muted-foreground">
                      {{ formatDate(f.created_at) }} · {{ formatFileSize(f.size) }}
                      <span v-if="f.uploader"> · {{ f.uploader.name }}</span>
                    </div>
                  </div>
                  <div class="flex shrink-0 items-center gap-1">
                    <a
                      :href="`/request-files/${f.id}`"
                      target="_blank"
                      rel="noopener"
                      class="rounded-md p-1.5 text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                      title="Descargar"
                    >
                      <Download class="h-3.5 w-3.5" />
                    </a>
                    <button
                      v-if="$page.props.auth?.can?.eliminar"
                      type="button"
                      class="rounded-md p-1.5 text-rose-600 transition-colors hover:bg-rose-50"
                      title="Eliminar orden adjunta"
                      @click="deleteRequestFile(f)"
                    >
                      <Trash2 class="h-3.5 w-3.5" />
                    </button>
                  </div>
                </div>
              </div>

              <div v-if="canEditWorklist" class="space-y-2 rounded-md border border-dashed border-border bg-muted/20 p-3">
                <Input v-model="requestFileTitle" placeholder="Título (opcional; si se deja vacío se usa el nombre del archivo)" />
                <input
                  ref="requestFileInput"
                  type="file"
                  accept=".pdf,.jpg,.jpeg,.png,.webp"
                  class="block w-full text-xs text-muted-foreground file:mr-3 file:rounded-md file:border-0 file:bg-muted file:px-3 file:py-1.5 file:text-xs file:font-medium file:text-foreground"
                  @change="onRequestFilePicked"
                />
                <p v-if="requestFileError" class="text-xs text-rose-600">{{ requestFileError }}</p>
                <div class="flex items-center justify-between">
                  <span class="text-[11px] text-muted-foreground">PDF o imagen, hasta {{ $page.props.subidas?.maxTexto || '1 GB' }}.</span>
                  <Button variant="primary" size="sm" :disabled="!requestFile || requestFileUploading" @click="uploadRequestFile">
                    <Upload class="h-3.5 w-3.5" />
                    {{ requestFileUploading ? 'Subiendo…' : 'Adjuntar orden' }}
                  </Button>
                </div>
              </div>
            </div>
          </template>

          <!-- TAB: LABORATORIOS — recepción captura solicitudes y resultados preoperatorios.
               Mismo componente que la estación clínica (una sola fuente de verdad). -->
          <template v-else-if="panelTab === 'laboratorios'">
            <LabOrdersPanel
              :study="selectedStudy"
              :lab-tests="labTests"
              :required-preop="requiredPreop"
              compact
              @refresh="refreshSelectedStudy"
            />
          </template>

          <!-- TAB: ARCHIVOS — expediente documental del paciente (recepción anexa los
               estudios que trae el paciente antes de que el caso llegue a Procedimientos). -->
          <template v-else-if="panelTab === 'archivos'">
            <PatientFilesPanel :study="selectedStudy" input-id="worklist-file-input" />
          </template>

          <!-- TAB: COBRO (estado de pago + POS) -->
          <template v-else>
            <div class="space-y-3">
              <div class="flex items-center justify-between">
                <span class="text-xs font-medium uppercase tracking-wide text-muted-foreground">Estado del pago</span>
                <Badge :tone="pagoPill(selectedStudy).tone">{{ pagoPill(selectedStudy).label }}</Badge>
              </div>
              <div
                v-if="selectedStudy.payments.length === 0"
                class="rounded-md border border-border bg-muted/40 px-3 py-3 text-center text-xs text-muted-foreground"
              >
                Sin pagos registrados.
              </div>
              <div v-else class="space-y-2">
                <div v-for="pay in selectedStudy.payments" :key="pay.id" class="rounded-md border border-border bg-card p-3 text-xs">
                  <div class="flex items-center justify-between">
                    <span class="font-mono font-semibold tabular-nums text-foreground">PAGO #{{ pay.id }}</span>
                    <span class="font-mono font-semibold tabular-nums text-primary">${{ formatPrice(pay.total) }}</span>
                  </div>
                  <div class="mt-0.5 text-muted-foreground">
                    {{ formatDate(pay.created_at) }} · {{ methodLabel(pay.payment_method) }}
                    <span v-if="pay.card_last4" class="font-mono tabular-nums">·•••• {{ pay.card_last4 }}</span>
                  </div>
                  <div v-if="pay.change_given != null" class="mt-0.5 text-muted-foreground">
                    Recibí ${{ formatPrice(pay.amount_tendered) }} · Cambio
                    <span class="font-medium text-foreground">${{ formatPrice(pay.change_given) }}</span>
                  </div>
                  <div class="mt-2 flex justify-end border-t border-border/60 pt-2">
                    <Button variant="secondary" size="sm" @click="openReceipt(pay.id)">
                      <Printer class="h-3.5 w-3.5" /> Ver recibo
                    </Button>
                  </div>
                </div>
              </div>
              <Button
                v-if="!isStudyPaid(selectedStudy)"
                variant="primary"
                class="w-full"
                @click="openCheckoutModal(selectedStudy)"
              >
                <DollarSign class="h-4 w-4" /> Cobrar ahora
              </Button>
              <Button
                v-if="isStudyPaid(selectedStudy) && $page.props.auth.can.facturar"
                variant="secondary"
                class="w-full"
                @click="openFactura(selectedStudy)"
              >
                <Receipt class="h-4 w-4" /> Facturar (CFDI)
              </Button>
            </div>
          </template>
        </CardContent>
      </Card>
      </div>
    </div>

    <!-- DRAWER: ALTA DE NUEVO ESTUDIO -->
    <Dialog
      v-model:open="createDrawer"
      variant="drawer"
      title="Registrar nuevo procedimiento"
      description="Alta de paciente y orden de estudios"
    >
      <!-- Cabecera del drawer (slate-900) -->
      <div class="flex h-16 shrink-0 items-center gap-2 bg-nav px-5 text-white">
        <FilePlus class="h-[18px] w-[18px] text-teal-400" />
        <h2 class="text-sm font-semibold">Registrar nuevo procedimiento</h2>
      </div>

      <form class="flex min-h-0 flex-1 flex-col" @submit.prevent="submitCreateStudy">
        <div class="min-h-0 flex-1 space-y-5 overflow-y-auto p-5">
          <!-- 1. Paciente -->
          <div>
            <div class="mb-3 flex items-center justify-between">
              <span class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Información del paciente</span>
              <div class="inline-flex rounded-md border border-border p-0.5">
                <button
                  type="button"
                  @click="patientSearchMode = true"
                  :class="cn('rounded px-3 py-1 text-xs font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
                    patientSearchMode ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:bg-muted')"
                >Buscar existente</button>
                <button
                  type="button"
                  @click="patientSearchMode = false"
                  :class="cn('rounded px-3 py-1 text-xs font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
                    !patientSearchMode ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:bg-muted')"
                >Nuevo paciente</button>
              </div>
            </div>

            <!-- Modo A: buscar paciente existente.
                 M1 · Mismo componente que AgendaQX: los pacientes recientes se ven AL ABRIR,
                 sin teclear. Antes esta lista se gateaba con `query.length >= 2` y el campo
                 arrancaba vacío, así que quien no recordaba el nombre exacto no veía nada.
                 El alta rápida del picker se apaga: esta pantalla ya tiene su propia pestaña
                 «Nuevo paciente» (con escaneo de identificación por IA), más completa. -->
            <div v-if="patientSearchMode" class="rounded-md border border-border bg-muted/40 p-4">
              <PatientPicker
                v-model="createStudyForm.patient_id"
                :patients="patients"
                :quick-register="false"
                label="Buscar paciente"
                placeholder="Escriba nombre o teléfono…"
                @select="onPatientPicked"
              />

              <div v-if="selectedPatientObj" class="mt-3 grid grid-cols-2 gap-x-3 gap-y-1 text-xs">
                <span class="text-muted-foreground">Nombre: <span class="font-medium text-foreground">{{ selectedPatientObj.first_name }} {{ selectedPatientObj.paternal_last_name }}</span></span>
                <span class="text-muted-foreground">Teléfono: <span class="font-medium text-foreground">{{ selectedPatientObj.phone_primary }}</span></span>
                <span class="col-span-2 text-muted-foreground">Dirección: <span class="font-medium text-foreground">{{ selectedPatientObj.address || 'N/A' }}</span></span>
              </div>
            </div>

            <!-- Modo B: nuevo paciente -->
            <div v-else class="grid grid-cols-1 gap-3 rounded-md border border-border bg-muted/40 p-4 sm:grid-cols-3">
              <!-- Captura por foto de identificación (IA) -->
              <div class="sm:col-span-3 flex flex-wrap items-center gap-3 rounded-md border border-dashed border-border bg-background/60 p-3">
                <input ref="idFileInput" type="file" accept="image/*" capture="environment" class="hidden" @change="onIdFileSelected" />
                <Button type="button" variant="secondary" :disabled="scanState.loading" @click="triggerIdScan">
                  <Loader2 v-if="scanState.loading" class="h-4 w-4 animate-spin" />
                  <Camera v-else class="h-4 w-4" />
                  {{ scanState.loading ? 'Leyendo identificación…' : 'Escanear identificación (IA)' }}
                </Button>
                <span class="text-xs text-muted-foreground">Toma o sube una foto del INE/IFE/credencial y la IA rellena los datos.</span>
                <p v-if="scanState.error" class="w-full text-xs text-rose-600">{{ scanState.error }}</p>
                <p v-else-if="scanState.result" class="w-full text-xs text-emerald-600">
                  Datos prellenados desde {{ scanState.result.document_type }}. Revisa y corrige antes de guardar.
                </p>
              </div>
              <div>
                <Label for="np-first" class="mb-1 block text-xs">Nombre(s)*</Label>
                <Input id="np-first" v-model="createStudyForm.first_name" required />
              </div>
              <div>
                <Label for="np-pat" class="mb-1 block text-xs">Ape. paterno*</Label>
                <Input id="np-pat" v-model="createStudyForm.paternal_last_name" required />
              </div>
              <div>
                <Label for="np-mat" class="mb-1 block text-xs">Ape. materno</Label>
                <Input id="np-mat" v-model="createStudyForm.maternal_last_name" />
              </div>
              <div class="sm:col-span-1">
                <Label for="np-gender" class="mb-1 block text-xs">Género*</Label>
                <Select id="np-gender" v-model="createStudyForm.gender" required>
                  <option value="M">M</option>
                  <option value="F">F</option>
                </Select>
              </div>
              <div class="sm:col-span-2">
                <Label for="np-birth" class="mb-1 block text-xs">Fecha nacimiento*</Label>
                <Input id="np-birth" v-model="createStudyForm.birth_date" type="date" required />
              </div>
              <div class="sm:col-span-1">
                <Label for="np-phone" class="mb-1 block text-xs">Teléfono primario*</Label>
                <Input id="np-phone" v-model="createStudyForm.phone_primary" required />
              </div>
              <div class="sm:col-span-2">
                <Label for="np-curp" class="mb-1 block text-xs">CURP</Label>
                <Input id="np-curp" v-model="createStudyForm.curp" maxlength="18" placeholder="18 caracteres" class="uppercase" />
              </div>
              <div class="sm:col-span-2">
                <Label for="np-email" class="mb-1 block text-xs">Correo electrónico</Label>
                <Input id="np-email" v-model="createStudyForm.email" type="email" />
              </div>
              <div class="sm:col-span-3">
                <Label for="np-addr" class="mb-1 block text-xs">Dirección completa</Label>
                <Input id="np-addr" v-model="createStudyForm.address" />
              </div>
            </div>
          </div>

          <!-- 2. Orden de estudios -->
          <div>
            <div class="mb-3 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Información de la orden</div>
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
              <div>
                <Label for="os-branch" class="mb-1 block text-xs">Unidad de atención*</Label>
                <Select
                  id="os-branch"
                  v-model="createStudyForm.branch_id"
                  required
                  :disabled="$page.props.auth?.user?.role !== 1 && !!$page.props.auth?.user?.branch_id"
                >
                  <option v-for="b in catalogs.branches" :key="b.id" :value="b.id">{{ b.name }}</option>
                </Select>
              </div>
              <div>
                <Label for="os-payer" class="mb-1 block text-xs">Convenio / aseguradora*</Label>
                <Select id="os-payer" v-model="createStudyForm.payer_id" required @update:model-value="onPayerChanged">
                  <option v-for="p in catalogs.payers" :key="p.id" :value="p.id">{{ p.name }}</option>
                </Select>
              </div>

              <!-- Médico solicitante (autocomplete) -->
              <div class="sm:col-span-2">
                <Label for="os-doctor" class="mb-1 block text-xs">Médico solicitante</Label>
                <div class="relative">
                  <Stethoscope class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                  <Input
                    id="os-doctor"
                    v-model="doctorSearchQuery"
                    class="pl-9"
                    placeholder="Escriba para buscar o registrar nuevo…"
                    autocomplete="off"
                    @focus="doctorListOpen = true"
                    @input="doctorListOpen = true"
                    @keydown.esc="doctorListOpen = false"
                  />
                  <ul
                    v-if="doctorListOpen && doctorAutocompleteList.length"
                    class="absolute z-20 mt-1 max-h-56 w-full overflow-y-auto rounded-md border border-border bg-card py-1 shadow-[0_8px_24px_rgba(15,23,42,0.12)]"
                  >
                    <li v-for="d in doctorAutocompleteList" :key="d.id">
                      <button
                        type="button"
                        @click="selectDoctorFromList(d)"
                        class="flex w-full items-center px-3 py-1.5 text-left text-sm text-foreground transition-colors hover:bg-muted focus-visible:bg-muted focus-visible:outline-none"
                      >{{ d.label }}</button>
                    </li>
                  </ul>
                </div>
                <!-- Registro de médico nuevo por texto libre -->
                <div v-if="!selectedDoctorObj" class="mt-2">
                  <Input
                    v-model="createStudyForm.doctor_name"
                    placeholder="Ej. Dr. Juan Pérez (médico nuevo)"
                  />
                  <p class="mt-1 text-xs text-muted-foreground">
                    Si no selecciona un médico existente, escriba el nombre aquí para registrarlo automáticamente.
                  </p>
                </div>
              </div>

              <!-- Estudios a realizar: misma UX que la agenda (escribir → filtrar con precio) -->
              <div class="sm:col-span-2">
                <Label class="mb-1 block text-xs">Procedimientos a realizar (uno o varios)*</Label>
                <div class="relative">
                  <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                  <Input v-model="createStudyQuery" class="pl-9" placeholder="Escriba para buscar procedimientos (ej. rinoplastia)…" />
                </div>
                <div v-if="createStudyResults.length" class="mt-1 max-h-44 overflow-y-auto rounded-md border border-border bg-card">
                  <button
                    v-for="st in createStudyResults"
                    :key="st.id"
                    type="button"
                    class="flex w-full items-center justify-between gap-2 px-3 py-1.5 text-left text-sm text-foreground transition-colors hover:bg-muted focus-visible:bg-muted focus-visible:outline-none"
                    @click="addCreateStudy(st)"
                  >
                    <span>{{ st.name }} <span class="text-xs text-muted-foreground">{{ st.modalityCode }}</span></span>
                    <span class="font-mono text-xs tabular-nums text-muted-foreground">
                      {{ st.price != null ? '$' + formatPrice(st.price) : 's/precio' }}
                    </span>
                  </button>
                </div>
                <p v-else-if="createStudyQuery.length >= 2" class="mt-1 text-xs text-muted-foreground">Sin coincidencias.</p>
                <p class="mt-1 text-[11px] text-muted-foreground">
                  Solo aparecen los servicios de <strong>consultorio</strong>. Lo marcado como
                  «Es QX» en Catálogos se programa en <strong>AgendaQX</strong>, que le asigna
                  sala, equipo y hoja de programación quirúrgica.
                </p>

                <!-- Seleccionados (con precio del convenio elegido) -->
                <div v-if="createStudyForm.study_type_ids.length" class="mt-2 space-y-1">
                  <div
                    v-for="id in createStudyForm.study_type_ids"
                    :key="id"
                    class="flex items-center justify-between gap-2 rounded-md border border-teal-100 bg-teal-50/60 px-3 py-1.5 text-sm text-teal-800"
                  >
                    <span>{{ studyTypeName(id) }}</span>
                    <span class="flex items-center gap-2">
                      <span class="font-mono text-xs tabular-nums">${{ formatPrice(getStudyTypePrice(id, createStudyForm.payer_id)) }}</span>
                      <button type="button" @click="removeStudyType(id)" class="rounded p-0.5 text-teal-600 hover:bg-teal-100" aria-label="Quitar">
                        <X class="h-3.5 w-3.5" />
                      </button>
                    </span>
                  </div>
                </div>
              </div>

              <div class="sm:col-span-2">
                <Label for="os-reason" class="mb-1 block text-xs">Causa / a quién corresponda</Label>
                <Input id="os-reason" v-model="createStudyForm.placeholder_reason" placeholder="Ej. A QUIEN CORRESPONDA…" />
              </div>

              <div class="sm:col-span-2">
                <Label for="os-notes" class="mb-1 block text-xs">Notas clínicas / indicaciones</Label>
                <textarea
                  id="os-notes"
                  v-model="createStudyForm.notes"
                  rows="2"
                  class="w-full rounded-md border border-input bg-card px-3 py-2 text-sm text-foreground placeholder:text-muted-foreground transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                ></textarea>
              </div>
            </div>

            <!-- Preview subtotal -->
            <div class="mt-4 flex items-center justify-between rounded-md border border-teal-200 bg-teal-50 px-4 py-3">
              <span class="text-xs font-semibold uppercase tracking-wide text-teal-700">Subtotal estimado (s/IVA)</span>
              <span class="font-mono text-2xl font-semibold text-teal-700 tabular-nums">${{ formatPrice(computedClientSubtotal) }}</span>
            </div>
          </div>
        </div>

        <!-- Acciones del drawer (footer fijo) -->
        <div class="flex shrink-0 gap-3 border-t border-border bg-card p-4">
          <Button type="button" variant="secondary" class="flex-1" @click="createDrawer = false">Cancelar</Button>
          <Button type="submit" variant="primary" class="flex-1" :disabled="savingStudy">
            {{ savingStudy ? 'Registrando…' : 'Registrar' }}
          </Button>
        </div>
      </form>
    </Dialog>

    <!-- DIALOG: COBRO POS -->
    <Dialog
      v-model:open="checkoutDialog"
      variant="modal"
      title="Punto de venta — cobro de estudios"
      description="Cobro POS del estudio"
    >
      <template v-if="checkoutStudy">
        <!-- Cabecera POS (teal) -->
        <div class="flex h-14 shrink-0 items-center gap-2 rounded-t-lg bg-nav px-5 text-white">
          <CashRegister class="h-[18px] w-[18px] text-teal-400" />
          <h2 class="text-sm font-semibold">Punto de venta (POS) · Cobro</h2>
        </div>

        <div class="min-h-0 flex-1 space-y-4 overflow-y-auto p-5">
          <!-- Resumen -->
          <div>
            <div class="text-xs font-medium uppercase tracking-wide text-muted-foreground">Orden #{{ checkoutStudy.id }}</div>
            <div class="text-base font-semibold text-foreground">{{ checkoutStudy.patient.first_name }} {{ checkoutStudy.patient.paternal_last_name }}</div>
            <div class="text-xs text-muted-foreground">Convenio activo: <span class="font-medium text-foreground">{{ checkoutStudy.payer.name }}</span></div>
            <!-- El desglose son los renglones de COSTO del estudio: exactamente lo que el servidor
                 cobra (incluido el consumo de cafetería), no el tarifario recalculado aquí. -->
            <div class="mt-3 space-y-1 rounded-md border border-border bg-muted/40 p-3">
              <div
                v-for="cost in checkoutStudy.costs"
                :key="cost.id"
                class="flex items-center justify-between text-sm"
              >
                <span class="text-foreground">{{ cost.study_type?.name }}</span>
                <span v-if="cuentaDesglosada && cost.study_type?.name !== CAFETERIA" class="text-xs text-muted-foreground">cuenta desglosada ↓</span>
                <span v-else class="font-mono font-medium text-foreground tabular-nums">${{ formatPrice(cost.price) }}</span>
              </div>
            </div>
            <!-- F2 · Cuenta desglosada (insumos, medicamentos, cargos hospitalarios) con IVA por
                 renglón. Solo aparece si el servicio se cobra así; en paquete no pinta nada. -->
            <StudyAccountPanel :study-id="checkoutStudy.id" :version="checkoutVersion" @update="(a) => (checkoutAccount = a)" />
            <!-- CONSUMO DE CAFETERÍA (25-sep-2026): el importe del ticket, IVA incluido. Se agrega
                 como un renglón más del estudio y se cobra por la misma vía que el resto. -->
            <div class="mt-3 flex items-end gap-2">
              <div class="flex-1">
                <Label for="co-cafeteria" class="mb-1 block text-xs">Consumo de cafetería (ticket, IVA incluido)</Label>
                <Input id="co-cafeteria" v-model="cafeteriaAmount" type="number" min="0" step="0.01" placeholder="0.00" class="font-mono tabular-nums" />
              </div>
              <Button type="button" variant="secondary" size="sm" :disabled="cafeteriaSaving" @click="aplicarCafeteria">
                {{ cafeteriaSaving ? 'Aplicando…' : 'Aplicar' }}
              </Button>
            </div>
            <p v-if="cafeteriaError" class="mt-1 text-xs text-destructive">{{ cafeteriaError }}</p>
          </div>

          <!-- M6 · TARJETA CLIENTE FRECUENTE: canje de puntos (solo Público en General).
               P2: se muestra aunque el paciente no tenga saldo, porque puede pagar con el
               monedero de un familiar y ese caso también entra por aquí. -->
          <div v-if="loyaltyEligible" class="rounded-md border border-amber-200 bg-amber-50/60 p-3">
            <div class="flex items-center justify-between">
              <span class="flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide text-amber-800">
                <CreditCard class="h-3.5 w-3.5" /> Tarjeta Cliente Frecuente
              </span>
              <span class="font-mono text-sm font-semibold tabular-nums text-amber-900">
                Saldo: {{ formatPrice(loyaltyBalance) }} pts
              </span>
            </div>
            <p class="mt-1 text-[11px] text-amber-800">
              1 punto = $1. Se aplica como forma de pago «Puntos (canje)»; la venta se registra completa.
            </p>
            <!-- P2 · MONEDERO DE OTRA PERSONA: el canje se registra contra el DUEÑO y su
                 estado de cuenta lo dice con el nombre y el expediente beneficiado. -->
            <div v-if="!pointsApplied" class="mt-2 flex items-end gap-2">
              <div class="flex-1">
                <Label for="co-wallet" class="mb-1 block text-xs">Monedero de otra persona (expediente)</Label>
                <Input
                  id="co-wallet" v-model="walletSearch" inputmode="numeric"
                  placeholder="Escanea o teclea el expediente…" class="font-mono tabular-nums"
                  @keyup.enter.prevent="buscarMonedero"
                />
              </div>
              <Button type="button" variant="secondary" size="sm" @click="buscarMonedero">Buscar</Button>
              <Button v-if="walletOwner" type="button" variant="ghost" size="sm" @click="quitarMonedero">Quitar</Button>
            </div>
            <p v-if="!pointsApplied" class="mt-1 text-[11px]" :class="walletOwner ? 'font-semibold text-rose-700' : 'text-amber-800'">
              <template v-if="walletError">⚠ {{ walletError }}</template>
              <template v-else-if="walletOwner">
                ⚠ Puntos de {{ walletOwner.name }} (exp. {{ walletOwner.id }}) · Saldo: {{ formatPrice(walletOwner.balance) }} pts
              </template>
              <template v-else>Usando los puntos del propio paciente.</template>
            </p>
            <div v-if="!pointsApplied" class="mt-2 flex items-end gap-2">
              <div class="flex-1">
                <Label for="co-points" class="mb-1 block text-xs">Puntos a usar (máx. {{ formatPrice(maxRedeemablePoints) }})</Label>
                <Input
                  id="co-points" v-model.number="pointsToUse" type="number" min="0" step="0.01"
                  :max="maxRedeemablePoints" class="font-mono tabular-nums"
                />
              </div>
              <Button type="button" variant="secondary" :disabled="!canApplyPoints" @click="applyPoints">Aplicar</Button>
              <!-- «Usar todos» = min(saldo, total): el caso más común, en un gesto. -->
              <Button type="button" variant="ghost" :disabled="maxRedeemablePoints <= 0" @click="usarTodos">Usar todos</Button>
            </div>
            <div v-else class="mt-2 flex items-center justify-between rounded-md border border-amber-300 bg-card px-3 py-2">
              <span class="text-sm text-amber-900">
                Canje aplicado: <span class="font-mono font-semibold tabular-nums">{{ formatPrice(pointsApplied) }} pts</span>
                (${{ formatPrice(pointsApplied) }})
              </span>
              <Button type="button" variant="ghost" size="sm" @click="removePoints">Quitar</Button>
            </div>
          </div>

          <!-- Descuento -->
          <div class="grid grid-cols-2 gap-3">
            <div>
              <Label for="co-disc-type" class="mb-1 block text-xs">Tipo descuento</Label>
              <Select id="co-disc-type" v-model="checkoutForm.discount_type">
                <option value="pesos">Pesos ($)</option>
                <option value="percentage">Porcentaje (%)</option>
              </Select>
            </div>
            <div>
              <Label for="co-disc-amt" class="mb-1 block text-xs">Cantidad</Label>
              <Input id="co-disc-amt" v-model.number="checkoutForm.discount_amount" type="number" min="0" />
            </div>
          </div>

          <!-- Motivo de descuento (catálogo): obligatorio cuando hay descuento -->
          <div v-if="(parseFloat(checkoutForm.discount_amount) || 0) > 0">
            <Label for="co-disc-reason" class="mb-1 block text-xs">Motivo del descuento *</Label>
            <Select id="co-disc-reason" v-model="checkoutForm.discount_reason_id">
              <option :value="null" disabled>Selecciona el motivo…</option>
              <option v-for="r in (catalogs.discountReasons || [])" :key="r.id" :value="r.id">{{ r.name }}</option>
            </Select>
            <p v-if="!catalogs.discountReasons || catalogs.discountReasons.length === 0" class="mt-1 text-[11px] text-amber-600">
              No hay motivos de descuento configurados. Agrégalos en Config. Facturación.
            </p>
          </div>

          <!-- Formas de pago (una o varias: efectivo + tarjeta, etc.) -->
          <div class="space-y-2">
            <div class="flex items-center justify-between">
              <Label class="text-xs">Forma(s) de pago*</Label>
              <button type="button" class="flex items-center gap-1 text-xs font-medium text-primary hover:underline" @click="addTender">
                <Plus class="h-3.5 w-3.5" /> Agregar forma
              </button>
            </div>
            <div v-for="(t, i) in checkoutForm.tenders" :key="i" class="space-y-2 rounded-md border border-border bg-card p-2.5">
              <div class="flex items-center gap-2">
                <!-- M6: el canje de puntos NO se teclea a mano — lo pone (y lo topa) el
                     recuadro de la Tarjeta Cliente Frecuente, que es quien ve el saldo. -->
                <Select v-model="t.method" class="flex-1" :disabled="isPointsTender(t)">
                  <option v-for="m in methodOptionsFor(t)" :key="m.value" :value="m.value">{{ m.label }}</option>
                </Select>
                <Input
                  v-model.number="t.amount" type="number" min="0" step="0.01" placeholder="0.00"
                  :readonly="isPointsTender(t)" class="w-28 text-right font-mono tabular-nums"
                  @input="importeEditadoAMano = true"
                />
                <button
                  v-if="checkoutForm.tenders.length > 1 && !isPointsTender(t)" type="button"
                  class="rounded p-1 text-muted-foreground transition-colors hover:bg-muted hover:text-rose-600"
                  title="Quitar forma" @click="removeTender(i)"
                >
                  <X class="h-4 w-4" />
                </button>
              </div>
              <!-- Tarjeta: últimos 4 dígitos y banco son OPCIONALES. Se ofrecen para la
                   trazabilidad del corte; el cobro procesa sin ellos. -->
              <div v-if="tenderCapturesCard(t.method)" class="space-y-1">
                <div class="grid grid-cols-2 gap-2">
                  <Input v-model="t.card_last4" maxlength="4" inputmode="numeric" placeholder="Últimos 4 díg. (opcional)" class="font-mono tabular-nums" />
                  <Select v-model="t.card_bank">
                    <option value="">Banco (opcional)…</option>
                    <option v-for="b in catalogs.banks" :key="b" :value="b">{{ b }}</option>
                  </Select>
                </div>
                <p class="text-[11px] text-muted-foreground">
                  Opcionales: si la tarjeta no trae los dígitos impresos, el cobro se procesa igual.
                </p>
              </div>
              <Input
                v-if="['transferencia', 'cheque'].includes(t.method)" v-model="t.reference"
                :placeholder="t.method === 'cheque' ? 'Número de cheque' : 'Referencia / SPEI'"
                class="font-mono tabular-nums"
              />
            </div>
          </div>

          <!-- Recálculo (espejo del server-side) -->
          <div class="space-y-1.5 rounded-md border border-border bg-muted/40 p-4 text-sm">
            <div class="flex justify-between text-muted-foreground">
              <span>Subtotal s/IVA</span>
              <span class="font-mono font-medium text-foreground tabular-nums">${{ formatPrice(checkoutCalculatedMath.subtotal) }}</span>
            </div>
            <div class="flex justify-between text-rose-600">
              <span>Descuento aplicado</span>
              <span class="font-mono font-medium tabular-nums">-${{ formatPrice(checkoutCalculatedMath.discountReal) }}</span>
            </div>
            <div class="flex justify-between border-t border-border pt-1.5 text-muted-foreground">
              <span>Base gravable</span>
              <span class="font-mono font-medium text-foreground tabular-nums">${{ formatPrice(checkoutCalculatedMath.netSubtotal) }}</span>
            </div>
            <div v-for="r in checkoutCalculatedMath.porTasa" :key="r.rate" class="flex justify-between text-muted-foreground">
              <span>IVA {{ Math.round(r.rate * 10000) / 100 }}%<template v-if="checkoutCalculatedMath.porTasa.length > 1"> s/ ${{ formatPrice(r.base) }}</template></span>
              <span class="font-mono font-medium text-foreground tabular-nums">${{ formatPrice(r.tax) }}</span>
            </div>
            <div class="mt-1 flex items-center justify-between border-t border-border pt-2">
              <span class="text-sm font-semibold text-foreground">Total neto c/IVA</span>
              <span class="font-mono text-2xl font-semibold text-primary tabular-nums">${{ formatPrice(checkoutCalculatedMath.total) }}</span>
            </div>
          </div>

          <!-- Resumen: total vs suma de formas vs cambio/faltante -->
          <div class="grid grid-cols-3 gap-3 rounded-md border border-teal-100 bg-teal-50/50 p-4 text-center">
            <div>
              <div class="text-[11px] font-medium uppercase tracking-wide text-muted-foreground">Total</div>
              <div class="font-mono text-lg font-semibold tabular-nums text-foreground">${{ formatPrice(checkoutCalculatedMath.total) }}</div>
            </div>
            <div>
              <div class="text-[11px] font-medium uppercase tracking-wide text-muted-foreground">Suma formas</div>
              <div class="font-mono text-lg font-semibold tabular-nums" :class="checkoutShort > 0 ? 'text-rose-600' : 'text-foreground'">${{ formatPrice(tendersSum) }}</div>
            </div>
            <div>
              <div class="text-[11px] font-medium uppercase tracking-wide text-muted-foreground">{{ checkoutShort > 0 ? 'Faltan' : 'Cambio' }}</div>
              <div
                class="font-mono text-lg font-semibold tabular-nums"
                :class="checkoutShort > 0 ? 'text-rose-600' : (checkoutChange > 0 ? 'text-emerald-600' : 'text-foreground')"
              >${{ formatPrice(checkoutShort > 0 ? checkoutShort : checkoutChange) }}</div>
            </div>
          </div>

          <div>
            <!-- El folio propio (nota de venta) lo asigna el sistema al cobrar;
                 este campo es SOLO para el folio de factura externa. -->
            <Label for="co-folio" class="mb-1 block text-xs">Folio de factura (opcional)</Label>
            <Input id="co-folio" v-model="checkoutForm.billing_folio" />
            <p class="mt-1 text-xs text-muted-foreground">
              La nota de venta recibe su folio consecutivo propio automáticamente al cobrar.
            </p>
          </div>
          <div>
            <Label for="co-notes" class="mb-1 block text-xs">Notas del cobro</Label>
            <textarea
              id="co-notes"
              v-model="checkoutForm.notes"
              rows="2"
              class="w-full rounded-md border border-input bg-card px-3 py-2 text-sm text-foreground placeholder:text-muted-foreground transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
            ></textarea>
          </div>
        </div>

        <!-- Acciones POS -->
        <div class="flex shrink-0 gap-3 border-t border-border bg-card p-4">
          <Button type="button" variant="secondary" class="flex-1" @click="checkoutDialog = false">Cancelar</Button>
          <Button type="button" variant="primary" class="flex-1" :disabled="payingPOS || checkoutShort > 0 || discountReasonMissing" @click="confirmPOSPayment">
            {{ payingPOS ? 'Cobrando…' : (checkoutShort > 0 ? `Faltan $${formatPrice(checkoutShort)}` : (discountReasonMissing ? 'Falta motivo de descuento' : 'Confirmar y cobrar')) }}
          </Button>
        </div>
      </template>
    </Dialog>

    <!-- M6 · AVISO DE PUNTOS: antes de cerrar el cobro, la caja ve a quién se le acreditan,
         su saldo actual y cuántos puntos ganará (paridad con el aviso del legacy). -->
    <Dialog v-model:open="loyaltyNoticeDialog" variant="modal" title="Tarjeta Cliente Frecuente" content-class="max-w-md">
      <div class="flex flex-col">
        <div class="shrink-0 border-b border-border px-6 py-4">
          <h2 class="flex items-center gap-2 text-base font-semibold text-foreground">
            <CreditCard class="h-[18px] w-[18px] text-amber-600" /> Tarjeta Cliente Frecuente
          </h2>
        </div>
        <div class="space-y-3 px-6 py-5">
          <div class="rounded-md border border-border bg-muted/40 p-3">
            <div class="text-xs uppercase tracking-wide text-muted-foreground">Cliente</div>
            <div class="text-sm font-semibold text-foreground">{{ checkoutPatientName }}</div>
          </div>
          <div class="grid grid-cols-2 gap-3 text-center">
            <div class="rounded-md border border-border p-3">
              <div class="text-[11px] uppercase tracking-wide text-muted-foreground">Saldo actual</div>
              <div class="font-mono text-lg font-semibold tabular-nums text-foreground">{{ formatPrice(loyaltyBalance) }}</div>
            </div>
            <div class="rounded-md border border-amber-200 bg-amber-50/60 p-3">
              <div class="text-[11px] uppercase tracking-wide text-amber-800">Ganará con este cobro</div>
              <div class="font-mono text-lg font-semibold tabular-nums text-amber-900">+{{ formatPrice(pointsWillEarn) }}</div>
            </div>
          </div>
          <p v-if="pointsApplied" class="text-xs text-muted-foreground">
            Canje aplicado en este cobro: <span class="font-mono font-semibold tabular-nums">{{ formatPrice(pointsApplied) }} pts</span>.
            Saldo tras el cobro: <span class="font-mono font-semibold tabular-nums">{{ formatPrice(loyaltyBalance - pointsApplied + pointsWillEarn) }} pts</span>.
          </p>
          <p v-else class="text-xs text-muted-foreground">
            Saldo tras el cobro: <span class="font-mono font-semibold tabular-nums">{{ formatPrice(loyaltyBalance + pointsWillEarn) }} pts</span>.
          </p>
        </div>
        <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
          <Button variant="secondary" @click="loyaltyNoticeDialog = false">Cancelar</Button>
          <Button variant="primary" :disabled="payingPOS" @click="submitPOSPayment">
            {{ payingPOS ? 'Cobrando…' : 'Confirmar y cobrar' }}
          </Button>
        </div>
      </div>
    </Dialog>

    <!-- DIALOG: ENTREGA DE RESULTADOS (3 → 4, paridad v1 ENTREGADOA) -->
    <Dialog v-model:open="deliverDialog" variant="modal" title="Registrar entrega" content-class="max-w-md">
      <template #default="{ close }">
        <div v-if="deliverStudyObj" class="flex flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="flex items-center gap-2 text-base font-semibold text-foreground">
              <PackageCheck class="h-[18px] w-[18px] text-primary" />
              Registrar entrega de resultados
            </h2>
          </div>
          <div class="space-y-3 px-6 py-5">
            <p class="text-sm text-muted-foreground">
              Estudio <span class="font-mono font-medium tabular-nums text-foreground">#{{ deliverStudyObj.id }}</span> de
              <span class="font-medium text-foreground">
                {{ deliverStudyObj.patient.first_name }} {{ deliverStudyObj.patient.paternal_last_name }}
              </span>. El procedimiento pasará a <span class="font-semibold text-foreground">Entregado</span>.
            </p>
            <div>
              <Label class="mb-1 block text-xs">¿A quién se entrega? (entrega en persona)</Label>
              <Input
                v-model="deliverForm.delivered_to"
                placeholder="ej. al paciente / a su esposa María…"
                @keyup.enter="deliverForm.delivered_to && submitDeliver()"
              />
            </div>
            <div class="rounded-md border border-border bg-muted/30 p-3">
              <p class="mb-2 text-xs font-medium text-muted-foreground">O entregar por canal digital (envía el enlace seguro de resultados):</p>
              <div class="flex flex-wrap gap-2">
                <Button variant="secondary" size="sm" :disabled="delivering" @click="deliverByEmail">
                  <Mail class="h-4 w-4" /> Enviar por correo
                </Button>
                <Button variant="secondary" size="sm" :disabled="delivering" @click="deliverByWhatsApp">
                  <MessageCircle class="h-4 w-4" /> WhatsApp
                </Button>
              </div>
            </div>
          </div>
          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" :disabled="!deliverForm.delivered_to || delivering" @click="submitDeliver()">
              <PackageCheck class="h-4 w-4" />
              {{ delivering ? 'Registrando…' : 'Entregar en persona' }}
            </Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- Modal de facturación (CFDI) desde el cobro -->
    <FacturarNormalModal v-model:open="facturaOpen" :payment-id="facturaPaymentId" :patient="facturaPatient" :emisores="catalogs.emisores || []" />
  </AppLayout>
</template>

<script setup>
import { ref, computed, watch } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import LabOrdersPanel from '@/Components/clinical/LabOrdersPanel.vue';
import PatientFilesPanel from '@/Components/clinical/PatientFilesPanel.vue';
import PatientPicker from '@/Components/PatientPicker.vue';
import { useCaps } from '@/composables/useCaps';
import { cn } from '@/lib/utils';
import { Card, CardContent } from '@/Components/ui/card';
import { Badge } from '@/Components/ui/badge';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Dialog } from '@/Components/ui/dialog';
import {
  AlertTriangle, CheckCircle2, Search, ClipboardList, Plus, Cake, User, Phone,
  ChevronUp, ChevronDown, DollarSign, Receipt, CreditCard, FilePlus,
  Stethoscope, X, Banknote as CashRegister, Camera, Loader2, Printer,
  Save, PackageCheck, History, Info, ListChecks, Wallet, Mail, MessageCircle,
  FlaskConical,
  FolderOpen,
  Scissors, Paperclip, Upload, Download, Trash2,
} from 'lucide-vue-next';
import { useAutosave } from '@/composables/useAutosave';
import FacturarNormalModal from '@/Components/Facturacion/FacturarNormalModal.vue';
import StudyAccountPanel from '@/Components/Facturacion/StudyAccountPanel.vue';

const props = defineProps({
  studies: Array,
  filters: Object,
  kpis: Object,
  catalogs: Object,
  // M1 · Pacientes recientes: listado que PatientPicker muestra AL ABRIR el drawer,
  // sin teclear. Desde el 2º carácter el componente va a /patients/autocomplete.
  patients: { type: Array, default: () => [] },
  // Catálogo de estudios de laboratorio (panel de recepción).
  labTests: { type: Object, default: () => ({}) },
  requiredPreop: { type: Array, default: () => [] },
  // F2 · Tasa de IVA de la cafetería (configurable): el ticket se teclea CON IVA.
  ivaCafeteria: { type: Number, default: 0.16 },
});

// Capacidades por vista (Configuración → Usuarios y permisos). El backend bloquea con cap:.
const { can: viewCan } = useCaps();
const canCreateWorklist = computed(() => viewCan('menu.worklist', 'crear'));
const canEditWorklist = computed(() => viewCan('menu.worklist', 'editar'));

const successMessage = ref(null);

// --- Facturación (CFDI) desde el cobro ---
const facturaOpen = ref(false);
const facturaPaymentId = ref(null);
const facturaPatient = ref(null);
function openFactura(study) {
  const pay = (study.payments || [])[0];
  if (!pay) return;
  facturaPaymentId.value = pay.id;
  facturaPatient.value = {
    id: study.patient?.id,
    full_name: [study.patient?.first_name, study.patient?.paternal_last_name, study.patient?.maternal_last_name].filter(Boolean).join(' '),
    email: study.patient?.email,
  };
  facturaOpen.value = true;
}

// Row Expand State
const expandedRows = ref([]);
const isRowExpanded = (id) => expandedRows.value.includes(id);
const toggleRow = (id) => {
  if (expandedRows.value.includes(id)) {
    expandedRows.value = expandedRows.value.filter(rowId => rowId !== id);
  } else {
    expandedRows.value.push(id);
  }
};

// Filters Setup
const filterForm = ref({
  branch_id: props.filters.branch_id || null,
  start_date: props.filters.start_date || '',
  end_date: props.filters.end_date || '',
  status: props.filters.status || null,
  search: props.filters.search || '',
  origin: props.filters.origin || null, // null | 'consultorio' | 'qx' — rebana la lista fusionada
});

const applyFilters = () => {
  router.get('/main', filterForm.value, {
    preserveState: true,
    preserveScroll: true,
  });
};

// Etiqueta del estatus quirúrgico (mismos valores que Surgery::STATUSES).
const SURGERY_STATUS_LABELS = {
  por_confirmar: 'Por confirmar',
  confirmada: 'Confirmada',
  programada: 'Programada',
  en_sala: 'En sala',
  en_curso: 'En curso',
  recuperacion: 'Recuperación',
  finalizada: 'Finalizada',
  cancelada: 'Cancelada',
  reprogramada: 'Reprogramada',
};
const surgeryStatusLabel = (s) => SURGERY_STATUS_LABELS[s] ?? s ?? '';

// Ver la programación quirúrgica: se LIMPIAN las fechas a propósito — sin fechas el
// servidor abre la ventana, que es justo lo que la vista de "hoy" esconde.
const showUpcomingSurgeries = () => {
  filterForm.value = { ...filterForm.value, origin: 'qx', start_date: '', end_date: '' };
  applyFilters();
};

// Dynamic role & branch text helpers
const userRoleLabel = (role) => {
  const mapping = {
    1: 'Administrador',
    2: 'Administrativo',
    3: 'Médico',
    4: 'Doctor',
    5: 'Técnico',
    6: 'Médico Externo',
    7: 'Capturista',
    9: 'Dependencia'
  };
  return mapping[role] || 'Usuario';
};

const userBranch = computed(() => {
  const currentBranchId = router.page?.props?.auth?.user?.branch_id;
  if (!currentBranchId) return null;
  return props.catalogs.branches.find(b => b.id === currentBranchId) || null;
});

const getStatusLabel = (status) => {
  const match = props.catalogs.statuses.find(s => s.value === status);
  return match ? match.label : 'Desconocido';
};

const getStatusColor = (status) => {
  const mapping = {
    1: 'blue',      // En proceso
    2: 'purple',    // Generado
    3: 'teal',      // Para entrega
    4: 'success',   // Entregado
    5: 'error',     // Retraso
    6: 'grey',      // Cancelado
    7: 'amber',     // En espera
    8: 'indigo',    // Agendado
    9: 'orange',    // En revisión
    10: 'blue-grey',// Revisado
    11: 'success'   // Aprobado
  };
  return mapping[status] || 'grey';
};

// Tonos de badge por estado (DESIGN-SYSTEM §3, §7): fondo color/10 + texto color/700.
// Mapea StudyStatus a las tonalidades del design system.
const statusTone = (status) => ({
  1: 'sky',     // En proceso
  2: 'sky',     // Generado
  3: 'amber',   // Para entrega
  4: 'emerald', // Entregado
  5: 'rose',    // Retraso
  6: 'rose',    // Cancelado
  7: 'amber',   // En espera
  8: 'sky',     // Agendado
  9: 'amber',   // En revisión
  10: 'sky',    // Revisado
  11: 'emerald',// Aprobado
}[status] ?? 'neutral');

// Math Helpers
const formatPrice = (price) => {
  const num = parseFloat(price);
  if (isNaN(num)) return '0.00';
  return num.toFixed(2).replace(/\d(?=(\d{3})+\.)/g, '$&,');
};

// F2 · Total s/IVA = la CUENTA que arma el servidor (StudyAccountService): en paquete los costos
// de siempre; en desglosada, los cargos vigentes + cafetería.
const calculateStudyTotal = (study) => {
  if (study.cuenta) return Number(study.cuenta.subtotal) || 0;
  return study.costs.reduce((sum, cost) => sum + parseFloat(cost.price), 0);
};
const esDesglosada = (study) => study?.cuenta?.billing_mode === 'desglosada';
// Lo que vale el renglón de un servicio en la cuenta: en desglosada, $0 (salvo la cafetería).
const precioDelServicio = (study, cost) => (esDesglosada(study) && cost.study_type?.name !== CAFETERIA ? 0 : cost.price);
// Renglones de la cuenta desglosada que no son servicios (insumos, medicamentos, cargos).
const cargosDeCuenta = (study) => (study?.cuenta?.lines || []).filter((l) => !['servicio', 'cafeteria'].includes(l.kind));
const KIND_LABEL = { insumo: 'Insumo', medicamento: 'Medicamento (sin IVA)', cargo_hospitalario: 'Cargo hospitalario', otro: 'Otro' };

// ── Ordenamiento de la tabla al clic en el encabezado (1er clic = mayor a menor) ──
const sortKey = ref(null);
const sortDir = ref('desc');
function sortBy(key) {
  if (sortKey.value === key) { sortDir.value = sortDir.value === 'desc' ? 'asc' : 'desc'; }
  else { sortKey.value = key; sortDir.value = 'desc'; }
}
function sortArrow(col) {
  if (sortKey.value !== col) return '';
  return sortDir.value === 'desc' ? ' ↓' : ' ↑';
}
function sortValue(study, key) {
  switch (key) {
    case 'id': return study.id;
    case 'fecha': return study.study_date ? new Date(study.study_date).getTime() : 0;
    case 'paciente': return `${study.patient?.paternal_last_name || ''} ${study.patient?.maternal_last_name || ''} ${study.patient?.first_name || ''}`.toLowerCase();
    case 'unidad': return (study.branch?.name || '').toLowerCase();
    case 'convenio': return (study.payer?.name || '').toLowerCase();
    case 'procedimiento': return (study.study_types?.[0]?.name || '').toLowerCase();
    case 'total': return calculateStudyTotal(study);
    case 'estado': return study.status;
    case 'pago': return isStudyPaid(study) ? 1 : 0;
    default: return 0;
  }
}
const sortedStudies = computed(() => {
  if (!sortKey.value) return props.studies;
  const arr = [...props.studies];
  const dir = sortDir.value === 'desc' ? -1 : 1;
  return arr.sort((a, b) => {
    const va = sortValue(a, sortKey.value); const vb = sortValue(b, sortKey.value);
    if (va < vb) return -1 * dir;
    if (va > vb) return 1 * dir;
    return 0;
  });
});

const sumStudyField = (study, field) => {
  return study.costs.reduce((sum, cost) => sum + parseFloat(cost[field] || 0), 0);
};

const isStudyPaid = (study) => {
  return study.payments && study.payments.length > 0;
};

// Columna Pago: SOLO estado de cobro (revisión de producto: nunca repetir "Agendado"
// aquí). Derivado de payments (verdad del cobro), nunca de flags.
const pagoPill = (study) => (
  isStudyPaid(study)
    ? { tone: 'emerald', label: 'Pagado' }
    : { tone: 'amber', label: 'Sin pago' }
);

// Indicador de facturación (CFDI) del estudio: null = no facturado; si no, tipo legible.
const facturaTipoLabel = { global: 'Global PG', concentradora: 'Dependencia', normal: 'Individual' };
const facturaPill = (study) => {
  const inv = (study.invoices || []).find((i) => i.status === 'stamped');
  return inv ? { label: 'CFDI ' + (facturaTipoLabel[inv.type] || ''), uuid: inv.uuid } : null;
};

// ----------------------------------------------------
// PANEL DERECHO DE RECEPCIÓN (paridad v1: Información / Solicitud / Cobro).
// GUARDAR = paciente en el edificio (AGENDADO → EN PROCESO, ciclo RIS).
// ----------------------------------------------------
const selectedStudy = ref(null);
const panelTab = ref('info');
const panelSaving = ref(false);

/**
 * Recarga la lista y vuelve a apuntar el panel al estudio actualizado.
 * `selectedStudy` guarda el objeto, no un computed: tras `router.reload` Inertia entrega
 * objetos nuevos y el panel se quedaba mostrando los datos viejos (p. ej. una solicitud de
 * laboratorio recién creada no aparecía hasta recargar a mano).
 */
const refreshSelectedStudy = () => {
  const id = selectedStudy.value?.id;
  if (!id) return;
  router.reload({
    only: ['studies'],
    preserveScroll: true,
    onSuccess: () => {
      const fresh = (props.studies || []).find((s) => s.id === id);
      if (fresh) selectedStudy.value = fresh;
    },
  });
};

// ── Órdenes de solicitud adjuntas (tab Solicitud) ───────────────────────────
// La hoja con la que llega el paciente (IMSS, aseguradora, envío de otro médico) se
// archiva en el expediente; se sirve y se borra SIEMPRE por el servidor (es PHI, y
// cada alta / consulta / baja deja bitácora).
const requestFile = ref(null);
const requestFileTitle = ref('');
const requestFileInput = ref(null);
const requestFileError = ref('');
const requestFileUploading = ref(false);

const formatFileSize = (bytes) => {
  const n = Number(bytes) || 0;
  if (n < 1024) return `${n} B`;
  if (n < 1024 * 1024) return `${(n / 1024).toFixed(0)} KB`;
  return `${(n / (1024 * 1024)).toFixed(1)} MB`;
};

function onRequestFilePicked(e) {
  requestFileError.value = '';
  requestFile.value = e.target.files?.[0] ?? null;
}

function resetRequestFileForm() {
  requestFile.value = null;
  requestFileTitle.value = '';
  requestFileError.value = '';
  if (requestFileInput.value) requestFileInput.value.value = '';
}

function uploadRequestFile() {
  if (!requestFile.value || !selectedStudy.value) return;
  requestFileError.value = '';
  requestFileUploading.value = true;

  const data = new FormData();
  data.append('file', requestFile.value);
  if (requestFileTitle.value) data.append('title', requestFileTitle.value);

  router.post(`/studies/${selectedStudy.value.id}/request-files`, data, {
    forceFormData: true,
    preserveScroll: true,
    onSuccess: () => {
      resetRequestFileForm();
      refreshSelectedStudy();
    },
    onError: (errors) => {
      requestFileError.value = errors.file || errors.error || 'No se pudo adjuntar el archivo.';
    },
    onFinish: () => { requestFileUploading.value = false; },
  });
}

function deleteRequestFile(file) {
  if (!window.confirm(`¿Eliminar la orden adjunta "${file.title}"? El archivo se borra; la bitácora se conserva.`)) return;
  router.delete(`/request-files/${file.id}`, {
    preserveScroll: true,
    onSuccess: refreshSelectedStudy,
  });
}

const panelForm = ref({
  study_id: null, patient_id: null, payer_id: null, doctor_id: null,
  technician_id: null, radiologist_id: null, study_date: '', study_type_ids: [], notes: '',
});

// Autoguardado del panel (un borrador; solo se ofrece si es del mismo estudio).
const panelDraft = useAutosave('worklist.panel', panelForm);

const toLocalInput = (dateStr) => {
  const d = new Date(dateStr);
  return new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().substring(0, 16);
};

// Buscador de estudios del panel (misma UX que la agenda: escribir → filtrar con precio).
const panelStudyQuery = ref('');
const panelStudyResults = ref([]);
const panelSelectedStudies = ref([]); // [{id, name, price}]
let panelStudyTimer = null;

watch(panelStudyQuery, (val) => {
  clearTimeout(panelStudyTimer);
  panelStudyTimer = setTimeout(() => {
    panelStudyResults.value = searchStudyTypesLocal(val || '', panelForm.value.payer_id, panelForm.value.study_type_ids);
  }, 120);
});

// Si cambia el convenio, refrescar precios de los chips desde la matriz local.
watch(() => panelForm.value.payer_id, (payerId) => {
  panelSelectedStudies.value = panelSelectedStudies.value.map((st) => ({
    ...st,
    price: getStudyTypePrice(st.id, payerId),
  }));
});

const addPanelStudy = (st) => {
  if (!panelForm.value.study_type_ids.includes(st.id)) {
    panelForm.value.study_type_ids.push(st.id);
    panelSelectedStudies.value.push({ id: st.id, name: st.name, price: st.price ?? getStudyTypePrice(st.id, panelForm.value.payer_id) });
  }
  panelStudyQuery.value = '';
  panelStudyResults.value = [];
};

const removePanelStudy = (id) => {
  panelForm.value.study_type_ids = panelForm.value.study_type_ids.filter((x) => x !== id);
  panelSelectedStudies.value = panelSelectedStudies.value.filter((x) => x.id !== id);
};

const selectStudy = async (study) => {
  selectedStudy.value = study;
  panelTab.value = 'info';
  panelDraft.stop();
  panelForm.value = {
    study_id: study.id,
    patient_id: study.patient_id,
    payer_id: study.payer_id,
    doctor_id: study.doctor_id,
    technician_id: study.technician_id,
    radiologist_id: study.radiologist_id,
    study_date: toLocalInput(study.study_date),
    study_type_ids: study.study_types.map((s) => s.id),
    notes: study.notes || '',
  };
  // Chips desde los costos reales del estudio (nombre + precio cobrado).
  panelSelectedStudies.value = study.costs.map((c) => ({
    id: c.study_type.id,
    name: c.study_type.name,
    price: parseFloat(c.price),
  }));
  panelStudyQuery.value = '';
  panelStudyResults.value = [];
  // El archivo elegido pertenece al estudio que se estaba viendo: cambiar de fila no
  // puede dejarlo cargado o se sube la orden de un paciente al expediente de otro.
  resetRequestFileForm();
  await panelDraft.check((p) => p.study_id === study.id);
  panelDraft.start();
};

const closePanel = () => {
  panelDraft.stop();
  selectedStudy.value = null;
};

const panelSubtotal = computed(() =>
  panelSelectedStudies.value.reduce((sum, st) => sum + (Number(st.price) || 0), 0),
);

const savePanel = () => {
  panelSaving.value = true;
  router.put(`/studies/${panelForm.value.study_id}`, panelForm.value, {
    preserveScroll: true,
    onSuccess: () => {
      panelDraft.clear();
      closePanel();
      successMessage.value = 'Estudio guardado correctamente.';
      setTimeout(() => { successMessage.value = null; }, 5000);
    },
    onFinish: () => { panelSaving.value = false; },
  });
};

// ----------------------------------------------------
// ENTREGA DE RESULTADOS (3 → 4 con "a quién", paridad v1 ENTREGADOA)
// ----------------------------------------------------
const deliverDialog = ref(false);
const deliverStudyObj = ref(null);
const deliverForm = ref({ delivered_to: '' });
const delivering = ref(false);

const openDeliver = (study) => {
  deliverStudyObj.value = study;
  deliverForm.value = { delivered_to: '' };
  deliverDialog.value = true;
};

// Entrega en persona (canal por defecto).
const submitDeliver = (channel = 'persona') => {
  delivering.value = true;
  router.post(`/studies/${deliverStudyObj.value.id}/deliver`,
    { delivered_to: deliverForm.value.delivered_to, channel }, {
    preserveScroll: true,
    onSuccess: () => {
      deliverDialog.value = false;
      successMessage.value = 'Entrega registrada correctamente.';
      setTimeout(() => { successMessage.value = null; }, 5000);
    },
    onFinish: () => { delivering.value = false; },
  });
};

// Entrega por CORREO: envía el PDF tokenizado al paciente y marca entregado.
const deliverByEmail = () => {
  deliverForm.value.delivered_to = deliverForm.value.delivered_to || 'Correo del paciente';
  submitDeliver('email');
};

// Entrega por WhatsApp: abre wa.me con el enlace tokenizado y marca entregado.
const deliverByWhatsApp = async () => {
  delivering.value = true;
  try {
    const res = await fetch(`/studies/${deliverStudyObj.value.id}/result-link`, {
      headers: { Accept: 'application/json' }, credentials: 'same-origin',
    });
    const data = await res.json();
    if (!res.ok) { alert(data.error || 'No se pudo generar el enlace.'); delivering.value = false; return; }
    const msg = `Resultados de su procedimiento: ${data.url}`;
    const phone = (data.patient_phone || '').replace(/\D/g, '');
    const wa = phone ? `https://wa.me/52${phone}?text=${encodeURIComponent(msg)}`
                     : `https://wa.me/?text=${encodeURIComponent(msg)}`;
    window.open(wa, '_blank');
    deliverForm.value.delivered_to = deliverForm.value.delivered_to || 'WhatsApp';
    submitDeliver('whatsapp');
  } catch {
    alert('Error de red al generar el enlace.');
    delivering.value = false;
  }
};

// Envío del diagnóstico firmado DESDE el panel/drawer (recepción manda manual por correo/WhatsApp).
// Reusa el flujo de entrega sobre el estudio seleccionado.
const sendSelectedByEmail = () => {
  deliverStudyObj.value = selectedStudy.value;
  deliverForm.value.delivered_to = 'Correo del paciente';
  deliverByEmail();
};
const sendSelectedByWhatsApp = () => {
  deliverStudyObj.value = selectedStudy.value;
  deliverForm.value.delivered_to = 'WhatsApp';
  deliverByWhatsApp();
};

const formatDate = (dateStr) => {
  if (!dateStr) return '';
  const d = new Date(dateStr);
  return d.toLocaleString('es-MX', {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit'
  });
};

const calculateAge = (birthDateStr) => {
  if (!birthDateStr) return '';
  const birth = new Date(birthDateStr);
  const today = new Date();
  let age = today.getFullYear() - birth.getFullYear();
  const m = today.getMonth() - birth.getMonth();
  if (m < 0 || (m === 0 && today.getDate() < birth.getDate())) {
    age--;
  }
  return age;
};

// KPIs (presentación reskin; cifras desde props.kpis, sin cambiar el shape).
const kpiCards = computed(() => [
  {
    label: 'Procedimientos hoy',
    value: String(props.kpis?.today_count ?? 0),
    hint: 'Registrados en la fecha actual',
    tone: 'text-foreground',
    icon: ClipboardList,
    iconWrap: 'bg-sky-50 text-sky-600',
  },
  {
    label: 'Recaudación hoy',
    value: '$' + formatPrice(props.kpis?.today_collection),
    hint: 'Dinero ingresado hoy (c/IVA)',
    tone: 'text-primary',
    icon: CashRegister,
    iconWrap: 'bg-teal-50 text-primary',
  },
  {
    label: 'Pendientes de pago',
    value: String(props.kpis?.pending_count ?? 0),
    hint: 'Pacientes en lista sin saldar pago',
    tone: 'text-amber-600',
    icon: AlertTriangle,
    iconWrap: 'bg-amber-50 text-amber-600',
  },
  {
    label: 'Por cobrar',
    value: '$' + formatPrice(props.kpis?.pending_total),
    hint: 'Monto pendiente de cobro s/descuento',
    tone: 'text-rose-600',
    icon: DollarSign,
    iconWrap: 'bg-rose-50 text-rose-600',
  },
]);

// ----------------------------------------------------
// ALTA DE ESTUDIOS (DRAWER FLOW)
// ----------------------------------------------------
const createDrawer = ref(false);
const patientSearchMode = ref(true);
const savingStudy = ref(false);

const createStudyForm = ref({
  patient_id: null,
  // New Patient info
  first_name: '',
  paternal_last_name: '',
  maternal_last_name: '',
  gender: 'M',
  birth_date: '',
  phone_primary: '',
  phone_secondary: '',
  curp: '',
  email: '',
  address: '',
  state: 'Chihuahua',
  municipality: 'Chihuahua',
  civil_status: 'Soltero/a',
  occupation: '',

  // Study Parameters
  branch_id: router.page?.props?.auth?.user?.branch_id || 1,
  payer_id: 1, // Default "Público en General"
  doctor_id: null,
  doctor_name: '',
  study_type_ids: [],
  placeholder_reason: '',
  notes: '',
});

// M1 · La búsqueda de paciente vive en PatientPicker (compartido con AgendaQX): él
// mantiene el listado de recientes + el autocomplete desde el 2º carácter y escribe
// `createStudyForm.patient_id` por v-model. Aquí solo queda el paciente elegido, que
// esta pantalla sigue usando para pintar su ficha (nombre / teléfono / dirección).
const selectedPatientObj = ref(null);

const onPatientPicked = (patient) => {
  selectedPatientObj.value = patient;
};

// Doctor Autocomplete Search
const doctorSearchQuery = ref('');
const doctorAutocompleteList = ref([]);
const selectedDoctorObj = ref(null);
const doctorListOpen = ref(false); // UI-only: visibilidad del dropdown del autocomplete

watch(doctorSearchQuery, async (val) => {
  if (val && val.length >= 2) {
    try {
      const response = await fetch(`/doctors/autocomplete?q=${encodeURIComponent(val)}`);
      doctorAutocompleteList.value = await response.json();
    } catch (e) {
      console.error(e);
    }
  } else {
    doctorAutocompleteList.value = [];
  }
});

const onDoctorSelected = (doc) => {
  if (doc) {
    createStudyForm.value.doctor_id = doc.id;
    createStudyForm.value.doctor_name = doc.name;
  } else {
    createStudyForm.value.doctor_id = null;
  }
};

// UI-only: seleccionar un médico de la lista del autocomplete (mantiene el wiring original).
const selectDoctorFromList = (doc) => {
  selectedDoctorObj.value = doc;
  doctorSearchQuery.value = doc.name ?? doc.label;
  doctorListOpen.value = false;
  onDoctorSelected(doc);
};

// Trigger pricing changes reactively in the UI
const getStudyTypePrice = (studyTypeId, payerId) => {
  const row = props.catalogs.pricingMatrix[studyTypeId];
  if (row && row[payerId] !== undefined) {
    return parseFloat(row[payerId]);
  }
  return 0.00;
};

// Búsqueda de tipos de estudio: filtrado en cliente contra el catálogo ya cargado
// (props.catalogs.studyTypes), sin round-trip al servidor — antes apuntaba a un
// endpoint /agenda/study-types que nunca existió (siempre "Sin coincidencias").
// `onlyConsultorio` (M1): el ALTA de recepción es la agenda estándar y solo ofrece
// servicios de consultorio; lo quirúrgico se programa en AgendaQX (el servidor lo
// rechaza aquí de todos modos). El panel de un estudio YA registrado no filtra: si
// la cirugía nació en AgendaQX, su servicio quirúrgico tiene que seguir viéndose.
const searchStudyTypesLocal = (query, payerId, excludeIds = [], onlyConsultorio = false) => {
  const q = query.trim().toLowerCase();
  if (q.length < 2) return [];

  return props.catalogs.studyTypes
    .filter((st) => !excludeIds.includes(st.id) && st.name.toLowerCase().includes(q))
    .filter((st) => !onlyConsultorio || !st.is_qx)
    .slice(0, 20)
    .map((st) => ({
      id: st.id,
      name: st.name,
      // La sugerencia pintaba el código de modalidad tal cual, y un servicio de
      // consultorio cuyo catálogo trae la modalidad «QX» salía rotulado «QX» en el mismo cajón
      // que dice que sólo ofrece consultorio. El distintivo quirúrgico lo decide `is_qx`, que es
      // el campo que de verdad manda a la cirugía a AgendaQX; la modalidad es otra cosa.
      modalityCode: (st.modality?.code === 'QX' && ! st.is_qx) ? '' : (st.modality?.code ?? ''),
      price: getStudyTypePrice(st.id, payerId),
    }));
};

// UI-only: convenio cambió (recalcula precios; el server es la fuente de verdad).
const onPayerChanged = () => {};

// Buscador de estudios del drawer de Nuevo Registro (misma UX que agenda/panel).
const createStudyQuery = ref('');
const createStudyResults = ref([]);
let createStudyTimer = null;

watch(createStudyQuery, (val) => {
  clearTimeout(createStudyTimer);
  createStudyTimer = setTimeout(() => {
    createStudyResults.value = searchStudyTypesLocal(val || '', createStudyForm.value.payer_id, createStudyForm.value.study_type_ids, true);
  }, 120);
});

const addCreateStudy = (st) => {
  if (!createStudyForm.value.study_type_ids.includes(st.id)) {
    createStudyForm.value.study_type_ids.push(st.id);
  }
  createStudyQuery.value = '';
  createStudyResults.value = [];
};

// UI-only: nombre de un tipo de estudio por id (para los chips de seleccionados).
const studyTypeName = (id) => props.catalogs.studyTypes.find(st => st.id === id)?.name ?? id;
const removeStudyType = (id) => {
  createStudyForm.value.study_type_ids = createStudyForm.value.study_type_ids.filter(x => x !== id);
};

const computedClientSubtotal = computed(() => {
  const payerId = createStudyForm.value.payer_id;
  return createStudyForm.value.study_type_ids.reduce((sum, typeId) => {
    return sum + getStudyTypePrice(typeId, payerId);
  }, 0);
});

const openCreateDrawer = () => {
  // Reset form
  createStudyForm.value = {
    patient_id: null,
    first_name: '',
    paternal_last_name: '',
    maternal_last_name: '',
    gender: 'M',
    birth_date: '',
    phone_primary: '',
    phone_secondary: '',
    curp: '',
    email: '',
    address: '',
    state: 'Chihuahua',
    municipality: 'Chihuahua',
    civil_status: 'Soltero/a',
    occupation: '',
    branch_id: router.page?.props?.auth?.user?.branch_id || props.catalogs.branches[0]?.id,
    payer_id: props.catalogs.payers[0]?.id || 1,
    doctor_id: null,
    doctor_name: '',
    study_type_ids: [],
    placeholder_reason: '',
    notes: '',
  };
  selectedPatientObj.value = null;
  selectedDoctorObj.value = null;
  doctorSearchQuery.value = '';
  createStudyQuery.value = '';
  createStudyResults.value = [];
  patientSearchMode.value = true;
  createDrawer.value = true;
};

// Etiqueta de forma de pago desde el catálogo del backend (PaymentMethod).
const methodLabel = (value) =>
  props.catalogs.paymentMethods?.find((m) => m.value === value)?.label ?? value;

// ----------------------------------------------------
// CAPTURA POR FOTO DE IDENTIFICACIÓN (IA)
// ----------------------------------------------------
const idFileInput = ref(null);
const scanState = ref({ loading: false, error: null, result: null });

const triggerIdScan = () => {
  scanState.value.error = null;
  idFileInput.value?.click();
};

const onIdFileSelected = async (e) => {
  const file = e.target.files?.[0];
  if (!file) return;
  scanState.value = { loading: true, error: null, result: null };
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
      scanState.value.error = data.error || 'No se pudo leer la identificación.';
      return;
    }
    // Prellenar solo los campos detectados; recepción revisa y corrige antes de guardar.
    const f = data.fields || {};
    ['first_name', 'paternal_last_name', 'maternal_last_name', 'gender', 'birth_date', 'state', 'municipality', 'address']
      .forEach((k) => { if (f[k]) createStudyForm.value[k] = f[k]; });
    scanState.value.result = data;
  } catch (err) {
    scanState.value.error = 'Error de red al escanear la identificación.';
  } finally {
    scanState.value.loading = false;
    e.target.value = '';
  }
};

const submitCreateStudy = () => {
  savingStudy.value = true;
  router.post('/studies', createStudyForm.value, {
    preserveState: false,
    preserveScroll: true,
    onSuccess: () => {
      createDrawer.value = false;
      successMessage.value = 'Estudio y paciente registrados exitosamente.';
      setTimeout(() => { successMessage.value = null; }, 5000);
    },
    onFinish: () => {
      savingStudy.value = false;
    }
  });
};

// ----------------------------------------------------
// COBRO POS (CHECKOUT MODAL FLOW)
// ----------------------------------------------------
const checkoutDialog = ref(false);
const checkoutStudy = ref(null);
const payingPOS = ref(false);
// F2 · La cuenta del estudio tal como la arma el SERVIDOR (renglones con su tasa de IVA). Mientras
// no llega, la vista previa usa los renglones de costo al 16 % (lo de siempre).
const checkoutAccount = ref(null);
const checkoutVersion = ref(0);
const cuentaDesglosada = computed(() => checkoutAccount.value?.billing_mode === 'desglosada');
// Renglones cobrables {study_type_id, price, iva_rate}: los del servidor o, en su defecto, los costos.
const cuentaRenglones = computed(() => {
  if (checkoutAccount.value && checkoutAccount.value.lines) {
    return checkoutAccount.value.lines.map((l) => ({ study_type_id: l.study_type_id, price: Number(l.amount), iva_rate: Number(l.iva_rate) }));
  }
  if (checkoutStudy.value?.cuenta?.lines) {
    return checkoutStudy.value.cuenta.lines.map((l) => ({ study_type_id: l.study_type_id, price: Number(l.amount), iva_rate: Number(l.iva_rate) }));
  }
  return (checkoutStudy.value?.costs || []).map((c) => ({ study_type_id: c.study_type_id, price: parseFloat(c.price), iva_rate: 0.16 }));
});

const checkoutForm = ref({
  study_ids: [],
  discount_type: 'pesos',
  discount_amount: 0,
  discount_reason_id: null,
  // Formas de pago (split): una o varias. Cada una {method, amount, card…, reference}.
  tenders: [{ method: 'efectivo', amount: null, card_last4: '', card_bank: '', reference: '' }],
  // P2 · Monedero de otra persona: de qué expediente salen los puntos (null = del propio).
  wallet_patient_id: null,
  billing_folio: '',
  notes: '',
});

// ¿Una forma de pago MUESTRA los campos de tarjeta (últimos 4 + banco)? Viene del enum.
// Mostrarlos NO es exigirlos: son opcionales desde el 22-ago-2026 — muchas tarjetas ya no
// traen los dígitos impresos y el cobro no puede trabarse por un dato ilegible.
function tenderCapturesCard(method) {
  return props.catalogs.paymentMethods?.find((m) => m.value === method)?.capturesCard ?? false;
}
function newTender(amount = null) {
  return { method: 'efectivo', amount, card_last4: '', card_bank: '', reference: '' };
}

// ¿La caja escribió el importe a mano?
//
// Al abrir, la primera forma de pago viene prellenada con el total. Si después se aplica un
// descuento, el total baja pero el importe se quedaba en el viejo: con 10 % sobre $44,080 el
// total pasaba a $39,672 y la pantalla seguía diciendo «Efectivo $44,080» y «Cambio $4,408».
// Cobrar de más es peor que cobrar de menos: el error se descubre con la paciente afuera.
//
// El importe sigue al total MIENTRAS nadie lo haya tocado. En cuanto la caja escribe una
// cantidad —porque la paciente entrega un billete de $500— manda lo que escribió.
const importeEditadoAMano = ref(false);

// --- Consumo de cafetería (capturado en caja) ---
const cafeteriaAmount = ref('');
const cafeteriaSaving = ref(false);
const cafeteriaError = ref('');
const CAFETERIA = 'Consumo de cafetería';
const cafeteriaDe = (study) => {
  const c = (study?.costs || []).find((x) => x.study_type?.name === CAFETERIA);
  // El ticket se muestra CON IVA, con la tasa de cafetería que manda el servidor.
  return c ? Math.round(parseFloat(c.price) * (1 + Number(props.ivaCafeteria)) * 100) / 100 : '';
};
const aplicarCafeteria = () => {
  if (!checkoutStudy.value) return;
  cafeteriaSaving.value = true;
  cafeteriaError.value = '';
  const id = checkoutStudy.value.id;
  router.post(`/studies/${id}/cafeteria`, { amount: cafeteriaAmount.value === '' ? 0 : cafeteriaAmount.value }, {
    preserveScroll: true,
    preserveState: true,
    onSuccess: (page) => {
      // Se vuelve a abrir el POS con el estudio YA actualizado: el total y la primera forma de
      // pago tienen que incluir el cargo nuevo (el servidor lo cobrará de todos modos).
      const actualizado = (page.props.studies || []).find((s) => s.id === id);
      if (actualizado) openCheckoutModal(actualizado);
    },
    onError: (errors) => { cafeteriaError.value = errors.amount || 'No se pudo aplicar el consumo.'; },
    onFinish: () => { cafeteriaSaving.value = false; },
  });
};

const openCheckoutModal = (study) => {
  importeEditadoAMano.value = false;
  if (checkoutStudy.value?.id !== study.id) checkoutAccount.value = null;
  checkoutVersion.value += 1;
  checkoutStudy.value = study;
  cafeteriaAmount.value = cafeteriaDe(study);
  cafeteriaError.value = '';
  // Total inicial (sin descuento) para prellenar la primera forma de pago: el de la cuenta del
  // servidor (IVA por tasa). El watch BT-038 lo ajusta si la cuenta cambia en el POS.
  const total = study.cuenta
    ? Number(study.cuenta.total) || 0
    : Math.round(study.costs.reduce((s, c) => s + parseFloat(c.price), 0) * 1.16 * 100) / 100;
  checkoutForm.value = {
    study_ids: [study.id],
    discount_type: 'pesos',
    discount_amount: 0,
    discount_reason_id: null,
    tenders: [newTender(total)],
    wallet_patient_id: null,
    billing_folio: '',
    notes: '',
  };
  pointsToUse.value = null;
  // El monedero ajeno NO se hereda del cobro anterior: sería el error más caro de esta
  // pantalla (descontarle los puntos a quien ya se fue).
  walletOwner.value = null;
  walletError.value = '';
  walletSearch.value = '';
  checkoutDialog.value = true;
};

// ----------------------------------------------------
// M6 · TARJETA CLIENTE FRECUENTE (programa de puntos)
// ----------------------------------------------------
// Todo lo de aquí es ESPEJO de la regla del servidor: la UI topa para que la caja no
// intente lo imposible, pero quien decide es `PaymentController::store`.
const loyaltyCfg = computed(() => props.catalogs.loyalty || {});
const loyaltyMethod = computed(() => loyaltyCfg.value.method || 'puntos');
const pointsToUse = ref(null);
const loyaltyNoticeDialog = ref(false);

function isPointsTender(t) {
  return t.method === loyaltyMethod.value;
}
// Formas de pago que la caja puede teclear. El canje de puntos solo aparece en el
// renglón que ya lo lleva (para que su Select no se quede en blanco).
function methodOptionsFor(t) {
  const all = props.catalogs.paymentMethods || [];
  return isPointsTender(t)
    ? all.filter((m) => m.value === loyaltyMethod.value)
    : all.filter((m) => m.selectable !== false);
}

const checkoutPatientName = computed(() => {
  const p = checkoutStudy.value?.patient;
  return p ? `${p.first_name} ${p.paternal_last_name} ${p.maternal_last_name || ''}`.trim() : '—';
});

// Solo Público en General participa en el programa.
const loyaltyEligible = computed(() =>
  !!checkoutStudy.value
  && loyaltyCfg.value.public_payer_id != null
  && Number(checkoutStudy.value.payer_id) === Number(loyaltyCfg.value.public_payer_id),
);

const loyaltyBalance = computed(() => {
  const id = checkoutStudy.value?.patient_id;
  return id != null ? Number((loyaltyCfg.value.balances || {})[id] || 0) : 0;
});

// P2 · MONEDERO DE OTRA PERSONA. El canje puede salir de los puntos de un familiar; el
// saldo se consulta al servidor (`/loyalty/wallet/{expediente}`) porque los saldos que
// trae la pantalla son solo los de los pacientes de la lista. Esto es ESPEJO: el candado
// real (tarjeta activa, saldo suficiente, movimiento contra el DUEÑO) vive en
// `PaymentController::store`.
const walletSearch = ref('');
const walletOwner = ref(null);
const walletError = ref('');
const walletLoading = ref(false);

const quitarMonedero = () => {
  walletOwner.value = null;
  walletError.value = '';
  walletSearch.value = '';
  checkoutForm.value.wallet_patient_id = null;
  pointsToUse.value = null;
};

const buscarMonedero = async () => {
  // Solo dígitos: el campo acepta lector de código de barras, que puede traer basura.
  const id = String(walletSearch.value ?? '').replace(/\D+/g, '');
  walletOwner.value = null;
  walletError.value = '';
  checkoutForm.value.wallet_patient_id = null;

  if (!id) {
    walletError.value = 'Escanea o teclea el expediente del monedero.';
    return;
  }
  if (Number(id) === Number(checkoutStudy.value?.patient_id)) {
    walletError.value = 'Ese es el expediente del propio paciente; no hace falta un monedero ajeno.';
    return;
  }

  walletLoading.value = true;
  try {
    const res = await fetch(`/loyalty/wallet/${id}`, { headers: { Accept: 'application/json' } });
    if (!res.ok) {
      walletError.value = `No se encontró el expediente ${id}.`;
      return;
    }
    const data = await res.json();
    if (!data.has_card) {
      walletError.value = `El expediente ${id} no tiene Tarjeta Cliente Frecuente.`;
      return;
    }
    if (!data.active) {
      walletError.value = `La tarjeta del expediente ${id} está dada de baja: no puede canjear.`;
      return;
    }
    if (!(Number(data.balance) > 0)) {
      walletError.value = `El expediente ${id} no tiene puntos disponibles.`;
      return;
    }
    walletOwner.value = { id: data.id, name: data.name, balance: Number(data.balance) };
    // Viaja en el cobro: el servidor descuenta del DUEÑO, no del paciente del estudio.
    checkoutForm.value.wallet_patient_id = data.id;
    pointsToUse.value = null;
  } catch (e) {
    walletError.value = 'No se pudo consultar el monedero. Intenta de nuevo.';
  } finally {
    walletLoading.value = false;
  }
};

// De qué saldo sale el canje: del monedero ajeno si se eligió uno, del propio si no.
const redeemableBalance = computed(() =>
  walletOwner.value ? Number(walletOwner.value.balance) || 0 : loyaltyBalance.value,
);

// Canje ya aplicado al ticket (0 si no hay).
const pointsApplied = computed(() => {
  const t = (checkoutForm.value.tenders || []).find(isPointsTender);
  return t ? Number(t.amount) || 0 : 0;
});

// Tope: ni más que el saldo del que paga, ni más que el total del ticket (1 pt = $1).
const maxRedeemablePoints = computed(() => {
  const value = Number(loyaltyCfg.value.point_value) || 1;
  const byTotal = checkoutCalculatedMath.value.total / value;
  return Math.max(0, Math.floor(Math.min(redeemableBalance.value, byTotal) * 100) / 100);
});

// «Usar todos» = min(saldo, total) en un gesto: el caso más común de la caja.
const usarTodos = () => {
  pointsToUse.value = maxRedeemablePoints.value;
  if (pointsToUse.value > 0) applyPoints();
};

const canApplyPoints = computed(() =>
  (Number(pointsToUse.value) || 0) > 0 && (Number(pointsToUse.value) || 0) <= maxRedeemablePoints.value,
);

// Puntos que ganará el cobro: % de cada servicio (columna del catálogo) sobre lo que se
// cobra por él, con IVA. Mezcla de % distintos ⇒ ponderación natural, línea por línea.
const pointsWillEarn = computed(() => {
  if (!loyaltyEligible.value || !checkoutStudy.value) return 0;
  const factor = Number(loyaltyCfg.value.tax_factor) || 1.16;
  const fallback = Number(loyaltyCfg.value.default_percent) || 2;
  const math = checkoutCalculatedMath.value;
  const discountFactor = math.subtotal > 0 ? math.netSubtotal / math.subtotal : 1;

  const points = cuentaRenglones.value.reduce((sum, cost) => {
    const type = (props.catalogs.studyTypes || []).find((s) => s.id === cost.study_type_id);
    const pct = type?.points_percent != null ? Number(type.points_percent) : fallback;
    if (!(pct > 0)) return sum;
    return sum + parseFloat(cost.price) * discountFactor * factor * (pct / 100);
  }, 0);

  return Math.round(points * 100) / 100;
});

// Aplicar: agrega la forma de pago «Puntos (canje)» y baja el efectivo lo mismo.
const applyPoints = () => {
  const pts = Math.round((Number(pointsToUse.value) || 0) * 100) / 100;
  if (!(pts > 0) || pts > maxRedeemablePoints.value) return;

  const value = Number(loyaltyCfg.value.point_value) || 1;
  const amount = Math.round(pts * value * 100) / 100;
  const rest = Math.round((checkoutCalculatedMath.value.total - amount) * 100) / 100;

  const cash = checkoutForm.value.tenders.filter((t) => !isPointsTender(t));
  if (cash.length) {
    cash[0].amount = Math.max(0, rest);
    for (let i = 1; i < cash.length; i++) cash[i].amount = 0;
  }
  checkoutForm.value.tenders = [
    ...cash.filter((t, i) => i === 0 || (Number(t.amount) || 0) > 0),
    { method: loyaltyMethod.value, amount, card_last4: '', card_bank: '', reference: '' },
  ];
};

const removePoints = () => {
  const cash = checkoutForm.value.tenders.filter((t) => !isPointsTender(t));
  checkoutForm.value.tenders = cash.length ? cash : [newTender(checkoutCalculatedMath.value.total)];
  checkoutForm.value.tenders[0].amount = Math.round(checkoutCalculatedMath.value.total * 100) / 100;
  pointsToUse.value = null;
};

// Si el descuento cambia DESPUÉS de aplicar el canje, el reparto queda descuadrado y el
// cobro se bloquearía sin explicar por qué. Se retira el canje para que la caja lo vuelva
// a aplicar sobre el total nuevo.
watch(
  () => [checkoutForm.value.discount_amount, checkoutForm.value.discount_type],
  () => { if (pointsApplied.value) removePoints(); },
);

// Agregar / quitar formas de pago.
const addTender = () => {
  const remaining = Math.max(0, Math.round((checkoutCalculatedMath.value.total - tendersSum.value) * 100) / 100);
  checkoutForm.value.tenders.push(newTender(remaining || null));
};
const removeTender = (i) => {
  if (checkoutForm.value.tenders.length > 1) checkoutForm.value.tenders.splice(i, 1);
};

// Abre la nota de venta imprimible en pestaña nueva (vista blade con window.print,
// mismo patrón que el PDF de diagnósticos).
const openReceipt = (paymentId) => {
  window.open(`/payments/${paymentId}/receipt`, '_blank');
};

// Recalculates dynamically in frontend matching strict server formulas
const checkoutCalculatedMath = computed(() => {
  if (!checkoutStudy.value) return { subtotal: 0, discountReal: 0, netSubtotal: 0, tax: 0, total: 0, porTasa: [] };

  const subtotal = cuentaRenglones.value.reduce((sum, cost) => sum + cost.price, 0);
  const discAmount = parseFloat(checkoutForm.value.discount_amount) || 0;

  let discountReal = 0;
  if (checkoutForm.value.discount_type === 'percentage') {
    discountReal = subtotal * (discAmount / 100);
  } else {
    discountReal = discAmount;
  }

  if (discountReal > subtotal) {
    discountReal = subtotal;
  }

  const netSubtotal = subtotal - discountReal;

  // F2 · IVA POR TASA, espejo de App\Support\Iva::totales: descuento prorrateado sobre la base;
  // una sola tasa → round(neto × (1+t)); varias → un redondeo por tasa. El servidor manda.
  const factor = subtotal > 0 ? netSubtotal / subtotal : 1;
  const bases = {};
  for (const r of cuentaRenglones.value) {
    const k = r.iva_rate.toFixed(4);
    bases[k] = (bases[k] || 0) + r.price;
  }
  const keys = Object.keys(bases).filter((k) => Math.abs(bases[k]) > 0.000001).sort();
  const r2 = (v) => Math.round((v + Number.EPSILON) * 100) / 100;
  let tax;
  let total;
  let porTasa;
  if (keys.length <= 1) {
    const rate = keys.length ? Number(keys[0]) : 0.16;
    tax = r2(netSubtotal * rate);
    total = r2(netSubtotal * (1 + rate));
    porTasa = [{ rate, base: netSubtotal, tax }];
  } else {
    porTasa = keys.map((k) => ({ rate: Number(k), base: bases[k] * factor, tax: r2(bases[k] * factor * Number(k)) }));
    tax = r2(porTasa.reduce((s, x) => s + x.tax, 0));
    total = r2(netSubtotal + tax);
  }

  return {
    subtotal,
    discountReal,
    netSubtotal,
    tax,
    total,
    porTasa,
  };
});

// El importe prellenado sigue al total mientras la caja no lo haya escrito a mano.
// Sólo aplica con UNA forma de pago: repartido entre varias, la suma la decide quien cobra.
// Va DESPUÉS de `checkoutCalculatedMath`: declarado antes, su primera lectura caía en la zona
// muerta temporal («Cannot access before initialization»), el watch no registraba dependencias
// y el importe nunca seguía al total (F2 lo hizo visible: la cuenta desglosada llega después).
watch(
  () => checkoutCalculatedMath.value.total,
  (total) => {
    if (importeEditadoAMano.value) return;
    if (checkoutForm.value.tenders.length !== 1) return;
    if (isPointsTender(checkoutForm.value.tenders[0])) return;
    checkoutForm.value.tenders[0].amount = Math.round(total * 100) / 100;
  },
);

// Si hay descuento aplicado, el motivo es obligatorio (paridad con el backend).
const discountReasonMissing = computed(() =>
  checkoutCalculatedMath.value.discountReal > 0 && !checkoutForm.value.discount_reason_id,
);

// Suma de las formas de pago capturadas.
const tendersSum = computed(() =>
  (checkoutForm.value.tenders || []).reduce((s, t) => s + (parseFloat(t.amount) || 0), 0),
);
// Cambio = suma de formas − total (la sobra, normalmente el efectivo). Nunca negativo.
const checkoutChange = computed(() => Math.max(0, tendersSum.value - checkoutCalculatedMath.value.total));
// Faltante: si las formas no cubren el total.
const checkoutShort = computed(() => Math.max(0, checkoutCalculatedMath.value.total - tendersSum.value));

// M6 · Antes de cerrar: si el cobro acumula puntos, se muestra el aviso con nombre,
// saldo y puntos a ganar (como el legacy). Si no acumula, se cobra directo.
const confirmPOSPayment = () => {
  if (loyaltyEligible.value && pointsWillEarn.value > 0) {
    loyaltyNoticeDialog.value = true;

    return;
  }
  submitPOSPayment();
};

const submitPOSPayment = () => {
  payingPOS.value = true;
  router.post('/payments', checkoutForm.value, {
    preserveState: false,
    preserveScroll: true,
    onSuccess: () => {
      loyaltyNoticeDialog.value = false;
      checkoutDialog.value = false;
      // El pago NO cambia el estado clínico (regla del ciclo RIS); solo el cobro.
      successMessage.value = 'Pago registrado correctamente.';
      setTimeout(() => { successMessage.value = null; }, 5000);
    },
    onFinish: () => {
      payingPOS.value = false;
      loyaltyNoticeDialog.value = false;
    }
  });
};

</script>
