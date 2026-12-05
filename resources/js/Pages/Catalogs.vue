<template>
  <AppLayout>
    <div class="mx-auto max-w-[1400px] space-y-6">
      <!-- Mensajes de éxito / error -->
      <!-- El aviso vivía mientras durara la página: se guardaba un servicio, se pasaba
           a Convenios, y el «guardado exitosamente» seguía arriba, ya sin referirse a nada de lo
           que se está viendo. Ahora se retira al cambiar de pestaña. -->
      <div
        v-if="avisoVisible && successMessage"
        class="flex items-start gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700 cr-rise"
        role="status"
      >
        <CheckCircle2 class="mt-0.5 h-4 w-4 shrink-0" />
        <span>{{ successMessage }}</span>
      </div>
      <div
        v-if="errorMessage"
        class="flex items-start gap-2 rounded-md border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700 cr-rise"
        role="alert"
      >
        <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" />
        <span>{{ errorMessage }}</span>
      </div>

      <!-- Encabezado -->
      <div>
        <h1 class="text-xl font-semibold text-foreground">Catálogos y Configuración</h1>
        <p class="mt-1 text-sm text-muted-foreground">
          Servicios, convenios, dependencias, usuarios y PINs de cobro.
        </p>
      </div>

      <Tabs v-model="activeTab" class="cr-rise">
        <!-- Son muchas pestañas: si no caben bajan a otro renglón en vez de encimarse. -->
        <TabsList class="flex flex-wrap gap-y-0.5 [&>*]:whitespace-nowrap">
          <!-- ── Qué se ofrece y a quién se le cobra ── -->
          <span class="mx-1 self-center text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">Servicios</span>
          <TabsTrigger value="services">
            <Stethoscope class="h-4 w-4" />
            Catálogo de Servicios
          </TabsTrigger>
          <TabsTrigger value="payers">
            <Handshake class="h-4 w-4" />
            Convenios y Dependencias
          </TabsTrigger>
          <TabsTrigger value="product_categories">
            <Boxes class="h-4 w-4" />
            Categorías de producto
          </TabsTrigger>
          <TabsTrigger value="therapy_types">
            <HeartPulse class="h-4 w-4" />
            Terapias de rehabilitación
          </TabsTrigger>
          <TabsTrigger value="pathologists">
            <Microscope class="h-4 w-4" />
            Patólogos
          </TabsTrigger>
          <TabsTrigger value="hospital_charges">
            <ReceiptText class="h-4 w-4" />
            Cargos hospitalarios
          </TabsTrigger>
          <!-- ── Infraestructura ── -->
          <span class="mx-1 self-center text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">Infraestructura</span>
          <TabsTrigger value="branches">
            <Building2 class="h-4 w-4" />
            Unidades
          </TabsTrigger>
          <TabsTrigger value="modalities">
            <Layers class="h-4 w-4" />
            Modalidades / Departamentos
          </TabsTrigger>
          <TabsTrigger value="equipment">
            <MonitorSpeaker class="h-4 w-4" />
            Equipos y Salas
          </TabsTrigger>
          <!-- «Médicos tratantes» se retiró el 02-sep-2026: duplicaba Menú → Médicos con
               menos campos, y era el único lugar donde se podía cargar la firma autógrafa —
               que ahora vive en el expediente credencializado, donde el manual ya decía. -->
          <TabsTrigger v-if="quirofanoEnabled" value="rooms">
            <Scissors class="h-4 w-4" />
            Quirófanos
          </TabsTrigger>
          <TabsTrigger value="consulting_rooms">
            <DoorOpen class="h-4 w-4" />
            Consultorios
          </TabsTrigger>
          <!-- ── Equipo quirúrgico. Los datos profesionales (cédula de especialidad, consejo,
                   vigencia, documentos, firma) viven en Menú → Médicos. ── -->
          <span v-if="quirofanoEnabled" class="mx-1 self-center text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">Equipo</span>
          <TabsTrigger v-if="quirofanoEnabled" value="surgeons">
            <Stethoscope class="h-4 w-4" />
            Cirujanos
          </TabsTrigger>
          <TabsTrigger v-if="quirofanoEnabled" value="anesthesiologists">
            <Syringe class="h-4 w-4" />
            Anestesiólogos
          </TabsTrigger>
          <TabsTrigger v-if="quirofanoEnabled" value="nurses">
            <HeartPulse class="h-4 w-4" />
            Enfermería
          </TabsTrigger>
          <!-- Usuarios se gestionan ahora en Configuración → Usuarios y permisos. -->
        </TabsList>
        

        <!-- 1. SERVICIOS -->
        <TabsContent value="services" class="space-y-4">
          <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="relative w-full sm:max-w-xs">
              <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--text-subtle)]" />
              <Input v-model="searchService" class="pl-9" placeholder="Buscar servicio..." />
            </div>
            <Button v-if="canCreate" variant="primary" @click="openServiceModal()">
              <Plus class="h-4 w-4" />
              Nuevo Servicio
            </Button>
          </div>

          <Card class="overflow-hidden">
            <Table>
              <TableHeader>
                <TableRow class="hover:bg-transparent">
                  <TableHead class="w-10"></TableHead>
                  <TableHead>Servicio / Procedimiento</TableHead>
                  <TableHead class="text-center">Modalidad</TableHead>
                  <!-- M1: a qué agenda va el servicio. Quirófano = AgendaQX; Consultorio = Consulta Externa. -->
                  <TableHead class="text-center">Agenda</TableHead>
                  <TableHead class="text-center">Requiere nota</TableHead>
                  <TableHead class="text-center">Estado</TableHead>
                  <TableHead class="text-right">Precio General (s/IVA)</TableHead>
                  <!-- M6: el % de la Tarjeta Cliente Frecuente vive aquí, no en el código. -->
                  <TableHead class="text-right">Puntos %</TableHead>
                  <TableHead class="text-right">Acciones</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                <template v-for="service in filteredServices" :key="service.id">
                  <TableRow :class="expandedServices[service.id] ? 'bg-muted/40' : ''">
                    <TableCell class="text-center">
                      <Button
                        variant="ghost"
                        size="icon"
                        class="h-7 w-7"
                        :title="expandedServices[service.id] ? 'Ocultar tarifario' : 'Ver tarifario por convenio'"
                        @click="toggleService(service.id)"
                      >
                        <ChevronDown v-if="expandedServices[service.id]" class="h-4 w-4" />
                        <ChevronRight v-else class="h-4 w-4" />
                      </Button>
                    </TableCell>
                    <TableCell class="font-medium text-foreground">{{ service.name }}</TableCell>
                    <TableCell class="text-center">
                      <Badge tone="teal">{{ service.modality?.name }}</Badge>
                    </TableCell>
                    <TableCell class="text-center">
                      <Badge :tone="service.is_qx ? 'amber' : 'neutral'">
                        {{ service.is_qx ? 'Quirófano' : 'Consultorio' }}
                      </Badge>
                    </TableCell>
                    <TableCell class="text-center">
                      <span class="inline-flex items-center justify-center">
                        <CheckCircle2 v-if="service.is_interpretable" class="h-4 w-4 text-emerald-600" />
                        <MinusCircle v-else class="h-4 w-4 text-[var(--text-subtle)]" />
                      </span>
                    </TableCell>
                    <TableCell class="text-center">
                      <Badge :tone="service.active ? 'emerald' : 'rose'">
                        {{ service.active ? 'Activo' : 'Inactivo' }}
                      </Badge>
                      <span v-if="service.retired_at" class="ml-1 text-xs font-medium text-amber-600">· Baja</span>
                    </TableCell>
                    <TableCell class="text-right font-mono font-semibold text-foreground tabular-nums">
                      ${{ formatMoney(generalPrice(service.id)) }}
                    </TableCell>
                    <!-- Tarjeta Cliente Frecuente: 0% se pinta apagado (no da puntos). -->
                    <TableCell
                      class="text-right font-mono tabular-nums"
                      :class="pointsPercent(service) > 0 ? 'text-foreground' : 'text-muted-foreground'"
                    >
                      {{ pointsPercent(service) }}%
                    </TableCell>
                    <TableCell class="text-right">
                      <Button v-if="canEdit" variant="ghost" size="icon" class="h-8 w-8" title="Editar servicio" @click="openServiceModal(service)">
                        <Pencil class="h-4 w-4" />
                      </Button>
                      <Button v-if="canDelete" variant="ghost" size="icon" class="h-8 w-8 text-destructive" title="Eliminar servicio" @click="deleteCatalog('services', service)">
                        <Trash2 class="h-4 w-4" />
                      </Button>
                    </TableCell>
                  </TableRow>

                  <!-- Tarifario multi-convenio expandible -->
                  <TableRow v-if="expandedServices[service.id]" class="hover:bg-transparent bg-muted/40">
                    <TableCell></TableCell>
                    <TableCell colspan="8" class="py-3">
                      <div class="mb-2 text-xs font-medium uppercase tracking-wide text-[var(--text-subtle)]">
                        Tarifario por convenio (precios s/IVA)
                      </div>
                      <div
                        v-if="payerPrices(service.id).length"
                        class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3"
                      >
                        <div
                          v-for="row in payerPrices(service.id)"
                          :key="row.payerId"
                          class="flex items-center justify-between rounded-md border border-border bg-card px-3 py-1.5"
                        >
                          <span class="text-sm text-muted-foreground">{{ row.payerName }}</span>
                          <span class="font-mono text-sm font-semibold text-foreground tabular-nums">
                            ${{ formatMoney(row.price) }}
                          </span>
                        </div>
                      </div>
                      <div v-else class="text-sm italic text-muted-foreground">
                        Sin precios por convenio registrados para este servicio.
                      </div>

                      <!-- La receta de insumos sólo se podía ver abriendo la edición, así
                           que no había forma de auditar de un vistazo qué consume cada servicio —
                           que es justo lo que COFEPRIS pregunta. -->
                      <div class="mt-4 mb-2 text-xs font-medium uppercase tracking-wide text-[var(--text-subtle)]">
                        Receta de insumos
                      </div>
                      <div v-if="service.materials?.length" class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                        <div
                          v-for="m in service.materials"
                          :key="m.id"
                          class="flex items-center justify-between rounded-md border border-border bg-card px-3 py-1.5"
                        >
                          <span class="text-sm text-muted-foreground">{{ m.name }}</span>
                          <span class="font-mono text-sm font-semibold text-foreground tabular-nums">
                            × {{ m.pivot?.quantity ?? 1 }}
                          </span>
                        </div>
                      </div>
                      <div v-else class="text-sm italic text-muted-foreground">
                        Sin insumos declarados para este servicio.
                      </div>
                      <!-- Costo POR USO: el instrumental reutilizable no se cobra completo
                           en cada procedimiento (tipos de producto, 2026-09-23). -->
                      <div v-if="service.materials?.length" class="mt-2 text-xs text-muted-foreground">
                        Costo de insumos por procedimiento:
                        <span class="font-mono font-semibold tabular-nums text-foreground">
                          ${{ Number(service.supplies_cost || 0).toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) }}
                        </span>
                        <span>(los reutilizables cuentan por uso; los de uso indefinido, cero)</span>
                      </div>

                      <div class="mt-4 mb-2 text-xs font-medium uppercase tracking-wide text-[var(--text-subtle)]">
                        Cargos hospitalarios (plantilla)
                      </div>
                      <div v-if="service.hospital_charges?.length" class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                        <div
                          v-for="c in service.hospital_charges"
                          :key="c.id"
                          class="flex items-center justify-between rounded-md border border-border bg-card px-3 py-1.5"
                        >
                          <span class="text-sm text-muted-foreground">{{ c.name }}</span>
                          <span class="font-mono text-sm font-semibold text-foreground tabular-nums">
                            × {{ c.pivot?.quantity ?? 1 }}
                          </span>
                        </div>
                      </div>
                      <div v-else class="text-sm italic text-muted-foreground">
                        Sin cargos hospitalarios en la plantilla de este servicio.
                      </div>
                    </TableCell>
                  </TableRow>
                </template>
              </TableBody>
            </Table>
          </Card>
        </TabsContent>

        <!-- 2. CONVENIOS Y DEPENDENCIAS -->
        <TabsContent value="payers" class="space-y-4">
          <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="relative w-full sm:max-w-xs">
              <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--text-subtle)]" />
              <Input v-model="searchPayer" class="pl-9" placeholder="Buscar dependencia..." />
            </div>
            <Button v-if="canCreate" variant="primary" @click="openPayerModal()">
              <Plus class="h-4 w-4" />
              Nueva Dependencia
            </Button>
          </div>

          <Card class="overflow-hidden">
            <Table>
              <TableHeader>
                <TableRow class="hover:bg-transparent">
                  <TableHead>Dependencia o Aseguradora</TableHead>
                  <TableHead>Tipo de paciente</TableHead>
                  <TableHead>Contraparte</TableHead>
                  <TableHead>Tipo de convenio</TableHead>
                  <TableHead>Vigencia</TableHead>
                  <TableHead class="text-center">Estado</TableHead>
                  <TableHead class="text-right">Acciones</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                <TableRow v-for="payer in filteredPayers" :key="payer.id">
                  <TableCell class="font-medium text-foreground">
                    {{ payer.name }}
                    <div v-if="payer.contact_name || payer.phone" class="text-[11px] text-muted-foreground">
                      {{ payer.contact_name }}<span v-if="payer.phone"> · {{ payer.phone }}</span>
                    </div>
                  </TableCell>
                  <TableCell class="text-muted-foreground">{{ payerCategoryLabel(payer.category) }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ payer.entity_type_label || '—' }}</TableCell>
                  <TableCell class="text-muted-foreground">
                    <span v-if="payer.agreement_type_label">{{ payer.agreement_type_label }}</span>
                    <span v-else class="text-xs italic">Sin capturar</span>
                  </TableCell>
                  <TableCell class="text-xs">
                    <span v-if="!payer.agreement_end" class="text-muted-foreground">Indefinido</span>
                    <span v-else :class="payer.vigente ? 'text-muted-foreground' : 'font-semibold text-rose-600'">
                      {{ payer.vigente ? `Hasta ${soloFecha(payer.agreement_end)}` : `Vencido ${soloFecha(payer.agreement_end)}` }}
                    </span>
                  </TableCell>
                  <TableCell class="text-center">
                    <Badge :tone="payer.active ? 'emerald' : 'rose'">
                      {{ payer.active ? 'Activo' : 'Inactivo' }}
                    </Badge>
                    <span v-if="payer.retired_at" class="ml-1 text-xs font-medium text-amber-600">· Baja</span>
                  </TableCell>
                  <TableCell class="text-right">
                    <Button v-if="canEdit" variant="ghost" size="icon" class="h-8 w-8" title="Editar dependencia" @click="openPayerModal(payer)">
                      <Pencil class="h-4 w-4" />
                    </Button>
                    <Button v-if="canDelete" variant="ghost" size="icon" class="h-8 w-8 text-destructive" title="Eliminar dependencia" @click="deleteCatalog('payers', payer)">
                      <Trash2 class="h-4 w-4" />
                    </Button>
                  </TableCell>
                </TableRow>
              </TableBody>
            </Table>
          </Card>
        </TabsContent>

        <!-- 2.5 CATEGORÍAS DE PRODUCTO (dos niveles; alimentan el catálogo de Inventarios) -->
        <TabsContent value="product_categories" class="space-y-4">
          <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
            <p class="max-w-3xl text-xs text-muted-foreground">
              Nivel 1: <strong>qué es</strong> el producto (las categorías canónicas son las mismas
              en todos los sistemas, para poder comparar consumos entre unidades). Nivel 2:
              <strong>para qué sirve</strong> — estas sí las administra la unidad.
              Una categoría marcada como <strong>medicamento</strong> enciende los campos clínicos
              (genérico, concentración, fracción COFEPRIS del art. 226, caducidad) en Inventarios.
              Los catálogos no se borran: se desactivan, porque el consumo histórico los referencia.
            </p>
            <div class="flex shrink-0 gap-2">
              <Button v-if="canCreate" variant="secondary" @click="openSubcategoryModal()">
                <Plus class="h-4 w-4" />
                Nueva subcategoría
              </Button>
              <Button v-if="canCreate" variant="primary" @click="openCategoryModal()">
                <Plus class="h-4 w-4" />
                Nueva categoría
              </Button>
            </div>
          </div>

          <Card v-for="cat in productCategories" :key="cat.id" class="overflow-hidden">
            <div class="flex items-center justify-between border-b border-border px-4 py-2.5">
              <div class="flex flex-wrap items-center gap-2">
                <span class="text-sm font-semibold text-foreground">{{ cat.name }}</span>
                <Badge v-if="cat.is_medication" tone="teal">Medicamento</Badge>
                <Badge :tone="cat.active ? 'emerald' : 'rose'">{{ cat.active ? 'Activa' : 'Inactiva' }}</Badge>
              </div>
              <Button v-if="canEdit" variant="ghost" size="icon" class="h-8 w-8" title="Editar categoría" @click="openCategoryModal(cat)">
                <Pencil class="h-4 w-4" />
              </Button>
            </div>
            <div class="flex flex-wrap gap-1.5 px-4 py-3">
              <button
                v-for="sub in cat.subcategories"
                :key="sub.id"
                type="button"
                class="inline-flex items-center gap-1 rounded-md border border-border px-2 py-1 text-xs transition-colors"
                :class="sub.active ? 'text-foreground hover:bg-muted' : 'text-muted-foreground line-through'"
                :title="canEdit ? 'Editar subcategoría' : sub.name"
                @click="canEdit && openSubcategoryModal(sub, cat)"
              >
                {{ sub.name }}
              </button>
              <span v-if="!cat.subcategories?.length" class="text-xs text-muted-foreground">Sin subcategorías.</span>
            </div>
          </Card>

          <Card v-if="!productCategories.length" class="p-8 text-center text-sm text-muted-foreground">
            Aún no hay categorías de producto. Crea la primera o corre el sembrado canónico.
          </Card>
        </TabsContent>

        <!-- 2.5 TERAPIAS DE REHABILITACIÓN (SPEC §3) -->
        <TabsContent value="therapy_types" class="space-y-4">
          <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
            <p class="max-w-3xl text-xs text-muted-foreground">
              Qué terapias ofrece la casa es <strong>dato del cliente</strong>, no código: esta lista es la que
              aparece al registrar una sesión desde <strong>Procedimientos → Terapias</strong> y la que agrupa el
              <strong>reporte semanal</strong>. Un tipo con sesiones históricas no se borra: se da de baja, porque
              el expediente de la paciente tiene que seguir diciendo qué terapia recibió.
            </p>
            <Button v-if="canCreate" variant="primary" class="shrink-0" @click="openTherapyTypeModal()">
              <Plus class="h-4 w-4" />
              Nuevo tipo de terapia
            </Button>
          </div>

          <Card class="overflow-hidden">
            <Table>
              <TableHeader>
                <TableRow class="hover:bg-transparent">
                  <TableHead>Tipo de terapia</TableHead>
                  <TableHead>Para qué es</TableHead>
                  <TableHead class="text-center">Duración típica</TableHead>
                  <TableHead class="text-center">Estado</TableHead>
                  <TableHead class="text-right">Acciones</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                <TableRow v-for="t in therapyTypes" :key="t.id">
                  <TableCell class="font-medium text-foreground">{{ t.name }}</TableCell>
                  <TableCell class="text-sm text-muted-foreground">{{ t.description || '—' }}</TableCell>
                  <TableCell class="text-center font-mono tabular-nums">{{ t.default_minutes }} min</TableCell>
                  <TableCell class="text-center">
                    <Badge :tone="t.active && !t.retired_at ? 'emerald' : 'rose'">
                      {{ t.retired_at ? 'Dada de baja' : (t.active ? 'Activa' : 'Inactiva') }}
                    </Badge>
                  </TableCell>
                  <TableCell class="text-right">
                    <Button v-if="canEdit" variant="ghost" size="icon" class="h-8 w-8" title="Editar tipo de terapia" @click="openTherapyTypeModal(t)">
                      <Pencil class="h-4 w-4" />
                    </Button>
                    <Button v-if="canDelete" variant="ghost" size="icon" class="h-8 w-8 text-destructive" title="Eliminar tipo de terapia" @click="deleteCatalog('therapy-types', t)">
                      <Trash2 class="h-4 w-4" />
                    </Button>
                  </TableCell>
                </TableRow>
                <TableRow v-if="!therapyTypes.length">
                  <TableCell colspan="5" class="py-8 text-center text-sm text-muted-foreground">
                    Aún no hay tipos de terapia. Crea el primero o corre el sembrado (`TherapyTypeSeeder`).
                  </TableCell>
                </TableRow>
              </TableBody>
            </Table>
          </Card>
        </TabsContent>

        <!-- 2.6 PATÓLOGOS (directorio de la clínica, 25-sep-2026) -->
        <TabsContent value="pathologists" class="space-y-4">
          <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
            <p class="max-w-3xl text-xs text-muted-foreground">
              Médicos patólogos con los que trabaja la clínica. Se sugieren al capturar un estudio en
              <strong>Procedimientos → Histopatología</strong>; el estudio guarda el nombre, así que lo impreso no
              cambia si aquí se edita o se da de baja.
            </p>
            <Button v-if="canCreate" variant="primary" class="shrink-0" @click="openPathologistModal()">
              <Plus class="h-4 w-4" />
              Nuevo patólogo
            </Button>
          </div>

          <Card class="overflow-hidden">
            <Table>
              <TableHeader>
                <TableRow class="hover:bg-transparent">
                  <TableHead>Patólogo</TableHead>
                  <TableHead>Teléfono</TableHead>
                  <TableHead>Notas</TableHead>
                  <TableHead class="text-center">Estado</TableHead>
                  <TableHead class="text-right">Acciones</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                <TableRow v-for="p in pathologists" :key="p.id">
                  <TableCell class="font-medium text-foreground">{{ p.name }}</TableCell>
                  <TableCell class="font-mono text-sm tabular-nums">{{ p.phone || '—' }}</TableCell>
                  <TableCell class="text-sm text-muted-foreground">{{ p.notes || '—' }}</TableCell>
                  <TableCell class="text-center">
                    <Badge :tone="p.active && !p.retired_at ? 'emerald' : 'rose'">
                      {{ p.retired_at ? 'Dado de baja' : (p.active ? 'Activo' : 'Inactivo') }}
                    </Badge>
                  </TableCell>
                  <TableCell class="text-right">
                    <Button v-if="canEdit" variant="ghost" size="icon" class="h-8 w-8" title="Editar patólogo" @click="openPathologistModal(p)">
                      <Pencil class="h-4 w-4" />
                    </Button>
                    <Button v-if="canDelete" variant="ghost" size="icon" class="h-8 w-8 text-destructive" title="Eliminar patólogo" @click="deleteCatalog('pathologists', p)">
                      <Trash2 class="h-4 w-4" />
                    </Button>
                  </TableCell>
                </TableRow>
                <TableRow v-if="!pathologists.length">
                  <TableCell colspan="5" class="py-8 text-center text-sm text-muted-foreground">Aún no hay patólogos.</TableCell>
                </TableRow>
              </TableBody>
            </Table>
          </Card>
        </TabsContent>

        <!-- 2.7 CARGOS HOSPITALARIOS (paquete de octubre de la clínica, 16-oct-2026) -->
        <TabsContent value="hospital_charges" class="space-y-4">
          <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
            <p class="max-w-3xl text-xs text-muted-foreground">
              Lo que la cuenta cobra y no es insumo: uso de sala, máquina de anestesia, monitoreo, recuperación,
              hospitalización, bultos de ropa… El precio es <strong>sin IVA</strong>. Qué cargos trae cada cirugía se
              define en su ficha (<strong>Catálogo de Servicios → editar → Cargos hospitalarios</strong>).
            </p>
            <Button v-if="canCreate" variant="primary" class="shrink-0" @click="openHospitalChargeModal()">
              <Plus class="h-4 w-4" />
              Nuevo cargo
            </Button>
          </div>

          <Card class="overflow-hidden">
            <Table>
              <TableHeader>
                <TableRow class="hover:bg-transparent">
                  <TableHead>Cargo</TableHead>
                  <TableHead class="text-right">Precio (sin IVA)</TableHead>
                  <TableHead class="text-right">IVA</TableHead>
                  <TableHead class="text-right">Servicios</TableHead>
                  <TableHead>Notas</TableHead>
                  <TableHead class="text-center">Estado</TableHead>
                  <TableHead class="text-right">Acciones</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                <TableRow v-for="c in hospitalCharges" :key="c.id">
                  <TableCell class="font-medium text-foreground">{{ c.name }}</TableCell>
                  <TableCell class="text-right font-mono text-sm tabular-nums">${{ formatMoney(c.price) }}</TableCell>
                  <TableCell class="text-right font-mono text-sm tabular-nums">{{ ivaPercent(c.iva_rate) }} %</TableCell>
                  <TableCell class="text-right font-mono text-sm tabular-nums">{{ c.study_types_count ?? 0 }}</TableCell>
                  <TableCell class="text-sm text-muted-foreground">{{ c.notes || '—' }}</TableCell>
                  <TableCell class="text-center">
                    <Badge :tone="c.active && !c.retired_at ? 'emerald' : 'rose'">
                      {{ c.retired_at ? 'Dado de baja' : (c.active ? 'Activo' : 'Inactivo') }}
                    </Badge>
                  </TableCell>
                  <TableCell class="text-right">
                    <Button v-if="canEdit" variant="ghost" size="icon" class="h-8 w-8" title="Editar cargo" @click="openHospitalChargeModal(c)">
                      <Pencil class="h-4 w-4" />
                    </Button>
                    <Button v-if="canDelete" variant="ghost" size="icon" class="h-8 w-8 text-destructive" title="Eliminar cargo" @click="deleteCatalog('hospital-charges', c)">
                      <Trash2 class="h-4 w-4" />
                    </Button>
                  </TableCell>
                </TableRow>
                <TableRow v-if="!hospitalCharges.length">
                  <TableCell colspan="7" class="py-8 text-center text-sm text-muted-foreground">Aún no hay cargos hospitalarios.</TableCell>
                </TableRow>
              </TableBody>
            </Table>
          </Card>
        </TabsContent>

        <!-- 2.4 UNIDADES (unidades / departamentos) -->
        <TabsContent value="branches" class="space-y-4">
          <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="relative w-full sm:max-w-xs">
              <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--text-subtle)]" />
              <Input v-model="searchBranch" class="pl-9" placeholder="Buscar unidad..." />
            </div>
            <Button v-if="canCreate" variant="primary" @click="openBranchModal()">
              <Plus class="h-4 w-4" />
              Nueva Unidad
            </Button>
          </div>

          <Card class="overflow-hidden">
            <Table>
              <TableHeader>
                <TableRow class="hover:bg-transparent">
                  <TableHead>Unidad</TableHead>
                  <TableHead>Dirección</TableHead>
                  <TableHead class="text-right">Acciones</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                <TableRow v-for="b in filteredBranches" :key="b.id">
                  <TableCell class="font-medium text-foreground">
                    {{ b.name }}
                    <span v-if="b.retired_at" class="ml-1 text-xs font-medium text-amber-600">· Baja</span>
                  </TableCell>
                  <TableCell class="text-muted-foreground">{{ b.address || '—' }}</TableCell>
                  <TableCell class="text-right">
                    <Button v-if="canEdit" variant="ghost" size="icon" class="h-8 w-8" title="Editar unidad" @click="openBranchModal(b)">
                      <Pencil class="h-4 w-4" />
                    </Button>
                    <Button v-if="canDelete" variant="ghost" size="icon" class="h-8 w-8 text-destructive" title="Eliminar unidad" @click="deleteCatalog('branches', b)">
                      <Trash2 class="h-4 w-4" />
                    </Button>
                  </TableCell>
                </TableRow>
                <TableRow v-if="!filteredBranches.length">
                  <TableCell colspan="3" class="py-6 text-center text-sm text-muted-foreground">
                    No hay unidades registradas. Agregue la primera con "Nueva Unidad".
                  </TableCell>
                </TableRow>
              </TableBody>
            </Table>
          </Card>
        </TabsContent>

        <!-- 2.45 MODALIDADES / DEPARTAMENTOS (catálogo white label: define departamentos y procedimientos) -->
        <TabsContent value="modalities" class="space-y-4">
          <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
            <p class="max-w-2xl text-sm text-muted-foreground">
              Las <strong>modalidades</strong> definen los <strong>departamentos y procedimientos</strong> del
              hospital (p. ej. Cirugía). Es el catálogo base sobre el que cuelgan servicios y equipos.
            </p>
            <Button v-if="canCreate" variant="primary" class="shrink-0" @click="openModalityModal()">
              <Plus class="h-4 w-4" />
              Nueva Modalidad
            </Button>
          </div>

          <Card class="overflow-hidden">
            <Table>
              <TableHeader>
                <TableRow class="hover:bg-transparent">
                  <TableHead>Modalidad / Departamento</TableHead>
                  <TableHead>Código</TableHead>
                  <TableHead class="text-center">Servicios</TableHead>
                  <TableHead class="text-center">Equipos</TableHead>
                  <TableHead class="text-center">Estado</TableHead>
                  <TableHead class="text-right">Acciones</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                <TableRow v-for="m in modalities" :key="m.id">
                  <TableCell class="font-medium text-foreground">{{ m.name }}</TableCell>
                  <TableCell class="font-mono text-xs text-muted-foreground">{{ m.code || '—' }}</TableCell>
                  <TableCell class="text-center tabular-nums">{{ m.study_types_count ?? 0 }}</TableCell>
                  <TableCell class="text-center tabular-nums">{{ m.equipment_count ?? 0 }}</TableCell>
                  <TableCell class="text-center">
                    <Badge :tone="m.active === false ? 'rose' : 'emerald'">
                      {{ m.active === false ? 'Inactivo' : 'Activo' }}
                    </Badge>
                    <span v-if="m.retired_at" class="ml-1 text-xs font-medium text-amber-600">· Baja</span>
                  </TableCell>
                  <TableCell class="text-right">
                    <Button v-if="canEdit" variant="ghost" size="icon" class="h-8 w-8" title="Editar modalidad" @click="openModalityModal(m)">
                      <Pencil class="h-4 w-4" />
                    </Button>
                    <Button v-if="canDelete" variant="ghost" size="icon" class="h-8 w-8 text-destructive" title="Eliminar modalidad" @click="deleteCatalog('modalities', m)">
                      <Trash2 class="h-4 w-4" />
                    </Button>
                  </TableCell>
                </TableRow>
                <TableRow v-if="!modalities.length">
                  <TableCell colspan="6" class="py-6 text-center text-sm text-muted-foreground">
                    No hay modalidades registradas. Agregue la primera con "Nueva Modalidad".
                  </TableCell>
                </TableRow>
              </TableBody>
            </Table>
          </Card>
        </TabsContent>

        <!-- 2.5 EQUIPOS Y SALAS (recursos de la agenda) -->
        <TabsContent value="equipment" class="space-y-4">
          <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="relative w-full sm:max-w-xs">
              <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--text-subtle)]" />
              <Input v-model="searchEquipment" class="pl-9" placeholder="Buscar equipo o sala..." />
            </div>
            <Button v-if="canCreate" variant="primary" @click="openEquipmentModal()">
              <Plus class="h-4 w-4" />
              Nuevo Equipo / Sala
            </Button>
          </div>

          <Card class="overflow-hidden">
            <Table>
              <TableHeader>
                <TableRow class="hover:bg-transparent">
                  <TableHead>Equipo / Sala</TableHead>
                  <TableHead>Código</TableHead>
                  <TableHead>Modalidad</TableHead>
                  <TableHead>Unidad</TableHead>
                  <TableHead class="text-center">Capacidad</TableHead>
                  <TableHead class="text-center">Estado</TableHead>
                  <TableHead class="text-right">Acciones</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                <TableRow v-for="eq in filteredEquipment" :key="eq.id">
                  <TableCell class="font-medium text-foreground">
                    {{ eq.name }}
                    <span v-if="eq.operating_room_id" class="block text-[11px] font-normal text-muted-foreground">
                      {{ operatingRooms.find(r => r.id === eq.operating_room_id)?.name || 'Quirófano' }}{{ eq.critical_for_or ? ' · primera necesidad' : '' }}
                    </span>
                    <Badge v-if="eq.service_status === 'fuera_de_servicio'" tone="rose" class="mt-1">Fuera de servicio</Badge>
                  </TableCell>
                  <TableCell class="font-mono text-xs text-muted-foreground">{{ eq.code || '—' }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ eq.modality?.name || '—' }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ eq.branch?.name || '—' }}</TableCell>
                  <TableCell class="text-center font-mono tabular-nums">{{ eq.capacity ?? 1 }}</TableCell>
                  <TableCell class="text-center">
                    <Badge :tone="eq.active ? 'emerald' : 'rose'">
                      {{ eq.active ? 'Activo' : 'Inactivo' }}
                    </Badge>
                    <span v-if="eq.retired_at" class="ml-1 text-xs font-medium text-amber-600">· Baja</span>
                  </TableCell>
                  <TableCell class="text-right">
                    <Button v-if="canEdit" variant="ghost" size="icon" class="h-8 w-8" title="Editar equipo" @click="openEquipmentModal(eq)">
                      <Pencil class="h-4 w-4" />
                    </Button>
                    <Button v-if="canDelete" variant="ghost" size="icon" class="h-8 w-8 text-destructive" title="Eliminar equipo" @click="deleteCatalog('equipment', eq)">
                      <Trash2 class="h-4 w-4" />
                    </Button>
                  </TableCell>
                </TableRow>
                <TableRow v-if="!filteredEquipment.length">
                  <TableCell colspan="7" class="py-6 text-center text-sm text-muted-foreground">
                    No hay equipos registrados. Agregue el primero con "Nuevo Equipo / Sala".
                  </TableCell>
                </TableRow>
              </TableBody>
            </Table>
          </Card>
        </TabsContent>

        <!-- MÉDICOS TRATANTES (catálogo Doctor + firma autógrafa) -->
        <!-- El panel de «Médicos tratantes» se retiró con su pestaña el 02-sep-2026.
             El expediente credencializado completo —datos profesionales, bancarios,
             fiscales, documentos y firma autógrafa— vive en Menú → Médicos. -->

        <!-- 3. USUARIOS Y SEGURIDAD -->
        <!-- 2.6 QUIRÓFANOS (recurso de la AgendaQX) -->
        <TabsContent v-if="quirofanoEnabled" value="rooms" class="space-y-4">
          <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="relative w-full sm:max-w-xs">
              <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--text-subtle)]" />
              <Input v-model="searchRoom" class="pl-9" placeholder="Buscar quirófano..." />
            </div>
            <Button v-if="canCreate" variant="primary" @click="openRoomModal()">
              <Plus class="h-4 w-4" />
              Nuevo Quirófano
            </Button>
          </div>

          <Card class="overflow-hidden">
            <Table>
              <TableHeader>
                <TableRow class="hover:bg-transparent">
                  <TableHead>Quirófano</TableHead>
                  <TableHead>Código</TableHead>
                  <TableHead>Unidad</TableHead>
                  <TableHead>Estado</TableHead>
                  <TableHead class="text-right">Acciones</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                <TableRow v-for="r in filteredRooms" :key="r.id">
                  <TableCell class="font-medium text-foreground">
                    <span class="inline-flex items-center gap-2">
                      <span v-if="r.color" class="inline-block h-3 w-3 rounded-full border border-border" :style="{ background: r.color }"></span>
                      {{ r.name }}
                    </span>
                  </TableCell>
                  <TableCell class="text-muted-foreground">{{ r.code || '—' }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ r.branch?.name || '—' }}</TableCell>
                  <TableCell>
                    <Badge :variant="r.active ? 'success' : 'secondary'">{{ r.active ? 'Activo' : 'Inactivo' }}</Badge>
                    <span v-if="r.retired_at" class="ml-1 text-xs font-medium text-amber-600">· Baja</span>
                  </TableCell>
                  <TableCell class="text-right">
                    <Button v-if="canEdit" variant="ghost" size="icon" class="h-8 w-8" title="Editar quirófano" @click="openRoomModal(r)">
                      <Pencil class="h-4 w-4" />
                    </Button>
                    <Button v-if="canDelete" variant="ghost" size="icon" class="h-8 w-8 text-destructive" title="Eliminar quirófano" @click="deleteCatalog('rooms', r)">
                      <Trash2 class="h-4 w-4" />
                    </Button>
                  </TableCell>
                </TableRow>
                <TableRow v-if="!filteredRooms.length">
                  <TableCell colspan="5" class="py-6 text-center text-sm text-muted-foreground">
                    No hay quirófanos registrados. Agregue el primero con "Nuevo Quirófano".
                  </TableCell>
                </TableRow>
              </TableBody>
            </Table>
          </Card>
        </TabsContent>

        <!-- 2.6b CONSULTORIOS EN RENTA (19-oct): cada uno es una agenda en «Agendas». Máximo 10.
             Los médicos que lo rentan se asignan en Menú → Médicos (un consultorio se comparte). -->
        <TabsContent value="consulting_rooms" class="space-y-4">
          <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <p class="text-sm text-muted-foreground">
              {{ consultingRoomsVigentes }} de {{ consultingRoomsMax }} consultorios. Los médicos se asignan en <strong>Menú → Médicos</strong>.
            </p>
            <Button v-if="canCreate" variant="primary" :disabled="consultingRoomsVigentes >= consultingRoomsMax" @click="openRoomModal(null, 'consultorio')">
              <Plus class="h-4 w-4" />
              Nuevo Consultorio
            </Button>
          </div>
          <Card class="overflow-hidden">
            <Table>
              <TableHeader>
                <TableRow class="hover:bg-transparent">
                  <TableHead>Consultorio</TableHead>
                  <TableHead>Médicos</TableHead>
                  <TableHead>Unidad</TableHead>
                  <TableHead>Estado</TableHead>
                  <TableHead class="text-right">Acciones</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                <TableRow v-for="r in consultingRooms" :key="r.id">
                  <TableCell class="font-medium text-foreground">
                    <span class="inline-flex items-center gap-2">
                      <span v-if="r.color" class="inline-block h-3 w-3 rounded-full border border-border" :style="{ background: r.color }"></span>
                      {{ r.name }}<span v-if="r.code" class="text-xs text-muted-foreground">· {{ r.code }}</span>
                    </span>
                  </TableCell>
                  <TableCell class="text-sm text-muted-foreground">{{ (r.doctors || []).map(d => d.name).join(', ') || 'Sin médico asignado' }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ r.branch?.name || '—' }}</TableCell>
                  <TableCell>
                    <Badge :variant="r.active ? 'success' : 'secondary'">{{ r.active ? 'Activo' : 'Inactivo' }}</Badge>
                    <span v-if="r.retired_at" class="ml-1 text-xs font-medium text-amber-600">· Baja</span>
                  </TableCell>
                  <TableCell class="text-right">
                    <Button v-if="canEdit" variant="ghost" size="icon" class="h-8 w-8" title="Editar consultorio" @click="openRoomModal(r, 'consultorio')">
                      <Pencil class="h-4 w-4" />
                    </Button>
                    <Button v-if="canDelete" variant="ghost" size="icon" class="h-8 w-8 text-destructive" title="Eliminar consultorio" @click="deleteCatalog('consulting-rooms', r)">
                      <Trash2 class="h-4 w-4" />
                    </Button>
                  </TableCell>
                </TableRow>
                <TableRow v-if="!consultingRooms.length">
                  <TableCell colspan="5" class="py-6 text-center text-sm text-muted-foreground">
                    No hay consultorios. Agregue el primero con "Nuevo Consultorio".
                  </TableCell>
                </TableRow>
              </TableBody>
            </Table>
          </Card>
        </TabsContent>

        <!-- 2.7 PERSONAL QUIRÚRGICO: catálogos SEPARADOS (cirujanos / anestesiólogos / enfermería) -->
        <TabsContent v-if="quirofanoEnabled" value="surgeons" class="space-y-4">
          <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="relative w-full sm:max-w-xs">
              <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--text-subtle)]" />
              <Input v-model="searchStaff" class="pl-9" placeholder="Buscar cirujano..." />
            </div>
            <Button v-if="canCreate" variant="primary" @click="openStaffModal('surgeon')"><Plus class="h-4 w-4" /> Nuevo Cirujano</Button>
          </div>
          <Card class="overflow-hidden">
            <Table>
              <TableHeader><TableRow class="hover:bg-transparent">
                <TableHead>Nombre</TableHead><TableHead>Cédula</TableHead><TableHead>Especialidad</TableHead>
                <TableHead>Unidad</TableHead><TableHead>Usuario</TableHead><TableHead>Estado</TableHead><TableHead class="text-right">Acciones</TableHead>
              </TableRow></TableHeader>
              <TableBody>
                <TableRow v-for="s in filteredSurgeons" :key="s.id">
                  <TableCell class="font-medium text-foreground">{{ s.name }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ s.professional_id || '—' }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ s.specialty || '—' }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ s.branch?.name || 'Todas' }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ s.user?.name || '—' }}</TableCell>
                  <TableCell><Badge :variant="s.active ? 'success' : 'secondary'">{{ s.active ? 'Activo' : 'Inactivo' }}</Badge><span v-if="s.retired_at" class="ml-1 text-xs font-medium text-amber-600">· Baja</span></TableCell>
                  <TableCell class="text-right"><Button v-if="canEdit" variant="ghost" size="icon" class="h-8 w-8" title="Editar cirujano" @click="openStaffModal('surgeon', s)"><Pencil class="h-4 w-4" /></Button><Button v-if="canDelete" variant="ghost" size="icon" class="h-8 w-8 text-destructive" title="Eliminar cirujano" @click="deleteCatalog('surgeons', s)"><Trash2 class="h-4 w-4" /></Button></TableCell>
                </TableRow>
                <TableRow v-if="!filteredSurgeons.length"><TableCell colspan="7" class="py-6 text-center text-sm text-muted-foreground">No hay cirujanos registrados.</TableCell></TableRow>
              </TableBody>
            </Table>
          </Card>
        </TabsContent>

        <TabsContent v-if="quirofanoEnabled" value="anesthesiologists" class="space-y-4">
          <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="relative w-full sm:max-w-xs">
              <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--text-subtle)]" />
              <Input v-model="searchStaff" class="pl-9" placeholder="Buscar anestesiólogo..." />
            </div>
            <Button v-if="canCreate" variant="primary" @click="openStaffModal('anesthesiologist')"><Plus class="h-4 w-4" /> Nuevo Anestesiólogo</Button>
          </div>
          <Card class="overflow-hidden">
            <Table>
              <TableHeader><TableRow class="hover:bg-transparent">
                <TableHead>Nombre</TableHead><TableHead>Cédula</TableHead><TableHead>Especialidad</TableHead>
                <TableHead>Unidad</TableHead><TableHead>Usuario</TableHead><TableHead>Estado</TableHead><TableHead class="text-right">Acciones</TableHead>
              </TableRow></TableHeader>
              <TableBody>
                <TableRow v-for="s in filteredAnesthesiologists" :key="s.id">
                  <TableCell class="font-medium text-foreground">{{ s.name }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ s.professional_id || '—' }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ s.specialty || '—' }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ s.branch?.name || 'Todas' }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ s.user?.name || '—' }}</TableCell>
                  <TableCell><Badge :variant="s.active ? 'success' : 'secondary'">{{ s.active ? 'Activo' : 'Inactivo' }}</Badge><span v-if="s.retired_at" class="ml-1 text-xs font-medium text-amber-600">· Baja</span></TableCell>
                  <TableCell class="text-right"><Button v-if="canEdit" variant="ghost" size="icon" class="h-8 w-8" title="Editar anestesiólogo" @click="openStaffModal('anesthesiologist', s)"><Pencil class="h-4 w-4" /></Button><Button v-if="canDelete" variant="ghost" size="icon" class="h-8 w-8 text-destructive" title="Eliminar anestesiólogo" @click="deleteCatalog('anesthesiologists', s)"><Trash2 class="h-4 w-4" /></Button></TableCell>
                </TableRow>
                <TableRow v-if="!filteredAnesthesiologists.length"><TableCell colspan="7" class="py-6 text-center text-sm text-muted-foreground">No hay anestesiólogos registrados.</TableCell></TableRow>
              </TableBody>
            </Table>
          </Card>
        </TabsContent>

        <TabsContent v-if="quirofanoEnabled" value="nurses" class="space-y-4">
          <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="relative w-full sm:max-w-xs">
              <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--text-subtle)]" />
              <Input v-model="searchStaff" class="pl-9" placeholder="Buscar enfermera/o..." />
            </div>
            <Button v-if="canCreate" variant="primary" @click="openStaffModal('nurse')"><Plus class="h-4 w-4" /> Nueva Enfermera/o</Button>
          </div>
          <Card class="overflow-hidden">
            <Table>
              <TableHeader><TableRow class="hover:bg-transparent">
                <TableHead>Nombre</TableHead><TableHead>Cédula</TableHead><TableHead>Especialidad</TableHead>
                <TableHead>Unidad</TableHead><TableHead>Usuario</TableHead><TableHead>Estado</TableHead><TableHead class="text-right">Acciones</TableHead>
              </TableRow></TableHeader>
              <TableBody>
                <TableRow v-for="s in filteredNurses" :key="s.id">
                  <TableCell class="font-medium text-foreground">{{ s.name }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ s.professional_id || '—' }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ s.specialty || '—' }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ s.branch?.name || 'Todas' }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ s.user?.name || '—' }}</TableCell>
                  <TableCell><Badge :variant="s.active ? 'success' : 'secondary'">{{ s.active ? 'Activo' : 'Inactivo' }}</Badge><span v-if="s.retired_at" class="ml-1 text-xs font-medium text-amber-600">· Baja</span></TableCell>
                  <TableCell class="text-right"><Button v-if="s.credential_request_id && $page.props.auth?.views?.['menu.medicos']" variant="ghost" size="icon" class="h-8 w-8" title="Documentos de su registro" @click="verDocumentosDeRegistro(s)"><FileText class="h-4 w-4" /></Button><Button v-if="canEdit" variant="ghost" size="icon" class="h-8 w-8" title="Editar enfermera/o" @click="openStaffModal('nurse', s)"><Pencil class="h-4 w-4" /></Button><Button v-if="canDelete" variant="ghost" size="icon" class="h-8 w-8 text-destructive" title="Eliminar enfermera/o" @click="deleteCatalog('nurses', s)"><Trash2 class="h-4 w-4" /></Button></TableCell>
                </TableRow>
                <TableRow v-if="!filteredNurses.length"><TableCell colspan="7" class="py-6 text-center text-sm text-muted-foreground">No hay enfermería registrada.</TableCell></TableRow>
              </TableBody>
            </Table>
          </Card>
        </TabsContent>

      </Tabs>
    </div>

    <!-- DIÁLOGO: SERVICIO -->
    <Dialog
      v-model:open="serviceModal"
      variant="modal"
      :title="serviceForm.id ? 'Editar Servicio' : 'Nuevo Servicio'"
      content-class="max-w-2xl"
      :confirm-close="serviceFormDirty"
    >
      <template #default="{ close }">
        <div class="flex max-h-[92vh] flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">
              {{ serviceForm.id ? 'Editar Servicio' : 'Nuevo Servicio' }}
            </h2>
            <p class="mt-1 text-sm text-muted-foreground">Datos del procedimiento y tarifario por convenio.</p>
          </div>

          <div class="flex-1 overflow-y-auto px-6 py-5">
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
              <div class="space-y-1.5 sm:col-span-2">
                <Label>Nombre del procedimiento</Label>
                <Input v-model="serviceForm.name" />
              </div>
              <div class="space-y-1.5">
                <Label>Modalidad</Label>
                <Select v-model="serviceForm.modality_id">
                  <option v-for="m in modalities" :key="m.id" :value="m.id">{{ m.name }}</option>
                </Select>
              </div>

              <label class="flex items-center gap-2 sm:col-span-3">
                <input
                  v-model="serviceForm.is_interpretable"
                  type="checkbox"
                  class="h-4 w-4 rounded border-border text-primary focus-visible:ring-2 focus-visible:ring-ring"
                />
                <span class="text-sm text-foreground">¿Requiere nota / reporte?</span>
              </label>
              <!-- M1: a qué agenda va. El servidor lo hace valer en las dos. -->
              <label class="flex items-start gap-2 sm:col-span-3">
                <input
                  v-model="serviceForm.is_qx"
                  type="checkbox"
                  class="mt-0.5 h-4 w-4 rounded border-border text-primary focus-visible:ring-2 focus-visible:ring-ring"
                />
                <span class="text-sm text-foreground">
                  Es QX (se programa en quirófano)
                  <span class="mt-0.5 block text-xs text-muted-foreground">
                    Marcado: solo aparece en <strong>AgendaQX</strong>. Sin marcar: solo en la
                    <strong>Consulta Externa</strong>. La agenda equivocada lo rechaza en el servidor.
                  </span>
                </span>
              </label>
              <!-- M6: % de puntos POR SERVICIO (Tarjeta Cliente Frecuente). -->
              <div class="space-y-1.5 sm:col-span-3">
                <Label>Puntos % (Tarjeta Cliente Frecuente)</Label>
                <div class="relative max-w-[180px]">
                  <Input
                    v-model.number="serviceForm.points_percent"
                    type="number" step="0.1" min="0" max="100"
                    class="pr-7 font-mono tabular-nums"
                  />
                  <span class="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 text-sm text-muted-foreground">%</span>
                </div>
                <p class="text-xs text-muted-foreground">
                  Porcentaje de lo cobrado que el paciente acumula como puntos (1 punto = $1).
                  <strong>0</strong> = este servicio no da puntos; <strong>2</strong> es el estándar.
                  Aplica desde el siguiente cobro y solo para <strong>Público en General</strong>.
                </p>
              </div>

              <!-- Honorarios SUGERIDOS: el punto de partida de la cotización. El médico los
                   ajusta al cotizar sin tocar el catálogo (patrón de otro sistema de la familia). -->
              <div class="space-y-1.5 sm:col-span-3">
                <Label>Honorarios sugeridos (para cotizar, s/IVA)</Label>
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                  <div class="space-y-1">
                    <span class="text-xs text-muted-foreground">Médicos</span>
                    <Input v-model="serviceForm.suggested_doctor_fee" type="number" step="0.01" min="0" class="font-mono tabular-nums" />
                  </div>
                  <div class="space-y-1">
                    <span class="text-xs text-muted-foreground">Anestesiología</span>
                    <Input v-model="serviceForm.suggested_anesthesia_fee" type="number" step="0.01" min="0" class="font-mono tabular-nums" />
                  </div>
                  <!-- 🔴 Comisión: solo administración; no se imprime en la cotización. -->
                  <div v-if="$page.props.auth?.can?.es_admin" class="space-y-1">
                    <span class="text-xs text-muted-foreground">Comisión (oculta al paciente)</span>
                    <Input v-model="serviceForm.suggested_commission" type="number" step="0.01" min="0" class="font-mono tabular-nums" />
                  </div>
                </div>
              </div>

              <label class="flex items-center gap-2 sm:col-span-3">
                <input
                  v-model="serviceForm.active"
                  type="checkbox"
                  class="h-4 w-4 rounded border-border text-primary focus-visible:ring-2 focus-visible:ring-ring"
                />
                <span class="text-sm text-foreground">Servicio activo</span>
              </label>

              <!-- White label clínico por servicio (corta estancia): plantillas como DATOS -->
              <div class="space-y-1.5 sm:col-span-3">
                <Label>Plantilla de consentimiento informado del servicio</Label>
                <textarea v-model="serviceForm.consent_template" rows="4"
                  class="w-full rounded-md border border-border bg-background px-3 py-2 text-sm"
                  placeholder="Riesgos específicos del procedimiento, alternativas y autorización. Se precarga al generar el consentimiento en la estación."></textarea>
              </div>
              <div class="space-y-1.5 sm:col-span-2">
                <Label>Protocolo fotográfico (una vista por línea)</Label>
                <textarea v-model="serviceForm.photo_views_text" rows="3"
                  class="w-full rounded-md border border-border bg-background px-3 py-2 text-sm font-mono"
                  placeholder="Frontal&#10;Oblicua derecha&#10;Lateral izquierda"></textarea>
              </div>
              <div class="space-y-1.5 sm:col-span-1">
                <Label>Plan de seguimiento (día: etiqueta)</Label>
                <textarea v-model="serviceForm.followup_plan_text" rows="3"
                  class="w-full rounded-md border border-border bg-background px-3 py-2 text-sm font-mono"
                  placeholder="1: Llamada 24 h&#10;7: Retiro de puntos&#10;30: Control 1 mes + fotos"></textarea>
              </div>
            </div>

            <div class="mt-6">
              <h3 class="mb-3 text-sm font-semibold text-foreground">Precios por Dependencia / Convenio (s/IVA — el IVA 16% se calcula al cobrar)</h3>
              <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                <div v-for="payer in payers" :key="payer.id" class="space-y-1.5">
                  <Label>{{ payer.name }}</Label>
                  <div class="relative">
                    <span class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-sm text-muted-foreground">$</span>
                    <Input
                      v-model="serviceForm.prices[payer.id]"
                      type="number"
                      step="0.01"
                      class="pl-6 font-mono tabular-nums"
                    />
                  </div>
                </div>
              </div>
            </div>

            <!-- BOM de insumos (paridad CR v1: material necesario + cantidad por servicio) -->
            <div class="mt-6">
              <h3 class="mb-3 text-sm font-semibold text-foreground">Material necesario (insumos que consume este servicio)</h3>
              <div class="grid grid-cols-1 gap-3 sm:grid-cols-12">
                <div class="space-y-1.5 sm:col-span-7">
                  <Label>Insumo / Material</Label>
                  <MaterialPicker v-model="bomDraft.material_id" :materials="materials" />
                </div>
                <div class="space-y-1.5 sm:col-span-3">
                  <Label>Cantidad</Label>
                  <Input v-model.number="bomDraft.quantity" type="number" step="0.01" min="0.01" class="font-mono tabular-nums" />
                </div>
                <div class="flex items-end sm:col-span-2">
                  <Button type="button" variant="secondary" class="w-full" @click="addBomItem">Agregar</Button>
                </div>
              </div>
              <div v-if="serviceForm.materials.length" class="mt-3 space-y-1.5">
                <div
                  v-for="(item, idx) in serviceForm.materials"
                  :key="item.material_id"
                  class="flex items-center justify-between gap-2 rounded-md border border-border bg-muted/40 px-3 py-1.5 text-sm"
                >
                  <span class="text-foreground">{{ materialName(item.material_id) }}</span>
                  <span class="flex items-center gap-3">
                    <span class="font-mono text-xs tabular-nums text-muted-foreground">× {{ item.quantity }}</span>
                    <button type="button" class="rounded p-0.5 text-muted-foreground hover:bg-muted hover:text-rose-600" @click="serviceForm.materials.splice(idx, 1)" aria-label="Quitar">✕</button>
                  </span>
                </div>
              </div>
              <p v-else class="mt-2 text-xs text-muted-foreground">Sin insumos asignados. El tab de insumos del procedimiento se pre-llenará con esta lista.</p>
            </div>

            <!-- MODO DE COBRO (solo administración, solo servicios ya guardados). «Cuenta desglosada»:
                 se cobra lo consumido + cargos hospitalarios y el renglón del servicio va en $0 (el
                 médico cobra sus honorarios aparte). Se guarda en su propio endpoint, con bitácora,
                 y queda marcado como decisión manual: el sembrado ya no lo cambia. -->
            <div v-if="serviceForm.id && $page.props.auth?.can?.es_admin" class="mt-6 rounded-md border border-border p-3">
              <Label>Modo de cobro</Label>
              <div class="mt-1.5 flex flex-wrap items-center gap-2">
                <select :value="serviceBillingMode" class="h-9 rounded-md border border-input bg-background px-3 text-sm"
                        @change="cambiarModoCobro($event.target.value)">
                  <option value="paquete">Paquete (precio de lista)</option>
                  <option value="desglosada">Cuenta desglosada (consumo + cargos hospitalarios)</option>
                </select>
                <span class="text-xs text-muted-foreground">Se aplica a los procedimientos que aún no se cobran.</span>
              </div>
            </div>

            <!-- Plantilla de cargos hospitalarios (uso de sala, monitoreo, hospitalización…) -->
            <div class="mt-6">
              <h3 class="mb-3 text-sm font-semibold text-foreground">Cargos hospitalarios (lo que la cuenta cobra y no es insumo)</h3>
              <div class="grid grid-cols-1 gap-3 sm:grid-cols-12">
                <div class="space-y-1.5 sm:col-span-7">
                  <Label>Cargo</Label>
                  <Select v-model="chargeDraft.hospital_charge_id">
                    <option :value="null">Elige un cargo…</option>
                    <option v-for="c in activeHospitalCharges" :key="c.id" :value="c.id">{{ c.name }} — ${{ formatMoney(c.price) }}</option>
                  </Select>
                </div>
                <div class="space-y-1.5 sm:col-span-3">
                  <Label>Cantidad</Label>
                  <Input v-model.number="chargeDraft.quantity" type="number" step="0.01" min="0.01" class="font-mono tabular-nums" />
                </div>
                <div class="flex items-end sm:col-span-2">
                  <Button type="button" variant="secondary" class="w-full" @click="addChargeItem">Agregar</Button>
                </div>
              </div>
              <div v-if="serviceForm.hospital_charges.length" class="mt-3 space-y-1.5">
                <div
                  v-for="(item, idx) in serviceForm.hospital_charges"
                  :key="item.hospital_charge_id"
                  class="flex items-center justify-between gap-2 rounded-md border border-border bg-muted/40 px-3 py-1.5 text-sm"
                >
                  <span class="text-foreground">{{ hospitalChargeName(item.hospital_charge_id) }}</span>
                  <span class="flex items-center gap-3">
                    <span class="font-mono text-xs tabular-nums text-muted-foreground">× {{ item.quantity }}</span>
                    <button type="button" class="rounded p-0.5 text-muted-foreground hover:bg-muted hover:text-rose-600" @click="serviceForm.hospital_charges.splice(idx, 1)" aria-label="Quitar">✕</button>
                  </span>
                </div>
              </div>
              <p v-else class="mt-2 text-xs text-muted-foreground">Sin cargos en la plantilla de este servicio.</p>
            </div>
          </div>

          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="saveService">
              <Save class="h-4 w-4" />
              Guardar
            </Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO: DEPENDENCIA -->
    <Dialog
      v-model:open="payerModal"
      variant="modal"
      :title="payerForm.id ? 'Editar Dependencia' : 'Nueva Dependencia'"
      content-class="max-w-md"
    >
      <template #default="{ close }">
        <div class="flex flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">
              {{ payerForm.id ? 'Editar Dependencia' : 'Nueva Dependencia' }}
            </h2>
          </div>

          <div class="flex-1 space-y-4 px-6 py-5">
            <div class="space-y-1.5">
              <Label>Nombre de la Institución / Dependencia</Label>
              <Input v-model="payerForm.name" />
            </div>
            <div class="space-y-1.5">
              <Label>Tipo de paciente</Label>
              <Select v-model="payerForm.category">
                <option value="particular">Particular</option>
                <option value="convenio">Convenio</option>
                <option value="aseguradora">Aseguradora</option>
              </Select>
            </div>
            <!-- CONVENIOS (SPEC §3): con quién y de qué tipo. Es otro eje que el de
                 arriba, que clasifica al PACIENTE para la hoja quirúrgica. -->
            <div class="grid gap-3 sm:grid-cols-2">
              <div class="space-y-1.5">
                <Label>Contraparte</Label>
                <Select v-model="payerForm.entity_type">
                  <option v-for="t in payerEntityTypes" :key="t.value" :value="t.value">{{ t.label }}</option>
                </Select>
              </div>
              <div class="space-y-1.5">
                <Label>Tipo de convenio</Label>
                <Select v-model="payerForm.agreement_type">
                  <option value="">Sin capturar</option>
                  <option v-for="t in payerAgreementTypes" :key="t.value" :value="t.value">{{ t.label }}</option>
                </Select>
              </div>
              <div class="space-y-1.5"><Label>Contacto</Label><Input v-model="payerForm.contact_name" /></div>
              <div class="space-y-1.5"><Label>Teléfono</Label><Input v-model="payerForm.phone" /></div>
              <div class="space-y-1.5"><Label>Correo</Label><Input v-model="payerForm.email" type="email" /></div>
              <div class="space-y-1.5"><Label>Inicio del convenio</Label><Input v-model="payerForm.agreement_start" type="date" /></div>
              <div class="space-y-1.5"><Label>Fin del convenio</Label><Input v-model="payerForm.agreement_end" type="date" /></div>
            </div>
            <div class="space-y-1.5"><Label>Notas del convenio</Label><Input v-model="payerForm.notes" /></div>
            <label class="flex items-center gap-2">
              <input
                v-model="payerForm.active"
                type="checkbox"
                class="h-4 w-4 rounded border-border text-primary focus-visible:ring-2 focus-visible:ring-ring"
              />
              <span class="text-sm text-foreground">Institución Activa</span>
            </label>
          </div>

          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="savePayer">
              <Save class="h-4 w-4" />
              Guardar
            </Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO: CATEGORÍA DE PRODUCTO (nivel 1) -->
    <Dialog
      v-model:open="categoryModal"
      variant="modal"
      :title="categoryForm.id ? 'Editar categoría' : 'Nueva categoría'"
      content-class="max-w-md"
    >
      <template #default="{ close }">
        <div class="flex flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">
              {{ categoryForm.id ? 'Editar categoría' : 'Nueva categoría de producto' }}
            </h2>
          </div>

          <div class="flex-1 space-y-4 px-6 py-5">
            <div class="space-y-1.5">
              <Label>Nombre</Label>
              <Input v-model="categoryForm.name" maxlength="60" />
            </div>
            <label class="flex items-start gap-2">
              <input
                v-model="categoryForm.is_medication"
                type="checkbox"
                class="mt-0.5 h-4 w-4 rounded border-border text-primary focus-visible:ring-2 focus-visible:ring-ring"
              />
              <span class="text-sm text-foreground">
                Es medicamento
                <span class="block text-xs text-muted-foreground">
                  Enciende los campos clínicos y la fracción COFEPRIS en Inventarios.
                </span>
              </span>
            </label>
            <label class="flex items-center gap-2">
              <input
                v-model="categoryForm.active"
                type="checkbox"
                class="h-4 w-4 rounded border-border text-primary focus-visible:ring-2 focus-visible:ring-ring"
              />
              <span class="text-sm text-foreground">Categoría activa</span>
            </label>
          </div>

          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="saveCategory">
              <Save class="h-4 w-4" />
              Guardar
            </Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO: TIPO DE TERAPIA DE REHABILITACIÓN (SPEC §3) -->
    <Dialog
      v-model:open="therapyTypeModal"
      variant="modal"
      :title="therapyTypeForm.id ? 'Editar tipo de terapia' : 'Nuevo tipo de terapia'"
      content-class="max-w-md"
    >
      <template #default="{ close }">
        <div class="flex flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">
              {{ therapyTypeForm.id ? 'Editar tipo de terapia' : 'Nuevo tipo de terapia' }}
            </h2>
          </div>

          <div class="flex-1 space-y-4 px-6 py-5">
            <div class="space-y-1.5">
              <Label>Nombre</Label>
              <Input v-model="therapyTypeForm.name" maxlength="80" placeholder="ej. Drenaje linfático manual" />
            </div>
            <div class="space-y-1.5">
              <Label>Para qué es (opcional)</Label>
              <Input v-model="therapyTypeForm.description" maxlength="255" placeholder="ej. Reducción de edema posquirúrgico" />
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5">
                <Label>Duración típica (min)</Label>
                <Input v-model.number="therapyTypeForm.default_minutes" type="number" min="5" max="480" />
              </div>
              <div class="space-y-1.5">
                <Label>Orden en la lista</Label>
                <Input v-model.number="therapyTypeForm.sort" type="number" min="0" max="9999" />
              </div>
            </div>
            <label class="flex items-center gap-2">
              <input
                v-model="therapyTypeForm.active"
                type="checkbox"
                class="h-4 w-4 rounded border-border text-primary focus-visible:ring-2 focus-visible:ring-ring"
              />
              <span class="text-sm text-foreground">Se ofrece al capturar sesiones</span>
            </label>
          </div>

          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="saveTherapyType">
              <Save class="h-4 w-4" />
              Guardar
            </Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO: PATÓLOGO -->
    <Dialog
      v-model:open="pathologistModal"
      variant="modal"
      :title="pathologistForm.id ? 'Editar patólogo' : 'Nuevo patólogo'"
      content-class="max-w-md"
    >
      <template #default="{ close }">
        <div class="flex flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">{{ pathologistForm.id ? 'Editar patólogo' : 'Nuevo patólogo' }}</h2>
          </div>
          <div class="flex-1 space-y-4 px-6 py-5">
            <div class="space-y-1.5">
              <Label>Nombre</Label>
              <Input v-model="pathologistForm.name" maxlength="160" placeholder="ej. Dra. Ana Ejemplo" />
            </div>
            <div class="space-y-1.5">
              <Label>Teléfono (opcional)</Label>
              <Input v-model="pathologistForm.phone" maxlength="40" />
            </div>
            <div class="space-y-1.5">
              <Label>Notas (opcional)</Label>
              <Input v-model="pathologistForm.notes" maxlength="500" placeholder="ej. Trabaja con el equipo de anestesia" />
            </div>
            <label class="flex items-center gap-2">
              <input v-model="pathologistForm.active" type="checkbox" class="h-4 w-4 rounded border-border text-primary focus-visible:ring-2 focus-visible:ring-ring" />
              <span class="text-sm text-foreground">Se sugiere al capturar estudios</span>
            </label>
          </div>
          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="savePathologist"><Save class="h-4 w-4" /> Guardar</Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO: CARGO HOSPITALARIO -->
    <Dialog
      v-model:open="hospitalChargeModal"
      variant="modal"
      :title="hospitalChargeForm.id ? 'Editar cargo hospitalario' : 'Nuevo cargo hospitalario'"
      content-class="max-w-md"
    >
      <template #default="{ close }">
        <div class="flex flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">{{ hospitalChargeForm.id ? 'Editar cargo hospitalario' : 'Nuevo cargo hospitalario' }}</h2>
          </div>
          <div class="flex-1 space-y-4 px-6 py-5">
            <div class="space-y-1.5">
              <Label>Nombre</Label>
              <Input v-model="hospitalChargeForm.name" maxlength="120" placeholder="ej. Uso de sala de quirófano" />
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5">
                <Label>Precio sin IVA</Label>
                <Input v-model="hospitalChargeForm.price" type="number" step="0.01" min="0" class="font-mono tabular-nums" />
              </div>
              <div class="space-y-1.5">
                <Label>IVA (%)</Label>
                <Input v-model="hospitalChargeForm.iva_percent" type="number" step="0.01" min="0" max="100" class="font-mono tabular-nums" />
              </div>
            </div>
            <div class="space-y-1.5">
              <Label>Orden (opcional)</Label>
              <Input v-model="hospitalChargeForm.sort" type="number" min="0" class="font-mono tabular-nums" />
            </div>
            <div class="space-y-1.5">
              <Label>Notas (opcional)</Label>
              <Input v-model="hospitalChargeForm.notes" maxlength="255" />
            </div>
            <label class="flex items-center gap-2">
              <input v-model="hospitalChargeForm.active" type="checkbox" class="h-4 w-4 rounded border-border text-primary focus-visible:ring-2 focus-visible:ring-ring" />
              <span class="text-sm text-foreground">Se ofrece en plantillas y cuentas nuevas</span>
            </label>
          </div>
          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="saveHospitalCharge"><Save class="h-4 w-4" /> Guardar</Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO: SUBCATEGORÍA DE PRODUCTO (nivel 2) -->
    <Dialog
      v-model:open="subcategoryModal"
      variant="modal"
      :title="subcategoryForm.id ? 'Editar subcategoría' : 'Nueva subcategoría'"
      content-class="max-w-md"
    >
      <template #default="{ close }">
        <div class="flex flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">
              {{ subcategoryForm.id ? 'Editar subcategoría' : 'Nueva subcategoría' }}
            </h2>
          </div>

          <div class="flex-1 space-y-4 px-6 py-5">
            <div class="space-y-1.5">
              <Label>Categoría</Label>
              <Select v-model="subcategoryForm.product_category_id">
                <option :value="null">Seleccione…</option>
                <option v-for="c in productCategories" :key="c.id" :value="c.id">{{ c.name }}</option>
              </Select>
            </div>
            <div class="space-y-1.5">
              <Label>Nombre</Label>
              <Input v-model="subcategoryForm.name" maxlength="80" />
            </div>
            <label class="flex items-center gap-2">
              <input
                v-model="subcategoryForm.active"
                type="checkbox"
                class="h-4 w-4 rounded border-border text-primary focus-visible:ring-2 focus-visible:ring-ring"
              />
              <span class="text-sm text-foreground">Subcategoría activa</span>
            </label>
          </div>

          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="saveSubcategory">
              <Save class="h-4 w-4" />
              Guardar
            </Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO: UNIDAD -->
    <Dialog
      v-model:open="branchModal"
      variant="modal"
      :title="branchForm.id ? 'Editar Unidad' : 'Nueva Unidad'"
      content-class="max-w-md"
    >
      <template #default="{ close }">
        <div class="flex flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">
              {{ branchForm.id ? 'Editar Unidad' : 'Nueva Unidad' }}
            </h2>
          </div>

          <div class="flex-1 space-y-4 px-6 py-5">
            <div class="space-y-1.5">
              <Label>Nombre de la unidad</Label>
              <Input v-model="branchForm.name" placeholder="ej. Unidad Centro / Departamento Pediátrico" />
            </div>
            <div class="space-y-1.5">
              <Label>Dirección (opcional)</Label>
              <Input v-model="branchForm.address" placeholder="Calle, número, colonia…" />
            </div>
          </div>

          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="saveBranch">
              <Save class="h-4 w-4" />
              Guardar
            </Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO: MODALIDAD / DEPARTAMENTO -->
    <Dialog
      v-model:open="modalityModal"
      variant="modal"
      :title="modalityForm.id ? 'Editar Modalidad' : 'Nueva Modalidad'"
      content-class="max-w-md"
    >
      <template #default="{ close }">
        <div class="flex flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">
              {{ modalityForm.id ? 'Editar Modalidad / Departamento' : 'Nueva Modalidad / Departamento' }}
            </h2>
            <p class="mt-1 text-sm text-muted-foreground">Define un departamento y sus procedimientos (p. ej. Cirugía).</p>
          </div>

          <div class="flex-1 space-y-4 px-6 py-5">
            <div class="space-y-1.5">
              <Label>Nombre</Label>
              <Input v-model="modalityForm.name" placeholder="ej. Cirugía" />
            </div>
            <div class="space-y-1.5">
              <Label>Código</Label>
              <Input v-model="modalityForm.code" placeholder="ej. QX" class="uppercase" />
            </div>
            <label class="flex items-center gap-2">
              <input
                v-model="modalityForm.active"
                type="checkbox"
                class="h-4 w-4 rounded border-border text-primary focus-visible:ring-2 focus-visible:ring-ring"
              />
              <span class="text-sm text-foreground">Activa (visible en capturas nuevas)</span>
            </label>
          </div>

          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="saveModality">
              <Save class="h-4 w-4" />
              Guardar
            </Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO: EQUIPO / SALA -->
    <Dialog
      v-model:open="equipmentModal"
      variant="modal"
      :title="equipmentForm.id ? 'Editar Equipo / Sala' : 'Nuevo Equipo / Sala'"
      content-class="max-w-md"
    >
      <template #default="{ close }">
        <div class="flex flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">
              {{ equipmentForm.id ? 'Editar Equipo / Sala' : 'Nuevo Equipo / Sala' }}
            </h2>
          </div>

          <div class="flex-1 space-y-4 px-6 py-5">
            <div class="space-y-1.5">
              <Label>Nombre del equipo o sala</Label>
              <Input v-model="equipmentForm.name" placeholder="ej. Quirófano 2 / Sala de recuperación" />
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5">
                <Label>Código (opcional)</Label>
                <Input v-model="equipmentForm.code" placeholder="ej. QX-02" />
              </div>
              <div class="space-y-1.5">
                <Label>Capacidad simultánea</Label>
                <Input v-model.number="equipmentForm.capacity" type="number" min="1" />
              </div>
            </div>
            <div class="space-y-1.5">
              <Label>Unidad</Label>
              <Select v-model="equipmentForm.branch_id">
                <option :value="null">— Selecciona —</option>
                <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
              </Select>
            </div>
            <div class="space-y-1.5">
              <Label>Modalidad (opcional)</Label>
              <Select v-model="equipmentForm.modality_id">
                <option :value="null">— Sin modalidad —</option>
                <option v-for="m in modalities" :key="m.id" :value="m.id">{{ m.name }}</option>
              </Select>
            </div>
            <label class="flex items-center gap-2">
              <input
                v-model="equipmentForm.active"
                type="checkbox"
                class="h-4 w-4 rounded border-border text-primary focus-visible:ring-2 focus-visible:ring-ring"
              />
              <span class="text-sm text-foreground">Equipo activo (aparece en la agenda)</span>
            </label>
            <!-- Biomédica (19-oct): dónde está y si es de primera necesidad. Si un equipo de primera
                 necesidad queda FUERA DE SERVICIO en la bitácora biomédica, su quirófano se bloquea. -->
            <div class="space-y-3 rounded-md border border-border bg-muted/20 p-3">
              <div class="grid grid-cols-2 gap-3">
                <div class="space-y-1.5">
                  <Label>Quirófano donde está</Label>
                  <Select v-model="equipmentForm.operating_room_id">
                    <option :value="null">— Ninguno —</option>
                    <option v-for="r in operatingRooms" :key="r.id" :value="r.id">{{ r.name }}</option>
                  </Select>
                </div>
                <div class="space-y-1.5">
                  <Label>N.º de serie</Label>
                  <Input v-model="equipmentForm.serial_number" maxlength="80" />
                </div>
              </div>
              <label class="flex items-start gap-2">
                <input v-model="equipmentForm.critical_for_or" type="checkbox" class="mt-0.5 h-4 w-4" :disabled="!equipmentForm.operating_room_id" />
                <span class="text-sm text-foreground">
                  Primera necesidad para el quirófano
                  <span class="block text-xs text-muted-foreground">Si queda fuera de servicio, el quirófano no admite cirugías (ej. máquina de anestesia, electrocauterio). Una torre de endoscopia normalmente NO.</span>
                </span>
              </label>
            </div>
          </div>

          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="saveEquipment">
              <Save class="h-4 w-4" />
              Guardar
            </Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO: QUIRÓFANO -->
    <Dialog
      v-model:open="roomModal"
      variant="modal"
      :title="(roomForm.id ? 'Editar ' : 'Nuevo ') + roomKindLabel"
      content-class="max-w-md"
    >
      <template #default="{ close }">
        <div class="flex flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">
              {{ (roomForm.id ? 'Editar ' : 'Nuevo ') + roomKindLabel }}
            </h2>
          </div>

          <div class="flex-1 space-y-4 px-6 py-5">
            <div class="space-y-1.5">
              <Label>Nombre del {{ roomKindLabel.toLowerCase() }}</Label>
              <Input v-model="roomForm.name" :placeholder="roomKind === 'consultorio' ? 'ej. Consultorio 3' : 'ej. Quirófano 1'" />
              <p v-if="errors?.name" class="text-xs text-rose-600">{{ Array.isArray(errors.name) ? errors.name[0] : errors.name }}</p>
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5">
                <Label>Código (opcional)</Label>
                <Input v-model="roomForm.code" placeholder="ej. QX-1" />
              </div>
              <div class="space-y-1.5">
                <Label>Orden</Label>
                <Input v-model.number="roomForm.sort_order" type="number" min="0" />
              </div>
            </div>
            <div class="space-y-1.5">
              <Label>Unidad</Label>
              <Select v-model="roomForm.branch_id">
                <option :value="null">— Selecciona —</option>
                <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
              </Select>
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5">
                <Label>Color (calendario)</Label>
                <input v-model="roomForm.color" type="color" class="h-9 w-full cursor-pointer rounded-md border border-border bg-transparent" />
              </div>
              <div class="flex items-end">
                <label class="flex items-center gap-2 pb-2">
                  <input
                    v-model="roomForm.active"
                    type="checkbox"
                    class="h-4 w-4 rounded border-border text-primary focus-visible:ring-2 focus-visible:ring-ring"
                  />
                  <span class="text-sm text-foreground">Activo (aparece en {{ roomKind === 'consultorio' ? 'Agendas' : 'AgendaQX' }})</span>
                </label>
              </div>
            </div>
            <div class="space-y-1.5">
              <Label>Notas (opcional)</Label>
              <Input v-model="roomForm.notes" placeholder="ej. Equipado para cirugía mayor / arco en C" />
            </div>
          </div>

          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="saveRoom">
              <Save class="h-4 w-4" />
              Guardar
            </Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO: PERSONAL QUIRÚRGICO (compartido por los 3 catálogos) -->
    <Dialog v-model:open="staffModal" variant="modal" :title="staffForm.id ? 'Editar' : 'Nuevo'" content-class="max-w-md">
      <template #default="{ close }">
        <div class="flex flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">{{ staffForm.id ? 'Editar' : 'Nuevo' }} {{ staffTypeLabel(staffForm.type) }}</h2>
          </div>
          <div class="flex-1 space-y-4 px-6 py-5">
            <div class="space-y-1.5">
              <Label>Vincular a usuario del sistema (opcional)</Label>
              <Select v-model="staffForm.user_id" @update:modelValue="onStaffUserLink">
                <option :value="null">— No vinculado (personal externo) —</option>
                <option v-for="u in users" :key="u.id" :value="u.id">{{ u.name }}</option>
              </Select>
              <p class="text-[11px] text-muted-foreground">Si la persona ya tiene cuenta de usuario en el sistema, vincúlala para no capturar dos veces.</p>
            </div>
            <div class="space-y-1.5">
              <Label>Nombre completo</Label>
              <Input v-model="staffForm.name" placeholder="ej. Dr. Juan Pérez García" />
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5">
                <Label>Cédula profesional</Label>
                <Input v-model="staffForm.professional_id" placeholder="ej. 1234567" />
              </div>
              <div class="space-y-1.5">
                <Label>Especialidad</Label>
                <Input v-model="staffForm.specialty" :placeholder="staffForm.type === 'nurse' ? 'Instrumentista / Circulante' : 'ej. Cirugía general'" />
              </div>
            </div>
            <div class="space-y-1.5">
              <Label>Unidad (opcional)</Label>
              <Select v-model="staffForm.branch_id">
                <option :value="null">— Todas las unidades —</option>
                <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
              </Select>
            </div>
            <label class="flex items-center gap-2">
              <input v-model="staffForm.active" type="checkbox" class="h-4 w-4 rounded border-border text-primary focus-visible:ring-2 focus-visible:ring-ring" />
              <span class="text-sm text-foreground">Activo (aparece en los selects de AgendaQX)</span>
            </label>

            <!-- Firma autógrafa (PNG) — se empalma en los impresos (nota Qx / anestesia) -->
            <div class="space-y-1.5 rounded-lg border border-border bg-muted/40 p-3">
              <Label>Firma autógrafa (PNG)</Label>
              <div v-if="staffForm.id && editingStaffHasSignature" class="mb-1.5 flex items-center gap-2">
                <img :src="staffSignatureUrl(staffForm.type, staffForm.id)" alt="Firma" class="h-12 w-auto rounded border border-border bg-white object-contain p-1" />
                <span class="text-[11px] text-muted-foreground">Firma cargada · subir otra la reemplaza.</span>
              </div>
              <input type="file" accept="image/png,image/jpeg" @change="onStaffSignature"
                class="block w-full text-sm text-muted-foreground file:mr-3 file:rounded-md file:border-0 file:bg-primary file:px-3 file:py-2 file:text-sm file:font-medium file:text-white hover:file:opacity-90" />
              <p class="text-[11px] text-muted-foreground">Sube un <strong>PNG con fondo transparente</strong> para que se empalme limpio sobre la línea de firma al imprimir. La firma de certificado digital se configurará después.</p>
            </div>
          </div>
          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="saveStaff"><Save class="h-4 w-4" /> Guardar</Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO: MÉDICO TRATANTE -->
    <Dialog v-model:open="doctorModal" variant="modal" :title="doctorForm.id ? 'Editar' : 'Nuevo'" content-class="max-w-md">
      <template #default="{ close }">
        <div class="flex max-h-[85vh] flex-col">
          <div class="border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">{{ doctorForm.id ? 'Editar' : 'Nuevo' }} médico tratante</h2>
          </div>
          <div class="flex-1 space-y-4 overflow-y-auto px-6 py-4">
            <div class="space-y-1.5"><Label>Nombre completo</Label><Input v-model="doctorForm.name" placeholder="ej. Dr. Juan Pérez García" /></div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5"><Label>Cédula profesional</Label><Input v-model="doctorForm.professional_id" placeholder="ej. 1234567" /></div>
              <div class="space-y-1.5"><Label>Especialidad</Label><Input v-model="doctorForm.specialty" placeholder="ej. Cirugía plástica" /></div>
            </div>
            <label class="flex items-center gap-2">
              <input v-model="doctorForm.active" type="checkbox" class="h-4 w-4 rounded border-border text-primary focus-visible:ring-2 focus-visible:ring-ring" />
              <span class="text-sm text-foreground">Activo</span>
            </label>
            <div class="space-y-1.5 rounded-lg border border-border bg-muted/40 p-3">
              <Label>Firma autógrafa (PNG)</Label>
              <div v-if="doctorForm.id && editingDoctorHasSignature" class="mb-1.5 flex items-center gap-2">
                <img :src="`/catalogs/doctors/${doctorForm.id}/signature`" alt="Firma" class="h-12 w-auto rounded border border-border bg-white object-contain p-1" />
                <span class="text-[11px] text-muted-foreground">Firma cargada · subir otra la reemplaza.</span>
              </div>
              <input type="file" accept="image/png,image/jpeg" @change="onDoctorSignature"
                class="block w-full text-sm text-muted-foreground file:mr-3 file:rounded-md file:border-0 file:bg-primary file:px-3 file:py-2 file:text-sm file:font-medium file:text-white hover:file:opacity-90" />
              <p class="text-[11px] text-muted-foreground">PNG con fondo transparente para empalmar en impresos.</p>
            </div>
          </div>
          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="saveDoctor"><Save class="h-4 w-4" /> Guardar</Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO: USUARIO -->
    <Dialog
      v-model:open="userModal"
      variant="modal"
      :title="userForm.id ? 'Editar Usuario' : 'Nuevo Usuario'"
      content-class="max-w-xl"
    >
      <template #default="{ close }">
        <div class="flex max-h-[92vh] flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">
              {{ userForm.id ? 'Editar Usuario' : 'Nuevo Usuario' }}
            </h2>
          </div>

          <div class="flex-1 overflow-y-auto px-6 py-5">
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <div class="space-y-1.5 sm:col-span-2">
                <Label>Nombre Completo</Label>
                <Input v-model="userForm.name" />
              </div>
              <div class="space-y-1.5">
                <Label>Correo Electrónico</Label>
                <Input v-model="userForm.email" type="email" />
              </div>
              <div class="space-y-1.5">
                <Label>Contraseña</Label>
                <Input
                  v-model="userForm.password"
                  type="password"
                  :placeholder="userForm.id ? 'Dejar en blanco para conservar' : 'Mínimo 6 caracteres'"
                />
              </div>
              <div class="space-y-1.5">
                <Label>Rol del Sistema</Label>
                <Select v-model="userForm.role">
                  <option v-for="r in roles" :key="r.value" :value="r.value">{{ r.label }}</option>
                </Select>
              </div>
              <div class="space-y-1.5">
                <Label>Unidad</Label>
                <Select v-model="userForm.branch_id">
                  <option :value="null">Todas</option>
                  <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
                </Select>
              </div>

              <div class="space-y-1.5">
                <Label>Cédula Profesional</Label>
                <Input
                  v-model="userForm.professional_id"
                  placeholder="Solo médicos que firman reportes"
                />
                <p class="text-xs text-muted-foreground">Se imprime bajo la firma en el PDF de resultados.</p>
              </div>
              <div class="space-y-1.5">
                <Label>Firma Digitalizada</Label>
                <input
                  type="file"
                  accept="image/png,image/jpeg"
                  class="block w-full text-sm text-muted-foreground file:mr-3 file:rounded-md file:border file:border-border file:bg-muted file:px-3 file:py-1.5 file:text-sm file:font-medium file:text-foreground hover:file:bg-muted/70"
                  @change="onSignatureSelected"
                />
                <p class="text-xs text-muted-foreground">
                  PNG o JPG, máx. 2 MB.
                  <span v-if="userForm.id && editingUserHasSignature">Ya hay una firma cargada; subir otra la reemplaza.</span>
                </p>
              </div>

              <label class="flex items-center gap-2">
                <input
                  v-model="userForm.show_kpis"
                  type="checkbox"
                  class="h-4 w-4 rounded border-border text-primary focus-visible:ring-2 focus-visible:ring-ring"
                />
                <span class="text-sm text-foreground">Recibe KPIs de Inicio</span>
              </label>
              <label class="flex items-center gap-2">
                <input
                  v-model="userForm.active"
                  type="checkbox"
                  class="h-4 w-4 rounded border-border text-primary focus-visible:ring-2 focus-visible:ring-ring"
                />
                <span class="text-sm text-foreground">Usuario Activo</span>
              </label>
            </div>
          </div>

          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="saveUser">
              <Save class="h-4 w-4" />
              Guardar
            </Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO: PIN DE SEGURIDAD -->
    <Dialog
      v-model:open="pinModal"
      variant="modal"
      title="Actualizar PIN de Seguridad"
      content-class="max-w-sm"
    >
      <template #default="{ close }">
        <div class="flex flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">Actualizar PIN de Seguridad</h2>
            <p class="mt-1 text-sm text-muted-foreground">
              Código único de 4 dígitos para autorizaciones de cobro en recepción.
            </p>
          </div>

          <div class="flex-1 px-6 py-5">
            <div class="space-y-1.5">
              <Label>Código PIN</Label>
              <Input
                v-model="pinForm.pin"
                maxlength="4"
                inputmode="numeric"
                class="text-center font-mono text-xl font-semibold tracking-[0.4em] tabular-nums"
              />
            </div>
          </div>

          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="savePin">
              <Save class="h-4 w-4" />
              Guardar PIN
            </Button>
          </div>
        </div>
      </template>
    </Dialog>
  </AppLayout>
</template>

<script>
import { router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import {
  Stethoscope, Handshake, MonitorSpeaker, Building2, Users, Search, Plus, UserPlus, Pencil, Save, Scissors, Syringe, HeartPulse,
  ChevronDown, ChevronRight, CheckCircle2, MinusCircle, AlertTriangle, Trash2,
  Eye, EyeOff, KeyRound, Layers, Boxes, Microscope, ReceiptText, DoorOpen, FileText,
} from 'lucide-vue-next';
import { Card } from '@/Components/ui/card';
import MaterialPicker from '@/Components/MaterialPicker.vue';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Table, TableHeader, TableBody, TableRow, TableHead, TableCell } from '@/Components/ui/table';
import { Dialog } from '@/Components/ui/dialog';
import { Tabs, TabsList, TabsTrigger, TabsContent } from '@/Components/ui/tabs';

export default {
  components: { MaterialPicker,
    AppLayout,
    Stethoscope, Handshake, MonitorSpeaker, Building2, Users, Search, Plus, UserPlus, Pencil, Save, Scissors, Syringe, HeartPulse,
    ChevronDown, ChevronRight, CheckCircle2, MinusCircle, AlertTriangle, Trash2,
    Eye, EyeOff, KeyRound, Microscope, ReceiptText, DoorOpen, FileText,
    Card, Button, Badge, Input, Label, Select,
    Table, TableHeader, TableBody, TableRow, TableHead, TableCell,
    Dialog, Tabs, TabsList, TabsTrigger, TabsContent, Layers, Boxes,
  },
  props: {
    studyTypes: Array,
    payers: Array,
    // Catálogos de CONVENIOS (SPEC §3): contraparte y tipo de convenio. Declarados aquí
    // —y no dados por hecho— por la misma razón que therapyTypes: una prop que el
    // servidor manda y el componente no declara es una pantalla rota con backend sano.
    payerEntityTypes: { type: Array, default: () => [] },
    payerAgreementTypes: { type: Array, default: () => [] },
    productCategories: { type: Array, default: () => [] },
    // Tipos de terapia de rehabilitación (SPEC §3). Declarado aquí a propósito: una prop que
    // el servidor manda y el componente no declara es exactamente el defecto que dejó
    // Inventarios con la pantalla rota mientras el backend respondía perfecto.
    therapyTypes: { type: Array, default: () => [] },
    pathologists: { type: Array, default: () => [] },
    hospitalCharges: { type: Array, default: () => [] },
    materials: Array,
    users: Array,
    modalities: Array,
    branches: Array,
    equipment: Array,
    operatingRooms: { type: Array, default: () => [] },
    consultingRooms: { type: Array, default: () => [] },
    consultingRoomsMax: { type: Number, default: 10 },
    errors: { type: Object, default: () => ({}) },
    doctors: { type: Array, default: () => [] },
    surgeons: { type: Array, default: () => [] },
    anesthesiologists: { type: Array, default: () => [] },
    nurses: { type: Array, default: () => [] },
    quirofanoEnabled: { type: Boolean, default: false },
    pricesMap: Object,
    roles: Array,
    successMessage: String,
    errorMessage: String,
    initialTab: {
      type: String,
      default: 'services'
    }
  },
  data() {
    return {
      activeTab: this.initialTab || 'services',
      avisoVisible: true,
      searchService: '',
      searchPayer: '',
      searchBranch: '',
      searchEquipment: '',
      searchRoom: '',
      searchStaff: '',
      searchDoctor: '',
      doctorModal: false,
      editingDoctorHasSignature: false,
      doctorForm: { id: null, name: '', professional_id: '', specialty: '', active: true, signature: null },
      staffModal: false,
      staffForm: {
        id: null, type: 'surgeon', name: '', professional_id: '', specialty: '',
        branch_id: null, user_id: null, active: true,
      },
      searchUser: '',
      expandedServices: {},

      // Modals
      serviceModal: false,
      payerModal: false,
      categoryModal: false,
      subcategoryModal: false,
      categoryForm: { id: null, name: '', is_medication: false, active: true },
      subcategoryForm: { id: null, product_category_id: null, name: '', active: true },
      therapyTypeModal: false,
      pathologistModal: false,
      pathologistForm: { id: null, name: '', phone: '', notes: '', active: true },
      hospitalChargeModal: false,
      hospitalChargeForm: { id: null, name: '', price: 0, iva_percent: 16, notes: '', sort: 0, active: true },
      therapyTypeForm: { id: null, name: '', description: '', default_minutes: 45, sort: 0, active: true },
      branchModal: false,
      equipmentModal: false,
      roomModal: false,
      userModal: false,
      pinModal: false,
      modalityModal: false,
      modalityForm: { id: null, name: '', code: '', active: true },
      roomKind: 'qx', // 'qx' | 'consultorio' — el mismo diálogo da de alta quirófanos y consultorios
      roomForm: {
        id: null,
        branch_id: null,
        name: '',
        code: '',
        color: '',
        sort_order: 0,
        active: true,
        notes: '',
      },

      // Forms
      serviceForm: {
        id: null,
        name: '',
        modality_id: null,
        is_interpretable: true,
        is_qx: false, // M1: a qué agenda va (quirófano vs consultorio)
        points_percent: 2, // M6: % de la Tarjeta Cliente Frecuente (catálogo, no código)
        suggested_doctor_fee: 0,
        suggested_anesthesia_fee: 0,
        suggested_commission: 0,
        active: true,
        prices: {},
        materials: [], // BOM: [{material_id, quantity}]
        hospital_charges: [], // plantilla: [{hospital_charge_id, quantity}]
        consent_template: '',
        photo_views_text: '',
        followup_plan_text: '',
      },
      bomDraft: { material_id: null, quantity: 1 },
      chargeDraft: { hospital_charge_id: null, quantity: 1 },
      payerForm: {
        id: null,
        name: '',
        active: true,
        category: 'convenio',
        // Convenios (SPEC §3): con quién y de qué tipo.
        entity_type: 'otro',
        agreement_type: '',
        contact_name: '',
        phone: '',
        email: '',
        agreement_start: '',
        agreement_end: '',
        notes: '',
      },
      equipmentForm: {
        id: null,
        name: '',
        code: '',
        modality_id: null,
        branch_id: null,
        capacity: 1,
        active: true,
        operating_room_id: null,
        critical_for_or: false,
        serial_number: '',
      },
      branchForm: {
        id: null,
        name: '',
        address: ''
      },
      userForm: {
        id: null,
        name: '',
        email: '',
        password: '',
        role: null,
        branch_id: null,
        show_kpis: true,
        active: true,
        // Cédula profesional y firma autógrafa del médico (PDF de resultados)
        professional_id: '',
        signature: null
      },
      editingUserHasSignature: false,
      editingStaffHasSignature: false,
      pinForm: {
        user_id: null,
        pin: ''
      }
    };
  },
  computed: {
    roomKindLabel() {
      return this.roomKind === 'consultorio' ? 'Consultorio' : 'Quirófano';
    },
    consultingRoomsVigentes() {
      return (this.consultingRooms || []).filter(r => !r.retired_at).length;
    },
    // Modo de cobro vigente del servicio abierto en el modal (sale del catálogo, no del form).
    serviceBillingMode() {
      const st = (this.studyTypes || []).find((t) => t.id === this.serviceForm.id);
      return st?.billing_mode || 'paquete';
    },
    // Cargos que se pueden poner en una plantilla nueva (lo dado de baja no se ofrece).
    activeHospitalCharges() {
      return (this.hospitalCharges || []).filter(c => c.active && !c.retired_at);
    },
    // ¿El formulario de servicio tiene captura sin guardar? Se usa para pedir confirmación
    // antes de cerrar con Escape o clic fuera (antes se perdía todo sin aviso).
    serviceFormDirty() {
      if (!this.serviceModal) return false;
      const f = this.serviceForm || {};
      const conPrecio = Object.values(f.prices || {}).some((v) => `${v ?? ''}`.trim() !== '');
      return !!(
        `${f.name ?? ''}`.trim()
        || `${f.consent_template ?? ''}`.trim()
        || `${f.photo_views ?? ''}`.trim()
        || `${f.followup_plan ?? ''}`.trim()
        || (f.materials || []).length
        || (f.hospital_charges || []).length
        || conPrecio
      );
    },
    // Capacidades por vista (Configuración → Usuarios y permisos). El backend bloquea con cap:.
    caps() {
      return this.$page.props.auth?.caps?.['menu.catalogos'] ?? {};
    },
    canCreate() {
      return this.caps.crear !== false;
    },
    canEdit() {
      return this.caps.editar !== false;
    },
    canDelete() {
      return this.caps.eliminar !== false;
    },
    filteredServices() {
      if (!this.searchService) return this.studyTypes;
      const term = this.searchService.toLowerCase();
      return this.studyTypes.filter(s =>
        s.name.toLowerCase().includes(term) ||
        s.modality?.name.toLowerCase().includes(term)
      );
    },
    filteredPayers() {
      if (!this.searchPayer) return this.payers;
      const term = this.searchPayer.toLowerCase();
      return this.payers.filter(p => p.name.toLowerCase().includes(term));
    },
    filteredBranches() {
      if (!this.searchBranch) return this.branches;
      const term = this.searchBranch.toLowerCase();
      return this.branches.filter(b =>
        b.name.toLowerCase().includes(term) ||
        (b.address || '').toLowerCase().includes(term)
      );
    },
    filteredEquipment() {
      if (!this.searchEquipment) return this.equipment;
      const term = this.searchEquipment.toLowerCase();
      return this.equipment.filter(e =>
        e.name.toLowerCase().includes(term) ||
        (e.code || '').toLowerCase().includes(term) ||
        (e.branch?.name || '').toLowerCase().includes(term) ||
        (e.modality?.name || '').toLowerCase().includes(term)
      );
    },
    filteredRooms() {
      if (!this.searchRoom) return this.operatingRooms;
      const term = this.searchRoom.toLowerCase();
      return this.operatingRooms.filter(r =>
        r.name.toLowerCase().includes(term) ||
        (r.code || '').toLowerCase().includes(term) ||
        (r.branch?.name || '').toLowerCase().includes(term)
      );
    },
    filteredDoctors() {
      if (!this.searchDoctor) return this.doctors;
      const term = this.searchDoctor.toLowerCase();
      return this.doctors.filter((d) =>
        (d.name || '').toLowerCase().includes(term) ||
        (d.professional_id || '').toLowerCase().includes(term) ||
        (d.specialty || '').toLowerCase().includes(term)
      );
    },
    filteredSurgeons() { return this.filterStaffList(this.surgeons); },
    filteredAnesthesiologists() { return this.filterStaffList(this.anesthesiologists); },
    filteredNurses() { return this.filterStaffList(this.nurses); },
    filteredUsers() {
      if (!this.searchUser) return this.users;
      const term = this.searchUser.toLowerCase();
      return this.users.filter(u =>
        u.name.toLowerCase().includes(term) ||
        u.email.toLowerCase().includes(term)
      );
    }
  },
  watch: {
    // El aviso pertenece a la pestaña donde se guardó, no a la pantalla.
    activeTab() { this.avisoVisible = false; },
  },

  methods: {
    // Los documentos de una enfermera/o registrada por /registro viven en su solicitud (05-nov).
    verDocumentosDeRegistro(s) {
      router.get(`/medicos/solicitudes/${s.credential_request_id}`);
    },
    // La vigencia del convenio salía como «Hasta 2027-08-31T06:00:00.000000Z»: el
    // timestamp crudo del servidor, interpolado tal cual en la columna.
    soloFecha(v) {
      if (!v) return '';
      const d = new Date(v);
      return Number.isNaN(d.getTime()) ? String(v).slice(0, 10) : d.toLocaleDateString('es-MX');
    },
    formatMoney(val) {
      return parseFloat(val || 0).toLocaleString('es-MX', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2
      });
    },
    user_role_label(roleVal) {
      const match = this.roles.find(r => r.value === parseInt(roleVal));
      return match ? match.label : 'Rol ' + roleVal;
    },
    toggleService(serviceId) {
      this.expandedServices[serviceId] = !this.expandedServices[serviceId];
    },
    // Precio "General" mostrado en la columna principal: usa la dependencia
    // marcada como pública/general si existe, si no el primer precio disponible.
    generalPrice(serviceId) {
      const prices = this.pricesMap[serviceId];
      if (!prices) return 0;
      // Buscar una dependencia tipo "Público / General"
      const generalPayer = this.payers.find(p => /p[uú]blico|general/i.test(p.name));
      if (generalPayer && prices[generalPayer.id] != null) {
        return prices[generalPayer.id];
      }
      const firstValue = Object.values(prices).find(v => v != null);
      return firstValue ?? 0;
    },
    // M6 · % de puntos del servicio (Tarjeta Cliente Frecuente). El default 2 cubre a
    // los servicios sembrados antes de que existiera la columna.
    pointsPercent(service) {
      const v = service?.points_percent;
      return v == null || v === '' ? 2 : Number(v);
    },
    // Lista de precios por convenio para un servicio: [{ payerId, payerName, price }]
    payerPrices(serviceId) {
      const prices = this.pricesMap[serviceId];
      if (!prices) return [];
      return this.payers
        .filter(p => prices[p.id] != null)
        .map(p => ({ payerId: p.id, payerName: p.name, price: prices[p.id] }));
    },
    logout() {
      router.post('/logout');
    },

    // Services methods
    openServiceModal(service = null) {
      if (service) {
        this.serviceForm.id = service.id;
        this.serviceForm.name = service.name;
        this.serviceForm.modality_id = service.modality_id;
        this.serviceForm.is_interpretable = !!service.is_interpretable;
        this.serviceForm.is_qx = !!service.is_qx;
        this.serviceForm.points_percent = this.pointsPercent(service);
        this.serviceForm.suggested_doctor_fee = Number(service.suggested_doctor_fee ?? 0);
        this.serviceForm.suggested_anesthesia_fee = Number(service.suggested_anesthesia_fee ?? 0);
        this.serviceForm.suggested_commission = Number(service.suggested_commission ?? 0);
        this.serviceForm.active = !!service.active;

        // Populate existing prices
        const currentPrices = {};
        this.payers.forEach(p => {
          currentPrices[p.id] = this.pricesMap[service.id]?.[p.id] || '';
        });
        this.serviceForm.prices = currentPrices;
        // BOM existente del servicio (viene eager-loaded con pivot.quantity)
        this.serviceForm.materials = (service.materials || []).map(m => ({
          material_id: m.id,
          quantity: parseFloat(m.pivot?.quantity ?? 1),
        }));
        this.serviceForm.hospital_charges = (service.hospital_charges || []).map(c => ({
          hospital_charge_id: c.id,
          quantity: parseFloat(c.pivot?.quantity ?? 1),
        }));
        this.serviceForm.consent_template = service.consent_template || '';
        this.serviceForm.photo_views_text = (service.photo_views || []).join('\n');
        this.serviceForm.followup_plan_text = (service.followup_plan || []).map(f => `${f.day}: ${f.label}`).join('\n');
      } else {
        this.serviceForm.id = null;
        this.serviceForm.name = '';
        this.serviceForm.modality_id = this.modalities[0]?.id || null;
        this.serviceForm.is_interpretable = true;
        this.serviceForm.is_qx = false; // por defecto, consultorio: lo QX se marca a propósito
        this.serviceForm.points_percent = 2; // el estándar del programa de puntos
        this.serviceForm.suggested_doctor_fee = 0;
        this.serviceForm.suggested_anesthesia_fee = 0;
        this.serviceForm.suggested_commission = 0;
        this.serviceForm.active = true;

        const emptyPrices = {};
        this.payers.forEach(p => { emptyPrices[p.id] = ''; });
        this.serviceForm.prices = emptyPrices;
        this.serviceForm.materials = [];
        this.serviceForm.hospital_charges = [];
        this.serviceForm.consent_template = '';
        this.serviceForm.photo_views_text = '';
        this.serviceForm.followup_plan_text = '';
      }
      this.bomDraft = { material_id: null, quantity: 1 };
      this.chargeDraft = { hospital_charge_id: null, quantity: 1 };
      this.serviceModal = true;
    },
    saveService() {
      // Parseo de plantillas: vistas (una por línea) y plan "día: etiqueta".
      const photoViews = (this.serviceForm.photo_views_text || '').split('\n').map(l => l.trim()).filter(Boolean);
      const followupPlan = (this.serviceForm.followup_plan_text || '').split('\n').map(l => l.trim()).filter(Boolean)
        .map(l => { const m = l.match(/^(\d+)\s*[:|-]\s*(.+)$/); return m ? { day: parseInt(m[1], 10), label: m[2].trim() } : null; })
        .filter(Boolean);
      router.post('/catalogs/services', { ...this.serviceForm, photo_views: photoViews, followup_plan: followupPlan }, {
        onSuccess: () => {
          this.serviceModal = false;
        }
      });
    },
    // BOM de insumos por servicio (paridad CR v1)
    addBomItem() {
      const id = this.bomDraft.material_id;
      const qty = parseFloat(this.bomDraft.quantity) || 0;
      if (!id || qty <= 0) return;
      const existing = this.serviceForm.materials.find(m => m.material_id === id);
      if (existing) existing.quantity = qty;
      else this.serviceForm.materials.push({ material_id: id, quantity: qty });
      this.bomDraft = { material_id: null, quantity: 1 };
    },
    // Plantilla de cargos hospitalarios del servicio.
    addChargeItem() {
      const id = Number(this.chargeDraft.hospital_charge_id);
      const qty = parseFloat(this.chargeDraft.quantity) || 0;
      if (!id || qty <= 0) return;
      const existing = this.serviceForm.hospital_charges.find(c => Number(c.hospital_charge_id) === id);
      if (existing) existing.quantity = qty;
      else this.serviceForm.hospital_charges.push({ hospital_charge_id: id, quantity: qty });
      this.chargeDraft = { hospital_charge_id: null, quantity: 1 };
    },
    hospitalChargeName(id) {
      const key = Number(id);
      return (this.hospitalCharges || []).find(c => Number(c.id) === key)?.name ?? `Cargo #${id}`;
    },
    ivaPercent(rate) {
      return Math.round(Number(rate || 0) * 10000) / 100;
    },
    openHospitalChargeModal(c = null) {
      this.hospitalChargeForm = c
        ? { id: c.id, name: c.name, price: Number(c.price ?? 0), iva_percent: this.ivaPercent(c.iva_rate),
          notes: c.notes ?? '', sort: c.sort ?? 0, active: !!c.active && !c.retired_at }
        : { id: null, name: '', price: 0, iva_percent: 16, notes: '', sort: 0, active: true };
      this.hospitalChargeModal = true;
    },
    saveHospitalCharge() {
      const { iva_percent, ...form } = this.hospitalChargeForm;
      router.post('/catalogs/hospital-charges', {
        ...form,
        price: Number(form.price || 0),
        iva_rate: Math.round(Number(iva_percent || 0) * 100) / 10000,
      }, {
        preserveScroll: true,
        onSuccess: () => { this.hospitalChargeModal = false; },
      });
    },
    materialName(id) {
      // El <select> entrega el id como texto y m.id es número: con === nunca coincidía y
      // se mostraba el fallback "Insumo #2" en vez del nombre mientras se armaba el BOM
      // (beta test 2026-07-24). Se comparan como números.
      const key = Number(id);
      return (this.materials || []).find(m => Number(m.id) === key)?.name ?? `Insumo #${id}`;
    },

    // Payers methods
    openPayerModal(payer = null) {
      if (payer) {
        this.payerForm.id = payer.id;
        this.payerForm.name = payer.name;
        this.payerForm.active = !!payer.active;
        this.payerForm.category = payer.category || 'convenio';
        this.payerForm.entity_type = payer.entity_type || 'otro';
        this.payerForm.agreement_type = payer.agreement_type || '';
        this.payerForm.contact_name = payer.contact_name || '';
        this.payerForm.phone = payer.phone || '';
        this.payerForm.email = payer.email || '';
        this.payerForm.agreement_start = payer.agreement_start || '';
        this.payerForm.agreement_end = payer.agreement_end || '';
        this.payerForm.notes = payer.notes || '';
      } else {
        this.payerForm.id = null;
        this.payerForm.name = '';
        this.payerForm.active = true;
        this.payerForm.category = 'convenio';
        this.payerForm.entity_type = 'otro';
        this.payerForm.agreement_type = '';
        this.payerForm.contact_name = '';
        this.payerForm.phone = '';
        this.payerForm.email = '';
        this.payerForm.agreement_start = '';
        this.payerForm.agreement_end = '';
        this.payerForm.notes = '';
      }
      this.payerModal = true;
    },
    payerCategoryLabel(category) {
      return { particular: 'Particular', convenio: 'Convenio', aseguradora: 'Aseguradora' }[category] || 'Convenio';
    },
    savePayer() {
      router.post('/catalogs/payers', this.payerForm, {
        onSuccess: () => {
          this.payerModal = false;
        }
      });
    },

    // Categorías de producto (dos niveles)
    openCategoryModal(cat = null) {
      this.categoryForm = cat
        ? { id: cat.id, name: cat.name, is_medication: !!cat.is_medication, active: !!cat.active }
        : { id: null, name: '', is_medication: false, active: true };
      this.categoryModal = true;
    },
    saveCategory() {
      router.post('/catalogs/product-categories', this.categoryForm, {
        preserveScroll: true,
        onSuccess: () => { this.categoryModal = false; },
      });
    },
    // La subcategoría cuelga siempre de una categoría: al abrirla desde una
    // tarjeta, esa categoría viene pre-elegida (`cat`) para no pedir dos veces
    // lo que ya se sabe.
    openSubcategoryModal(sub = null, cat = null) {
      this.subcategoryForm = sub
        ? {
            id: sub.id,
            product_category_id: sub.product_category_id ?? cat?.id ?? null,
            name: sub.name,
            active: !!sub.active,
          }
        : { id: null, product_category_id: cat?.id ?? null, name: '', active: true };
      this.subcategoryModal = true;
    },
    saveSubcategory() {
      router.post('/catalogs/product-subcategories', this.subcategoryForm, {
        preserveScroll: true,
        onSuccess: () => { this.subcategoryModal = false; },
      });
    },

    // Tipos de terapia de rehabilitación (SPEC §3): catálogo del cliente, no enum del código.
    openTherapyTypeModal(t = null) {
      this.therapyTypeForm = t
        ? {
            id: t.id,
            name: t.name,
            description: t.description ?? '',
            default_minutes: t.default_minutes ?? 45,
            sort: t.sort ?? 0,
            active: !!t.active,
          }
        : { id: null, name: '', description: '', default_minutes: 45, sort: 0, active: true };
      this.therapyTypeModal = true;
    },
    saveTherapyType() {
      router.post('/catalogs/therapy-types', this.therapyTypeForm, {
        preserveScroll: true,
        onSuccess: () => { this.therapyTypeModal = false; },
      });
    },

    // Modo de cobro del servicio (paquete / cuenta desglosada): endpoint propio, solo admin.
    cambiarModoCobro(modo) {
      if (!this.serviceForm.id) return;
      router.put(`/servicios/${this.serviceForm.id}/modo-cobro`, { billing_mode: modo }, {
        preserveScroll: true,
        preserveState: true,
      });
    },

    // Patólogos (directorio de la clínica): catálogo, no texto libre.
    openPathologistModal(p = null) {
      this.pathologistForm = p
        ? { id: p.id, name: p.name, phone: p.phone ?? '', notes: p.notes ?? '', active: !!p.active }
        : { id: null, name: '', phone: '', notes: '', active: true };
      this.pathologistModal = true;
    },
    savePathologist() {
      router.post('/catalogs/pathologists', this.pathologistForm, {
        preserveScroll: true,
        onSuccess: () => { this.pathologistModal = false; },
      });
    },

    // Unidad (branch) methods
    openBranchModal(branch = null) {
      if (branch) {
        this.branchForm.id = branch.id;
        this.branchForm.name = branch.name;
        this.branchForm.address = branch.address || '';
      } else {
        this.branchForm.id = null;
        this.branchForm.name = '';
        this.branchForm.address = '';
      }
      this.branchModal = true;
    },
    saveBranch() {
      router.post('/catalogs/branches', this.branchForm, {
        onSuccess: () => {
          this.branchModal = false;
        }
      });
    },
    // Borrado en 3 niveles unificado para TODOS los catálogos. El backend decide:
    // borra de verdad si no hay referencias históricas; si las hay, da de baja (se conserva
    // para el expediente y deja de ofrecerse en capturas nuevas).
    deleteCatalog(type, record) {
      const name = record.name || `#${record.id}`;
      if (!confirm(
        `¿Eliminar "${name}"?\n\n` +
        `• Si NO tiene registros históricos asociados, se borra definitivamente.\n` +
        `• Si SÍ los tiene, se da de baja: se conserva para el expediente y deja de ` +
        `aparecer en capturas nuevas.`
      )) return;
      router.delete(`/catalogs/${type}/${record.id}`, { preserveScroll: true });
    },

    // Modalidades / Departamentos (catálogo white label)
    openModalityModal(modality = null) {
      if (modality) {
        this.modalityForm = { id: modality.id, name: modality.name, code: modality.code || '', active: !!modality.active };
      } else {
        this.modalityForm = { id: null, name: '', code: '', active: true };
      }
      this.modalityModal = true;
    },
    saveModality() {
      router.post('/catalogs/modalities', this.modalityForm, {
        preserveScroll: true,
        onSuccess: () => { this.modalityModal = false; },
      });
    },

    // Equipment / Sala methods
    openEquipmentModal(equipment = null) {
      if (equipment) {
        this.equipmentForm.id = equipment.id;
        this.equipmentForm.name = equipment.name;
        this.equipmentForm.code = equipment.code || '';
        this.equipmentForm.modality_id = equipment.modality_id ?? null;
        this.equipmentForm.branch_id = equipment.branch_id ?? null;
        this.equipmentForm.capacity = equipment.capacity ?? 1;
        this.equipmentForm.active = !!equipment.active;
        this.equipmentForm.operating_room_id = equipment.operating_room_id ?? null;
        this.equipmentForm.critical_for_or = !!equipment.critical_for_or;
        this.equipmentForm.serial_number = equipment.serial_number || '';
      } else {
        this.equipmentForm.id = null;
        this.equipmentForm.name = '';
        this.equipmentForm.code = '';
        this.equipmentForm.modality_id = null;
        this.equipmentForm.branch_id = this.branches[0]?.id ?? null;
        this.equipmentForm.capacity = 1;
        this.equipmentForm.active = true;
        this.equipmentForm.operating_room_id = null;
        this.equipmentForm.critical_for_or = false;
        this.equipmentForm.serial_number = '';
      }
      this.equipmentModal = true;
    },
    saveEquipment() {
      router.post('/catalogs/equipment', this.equipmentForm, {
        onSuccess: () => {
          this.equipmentModal = false;
        }
      });
    },

    // Quirófano methods (AgendaQX)
    openRoomModal(room = null, kind = 'qx') {
      this.roomKind = kind;
      if (room) {
        this.roomForm.id = room.id;
        this.roomForm.branch_id = room.branch_id ?? null;
        this.roomForm.name = room.name;
        this.roomForm.code = room.code || '';
        this.roomForm.color = room.color || '';
        this.roomForm.sort_order = room.sort_order ?? 0;
        this.roomForm.active = !!room.active;
        this.roomForm.notes = room.notes || '';
      } else {
        this.roomForm.id = null;
        this.roomForm.branch_id = this.branches[0]?.id ?? null;
        this.roomForm.name = '';
        this.roomForm.code = '';
        this.roomForm.color = '';
        this.roomForm.sort_order = 0;
        this.roomForm.active = true;
        this.roomForm.notes = '';
      }
      this.roomModal = true;
    },
    saveRoom() {
      router.post(this.roomKind === 'consultorio' ? '/catalogs/consulting-rooms' : '/catalogs/operating-rooms', this.roomForm, {
        onSuccess: () => {
          this.roomModal = false;
        }
      });
    },

    // Personal quirúrgico (cirujanos / anestesiólogos / enfermeras) — UI compartida, tablas separadas.
    filterStaffList(list) {
      if (!this.searchStaff) return list;
      const term = this.searchStaff.toLowerCase();
      return list.filter(s =>
        (s.name || '').toLowerCase().includes(term) ||
        (s.professional_id || '').toLowerCase().includes(term) ||
        (s.specialty || '').toLowerCase().includes(term)
      );
    },
    staffTypeLabel(type) {
      return { surgeon: 'Cirujano', anesthesiologist: 'Anestesiólogo', nurse: 'Enfermera/o' }[type] || 'Personal';
    },
    openStaffModal(type, item = null) {
      if (item) {
        this.staffForm = {
          id: item.id, type,
          name: item.name, professional_id: item.professional_id || '', specialty: item.specialty || '',
          branch_id: item.branch_id ?? null, user_id: item.user_id ?? null, active: !!item.active,
          signature: null,
        };
        this.editingStaffHasSignature = !!item.signature_path;
      } else {
        this.staffForm = { id: null, type, name: '', professional_id: '', specialty: '', branch_id: null, user_id: null, active: true, signature: null };
        this.editingStaffHasSignature = false;
      }
      this.staffModal = true;
    },
    onStaffSignature(e) { this.staffForm.signature = e.target.files?.[0] || null; },
    staffSignatureUrl(type, id) { return `/catalogs/staff/${type}/${id}/signature`; },
    onStaffUserLink() {
      // Si se vincula a un usuario del sistema, prellenar nombre/cédula sin recapturar.
      const u = this.users.find(x => Number(x.id) === Number(this.staffForm.user_id));
      if (u) {
        if (!this.staffForm.name) this.staffForm.name = u.name;
        if (!this.staffForm.professional_id && u.professional_id) this.staffForm.professional_id = u.professional_id;
      }
    },
    saveStaff() {
      router.post('/catalogs/staff', this.staffForm, {
        forceFormData: true, // incluye la firma (File) como multipart
        onSuccess: () => { this.staffModal = false; }
      });
    },

    // Médicos tratantes (Doctor)
    openDoctorModal(doctor = null) {
      if (doctor) {
        this.doctorForm = { id: doctor.id, name: doctor.name, professional_id: doctor.professional_id || '', specialty: doctor.specialty || '', active: !!doctor.active, signature: null };
        this.editingDoctorHasSignature = !!doctor.signature_path;
      } else {
        this.doctorForm = { id: null, name: '', professional_id: '', specialty: '', active: true, signature: null };
        this.editingDoctorHasSignature = false;
      }
      this.doctorModal = true;
    },
    onDoctorSignature(e) { this.doctorForm.signature = e.target.files?.[0] || null; },
    saveDoctor() {
      router.post('/catalogs/doctors', this.doctorForm, {
        forceFormData: true,
        onSuccess: () => { this.doctorModal = false; }
      });
    },

    // Users methods
    openUserModal(user = null) {
      if (user) {
        this.userForm.id = user.id;
        this.userForm.name = user.name;
        this.userForm.email = user.email;
        this.userForm.password = '';
        this.userForm.role = typeof user.role === 'object' ? user.role.value : parseInt(user.role);
        this.userForm.branch_id = user.branch_id;
        this.userForm.show_kpis = !!user.show_kpis;
        this.userForm.active = !!user.active;
        this.userForm.professional_id = user.professional_id || '';
        this.userForm.signature = null;
        this.editingUserHasSignature = !!user.signature_path;
      } else {
        this.userForm.id = null;
        this.userForm.name = '';
        this.userForm.email = '';
        this.userForm.password = '';
        this.userForm.role = this.roles[0]?.value || null;
        this.userForm.branch_id = null;
        this.userForm.show_kpis = true;
        this.userForm.active = true;
        this.userForm.professional_id = '';
        this.userForm.signature = null;
        this.editingUserHasSignature = false;
      }
      this.userModal = true;
    },
    onSignatureSelected(e) {
      // Imagen de la firma autógrafa; Inertia detecta el File y envía multipart/form-data.
      this.userForm.signature = e.target.files?.[0] || null;
    },
    saveUser() {
      router.post('/catalogs/users', this.userForm, {
        forceFormData: !!this.userForm.signature,
        onSuccess: () => {
          this.userModal = false;
        }
      });
    },

    // Security PIN methods
    openPinModal(user) {
      this.pinForm.user_id = user.id;
      this.pinForm.pin = user.pin || '';
      this.pinModal = true;
    },
    savePin() {
      router.post(`/catalogs/users/${this.pinForm.user_id}/pin`, {
        pin: this.pinForm.pin
      }, {
        onSuccess: () => {
          this.pinModal = false;
        }
      });
    }
  }
};
</script>
