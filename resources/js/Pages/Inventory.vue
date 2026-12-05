<template>
  <AppLayout>
    <div class="space-y-6">
      <!-- Mensajes -->
      <div
        v-if="successMessage"
        class="flex items-center gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-sm text-emerald-700"
      >
        <CheckCircle2 class="h-4 w-4 shrink-0" />
        {{ successMessage }}
      </div>
      <div
        v-if="errors && Object.keys(errors).length > 0"
        class="rounded-md border border-rose-200 bg-rose-50 px-4 py-2.5 text-sm text-rose-700"
      >
        <div v-for="(err, key) in errors" :key="key" class="flex items-center gap-2">
          <AlertCircle class="h-4 w-4 shrink-0" />
          {{ err }}
        </div>
      </div>

      <!-- KPIs (sin gradiente — color sólido + jerarquía) -->
      <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <Card class="cr-stagger" :style="{ '--i': 0 }">
          <CardContent class="flex items-center gap-4 p-5">
            <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-md bg-slate-100 text-slate-600">
              <Package class="h-5 w-5" />
            </span>
            <div>
              <span class="block text-xs font-medium uppercase tracking-wide text-[var(--text-subtle)]">Catálogo de Materiales</span>
              <span class="font-mono text-2xl font-semibold tabular-nums text-foreground">{{ materials.length }}</span>
              <span class="mt-0.5 block text-xs text-muted-foreground">Materiales registrados</span>
            </div>
          </CardContent>
        </Card>

        <Card class="cr-stagger" :style="{ '--i': 1 }">
          <CardContent class="flex items-center gap-4 p-5">
            <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-md bg-amber-50 text-amber-600">
              <AlertTriangle class="h-5 w-5" />
            </span>
            <div>
              <span class="block text-xs font-medium uppercase tracking-wide text-[var(--text-subtle)]">Stock Crítico (Bajo Mínimo)</span>
              <span class="font-mono text-2xl font-semibold tabular-nums" :class="criticalStockCount > 0 ? 'text-amber-600' : 'text-foreground'">{{ criticalStockCount }}</span>
              <span class="mt-0.5 block text-xs text-muted-foreground">Requieren reabastecimiento</span>
            </div>
          </CardContent>
        </Card>

        <Card class="cr-stagger" :style="{ '--i': 2 }">
          <CardContent class="flex items-center gap-4 p-5">
            <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-md bg-teal-50 text-teal-600">
              <Truck class="h-5 w-5" />
            </span>
            <div>
              <span class="block text-xs font-medium uppercase tracking-wide text-[var(--text-subtle)]">Últimos Movimientos</span>
              <span class="font-mono text-2xl font-semibold tabular-nums text-foreground">{{ recentEntries.length }}</span>
              <span class="mt-0.5 block text-xs text-muted-foreground">Registros en bitácora reciente</span>
            </div>
          </CardContent>
        </Card>
      </div>

      <!-- Espacio de trabajo -->
      <Card class="cr-rise">
        <CardContent class="p-0">
          <Tabs v-model="tab" class="gap-0">
            <!-- Pestañas en su renglón (bajan a otro si no caben) y botones abajo: juntos se encimaban. -->
            <div class="flex flex-col gap-2 border-b border-border px-4 py-2">
              <TabsList class="flex flex-wrap gap-y-0.5 border-b-0 [&>*]:whitespace-nowrap">
                <!-- ── Lo del día a día ── -->
                <span class="mx-1 self-center text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">Existencias</span>
                <TabsTrigger value="stock">
                  <ListChecks class="h-4 w-4" />
                  Stock por Unidad
                </TabsTrigger>
                <TabsTrigger value="catalog">
                  <Database class="h-4 w-4" />
                  Catálogo de Materiales
                </TabsTrigger>
                <TabsTrigger value="expiring">
                  <CalendarClock class="h-4 w-4" />
                  Por caducar
                  <Badge v-if="expiringMaterials.length" tone="amber" class="ml-1">{{ expiringMaterials.length }}</Badge>
                </TabsTrigger>
                <TabsTrigger value="entries">
                  <History class="h-4 w-4" />
                  Bitácora de Movimientos
                </TabsTrigger>
                <TabsTrigger value="pieces">
                  <Wrench class="h-4 w-4" />
                  Piezas / Instrumental
                  <Badge v-if="piezasAgotadas.length" tone="rose" class="ml-1">{{ piezasAgotadas.length }}</Badge>
                </TabsTrigger>
                <TabsTrigger value="trays">
                  <Layers class="h-4 w-4" />
                  Charolas
                  <Badge v-if="trays.filter(t => t.status === 'por_esterilizar').length" tone="amber" class="ml-1">{{ trays.filter(t => t.status === 'por_esterilizar').length }}</Badge>
                </TabsTrigger>
                <TabsTrigger value="ceye">
                  <ShieldCheck class="h-4 w-4" />
                  CEYE
                </TabsTrigger>
                <TabsTrigger value="ward">
                  <BedDouble class="h-4 w-4" />
                  Camas / Carro rojo
                </TabsTrigger>
                <!-- ── Compras: del faltante a la factura pagada ── -->
                <span v-if="inventarioAvanzado" class="mx-1 self-center text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">Compras</span>
                <TabsTrigger v-if="inventarioAvanzado" value="suppliers">
                  <Truck class="h-4 w-4" />
                  Proveedores
                </TabsTrigger>
                <TabsTrigger v-if="inventarioAvanzado" value="lots">
                  <CalendarClock class="h-4 w-4" />
                  Almacenes / Lotes
                </TabsTrigger>
                <TabsTrigger v-if="inventarioAvanzado" value="po">
                  <ClipboardList class="h-4 w-4" />
                  Órdenes de compra
                  <Badge v-if="reposicionSugerida.length" tone="amber" class="ml-1">{{ reposicionSugerida.length }}</Badge>
                </TabsTrigger>
                <TabsTrigger v-if="inventarioAvanzado" value="payables">
                  <DollarSign class="h-4 w-4" />
                  Facturas de proveedor
                  <Badge v-if="pendingInvoices.length" tone="amber" class="ml-1">{{ pendingInvoices.length }}</Badge>
                </TabsTrigger>
                <TabsTrigger v-if="inventarioAvanzado" value="costing">
                  <DollarSign class="h-4 w-4" />
                  Costeo
                </TabsTrigger>
              </TabsList>
              

              <div class="flex flex-wrap items-center justify-end gap-2">
                <Button v-if="canCreate" variant="secondary" size="sm" @click="openEntryModal">
                  <Plus class="h-4 w-4" />
                  Entrada Stock
                </Button>
                <Button v-if="canEdit" variant="secondary" size="sm" @click="openTransferModal">
                  <ArrowLeftRight class="h-4 w-4" />
                  Traspaso
                </Button>
                <Button v-if="canCreate" variant="primary" size="sm" @click="openMaterialModal">
                  <FlaskConical class="h-4 w-4" />
                  Nuevo Material
                </Button>
                <Button v-if="canEdit" variant="ghost" size="sm" title="Factor de venta, correo del almacén y reposición" @click="openConfigModal">
                  <Settings class="h-4 w-4" />
                  Configuración
                </Button>
              </div>
            </div>

            <div class="p-4">
              <!-- TAB 1: STOCK POR SUCURSAL -->
              <TabsContent value="stock" class="space-y-4">
                <div class="flex flex-wrap items-center gap-2">
                  <div class="relative w-full max-w-md">
                    <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                    <Input v-model="stockSearch" placeholder="Buscar material en unidades..." class="pl-9" />
                  </div>
                  <!-- Tipo/grupo: controlados (fracc. I–III, libro de control) a la vista. -->
                  <Select v-model="controlFilter" class="w-52">
                    <option value="">Todos los grupos</option>
                    <option value="controlados">Solo controlados (I–III)</option>
                    <option value="no_controlados">No controlados</option>
                  </Select>
                </div>

                <div class="overflow-hidden rounded-lg border border-border">
                  <Table>
                    <TableHeader>
                      <TableRow>
                        <TableHead>Material</TableHead>
                        <TableHead>Tipo / grupo</TableHead>
                        <TableHead>Medida / Pres.</TableHead>
                        <TableHead v-for="branch in branches" :key="branch.id" class="text-center">
                          {{ branch.name }}
                        </TableHead>
                        <TableHead class="text-center">Estado General</TableHead>
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      <TableRow v-for="material in filteredStockMaterials" :key="material.id">
                        <TableCell>
                          <div class="text-sm font-medium text-foreground">{{ material.name }}</div>
                          <div class="text-xs text-muted-foreground">Prov: {{ material.provider }}</div>
                        </TableCell>
                        <TableCell class="text-sm">
                          <span v-if="material.category" class="block text-foreground">{{ material.category.name }}</span>
                          <span v-if="material.subcategory" class="block text-xs text-muted-foreground">{{ material.subcategory.name }}</span>
                          <Badge v-if="isControlled(material)" tone="rose" class="mt-1">Controlado · {{ fractionLabel(material.cofepris_fraction) }}</Badge>
                          <Badge v-else-if="material.cofepris_fraction" tone="neutral" class="mt-1">{{ fractionLabel(material.cofepris_fraction) }}</Badge>
                          <span v-if="!material.category && !material.cofepris_fraction" class="text-xs text-muted-foreground">Sin clasificar</span>
                        </TableCell>
                        <TableCell>
                          <Badge tone="neutral" class="mr-1">{{ material.measure_unit }}</Badge>
                          <span class="text-xs text-muted-foreground">{{ material.presentation }}</span>
                        </TableCell>
                        <TableCell
                          v-for="branch in branches"
                          :key="branch.id"
                          class="text-center font-mono text-sm tabular-nums"
                        >
                          <span :class="getStockClass(getBranchQuantity(material, branch.id), material.min_quantity)">
                            {{ getBranchQuantity(material, branch.id) }}
                          </span>
                        </TableCell>
                        <TableCell class="text-center">
                          <Badge :tone="isStockCritical(material) ? 'rose' : 'emerald'">
                            <component :is="isStockCritical(material) ? AlertCircle : CheckCircle2" class="mr-1 h-3 w-3" />
                            {{ isStockCritical(material) ? 'Crítico' : 'Estable' }}
                          </Badge>
                        </TableCell>
                      </TableRow>
                      <TableRow v-if="filteredStockMaterials.length === 0">
                        <TableCell :colspan="4 + branches.length" class="py-10 text-center">
                          <PackageX class="mx-auto mb-2 h-10 w-10 text-muted-foreground" />
                          <div class="text-sm font-medium text-muted-foreground">No se encontraron materiales.</div>
                        </TableCell>
                      </TableRow>
                    </TableBody>
                  </Table>
                </div>
              </TabsContent>

              <!-- TAB 2: CATALOGO DE MATERIALES -->
              <TabsContent value="catalog" class="space-y-4">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                  <div class="relative w-full max-w-md">
                    <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                    <!-- El mismo campo de siempre acepta el disparo de la pistola: el
                         código de barras se compara igual que el nombre. Una caja menos
                         en pantalla y una función menos que aprender. -->
                    <Input v-model="catalogSearch" placeholder="Buscar o escanear código de barras..." class="pl-9" />
                  </div>
                  <!-- CANTIDADES UTILIZADAS POR FECHAS: la columna «Utilizado»
                       responde a este rango. Sin él la lista dice qué hay, pero
                       no qué se mueve — y el mínimo se acaba fijando a ojo. -->
                  <div class="flex flex-wrap items-end gap-2">
                    <div class="space-y-1">
                      <Label class="text-[11px]">Utilizado desde</Label>
                      <Input v-model="usageFrom" type="date" class="h-9 w-[9.5rem]" />
                    </div>
                    <div class="space-y-1">
                      <Label class="text-[11px]">hasta</Label>
                      <Input v-model="usageTo" type="date" class="h-9 w-[9.5rem]" />
                    </div>
                    <Button variant="secondary" size="sm" @click="applyUsageRange">Aplicar</Button>
                  </div>
                </div>

                <div class="overflow-x-auto rounded-lg border border-border">
                  <Table>
                    <TableHeader>
                      <TableRow>
                        <TableHead>Nombre</TableHead>
                        <TableHead>Clasificación</TableHead>
                        <TableHead>Proveedor</TableHead>
                        <TableHead>Marca</TableHead>
                        <TableHead>Unidad de Medida</TableHead>
                        <TableHead>Presentación</TableHead>
                        <TableHead class="text-right">Precio Unit.</TableHead>
                        <TableHead class="text-right">Precio Venta</TableHead>
                        <TableHead class="text-center">Disponible</TableHead>
                        <TableHead class="text-center">Utilizado</TableHead>
                        <TableHead class="text-center">Cant. Mínima</TableHead>
                        <TableHead class="text-center">Caducidad</TableHead>
                        <TableHead class="text-center">Estatus</TableHead>
                        <TableHead class="text-right">Acciones</TableHead>
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      <TableRow v-for="material in filteredCatalogMaterials" :key="material.id">
                        <TableCell class="text-sm font-medium text-foreground">
                          {{ material.name }}
                          <span v-if="material.barcode" class="mt-0.5 block font-mono text-[11px] text-muted-foreground">
                            {{ material.barcode }}
                          </span>
                        </TableCell>
                        <TableCell class="text-sm">
                          <span v-if="material.category" class="text-foreground">{{ material.category.name }}</span>
                          <span v-else class="text-xs text-muted-foreground">Sin clasificar</span>
                          <span v-if="material.subcategory" class="block text-xs text-muted-foreground">
                            {{ material.subcategory.name }}
                          </span>
                          <!-- La fracción del art. 226 no es adorno: I–III exigen libro
                               de control, y eso se ve de un vistazo o no se ve. -->
                          <Badge v-if="material.cofepris_fraction" :tone="isControlled(material) ? 'rose' : 'neutral'" class="mt-1">
                            {{ fractionLabel(material.cofepris_fraction) }}
                          </Badge>
                          <Badge v-if="isControlled(material)" tone="rose" class="mt-1">Libro de control</Badge>
                          <Badge v-if="material.reuse_type && material.reuse_type !== 'desechable'" tone="teal" class="mt-1">
                            {{ reuseLabel(material) }}
                          </Badge>
                        </TableCell>
                        <TableCell class="text-sm text-muted-foreground">{{ material.supplier?.name || material.provider }}</TableCell>
                        <TableCell class="text-sm text-muted-foreground">{{ material.brand_name || '—' }}</TableCell>
                        <TableCell class="text-sm">{{ material.measure_unit }}</TableCell>
                        <TableCell class="text-sm">{{ material.presentation }}</TableCell>
                        <TableCell class="text-right font-mono text-sm font-medium tabular-nums text-foreground">
                          ${{ parseFloat(material.cost).toFixed(2) }}
                        </TableCell>
                        <!-- Precio de venta: el manual si alguien lo fijó, el
                             calculado (costo × factor) si no. Lo resuelve el
                             servidor; aquí solo se dice cuál de los dos es. -->
                        <TableCell class="text-right font-mono text-sm tabular-nums text-foreground">
                          {{ money(material.sale_price_effective) }}
                          <span class="block text-[10px] font-sans text-muted-foreground">
                            {{ material.sale_price_manual ? 'manual' : '×' + material.price_factor_effective }}
                          </span>
                        </TableCell>
                        <TableCell class="text-center font-mono text-sm tabular-nums" :class="getStockClass(totalQuantity(material), material.min_quantity)">
                          {{ totalQuantity(material) }}
                        </TableCell>
                        <TableCell class="text-center font-mono text-sm tabular-nums text-muted-foreground">
                          {{ material.used_in_period ?? 0 }}
                        </TableCell>
                        <TableCell class="text-center font-mono text-sm tabular-nums text-foreground">{{ material.min_quantity }}</TableCell>
                        <TableCell class="text-center font-mono text-xs tabular-nums" :class="expiryClass(material.expiry_date)">
                          {{ material.expiry_date ? shortDate(material.expiry_date) : '—' }}
                        </TableCell>
                        <TableCell class="text-center">
                          <Badge :tone="material.active ? 'emerald' : 'rose'">
                            {{ material.active ? 'Activo' : 'Inactivo' }}
                          </Badge>
                        </TableCell>
                        <TableCell class="text-right">
                          <Button v-if="canEdit" variant="ghost" size="icon" class="h-8 w-8" title="Editar material" @click="openMaterialModal(material)">
                            <Pencil class="h-4 w-4" />
                          </Button>
                        </TableCell>
                      </TableRow>
                      <TableRow v-if="filteredCatalogMaterials.length === 0">
                        <TableCell colspan="14" class="py-10 text-center">
                          <PackageX class="mx-auto mb-2 h-10 w-10 text-muted-foreground" />
                          <div class="text-sm font-medium text-muted-foreground">No se encontraron materiales registrados.</div>
                        </TableCell>
                      </TableRow>
                    </TableBody>
                  </Table>
                </div>
              </TabsContent>

              <!-- TAB: POR CADUCAR (fase 1 — fecha por producto, con existencia) -->
              <TabsContent value="expiring" class="space-y-4">
                <div class="flex flex-wrap items-center justify-between gap-3 rounded-md border border-border bg-muted/40 px-4 py-3">
                  <p class="text-xs text-muted-foreground">
                    Productos <strong>con existencia</strong> que ya caducaron o caducan dentro de
                    {{ caducidadUmbrales.amarillo }} días. Sin existencia no hay pérdida posible, por eso no se listan.
                  </p>
                  <div class="text-right">
                    <span class="block text-xs uppercase tracking-wide text-[var(--text-subtle)]">Valor en riesgo</span>
                    <span class="font-mono text-lg font-semibold tabular-nums text-amber-600">{{ money(totalValueAtRisk) }}</span>
                  </div>
                </div>

                <div class="overflow-x-auto rounded-lg border border-border">
                  <Table>
                    <TableHeader>
                      <TableRow>
                        <TableHead>Producto</TableHead>
                        <TableHead>Categoría</TableHead>
                        <TableHead class="text-center">Caduca</TableHead>
                        <TableHead class="text-right">Existencia</TableHead>
                        <TableHead class="text-right">Valor en riesgo</TableHead>
                        <TableHead class="text-center">Estado</TableHead>
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      <TableRow v-for="m in expiringMaterials" :key="m.id">
                        <TableCell class="text-sm font-medium text-foreground">{{ m.name }}</TableCell>
                        <TableCell class="text-sm text-muted-foreground">{{ m.category || 'Sin clasificar' }}</TableCell>
                        <TableCell class="text-center font-mono text-xs tabular-nums" :class="expiryClass(m.expiry_date)">
                          {{ shortDate(m.expiry_date) }}
                        </TableCell>
                        <TableCell class="text-right font-mono text-sm tabular-nums">{{ m.quantity }} {{ m.measure_unit }}</TableCell>
                        <TableCell class="text-right font-mono text-sm tabular-nums">{{ money(m.value_at_risk) }}</TableCell>
                        <TableCell class="text-center">
                          <Badge :tone="m.expired ? 'rose' : 'amber'">{{ m.expired ? 'Caducado' : 'Por caducar' }}</Badge>
                        </TableCell>
                      </TableRow>
                      <TableRow v-if="!expiringMaterials.length">
                        <TableCell colspan="6" class="py-10 text-center">
                          <CheckCircle2 class="mx-auto mb-2 h-10 w-10 text-emerald-500" />
                          <div class="text-sm font-medium text-muted-foreground">Nada por caducar en la ventana vigilada.</div>
                        </TableCell>
                      </TableRow>
                    </TableBody>
                  </Table>
                </div>
              </TabsContent>

              <!-- TAB 3: BITACORA DE MOVIMIENTOS -->
              <TabsContent value="entries" class="space-y-4">
                <div class="relative max-w-md">
                  <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                  <Input v-model="entriesSearch" placeholder="Filtrar movimientos (Material, Factura, Nota)..." class="pl-9" />
                </div>

                <div class="overflow-hidden rounded-lg border border-border">
                  <Table>
                    <TableHeader>
                      <TableRow>
                        <TableHead>Fecha</TableHead>
                        <TableHead>Material</TableHead>
                        <TableHead>Unidad</TableHead>
                        <TableHead class="text-center">Cantidad</TableHead>
                        <TableHead>Factura</TableHead>
                        <TableHead>Notas</TableHead>
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      <TableRow v-for="entry in filteredEntries" :key="entry.id">
                        <TableCell class="whitespace-nowrap font-mono text-xs tabular-nums text-muted-foreground">
                          {{ formatDateTime(entry.entry_date || entry.created_at) }}
                        </TableCell>
                        <TableCell class="text-sm font-medium text-foreground">
                          {{ entry.material ? entry.material.name : 'Material Eliminado' }}
                        </TableCell>
                        <TableCell>
                          <Badge tone="sky">{{ entry.branch ? entry.branch.name : 'N/A' }}</Badge>
                        </TableCell>
                        <TableCell class="text-center font-mono text-sm tabular-nums">
                          <span :class="parseFloat(entry.quantity) >= 0 ? 'text-teal' : 'text-error'">
                            {{ parseFloat(entry.quantity) >= 0 ? '+' : '' }}{{ entry.quantity }}
                          </span>
                        </TableCell>
                        <TableCell class="font-mono text-xs tabular-nums text-foreground">
                          {{ entry.invoice_number || 'N/A' }}
                        </TableCell>
                        <TableCell class="max-w-[250px] truncate text-xs text-muted-foreground">
                          {{ entry.notes || 'Sin anotaciones' }}
                        </TableCell>
                      </TableRow>
                      <TableRow v-if="filteredEntries.length === 0">
                        <TableCell colspan="6" class="py-10 text-center">
                          <History class="mx-auto mb-2 h-10 w-10 text-muted-foreground" />
                          <div class="text-sm font-medium text-muted-foreground">No hay movimientos recientes registrados.</div>
                        </TableCell>
                      </TableRow>
                    </TableBody>
                  </Table>
                </div>
              </TabsContent>

              <!-- PIEZAS: el instrumental reutilizable no se cuenta, se identifica.
                   Cada pieza con su código, sus usos, sus ciclos de CEYE y su estado. -->
              <!-- CHAROLAS (19-oct): un código para todo el set. Instrumental (vuelve a CEYE) +
                   consumibles sugeridos (en la cirugía entran como renglones editables y se
                   descuentan al terminar el procedimiento). -->
              <TabsContent value="trays" class="space-y-4">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                  <p class="text-sm text-muted-foreground">
                    Ciclo: <strong>Por esterilizar</strong> → carga de CEYE → <strong>Disponible</strong> → cirugía (<strong>En uso</strong>) → al terminar, <strong>Por esterilizar</strong>.
                  </p>
                  <Button v-if="canCreate" variant="primary" size="sm" @click="openTrayModal()"><Plus class="h-4 w-4" /> Nueva charola</Button>
                </div>
                <div class="overflow-x-auto rounded-lg border border-border">
                  <Table>
                    <TableHeader>
                      <TableRow>
                        <TableHead>Charola</TableHead>
                        <TableHead>Instrumental</TableHead>
                        <TableHead>Consumibles sugeridos</TableHead>
                        <TableHead class="text-center">Estado</TableHead>
                        <TableHead>Última esterilización</TableHead>
                        <TableHead class="text-right">Acciones</TableHead>
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      <TableRow v-for="t in trays" :key="t.id">
                        <TableCell>
                          <div class="font-mono text-sm font-semibold text-foreground">{{ t.code }}</div>
                          <div class="text-sm text-foreground">{{ t.name }}</div>
                          <Badge v-if="t.provisional" tone="amber" class="mt-1">Ejemplo (provisional)</Badge>
                        </TableCell>
                        <TableCell class="text-xs text-muted-foreground">
                          {{ t.items.filter(i => i.kind === 'instrumental').map(i => `${i.quantity} × ${i.name}`).join(' · ') || '—' }}
                        </TableCell>
                        <TableCell class="text-xs text-muted-foreground">
                          {{ t.items.filter(i => i.kind === 'consumible').map(i => `${i.quantity} × ${i.name}`).join(' · ') || '—' }}
                        </TableCell>
                        <TableCell class="text-center">
                          <Badge :tone="t.status === 'disponible' ? 'emerald' : (t.status === 'en_uso' ? 'sky' : (t.status === 'fuera_de_servicio' ? 'rose' : 'amber'))">{{ trayStatuses[t.status] || t.status }}</Badge>
                        </TableCell>
                        <TableCell class="text-xs text-muted-foreground">{{ t.last_load ? `Carga #${t.last_load.id} · ${t.last_load.date}` : '—' }}</TableCell>
                        <TableCell class="text-right">
                          <div class="flex items-center justify-end gap-1">
                            <Select v-if="canEdit" class="h-8 w-40 text-xs" :model-value="t.status" @update:model-value="v => setTrayStatus(t, v)">
                              <option v-for="(l, k) in trayStatuses" :key="k" :value="k">{{ l }}</option>
                            </Select>
                            <Button v-if="canEdit" variant="ghost" size="icon" class="h-8 w-8" title="Editar charola" @click="openTrayModal(t)"><Pencil class="h-4 w-4" /></Button>
                            <Button v-if="canDelete" variant="ghost" size="icon" class="h-8 w-8 text-destructive" title="Eliminar charola" @click="deleteTray(t)"><Trash2 class="h-4 w-4" /></Button>
                          </div>
                        </TableCell>
                      </TableRow>
                      <TableRow v-if="!trays.length">
                        <TableCell colspan="6" class="py-10 text-center text-sm text-muted-foreground">Aún no hay charolas. CEYE define cada una con «Nueva charola».</TableCell>
                      </TableRow>
                    </TableBody>
                  </Table>
                </div>
              </TabsContent>

              <TabsContent value="pieces" class="space-y-4">
                <div class="flex flex-wrap items-start justify-between gap-3">
                  <p class="max-w-2xl text-sm text-muted-foreground">
                    El instrumental reutilizable se rastrea pieza por pieza: cada una lleva su código,
                    su cuenta de usos y su paso por CEYE. Los desechables no aparecen aquí — esos se
                    controlan por cantidad.
                  </p>
                  <Button v-if="canCreate" variant="primary" size="sm" @click="openPieceModal">
                    <Plus class="h-4 w-4" /> Registrar pieza
                  </Button>
                </div>

                <div v-if="piezasAgotadas.length" class="flex items-start gap-2 rounded-md border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                  <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" />
                  <span>
                    <strong>{{ piezasAgotadas.length }}</strong>
                    {{ piezasAgotadas.length === 1 ? 'pieza llegó' : 'piezas llegaron' }} a su límite de usos.
                    Conviene retirarlas: {{ piezasAgotadas.map(p => p.code).join(', ') }}.
                  </span>
                </div>

                <div class="overflow-x-auto rounded-md border border-border">
                  <Table>
                    <TableHeader>
                      <TableRow class="hover:bg-transparent">
                        <TableHead>Código</TableHead>
                        <TableHead>Producto</TableHead>
                        <TableHead>Unidad</TableHead>
                        <TableHead class="text-center">Usos</TableHead>
                        <TableHead class="text-center">Ciclos CEYE</TableHead>
                        <TableHead>Estado</TableHead>
                        <TableHead class="text-right">Acciones</TableHead>
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      <TableRow v-for="p in pieces" :key="p.id" :class="p.status === 'retirada' ? 'opacity-50' : ''">
                        <TableCell class="font-mono text-xs tabular-nums">{{ p.code }}</TableCell>
                        <TableCell class="text-sm">
                          {{ p.material }}
                          <Badge v-if="p.tipo === 'reutilizable'" tone="neutral" class="ml-1">Activo fijo</Badge>
                        </TableCell>
                        <TableCell class="text-xs text-muted-foreground">{{ p.branch || '—' }}</TableCell>
                        <TableCell class="text-center font-mono tabular-nums">
                          <span :class="p.agotada ? 'font-semibold text-rose-600' : ''">{{ p.uses_count }}</span>
                          <span v-if="p.max_uses" class="text-muted-foreground">/{{ p.max_uses }}</span>
                          <span v-if="p.usos_restantes !== null" class="block text-[11px]"
                                :class="p.agotada ? 'text-rose-600' : 'text-muted-foreground'">
                            {{ p.agotada ? 'agotada' : p.usos_restantes + ' restantes' }}
                          </span>
                        </TableCell>
                        <TableCell class="text-center font-mono tabular-nums">{{ p.cycles_count }}</TableCell>
                        <TableCell>
                          <Badge :tone="pieceTone(p.status)">{{ pieceLabel(p.status) }}</Badge>
                          <span v-if="p.retired_reason" class="block text-[11px] text-muted-foreground">{{ p.retired_reason }}</span>
                        </TableCell>
                        <TableCell class="text-right">
                          <div v-if="canEdit && p.status !== 'retirada'" class="flex items-center justify-end gap-1">
                            <Button variant="ghost" size="sm" title="Registrar un uso en un procedimiento" @click="usarPieza(p)">Usar</Button>
                            <Button v-if="p.status !== 'en_ceye'" variant="ghost" size="sm" title="Enviar a esterilizar" @click="moverPieza(p, 'ceye')">→ CEYE</Button>
                            <Button v-else variant="ghost" size="sm" title="Regresa esterilizada (cuenta un ciclo)" @click="moverPieza(p, 'disponible')">Volvió</Button>
                            <Button variant="ghost" size="sm" title="Retirar del inventario (conserva su historia)" @click="openRetireModal(p)">Retirar</Button>
                          </div>
                        </TableCell>
                      </TableRow>
                      <TableRow v-if="!pieces.length">
                        <TableCell colspan="7" class="py-10 text-center text-sm text-muted-foreground">
                          Aún no hay piezas registradas. Clasifica un producto como reutilizable en el
                          catálogo y regístrale sus piezas.
                        </TableCell>
                      </TableRow>
                    </TableBody>
                  </Table>
                </div>
              </TabsContent>

              <!-- CEYE: cargas de esterilización + trazabilidad carga→procedimiento -->
              <TabsContent value="ceye" class="space-y-4">
                <div class="rounded-md border border-border bg-muted/40 p-4">
                  <h3 class="mb-3 text-sm font-semibold text-foreground">Registrar carga de esterilización</h3>
                  <div class="grid grid-cols-2 gap-3 sm:grid-cols-10">
                    <div class="sm:col-span-3">
                      <Label class="mb-1 block text-xs">Almacén CEYE *</Label>
                      <select v-model="ceyeForm.warehouse_id" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm">
                        <option :value="null">Seleccione…</option>
                        <option v-for="w in ceyeWarehouses" :key="w.id" :value="w.id">{{ w.branch?.name }} · {{ w.name }}</option>
                      </select>
                    </div>
                    <div class="sm:col-span-2">
                      <Label class="mb-1 block text-xs">Autoclave</Label>
                      <Input v-model="ceyeForm.autoclave" placeholder="ej. AC-1" />
                    </div>
                    <div class="sm:col-span-2">
                      <Label class="mb-1 block text-xs">Ciclo</Label>
                      <Input v-model="ceyeForm.cycle_number" placeholder="ej. 2026-118" class="font-mono tabular-nums" />
                    </div>
                    <div class="sm:col-span-2">
                      <Label class="mb-1 block text-xs">Fecha/hora *</Label>
                      <Input v-model="ceyeForm.load_date" type="datetime-local" />
                    </div>
                    <div class="flex items-end sm:col-span-1">
                      <Button variant="primary" class="w-full" :disabled="!ceyeForm.warehouse_id || !ceyeForm.load_date" @click="saveCeyeLoad">+</Button>
                    </div>
                  </div>
                </div>

                <div class="overflow-hidden rounded-md border border-border">
                  <Table>
                    <TableHeader>
                      <TableRow class="hover:bg-transparent">
                        <TableHead>Carga</TableHead>
                        <TableHead>Autoclave / Ciclo</TableHead>
                        <TableHead>Fecha</TableHead>
                        <TableHead class="text-center">Indicadores</TableHead>
                        <TableHead class="text-center">Estado</TableHead>
                        <TableHead>Procedimientos ligados</TableHead>
                        <TableHead>Piezas en la carga</TableHead>
                        <TableHead class="text-right">Trazabilidad</TableHead>
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      <TableRow v-for="load in ceyeLoads" :key="load.id">
                        <TableCell class="font-mono text-xs tabular-nums">#{{ load.id }} · {{ load.warehouse?.branch?.name }}</TableCell>
                        <TableCell class="text-sm">{{ load.autoclave || '—' }} <span class="font-mono text-xs tabular-nums text-muted-foreground">{{ load.cycle_number }}</span></TableCell>
                        <TableCell class="font-mono text-xs tabular-nums">{{ formatDate(load.load_date) }}</TableCell>
                        <TableCell class="text-center">
                          <template v-if="load.status === 'pendiente'">
                            <Button variant="secondary" size="sm" @click="markIndicators(load, true)">✓ Pasó</Button>
                            <Button variant="secondary" size="sm" class="ml-1" @click="markIndicators(load, false)">✗ Falló</Button>
                          </template>
                          <span v-else class="text-xs text-muted-foreground">
                            Quím {{ load.chemical_indicator ? '✓' : '✗' }} · Bio {{ load.biological_indicator ? '✓' : '✗' }}
                          </span>
                        </TableCell>
                        <TableCell class="text-center">
                          <Badge :tone="load.status === 'conforme' ? 'emerald' : load.status === 'no_conforme' ? 'rose' : 'amber'">
                            {{ load.status === 'conforme' ? 'Conforme' : load.status === 'no_conforme' ? 'NO conforme' : 'Pendiente' }}
                          </Badge>
                        </TableCell>
                        <TableCell class="text-xs">
                          <span v-if="load.studies?.length" class="font-mono tabular-nums">
                            {{ load.studies.map(st => '#' + st.id).join(', ') }}
                          </span>
                          <span v-else class="text-muted-foreground">—</span>
                        </TableCell>
                        <!-- Qué instrumental iba dentro: si la carga sale NO conforme,
                             esto dice qué piezas reprocesar. -->
                        <TableCell class="text-xs">
                          <span v-if="load.pieces?.length" class="block font-mono tabular-nums" :class="load.status === 'no_conforme' ? 'font-semibold text-rose-600' : ''">
                            {{ load.pieces.map(pz => pz.code).join(', ') }}
                          </span>
                          <span v-if="load.trays?.length" class="block font-mono tabular-nums" :class="load.status === 'no_conforme' ? 'font-semibold text-rose-600' : ''">
                            Charolas: {{ load.trays.map(t => t.code).join(', ') }}
                          </span>
                          <span v-if="!load.pieces?.length && !load.trays?.length" class="text-muted-foreground">—</span>
                        </TableCell>
                        <TableCell class="text-right">
                          <div class="flex items-center justify-end gap-1">
                            <Input v-model.number="linkDrafts[load.id]" type="number" placeholder="Folio" class="h-8 w-24 font-mono tabular-nums" />
                            <Button variant="secondary" size="sm" :disabled="!linkDrafts[load.id]" @click="linkLoadStudy(load)">Ligar</Button>
                          </div>
                          <div v-if="canEdit" class="mt-1 flex items-center justify-end gap-1">
                            <Input v-model="pieceLinkDrafts[load.id]" placeholder="Código de pieza" class="h-8 w-32 font-mono" />
                            <Button variant="secondary" size="sm" :disabled="!pieceLinkDrafts[load.id]" @click="linkLoadPiece(load)">+ Pieza</Button>
                          </div>
                          <div v-if="canEdit && load.status === 'pendiente'" class="mt-1 flex items-center justify-end gap-1">
                            <Input v-model="trayLinkDrafts[load.id]" placeholder="Código de charola" class="h-8 w-32 font-mono" list="tray-codes" />
                            <Button variant="secondary" size="sm" :disabled="!trayLinkDrafts[load.id]" @click="linkLoadTray(load)">+ Charola</Button>
                          </div>
                        </TableCell>
                      </TableRow>
                      <TableRow v-if="!ceyeLoads || ceyeLoads.length === 0">
                        <TableCell colspan="8" class="py-10 text-center">
                          <ShieldCheck class="mx-auto mb-2 h-10 w-10 text-muted-foreground" />
                          <div class="text-sm font-medium text-muted-foreground">Sin cargas de esterilización registradas.</div>
                        </TableCell>
                      </TableRow>
                    </TableBody>
                  </Table>
                </div>
                <p class="text-xs text-muted-foreground">
                  Si el indicador biológico falla, la columna "Procedimientos ligados" identifica de inmediato a qué pacientes contactar,
                  y "Piezas en la carga" qué instrumental y qué charolas hay que reprocesar.
                </p>
                <datalist id="tray-codes">
                  <option v-for="t in trays.filter(x => ['por_esterilizar', 'disponible'].includes(x.status))" :key="t.id" :value="t.code">{{ t.name }}</option>
                </datalist>
              </TabsContent>

              <!-- Camas y Carro rojo -->
              <TabsContent value="ward" class="space-y-6">
                <!-- CAMAS -->
                <div>
                  <div class="mb-2 flex flex-wrap items-end justify-between gap-3">
                    <h3 class="text-sm font-semibold text-foreground">Camas</h3>
                    <div class="flex flex-wrap items-end gap-2">
                      <select v-model="bedForm.branch_id" class="h-9 rounded-md border border-input bg-card px-3 text-sm">
                        <option :value="null">Unidad…</option>
                        <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
                      </select>
                      <Input v-model="bedForm.name" placeholder="ej. REC-3" class="w-28" />
                      <select v-model="bedForm.area" class="h-9 rounded-md border border-input bg-card px-3 text-sm">
                        <option v-for="(label, a) in bedAreas" :key="a" :value="a">{{ label }}</option>
                      </select>
                      <Button variant="primary" size="sm" :disabled="!bedForm.branch_id || !bedForm.name" @click="saveBed">+ Cama</Button>
                    </div>
                  </div>
                  <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
                    <div
                      v-for="bed in beds" :key="bed.id"
                      class="rounded-md border p-3"
                      :class="bed.status === 'ocupada' ? 'border-amber-200 bg-amber-50' : bed.status === 'disponible' ? 'border-emerald-200 bg-emerald-50/50' : 'border-border bg-muted/40'"
                    >
                      <div class="flex items-center justify-between">
                        <span class="font-mono text-sm font-semibold tabular-nums text-foreground">{{ bed.name }}</span>
                        <Badge :tone="bed.status === 'disponible' ? 'emerald' : bed.status === 'ocupada' ? 'amber' : 'neutral'">{{ bedStatuses[bed.status] ?? bed.status }}</Badge>
                      </div>
                      <p class="mt-0.5 text-xs text-muted-foreground">{{ bed.branch?.name }} · {{ bedAreas[bed.area] ?? bed.area }}</p>
                      <p v-if="bed.current_assignment?.patient" class="mt-1 truncate text-xs font-medium text-foreground">
                        {{ bed.current_assignment.patient.first_name }} {{ bed.current_assignment.patient.paternal_last_name }}
                      </p>
                      <div v-if="bed.status !== 'ocupada'" class="mt-2 flex gap-1">
                        <button
                          v-for="(label, st) in bedStatuses" :key="st"
                          v-show="st !== bed.status && st !== 'ocupada'"
                          type="button"
                          class="rounded border border-border bg-card px-1.5 py-0.5 text-[10px] text-muted-foreground hover:text-foreground"
                          @click="setBedStatus(bed, st)"
                        >{{ label }}</button>
                      </div>
                    </div>
                  </div>
                  <p v-if="!beds?.length" class="py-4 text-center text-xs text-muted-foreground">Sin camas registradas.</p>
                </div>

                <!-- CARRO ROJO -->
                <div>
                  <div class="mb-2 flex flex-wrap items-end justify-between gap-3">
                    <h3 class="text-sm font-semibold text-foreground">Carro rojo (revisión diaria)</h3>
                    <div class="flex flex-wrap items-end gap-2">
                      <select v-model="cartForm.branch_id" class="h-9 rounded-md border border-input bg-card px-3 text-sm">
                        <option :value="null">Unidad…</option>
                        <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
                      </select>
                      <Input v-model="cartForm.location" placeholder="Ubicación (ej. Quirófano 1)" class="w-44" />
                      <Button variant="primary" size="sm" :disabled="!cartForm.branch_id || !cartForm.location" @click="saveCart">+ Carro</Button>
                    </div>
                  </div>

                  <div v-for="cart in crashCarts" :key="cart.id" class="mb-3 rounded-md border border-border">
                    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-border bg-muted/40 px-4 py-2">
                      <span class="text-sm font-medium text-foreground">
                        🚨 {{ cart.location }} <span class="text-xs text-muted-foreground">· {{ cart.branch?.name }}</span>
                      </span>
                      <span class="flex items-center gap-2 text-xs">
                        <Badge :tone="cart.status === 'sellado' ? 'emerald' : 'rose'">{{ cart.status === 'sellado' ? 'Sellado' : 'Abierto' }}</Badge>
                        <span v-if="cart.seal_number" class="font-mono tabular-nums text-muted-foreground">sello {{ cart.seal_number }}</span>
                        <span class="text-muted-foreground">
                          Última revisión: <span class="font-mono tabular-nums">{{ cart.last_check_at ? formatDate(cart.last_check_at) : 'NUNCA' }}</span>
                        </span>
                        <Button variant="secondary" size="sm" @click="toggleCheck(cart.id)">
                          {{ checkOpen === cart.id ? 'Cerrar' : 'Revisar hoy' }}
                        </Button>
                      </span>
                    </div>
                    <!-- Checklist de revisión -->
                    <div v-if="checkOpen === cart.id" class="space-y-2 p-4">
                      <div
                        v-for="(label, key) in crashCartItems" :key="key"
                        class="grid grid-cols-12 items-center gap-2 text-sm"
                      >
                        <label class="col-span-5 flex items-center gap-2 text-foreground">
                          <input v-model="checkDraft[key].ok" type="checkbox" class="h-4 w-4 rounded border-border accent-[var(--primary)]" />
                          {{ label }}
                        </label>
                        <Input v-model="checkDraft[key].lote" placeholder="Lote" class="col-span-3 h-8 text-xs" />
                        <Input v-model="checkDraft[key].caducidad" type="month" class="col-span-2 h-8 font-mono text-xs tabular-nums" />
                        <Input v-model="checkDraft[key].nota" placeholder="Nota" class="col-span-2 h-8 text-xs" />
                      </div>
                      <div class="flex flex-wrap items-center justify-between gap-2 border-t border-border pt-3">
                        <div class="flex items-center gap-2">
                          <Label class="text-xs">Nuevo sello:</Label>
                          <Input v-model="checkSeal" placeholder="N° sello" class="h-8 w-28 font-mono text-xs tabular-nums" />
                        </div>
                        <Button variant="primary" size="sm" @click="submitCheck(cart)">Registrar revisión</Button>
                      </div>
                    </div>
                    <!-- Última revisión -->
                    <div v-else-if="cart.checks?.length" class="px-4 py-2 text-xs text-muted-foreground">
                      Última: {{ cart.checks[0].all_ok ? '✓ Conforme' : '⚠ Con faltantes' }} ·
                      {{ cart.checks[0].checker?.name ?? '—' }} ·
                      <span class="font-mono tabular-nums">{{ formatDate(cart.checks[0].check_date) }}</span>
                    </div>
                  </div>
                  <p v-if="!crashCarts?.length" class="py-4 text-center text-xs text-muted-foreground">Sin carros rojos registrados.</p>
                </div>
              </TabsContent>

              <!-- Inventario avanzado: Proveedores -->
              <TabsContent v-if="inventarioAvanzado" value="suppliers" class="space-y-3 p-4">
                <div class="flex items-center justify-between">
                  <h3 class="text-sm font-semibold text-foreground">Catálogo de proveedores</h3>
                  <Button v-if="canCreate" variant="primary" size="sm" @click="openSupplierModal()"><Plus class="h-4 w-4" /> Nuevo proveedor</Button>
                </div>
                <Table>
                  <TableHeader><TableRow>
                    <TableHead>Proveedor</TableHead><TableHead>Contacto</TableHead><TableHead>Teléfono</TableHead>
                    <TableHead>RFC</TableHead><TableHead>Estatus</TableHead><TableHead></TableHead>
                  </TableRow></TableHeader>
                  <TableBody>
                    <TableRow v-for="s in suppliers" :key="s.id">
                      <TableCell class="font-medium">{{ s.name }}</TableCell>
                      <TableCell>{{ s.contact_name || '—' }}</TableCell>
                      <TableCell>{{ s.phone || '—' }}</TableCell>
                      <TableCell class="font-mono text-xs">{{ s.rfc || '—' }}</TableCell>
                      <TableCell><Badge :tone="s.active ? 'emerald' : 'neutral'">{{ s.active ? 'Activo' : 'Inactivo' }}</Badge></TableCell>
                      <TableCell><Button v-if="canEdit" variant="ghost" size="sm" @click="openSupplierModal(s)"><Pencil class="h-3.5 w-3.5" /></Button></TableCell>
                    </TableRow>
                    <TableRow v-if="!suppliers.length"><TableCell colspan="6" class="py-4 text-center text-xs text-muted-foreground">Sin proveedores.</TableCell></TableRow>
                  </TableBody>
                </Table>
              </TabsContent>

              <!-- Inventario avanzado: Almacenes / Lotes / Caducidades -->
              <TabsContent v-if="inventarioAvanzado" value="lots" class="space-y-4 p-4">
                <div class="flex items-center justify-between">
                  <h3 class="text-sm font-semibold text-foreground">Almacenes</h3>
                  <Button v-if="canCreate" variant="secondary" size="sm" @click="openWarehouseModal"><Plus class="h-4 w-4" /> Nuevo almacén</Button>
                </div>
                <div class="flex flex-wrap gap-2">
                  <Badge v-for="w in warehouses" :key="w.id" tone="teal">{{ w.branch?.name }} · {{ w.name }} ({{ w.type }})</Badge>
                  <span v-if="!warehouses.length" class="text-xs text-muted-foreground">Sin almacenes.</span>
                </div>

                <div v-if="expiringLots.length" class="rounded-md border border-amber-300 bg-amber-50 p-3">
                  <h4 class="flex items-center gap-1.5 text-sm font-semibold text-amber-800"><AlertTriangle class="h-4 w-4" /> Caducidades próximas (≤90 días) o vencidas</h4>
                  <ul class="mt-1 space-y-0.5 text-xs text-amber-800">
                    <li v-for="l in expiringLots" :key="l.id">
                      {{ l.material?.name }} · Lote {{ l.lot_number || '—' }} · vence {{ shortDate(l.expiry_date) }} · {{ l.quantity }} {{ l.material?.measure_unit }} ({{ l.branch?.name }})
                    </li>
                  </ul>
                </div>

                <h3 class="text-sm font-semibold text-foreground">Existencias por lote</h3>
                <Table>
                  <TableHeader><TableRow>
                    <TableHead>Insumo</TableHead><TableHead>Unidad</TableHead><TableHead>Almacén</TableHead>
                    <TableHead>Lote</TableHead><TableHead>Caducidad</TableHead><TableHead class="text-right">Cantidad</TableHead>
                  </TableRow></TableHeader>
                  <TableBody>
                    <TableRow v-for="l in lots" :key="l.id">
                      <TableCell class="font-medium">{{ l.material?.name }}</TableCell>
                      <TableCell>{{ l.material?.measure_unit }}</TableCell>
                      <TableCell>{{ l.branch?.name }}<span v-if="l.warehouse"> · {{ l.warehouse.name }}</span></TableCell>
                      <TableCell class="font-mono text-xs">{{ l.lot_number || '—' }}</TableCell>
                      <TableCell class="font-mono text-xs">{{ shortDate(l.expiry_date) }}</TableCell>
                      <TableCell class="text-right font-mono tabular-nums">{{ l.quantity }}</TableCell>
                    </TableRow>
                    <TableRow v-if="!lots.length"><TableCell colspan="6" class="py-4 text-center text-xs text-muted-foreground">Sin lotes registrados (ingresa stock con lote/caducidad).</TableCell></TableRow>
                  </TableBody>
                </Table>
              </TabsContent>

              <!-- Inventario avanzado: Órdenes de compra -->
              <TabsContent v-if="inventarioAvanzado" value="po" class="space-y-3 p-4">
                <div class="flex flex-wrap items-center justify-between gap-2">
                  <h3 class="text-sm font-semibold text-foreground">Órdenes de compra</h3>
                  <div class="flex flex-wrap gap-2">
                    <Button v-if="canCreate" variant="secondary" size="sm" @click="generateAutoPos">
                      <ClipboardList class="h-4 w-4" /> Generar por mínimo ({{ reposicionSugerida.length }})
                    </Button>
                    <Button v-if="canCreate" variant="primary" size="sm" @click="openPoModal"><Plus class="h-4 w-4" /> Nueva orden</Button>
                  </div>
                </div>

                <!-- TOTAL DE ÓRDENES GENERADAS (lo pide el documento, textual). -->
                <div class="flex flex-wrap gap-3 rounded-md border border-border bg-muted/30 p-3 text-xs">
                  <span>Órdenes generadas: <strong class="text-foreground">{{ poSummary.total ?? 0 }}</strong></span>
                  <span>Monto (sin canceladas): <strong class="text-foreground">{{ money(poSummary.monto) }}</strong></span>
                  <span>Automáticas por mínimo: <strong class="text-foreground">{{ poSummary.automaticas ?? 0 }}</strong></span>
                  <span v-for="(n, estado) in (poSummary.por_estado || {})" :key="estado">
                    {{ poLabel(estado) }}: <strong class="text-foreground">{{ n }}</strong>
                  </span>
                </div>

                <!-- Lo que se generaría AHORA: el botón se pulsa a sabiendas. -->
                <div v-if="reposicionSugerida.length" class="rounded-md border border-border bg-card p-3 text-xs">
                  <div class="mb-1 font-medium text-foreground">Por debajo del mínimo y sin orden abierta</div>
                  <ul class="text-muted-foreground">
                    <li v-for="f in reposicionSugerida" :key="f.material_id + ':' + f.branch_id">
                      • {{ f.name }} — hay {{ f.available }}, mínimo {{ f.min_quantity }} → se pedirían {{ f.quantity }}
                    </li>
                  </ul>
                </div>

                <div v-for="po in purchaseOrders" :key="po.id" class="rounded-md border border-border bg-card p-3 text-sm">
                  <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="font-medium text-foreground">
                      {{ po.folio }} · {{ po.supplier?.name || 'Sin proveedor' }} · {{ po.branch?.name }}
                      <Badge v-if="po.auto_generated" tone="neutral" class="ml-1">automática</Badge>
                    </div>
                    <Badge :tone="poTone(po.status)">{{ poLabel(po.status) }}</Badge>
                  </div>
                  <div class="mt-0.5 text-xs text-muted-foreground">
                    Pedido {{ shortDate(po.order_date) }} · esperado {{ shortDate(po.expected_date) }} · total {{ money(po.total) }}
                  </div>
                  <ul class="mt-1 text-xs text-foreground">
                    <li v-for="it in po.items" :key="it.id">• {{ it.material?.name }} — {{ it.quantity }} {{ it.material?.measure_unit }} @ {{ money(it.unit_cost) }}</li>
                  </ul>

                  <!-- Cotizaciones: sin al menos una, la orden no se manda a autorizar. -->
                  <div class="mt-1.5 text-xs">
                    <span v-if="po.quotes?.length" class="text-muted-foreground">
                      Cotizaciones:
                      <span v-for="q in po.quotes" :key="q.id" class="text-foreground">
                        {{ q.supplier?.name || 'proveedor' }} {{ money(q.amount) }} ({{ shortDate(q.quote_date) }})
                        <a v-if="q.file_path" :href="`/inventory/attachments/quote/${q.id}`" class="underline">ver</a>&nbsp;
                      </span>
                    </span>
                    <span v-else class="text-amber-600">Sin cotización cargada.</span>
                  </div>
                  <div v-if="po.authorized_at" class="text-xs text-muted-foreground">
                    Autorizada por {{ po.authorizer?.name || '—' }} el {{ shortDate(po.authorized_at) }}
                  </div>
                  <div v-if="po.sent_at" class="text-xs text-muted-foreground">
                    Enviada a {{ po.sent_to }} desde {{ po.sent_from }} el {{ shortDate(po.sent_at) }}
                    <span v-if="po.send_error" class="text-rose-600">— falló el correo: {{ po.send_error }}</span>
                  </div>
                  <div v-if="po.invoices?.length" class="text-xs text-muted-foreground">
                    Facturas:
                    <span v-for="f in po.invoices" :key="f.id" class="text-foreground">
                      {{ f.invoice_number }} {{ money(f.amount) }} ({{ f.status }})&nbsp;
                    </span>
                  </div>

                  <!-- Los botones siguen la MISMA máquina de estados del backend:
                       lo que el servidor no acepta, aquí no se ofrece. -->
                  <div class="mt-2 flex flex-wrap gap-2">
                    <Button v-if="canCreate && po.status === 'borrador'" variant="ghost" size="sm" @click="openQuoteModal(po)">Cargar cotización</Button>
                    <Button v-if="canEdit && canPoGoTo(po, 'por_autorizar')" variant="secondary" size="sm" :disabled="!po.quotes?.length" @click="setPoStatus(po, 'por_autorizar')">
                      Enviar a autorizar
                    </Button>
                    <Button v-if="canEdit && canPoGoTo(po, 'autorizada')" variant="primary" size="sm" @click="setPoStatus(po, 'autorizada')">Autorizar</Button>
                    <Button v-if="canEdit && canPoGoTo(po, 'borrador')" variant="ghost" size="sm" @click="setPoStatus(po, 'borrador')">Regresar a borrador</Button>
                    <Button v-if="canEdit && canPoGoTo(po, 'enviada')" variant="primary" size="sm" @click="sendPo(po)">
                      <Truck class="h-3.5 w-3.5" /> Enviar al proveedor
                    </Button>
                    <Button v-if="canEdit && canPoGoTo(po, 'recibida')" variant="primary" size="sm" @click="setPoStatus(po, 'recibida')">
                      <CheckCircle2 class="h-3.5 w-3.5" /> Recibir (ingresa stock)
                    </Button>
                    <Button v-if="canCreate && po.supplier_id" variant="ghost" size="sm" @click="openInvoiceModal(po)">Cargar factura</Button>
                    <Button v-if="canEdit && canPoGoTo(po, 'cancelada')" variant="ghost" size="sm" @click="setPoStatus(po, 'cancelada')">Cancelar</Button>
                  </div>
                </div>
                <p v-if="!purchaseOrders.length" class="py-4 text-center text-xs text-muted-foreground">Sin órdenes de compra.</p>
              </TabsContent>

              <!-- Inventario avanzado: facturas de proveedor y reporte por proveedor -->
              <TabsContent v-if="inventarioAvanzado" value="payables" class="space-y-4 p-4">
                <div class="flex flex-wrap items-center justify-between gap-2">
                  <div>
                    <h3 class="text-sm font-semibold text-foreground">Facturas de proveedor</h3>
                    <p class="text-xs text-muted-foreground">
                      Pendientes: <strong>{{ pendingInvoices.length }}</strong> por {{ money(pendingInvoicesTotal) }}
                    </p>
                  </div>
                  <Button v-if="canCreate" variant="primary" size="sm" @click="openInvoiceModal()"><Plus class="h-4 w-4" /> Cargar factura</Button>
                </div>

                <Table>
                  <TableHeader><TableRow>
                    <TableHead>Factura</TableHead><TableHead>Proveedor</TableHead><TableHead>Orden</TableHead>
                    <TableHead>Emitida</TableHead><TableHead>Vence</TableHead>
                    <TableHead class="text-right">Importe</TableHead><TableHead class="text-center">Estatus</TableHead>
                    <TableHead class="text-right">Acciones</TableHead>
                  </TableRow></TableHeader>
                  <TableBody>
                    <TableRow v-for="f in supplierInvoices" :key="f.id">
                      <TableCell class="font-mono text-xs">
                        {{ f.invoice_number }}
                        <a v-if="f.file_path" :href="`/inventory/attachments/invoice/${f.id}`" class="ml-1 underline">ver</a>
                      </TableCell>
                      <TableCell class="text-sm">{{ f.supplier?.name }}</TableCell>
                      <TableCell class="font-mono text-xs">{{ f.purchase_order?.folio || '—' }}</TableCell>
                      <TableCell class="font-mono text-xs">{{ shortDate(f.invoice_date) }}</TableCell>
                      <TableCell class="font-mono text-xs" :class="f.vencida ? 'text-rose-600 font-semibold' : ''">
                        {{ f.due_date ? shortDate(f.due_date) : '—' }}
                      </TableCell>
                      <TableCell class="text-right font-mono tabular-nums">{{ money(f.amount) }}</TableCell>
                      <TableCell class="text-center">
                        <Badge :tone="f.status === 'pagada' ? 'emerald' : f.vencida ? 'rose' : 'amber'">
                          {{ f.status }}{{ f.vencida ? ' · vencida' : '' }}
                        </Badge>
                      </TableCell>
                      <TableCell class="text-right">
                        <Button v-if="canPayInvoices && f.status === 'pendiente'" variant="ghost" size="sm" @click="payInvoice(f)">Marcar pagada</Button>
                      </TableCell>
                    </TableRow>
                    <TableRow v-if="!supplierInvoices.length">
                      <TableCell colspan="8" class="py-4 text-center text-xs text-muted-foreground">Sin facturas de proveedor cargadas.</TableCell>
                    </TableRow>
                  </TableBody>
                </Table>

                <h3 class="pt-2 text-sm font-semibold text-foreground">Compras por proveedor</h3>
                <Table>
                  <TableHeader><TableRow>
                    <TableHead>Proveedor</TableHead>
                    <TableHead class="text-right">Órdenes</TableHead><TableHead class="text-right">Monto OC</TableHead>
                    <TableHead class="text-right">Facturas</TableHead>
                    <TableHead class="text-right">Pendiente</TableHead><TableHead class="text-right">Pagado</TableHead>
                    <TableHead class="text-center">Vencidas</TableHead>
                  </TableRow></TableHeader>
                  <TableBody>
                    <TableRow v-for="r in comprasPorProveedor" :key="r.supplier_id">
                      <TableCell class="text-sm font-medium">{{ r.supplier }}</TableCell>
                      <TableCell class="text-right font-mono tabular-nums">{{ r.ordenes }}</TableCell>
                      <TableCell class="text-right font-mono tabular-nums">{{ money(r.ordenes_monto) }}</TableCell>
                      <TableCell class="text-right font-mono tabular-nums">{{ r.facturas }}</TableCell>
                      <TableCell class="text-right font-mono tabular-nums">{{ money(r.monto_pendiente) }} <span class="text-[10px] text-muted-foreground">({{ r.pendientes }})</span></TableCell>
                      <TableCell class="text-right font-mono tabular-nums">{{ money(r.monto_pagado) }} <span class="text-[10px] text-muted-foreground">({{ r.pagadas }})</span></TableCell>
                      <TableCell class="text-center">
                        <Badge v-if="r.vencidas" tone="rose">{{ r.vencidas }}</Badge>
                        <span v-else class="text-xs text-muted-foreground">—</span>
                      </TableCell>
                    </TableRow>
                    <TableRow v-if="!comprasPorProveedor.length">
                      <TableCell colspan="7" class="py-4 text-center text-xs text-muted-foreground">Sin proveedores registrados.</TableCell>
                    </TableRow>
                  </TableBody>
                </Table>
              </TabsContent>

              <!-- Inventario avanzado: Costeo por procedimiento -->
              <TabsContent v-if="inventarioAvanzado" value="costing" class="space-y-3 p-4">
                <h3 class="text-sm font-semibold text-foreground">Costeo de insumos por procedimiento</h3>
                <p class="text-xs text-muted-foreground">
                  Consumo real × costo POR USO, por procedimiento: un desechable cuenta completo, un reutilizable con
                  vida finita la parte proporcional y uno de uso indefinido cero (es activo fijo). La última columna
                  muestra lo que se sumaba antes, a costo de compra.
                </p>
                <Table>
                  <TableHeader><TableRow>
                    <TableHead>Procedimiento</TableHead><TableHead>Paciente</TableHead><TableHead>Unidad</TableHead>
                    <TableHead>Fecha</TableHead><TableHead class="text-right">Insumos</TableHead><TableHead class="text-right">Costo por uso</TableHead>
                    <TableHead class="text-right">A costo de compra</TableHead>
                  </TableRow></TableHeader>
                  <TableBody>
                    <TableRow v-for="c in costing" :key="c.study_id">
                      <TableCell class="font-mono text-xs">#{{ c.study_id }}</TableCell>
                      <TableCell class="font-medium">{{ c.patient }}</TableCell>
                      <TableCell>{{ c.branch }}</TableCell>
                      <TableCell class="font-mono text-xs">{{ shortDate(c.date) }}</TableCell>
                      <TableCell class="text-right">{{ c.items }}</TableCell>
                      <TableCell class="text-right font-mono tabular-nums">{{ money(c.total_cost) }}</TableCell>
                      <TableCell class="text-right font-mono tabular-nums text-muted-foreground">{{ money(c.purchase_cost) }}</TableCell>
                    </TableRow>
                    <TableRow v-if="!costing.length"><TableCell colspan="7" class="py-4 text-center text-xs text-muted-foreground">Sin consumos registrados.</TableCell></TableRow>
                  </TableBody>
                </Table>
              </TabsContent>
            </div>
          </Tabs>
        </CardContent>
      </Card>
    </div>

    <!-- DIÁLOGO 1: ENTRADA STOCK -->
    <Dialog v-model:open="entryModal" variant="modal" title="Entrada de Inventario">
      <template #default="{ close }">
        <div class="flex max-h-[92vh] flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">Entrada de Inventario</h2>
          </div>

          <div class="flex-1 space-y-4 overflow-y-auto px-6 py-5">
            <div class="space-y-1.5">
              <Label>Seleccionar Material</Label>
              <Select v-model="entryFormPayload.material_id">
                <option v-for="m in materials" :key="m.id" :value="m.id">{{ m.name }}</option>
              </Select>
            </div>
            <div class="space-y-1.5">
              <Label>Unidad Destino</Label>
              <Select v-model="entryFormPayload.branch_id">
                <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
              </Select>
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5">
                <Label>Cantidad</Label>
                <Input v-model="entryFormPayload.quantity" type="number" step="0.01" />
              </div>
              <div class="space-y-1.5">
                <Label>Factura / Remisión</Label>
                <Input v-model="entryFormPayload.invoice_number" />
              </div>
            </div>
            <div class="space-y-1.5">
              <Label>Fecha de Entrada</Label>
              <Input v-model="entryFormPayload.entry_date" type="date" />
            </div>
            <!-- Inventario avanzado: almacén, lote y caducidad -->
            <template v-if="inventarioAvanzado">
              <div class="space-y-1.5">
                <Label>Almacén (opcional)</Label>
                <Select v-model="entryFormPayload.warehouse_id">
                  <option :value="null">— Almacén general —</option>
                  <option v-for="w in warehouses.filter(w => w.branch_id === entryFormPayload.branch_id)" :key="w.id" :value="w.id">{{ w.name }} ({{ w.type }})</option>
                </Select>
              </div>
              <div class="grid grid-cols-2 gap-3">
                <div class="space-y-1.5">
                  <Label>Lote (opcional)</Label>
                  <Input v-model="entryFormPayload.lot_number" />
                </div>
                <div class="space-y-1.5">
                  <Label>Caducidad (opcional)</Label>
                  <Input v-model="entryFormPayload.expiry_date" type="date" />
                </div>
              </div>
            </template>
            <div class="space-y-1.5">
              <Label>Anotaciones / Observaciones</Label>
              <Textarea v-model="entryFormPayload.notes" rows="3" />
            </div>
          </div>

          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="saveEntry">Ingresar Stock</Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO 2: TRASPASO -->
    <Dialog v-model:open="transferModal" variant="modal" title="Traspaso entre Unidades">
      <template #default="{ close }">
        <div class="flex max-h-[92vh] flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">Traspaso entre Unidades</h2>
          </div>

          <div class="flex-1 space-y-4 overflow-y-auto px-6 py-5">
            <div class="space-y-1.5">
              <Label>Material a Traspasar</Label>
              <Select v-model="transferFormPayload.material_id">
                <option v-for="m in materials" :key="m.id" :value="m.id">{{ m.name }}</option>
              </Select>
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5">
                <Label>Origen</Label>
                <Select v-model="transferFormPayload.from_branch_id">
                  <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
                </Select>
              </div>
              <div class="space-y-1.5">
                <Label>Destino</Label>
                <Select v-model="transferFormPayload.to_branch_id">
                  <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
                </Select>
              </div>
            </div>
            <div class="space-y-1.5">
              <Label>Cantidad a Enviar</Label>
              <Input v-model="transferFormPayload.quantity" type="number" step="0.01" />
            </div>
            <div class="space-y-1.5">
              <Label>Motivo del Traspaso / Notas</Label>
              <Textarea v-model="transferFormPayload.notes" rows="3" />
            </div>
          </div>

          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="saveTransfer">Completar Traspaso</Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO 3: MATERIAL (alta y edición comparten formulario y reglas) -->
    <Dialog v-model:open="materialModal" variant="modal" :title="materialFormPayload.id ? 'Editar Material' : 'Registrar Nuevo Material'">
      <template #default="{ close }">
        <div class="flex max-h-[92vh] flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">
              {{ materialFormPayload.id ? 'Editar Material' : 'Registrar Nuevo Material' }}
            </h2>
          </div>

          <div class="flex-1 space-y-4 overflow-y-auto px-6 py-5">
            <div class="space-y-1.5">
              <Label>Nombre del Material</Label>
              <Input v-model="materialFormPayload.name" />
            </div>

            <!-- Clasificación de dos niveles (se administra en Catálogos) -->
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5">
                <Label>Categoría</Label>
                <Select v-model="materialFormPayload.product_category_id" @change="onCategoryChange">
                  <option :value="null">— Sin clasificar —</option>
                  <option v-for="c in productCategories" :key="c.id" :value="c.id">{{ c.name }}</option>
                </Select>
              </div>
              <div class="space-y-1.5">
                <Label>Subcategoría</Label>
                <Select v-model="materialFormPayload.product_subcategory_id" :disabled="!subcategoryOptions.length">
                  <option :value="null">— Ninguna —</option>
                  <option v-for="s in subcategoryOptions" :key="s.id" :value="s.id">{{ s.name }}</option>
                </Select>
              </div>
            </div>

            <div class="space-y-1.5">
              <Label>Proveedor</Label>
              <Input v-model="materialFormPayload.provider" />
            </div>
            <div v-if="inventarioAvanzado && suppliers.length" class="space-y-1.5">
              <Label>Proveedor del catálogo (opcional)</Label>
              <Select v-model="materialFormPayload.supplier_id">
                <option :value="null">— Ninguno —</option>
                <option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}</option>
              </Select>
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5">
                <Label>Unidad (Pza, Caja, Litro...)</Label>
                <Input v-model="materialFormPayload.measure_unit" />
              </div>
              <div class="space-y-1.5">
                <Label>Presentación (e.g. 50 pzs)</Label>
                <Input v-model="materialFormPayload.presentation" />
              </div>
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5">
                <Label>Código de barras</Label>
                <!-- La pistola escribe aquí igual que en el buscador: es un teclado. -->
                <Input v-model="materialFormPayload.barcode" placeholder="Escanear o teclear" />
              </div>
              <div class="space-y-1.5">
                <Label>Registro sanitario</Label>
                <Input v-model="materialFormPayload.sanitary_reg" />
              </div>
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5">
                <Label>Costo Unitario ($)</Label>
                <Input v-model="materialFormPayload.cost" type="number" step="0.01" />
              </div>
              <div class="space-y-1.5">
                <Label>Cant. Mínima Alerta</Label>
                <Input v-model="materialFormPayload.min_quantity" type="number" step="0.01" />
                <p class="text-[11px] text-muted-foreground">Al bajar de aquí se genera la orden de compra.</p>
              </div>
            </div>

            <!-- PRECIO DE VENTA: al capturar el costo, el precio se despliega solo
                 (costo × factor). El factor se hereda de la categoría o de
                 configuración, y el precio se puede sobrescribir a mano. -->
            <div class="rounded-md border border-border bg-muted/30 p-3">
              <div class="grid grid-cols-2 gap-3">
                <div class="space-y-1.5">
                  <Label>Factor de venta</Label>
                  <Input v-model="materialFormPayload.price_factor" type="number" step="0.001" placeholder="Heredar" />
                  <p class="text-[11px] text-muted-foreground">
                    Vigente: <strong>×{{ formPriceFactor }}</strong> ({{ formPriceFactorSource }}).
                    Vacío = hereda.
                  </p>
                </div>
                <div class="space-y-1.5">
                  <Label>Precio de venta ($)</Label>
                  <Input
                    v-model="materialFormPayload.sale_price"
                    type="number"
                    step="0.01"
                    :placeholder="String(formSuggestedSalePrice)"
                  />
                  <p class="text-[11px] text-muted-foreground">
                    Calculado: <strong>{{ money(formSuggestedSalePrice) }}</strong>.
                    Vacío = sigue al costo; con valor, queda fijo.
                  </p>
                </div>
              </div>
              <p class="mt-2 text-xs font-medium text-foreground">
                Precio que quedará: {{ money(formEffectiveSalePrice) }}
              </p>
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5">
                <Label>Caducidad</Label>
                <Input v-model="materialFormPayload.expiry_date" type="date" />
              </div>
              <div class="space-y-1.5">
                <Label>Referencia del fabricante</Label>
                <Input v-model="materialFormPayload.manufacturer_ref" />
              </div>
            </div>

            <!-- Bloque clínico: SOLO si la categoría es de medicamento. La bandera
                 vive en la categoría, no en el nombre del producto. -->
            <div v-if="selectedCategoryIsMedication" class="space-y-4 rounded-md border border-border bg-muted/40 p-4">
              <h3 class="text-sm font-semibold text-foreground">Datos del medicamento (COFEPRIS)</h3>
              <div class="grid grid-cols-2 gap-3">
                <div class="space-y-1.5">
                  <Label>Denominación genérica</Label>
                  <Input v-model="materialFormPayload.generic_name" />
                </div>
                <div class="space-y-1.5">
                  <Label>Denominación distintiva</Label>
                  <Input v-model="materialFormPayload.brand_name" />
                </div>
              </div>
              <div class="grid grid-cols-3 gap-3">
                <div class="space-y-1.5">
                  <Label>Forma farmacéutica</Label>
                  <Input v-model="materialFormPayload.pharmaceutical_form" />
                </div>
                <div class="space-y-1.5">
                  <Label>Concentración</Label>
                  <Input v-model="materialFormPayload.concentration" />
                </div>
                <div class="space-y-1.5">
                  <Label>Vía de administración</Label>
                  <Input v-model="materialFormPayload.administration_route" />
                </div>
              </div>
              <div class="space-y-1.5">
                <Label>Fracción del art. 226 (Ley General de Salud)</Label>
                <Select v-model="materialFormPayload.cofepris_fraction">
                  <option :value="null">— Sin clasificar —</option>
                  <option v-for="f in cofeprisFractions" :key="f.value" :value="f.value">{{ f.label }}</option>
                </Select>
                <p v-if="selectedFraction" class="text-xs" :class="selectedFraction.control_book ? 'font-medium text-rose-600' : 'text-muted-foreground'">
                  {{ selectedFraction.requirement }}
                </p>
                <p v-else class="text-xs text-muted-foreground">
                  Si el empaque no la indica, déjala sin clasificar: no se adivina.
                </p>
              </div>
              <label class="flex items-center gap-2.5 text-sm text-foreground">
                <input v-model="materialFormPayload.is_high_risk" type="checkbox" class="cr-check" />
                Medicamento de alto riesgo
              </label>
            </div>

            <label class="flex items-center gap-2.5 text-sm text-foreground">
              <input v-model="materialFormPayload.is_sterile" type="checkbox" class="cr-check" />
              Producto estéril
            </label>

            <!-- Cómo se consume. Decide dos cosas: si el producto se rastrea pieza
                 por pieza, y cuánto de su costo le toca a cada procedimiento. -->
            <div class="rounded-md border border-border bg-muted/30 p-3">
              <h4 class="mb-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Tipo de uso</h4>
              <div class="space-y-2">
                <label
                  v-for="t in reuseTypes"
                  :key="t.value"
                  class="flex cursor-pointer items-start gap-2.5 rounded-md border p-2 text-sm transition-colors"
                  :class="materialFormPayload.reuse_type === t.value ? 'border-teal-600 bg-teal-50/60' : 'border-transparent hover:bg-muted'"
                >
                  <input v-model="materialFormPayload.reuse_type" :value="t.value" type="radio" class="mt-0.5" />
                  <span>
                    <span class="font-medium text-foreground">{{ t.label }}</span>
                    <span class="block text-[11px] text-muted-foreground">{{ t.hint }}</span>
                  </span>
                </label>
              </div>

              <!-- Solo el tipo de vida finita pide un máximo: en los otros dos mentiría. -->
              <div v-if="exigeMaximoDeUsos" class="mt-3 space-y-1.5">
                <Label>¿Cuántos usos aguanta cada pieza?</Label>
                <Input v-model="materialFormPayload.max_uses" type="number" min="1" step="1" class="font-mono tabular-nums" />
                <p class="text-[11px] text-muted-foreground">
                  <template v-if="parseInt(materialFormPayload.max_uses, 10) > 0">
                    Costo por procedimiento: {{ money(costoPorUsoPreview) }} de los
                    {{ money(materialFormPayload.cost || 0) }} que cuesta la pieza.
                  </template>
                  <template v-else>
                    Sin este dato se cobra completo en cada procedimiento: no se inventa una vida útil.
                  </template>
                </p>
              </div>
              <p v-else-if="materialFormPayload.reuse_type === 'reutilizable'" class="mt-3 text-[11px] text-muted-foreground">
                Es activo fijo: no suma al costo de insumos del procedimiento.
              </p>
            </div>
            <label class="flex items-center gap-2.5 text-sm text-foreground">
              <input v-model="materialFormPayload.active" type="checkbox" class="cr-check" />
              Material Activo
            </label>
          </div>

          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="saveMaterial">
              {{ materialFormPayload.id ? 'Guardar cambios' : 'Crear Material' }}
            </Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO 4: PROVEEDOR -->
    <Dialog v-model:open="supplierModal" variant="modal" title="Proveedor">
      <template #default="{ close }">
        <div class="flex max-h-[92vh] flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">{{ supplierForm.id ? 'Editar proveedor' : 'Nuevo proveedor' }}</h2>
          </div>
          <div class="flex-1 space-y-4 overflow-y-auto px-6 py-5">
            <div class="space-y-1.5"><Label>Nombre</Label><Input v-model="supplierForm.name" /></div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5"><Label>Contacto</Label><Input v-model="supplierForm.contact_name" /></div>
              <div class="space-y-1.5"><Label>Teléfono</Label><Input v-model="supplierForm.phone" /></div>
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5"><Label>Correo</Label><Input v-model="supplierForm.email" type="email" /></div>
              <div class="space-y-1.5"><Label>RFC</Label><Input v-model="supplierForm.rfc" /></div>
            </div>
            <div class="space-y-1.5"><Label>Dirección</Label><Input v-model="supplierForm.address" /></div>
            <div class="space-y-1.5"><Label>Notas</Label><Textarea v-model="supplierForm.notes" rows="2" /></div>
            <label class="flex items-center gap-2.5 text-sm text-foreground">
              <input v-model="supplierForm.active" type="checkbox" class="cr-check" /> Activo
            </label>
          </div>
          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" :disabled="!supplierForm.name" @click="saveSupplier">Guardar</Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO 5: ALMACÉN -->
    <Dialog v-model:open="warehouseModal" variant="modal" title="Almacén">
      <template #default="{ close }">
        <div class="flex max-h-[92vh] flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">Nuevo almacén</h2>
          </div>
          <div class="flex-1 space-y-4 overflow-y-auto px-6 py-5">
            <div class="space-y-1.5">
              <Label>Unidad</Label>
              <Select v-model="warehouseForm.branch_id"><option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option></Select>
            </div>
            <div class="space-y-1.5"><Label>Nombre</Label><Input v-model="warehouseForm.name" /></div>
            <div class="space-y-1.5">
              <Label>Tipo</Label>
              <Select v-model="warehouseForm.type">
                <option value="general">General</option><option value="ceye">CEYE</option><option value="quirofano">Quirófano</option>
              </Select>
            </div>
          </div>
          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" :disabled="!warehouseForm.name || !warehouseForm.branch_id" @click="saveWarehouse">Crear</Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO 6: ORDEN DE COMPRA -->
    <Dialog v-model:open="poModal" variant="modal" title="Orden de compra">
      <template #default="{ close }">
        <div class="flex max-h-[92vh] flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">Nueva orden de compra</h2>
          </div>
          <div class="flex-1 space-y-4 overflow-y-auto px-6 py-5">
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5">
                <Label>Proveedor</Label>
                <Select v-model="poForm.supplier_id">
                  <option :value="null">— Sin proveedor —</option>
                  <option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}</option>
                </Select>
              </div>
              <div class="space-y-1.5">
                <Label>Unidad destino</Label>
                <Select v-model="poForm.branch_id"><option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option></Select>
              </div>
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5"><Label>Fecha de pedido</Label><Input v-model="poForm.order_date" type="date" /></div>
              <div class="space-y-1.5"><Label>Fecha esperada</Label><Input v-model="poForm.expected_date" type="date" /></div>
            </div>

            <div class="space-y-2 rounded-md border border-border p-3">
              <Label class="text-xs">Agregar renglón</Label>
              <div class="grid grid-cols-12 gap-2">
                <Select v-model="poItemDraft.material_id" class="col-span-6">
                  <option v-for="m in materials" :key="m.id" :value="m.id">{{ m.name }}</option>
                </Select>
                <Input v-model="poItemDraft.quantity" type="number" step="0.01" placeholder="Cant." class="col-span-2" />
                <Input v-model="poItemDraft.unit_cost" type="number" step="0.01" placeholder="Costo" class="col-span-3" />
                <Button variant="secondary" size="sm" class="col-span-1" @click="addPoItem"><Plus class="h-4 w-4" /></Button>
              </div>
              <div v-for="(it, i) in poForm.items" :key="i" class="flex items-center justify-between rounded bg-muted/40 px-2 py-1 text-xs">
                <span>{{ it.name }} — {{ it.quantity }} @ {{ money(it.unit_cost) }} = {{ money(it.quantity * it.unit_cost) }}</span>
                <button type="button" class="text-muted-foreground hover:text-rose-600" @click="removePoItem(i)"><Trash2 class="h-3.5 w-3.5" /></button>
              </div>
              <p v-if="!poForm.items.length" class="text-center text-xs text-muted-foreground">Sin renglones.</p>
              <div v-if="poForm.items.length" class="text-right text-sm font-semibold text-foreground">Total: {{ money(poTotal) }}</div>
            </div>

            <div class="space-y-1.5"><Label>Notas</Label><Textarea v-model="poForm.notes" rows="2" /></div>
          </div>
          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" :disabled="!poForm.items.length || !poForm.branch_id" @click="savePo">Crear orden</Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO 7: COTIZACIÓN DEL PROVEEDOR (requisito para mandar a autorizar) -->
    <Dialog v-model:open="quoteModal" variant="modal" title="Cotización">
      <template #default="{ close }">
        <div class="flex max-h-[92vh] flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">Cargar cotización</h2>
            <p class="text-xs text-muted-foreground">Sin cotización, la orden no se puede mandar a autorizar.</p>
          </div>
          <div class="flex-1 space-y-4 overflow-y-auto px-6 py-5">
            <div class="space-y-1.5">
              <Label>Proveedor</Label>
              <Select v-model="quoteForm.supplier_id">
                <option :value="null">Sin proveedor</option>
                <option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}</option>
              </Select>
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5"><Label>Folio de la cotización</Label><Input v-model="quoteForm.folio" /></div>
              <div class="space-y-1.5"><Label>Importe ($)</Label><Input v-model="quoteForm.amount" type="number" step="0.01" /></div>
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5"><Label>Fecha</Label><Input v-model="quoteForm.quote_date" type="date" /></div>
              <div class="space-y-1.5"><Label>Vigente hasta</Label><Input v-model="quoteForm.valid_until" type="date" /></div>
            </div>
            <div class="space-y-1.5">
              <Label>Archivo de la cotización (PDF o imagen)</Label>
              <input type="file" accept=".pdf,.jpg,.jpeg,.png" class="text-sm" @change="onQuoteFile" />
              <p class="text-[11px] text-muted-foreground">Opcional: llega cotización por teléfono y el precio no se pierde por falta de papel.</p>
            </div>
            <div class="space-y-1.5"><Label>Notas</Label><Textarea v-model="quoteForm.notes" rows="2" /></div>
          </div>
          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" :disabled="quoteForm.amount === ''" @click="saveQuote">Guardar cotización</Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO 8: FACTURA DE PROVEEDOR (pendiente de pago, ligada a su orden) -->
    <Dialog v-model:open="invoiceModal" variant="modal" title="Factura de proveedor">
      <template #default="{ close }">
        <div class="flex max-h-[92vh] flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">Cargar factura de proveedor</h2>
            <p class="text-xs text-muted-foreground">Entra como pendiente de pago y aparece en el reporte por proveedor.</p>
          </div>
          <div class="flex-1 space-y-4 overflow-y-auto px-6 py-5">
            <div class="space-y-1.5">
              <Label>Proveedor</Label>
              <Select v-model="invoiceForm.supplier_id">
                <option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}</option>
              </Select>
            </div>
            <div class="space-y-1.5">
              <Label>Orden de compra</Label>
              <Select v-model="invoiceForm.purchase_order_id">
                <option :value="null">Sin orden (compra de mostrador)</option>
                <option v-for="po in purchaseOrders" :key="po.id" :value="po.id">{{ po.folio }} — {{ money(po.total) }}</option>
              </Select>
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5"><Label>Número de factura</Label><Input v-model="invoiceForm.invoice_number" /></div>
              <div class="space-y-1.5"><Label>Importe ($)</Label><Input v-model="invoiceForm.amount" type="number" step="0.01" /></div>
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5"><Label>Fecha de la factura</Label><Input v-model="invoiceForm.invoice_date" type="date" /></div>
              <div class="space-y-1.5"><Label>Vence</Label><Input v-model="invoiceForm.due_date" type="date" /></div>
            </div>
            <div class="space-y-1.5">
              <Label>Archivo de la factura (PDF, XML o imagen)</Label>
              <input type="file" accept=".pdf,.xml,.jpg,.jpeg,.png" class="text-sm" @change="onInvoiceFile" />
            </div>
            <div class="space-y-1.5"><Label>Notas</Label><Textarea v-model="invoiceForm.notes" rows="2" /></div>
          </div>
          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" :disabled="!invoiceForm.supplier_id || !invoiceForm.invoice_number" @click="saveInvoice">
              <Receipt class="h-4 w-4" /> Guardar factura
            </Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO 9: CONFIGURACIÓN DEL MÓDULO (sin programador) -->
    <Dialog v-model:open="configModal" variant="modal" title="Configuración de inventario">
      <template #default="{ close }">
        <div class="flex max-h-[92vh] flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">Configuración de inventario</h2>
            <p class="text-xs text-muted-foreground">Factor de venta, correo del almacén y reposición automática.</p>
          </div>
          <div class="flex-1 space-y-4 overflow-y-auto px-6 py-5">
            <div class="space-y-1.5">
              <Label>Factor de precio de venta por omisión</Label>
              <Input v-model="configForm.precio_venta_factor" type="number" step="0.001" />
              <p class="text-[11px] text-muted-foreground">
                Se usa cuando el producto y su categoría no traen factor propio.
                El de la categoría se edita en Catálogos.
              </p>
            </div>
            <div class="space-y-1.5">
              <Label>Correo de salida del almacén</Label>
              <Input v-model="configForm.correo_almacen" type="email" placeholder="almacen@…" />
              <p class="text-[11px] text-muted-foreground">Remitente de las órdenes de compra que se envían al proveedor.</p>
            </div>
            <div class="space-y-1.5">
              <Label>Reposición automática por mínimo</Label>
              <Select v-model="configForm.oc_automatica_enabled">
                <option :value="true">Encendida — genera borradores al bajar del mínimo</option>
                <option :value="false">Apagada</option>
              </Select>
            </div>
            <div class="space-y-1.5">
              <Label>Nivel objetivo (múltiplo del mínimo)</Label>
              <Input v-model="configForm.oc_factor_reposicion" type="number" step="0.1" min="1" />
              <p class="text-[11px] text-muted-foreground">
                Con 2, una existencia mínima de 10 se repone hasta 20. Pedir solo hasta el
                mínimo deja el producto pegado al límite y vuelve a disparar la orden.
              </p>
            </div>
          </div>
          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="saveConfig">Guardar configuración</Button>
          </div>
        </div>
      </template>
    </Dialog>
    <!-- Alta de pieza de instrumental reutilizable -->
    <Dialog v-model:open="pieceModal" variant="modal" title="Registrar pieza">
      <div class="flex flex-col">
        <div class="shrink-0 border-b border-border px-6 py-4">
          <h2 class="text-base font-semibold text-foreground">Registrar pieza</h2>
          <p class="mt-1 text-sm text-muted-foreground">
            Cada pieza física se identifica una sola vez. El código puede ser de barras,
            un número grabado o una etiqueta: lo que ya usen en la unidad.
          </p>
        </div>
        <div class="space-y-3 px-6 py-5">
          <div class="space-y-1.5">
            <Label>Producto</Label>
            <select v-model="pieceForm.material_id" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm">
              <option v-for="m in reusableMaterials" :key="m.id" :value="m.id">
                {{ m.name }}{{ m.max_uses ? ' · ' + m.max_uses + ' usos' : '' }}
              </option>
            </select>
            <p v-if="!reusableMaterials.length" class="text-[11px] text-amber-700">
              No hay productos reutilizables todavía. Clasifica uno en el catálogo primero.
            </p>
            <p v-if="errors?.material_id" class="text-xs text-rose-600">{{ errors.material_id }}</p>
          </div>
          <div class="space-y-1.5">
            <Label>Código de la pieza</Label>
            <Input v-model="pieceForm.code" placeholder="p. ej. PIN-001" class="font-mono" />
            <p v-if="errors?.code" class="text-xs text-rose-600">{{ errors.code }}</p>
          </div>
          <div class="grid grid-cols-2 gap-3">
            <div class="space-y-1.5">
              <Label>Fecha de compra</Label>
              <Input v-model="pieceForm.acquired_at" type="date" />
            </div>
            <div class="space-y-1.5">
              <Label>Costo de la pieza</Label>
              <Input v-model="pieceForm.acquisition_cost" type="number" step="0.01" min="0" class="font-mono tabular-nums" />
            </div>
          </div>
          <div class="space-y-1.5">
            <Label>Notas</Label>
            <Input v-model="pieceForm.notes" placeholder="Opcional" />
          </div>
        </div>
        <div class="flex shrink-0 justify-end gap-2 border-t border-border px-6 py-4">
          <Button variant="secondary" @click="pieceModal = false">Cancelar</Button>
          <Button variant="primary" :disabled="!pieceForm.material_id || !pieceForm.code.trim()" @click="savePiece">Registrar</Button>
        </div>
      </div>
    </Dialog>

    <!-- Retiro de pieza: exige motivo y NO la borra -->
    <Dialog v-model:open="retireModal" variant="modal" title="Retirar pieza">
      <div class="flex flex-col">
        <div class="shrink-0 border-b border-border px-6 py-4">
          <h2 class="text-base font-semibold text-foreground">Retirar la pieza {{ retireForm.code }}</h2>
          <p class="mt-1 text-sm text-muted-foreground">
            Sale del inventario pero conserva su historia: es lo que permite saber cuántos
            usos aguantan de verdad las piezas contra lo que promete el fabricante.
          </p>
        </div>
        <div class="space-y-1.5 px-6 py-5">
          <Label>¿Por qué se retira?</Label>
          <Input v-model="retireForm.motivo" placeholder="Agotada, dañada, perdida, obsoleta…" />
          <p v-if="errors?.motivo" class="text-xs text-rose-600">{{ errors.motivo }}</p>
        </div>
        <div class="flex shrink-0 justify-end gap-2 border-t border-border px-6 py-4">
          <Button variant="secondary" @click="retireModal = false">Cancelar</Button>
          <Button variant="primary" :disabled="retireForm.motivo.trim().length < 5" @click="retirarPieza">Retirar</Button>
        </div>
      </div>
    </Dialog>
    <!-- CHAROLA: alta / edición (contenido definido por CEYE) -->
    <Dialog v-model:open="trayModal" variant="modal" title="Charola" content-class="max-w-2xl">
      <div class="space-y-4 p-5">
        <h2 class="text-base font-semibold text-foreground">{{ trayForm.id ? `Editar charola ${trayForm.code}` : 'Nueva charola' }}</h2>
        <div class="grid gap-3 sm:grid-cols-[10rem_1fr]">
          <div class="space-y-1.5"><Label>Código</Label><Input v-model="trayForm.code" class="font-mono uppercase" maxlength="40" placeholder="ej. CH-RINO-01" /></div>
          <div class="space-y-1.5"><Label>Nombre</Label><Input v-model="trayForm.name" maxlength="160" placeholder="ej. Charola de rinoplastia" /></div>
        </div>
        <div class="space-y-1.5"><Label>Descripción (opcional)</Label><Input v-model="trayForm.description" maxlength="500" /></div>

        <div class="space-y-2 rounded-md border border-border p-3">
          <p class="text-xs font-medium uppercase tracking-wide text-muted-foreground">Contenido</p>
          <div class="grid grid-cols-1 gap-2 sm:grid-cols-[9rem_1fr_6rem_auto] sm:items-end">
            <Select v-model="trayItemDraft.kind">
              <option value="instrumental">Instrumental</option>
              <option value="consumible">Consumible</option>
            </Select>
            <MaterialPicker v-model="trayItemDraft.material_id" :materials="materials" />
            <Input v-model.number="trayItemDraft.quantity" type="number" min="1" class="font-mono" />
            <Button variant="secondary" size="sm" :disabled="!trayItemDraft.material_id" @click="addTrayItem"><Plus class="h-4 w-4" /> Agregar</Button>
          </div>
          <table class="w-full text-sm">
            <tbody>
              <tr v-for="(it, i) in trayForm.items" :key="i" class="border-t border-border">
                <td class="py-1 pr-2"><Badge :tone="it.kind === 'instrumental' ? 'teal' : 'sky'">{{ it.kind === 'instrumental' ? 'Instrumental' : 'Consumible' }}</Badge></td>
                <td class="py-1 pr-2 text-foreground">{{ it.name }}</td>
                <td class="w-24 py-1 pr-2"><Input v-model.number="it.quantity" type="number" min="1" class="h-8 text-center font-mono" /></td>
                <td class="w-8 py-1 text-right"><button type="button" class="text-muted-foreground hover:text-rose-600" @click="trayForm.items.splice(i, 1)">✕</button></td>
              </tr>
              <tr v-if="!trayForm.items.length"><td colspan="4" class="py-3 text-center text-xs text-muted-foreground">Agrega el instrumental y los consumibles de la charola.</td></tr>
            </tbody>
          </table>
          <p class="text-xs text-muted-foreground">Los consumibles se proponen en la cirugía y se descuentan solo si se usaron, al marcar «Procedimiento terminado».</p>
        </div>
        <p v-if="trayError" class="text-xs text-rose-600">{{ trayError }}</p>
        <div class="flex justify-end gap-2">
          <Button variant="ghost" @click="trayModal = false">Cancelar</Button>
          <Button :disabled="!trayForm.code || !trayForm.name" @click="saveTray">Guardar</Button>
        </div>
      </div>
    </Dialog>

  </AppLayout>
</template>

<script>
import { router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Textarea } from '@/Components/ui/textarea';
import { Dialog } from '@/Components/ui/dialog';
import { Tabs, TabsList, TabsTrigger, TabsContent } from '@/Components/ui/tabs';
import { Table, TableHeader, TableBody, TableRow, TableHead, TableCell } from '@/Components/ui/table';
import MaterialPicker from '@/Components/MaterialPicker.vue';
import {
  Package, AlertTriangle, Truck, ListChecks, Database, History, ShieldCheck, Layers,
  Plus, ArrowLeftRight, FlaskConical, Search, PackageX, BedDouble,
  CheckCircle2, AlertCircle, CalendarClock, DollarSign, ClipboardList, Pencil, Trash2, Settings, Receipt,
  Wrench,
} from 'lucide-vue-next';

/**
 * Formulario de material EN BLANCO (alta). Vive fuera del componente para que
 * `data()` y `openMaterialModal()` partan exactamente del mismo objeto: si el
 * alta y el reseteo se escriben por separado, un campo se queda pegado del
 * producto anterior y se guarda una fracción COFEPRIS que nadie capturó.
 *
 * Los clínicos nacen en null (no en ''): lo que no consta en el empaque queda
 * NULO en la base, nunca adivinado ni convertido en cadena vacía.
 */
function emptyMaterialForm() {
  return {
    id: null,
    name: '',
    product_category_id: null,
    product_subcategory_id: null,
    provider: '',
    supplier_id: null,
    measure_unit: '',
    presentation: '',
    barcode: '',
    sanitary_reg: '',
    manufacturer_ref: '',
    is_sterile: false,
    // Tipo de uso: desechable por omisión (lo que son casi todos los productos).
    // `max_uses` solo aplica a «reutilizable con vida finita»; el backend lo anula
    // en los otros dos tipos.
    reuse_type: 'desechable',
    max_uses: '',
    generic_name: '',
    brand_name: '',
    pharmaceutical_form: '',
    concentration: '',
    administration_route: '',
    cofepris_fraction: null,
    is_high_risk: false,
    expiry_date: '',
    cost: '',
    // Factor de venta PROPIO del producto y precio fijado A MANO. Vacío en los
    // dos casos significa «hereda» / «calculado»: se mandan como null (el
    // backend traduce la cadena vacía, pero mandarla ya vacía evita el viaje).
    price_factor: '',
    sale_price: '',
    min_quantity: '',
    active: true,
  };
}

export default {
  components: {
    AppLayout,
    Card, CardContent,
    Button, Badge, Input, Label, Select, Textarea, Dialog,
    Tabs, TabsList, TabsTrigger, TabsContent,
    Table, TableHeader, TableBody, TableRow, TableHead, TableCell,
    Package, AlertTriangle, Truck, ListChecks, Database, History, ShieldCheck, Layers, MaterialPicker,
    Plus, ArrowLeftRight, FlaskConical, Search, PackageX, BedDouble,
    CheckCircle2, AlertCircle, CalendarClock, DollarSign, ClipboardList, Pencil, Trash2, Settings, Receipt,
    Wrench,
  },
  props: {
    materials: Array,
    branches: Array,
    recentEntries: Array,
    warehouses: Array,
    ceyeLoads: Array,
    trays: { type: Array, default: () => [] },
    trayStatuses: { type: Object, default: () => ({}) },
    beds: Array,
    crashCarts: Array,
    bedAreas: Object,
    bedStatuses: Object,
    crashCartItems: Object,
    // Clasificación de producto y COFEPRIS (fase 1: NO depende del flag de
    // inventario avanzado). Con `default` para que la pantalla no reviente si el
    // controlador deja de mandarlos: se degrada a "sin clasificar", no a error.
    productCategories: { type: Array, default: () => [] },
    cofeprisFractions: { type: Array, default: () => [] },
    caducidadUmbrales: { type: Object, default: () => ({ ambar: 30, amarillo: 90 }) },
    expiringMaterials: { type: Array, default: () => [] },
    // Tipos de producto (desechable / vida finita / reutilizable) y piezas
    // individuales del instrumental. Fase 1: no dependen del inventario avanzado.
    reuseTypes: { type: Array, default: () => [] },
    pieces: { type: Array, default: () => [] },
    reusableMaterials: { type: Array, default: () => [] },
    // Inventario avanzado (flag propio)
    inventarioAvanzado: { type: Boolean, default: false },
    suppliers: { type: Array, default: () => [] },
    lots: { type: Array, default: () => [] },
    expiringLots: { type: Array, default: () => [] },
    purchaseOrders: { type: Array, default: () => [] },
    poStatuses: { type: Array, default: () => [] },
    // Circuito de compra: etiquetas legibles y transiciones permitidas. Llegan
    // del backend (fuente única): duplicar la máquina de estados en JavaScript
    // es garantizar que un día la pantalla ofrezca un botón que el servidor
    // rechaza.
    poLabels: { type: Object, default: () => ({}) },
    poTransitions: { type: Object, default: () => ({}) },
    poSummary: { type: Object, default: () => ({ total: 0, monto: 0, automaticas: 0, por_estado: {} }) },
    supplierInvoices: { type: Array, default: () => [] },
    comprasPorProveedor: { type: Array, default: () => [] },
    reposicionSugerida: { type: Array, default: () => [] },
    costing: { type: Array, default: () => [] },
    // Rango de las «cantidades utilizadas por fechas» de la lista de inventario.
    usageRange: { type: Object, default: () => ({ from: '', to: '' }) },
    // Configuración del módulo, editable desde la pantalla (sin programador).
    inventoryConfig: {
      type: Object,
      default: () => ({
        precio_venta_factor: 1.4, correo_almacen: '',
        oc_automatica_enabled: true, oc_factor_reposicion: 2,
      }),
    },
    successMessage: String,
    errors: Object,
  },
  data() {
    return {
      ceyeForm: { warehouse_id: null, autoclave: '', cycle_number: '', load_date: '' },
      linkDrafts: {},
      pieceLinkDrafts: {},
      trayLinkDrafts: {},
      trayModal: false,
      trayError: '',
      trayForm: { id: null, code: '', name: '', description: '', items: [] },
      trayItemDraft: { kind: 'instrumental', material_id: null, quantity: 1 },
      pieceModal: false,
      pieceForm: { material_id: null, code: '', acquired_at: '', acquisition_cost: '', notes: '' },
      retireModal: false,
      retireForm: { id: null, code: '', motivo: '' },
      bedForm: { branch_id: null, name: '', area: 'recuperacion' },
      cartForm: { branch_id: null, location: '' },
      checkOpen: null,
      checkDraft: {},
      checkSeal: '',
      // Iconos usados dinámicamente en plantilla (component :is)
      AlertCircle,
      CheckCircle2,

      tab: 'stock',
      stockSearch: '',
      controlFilter: '',
      catalogSearch: '',
      entriesSearch: '',

      // Modal Triggers
      entryModal: false,
      transferModal: false,
      materialModal: false,
      supplierModal: false,
      warehouseModal: false,
      poModal: false,
      quoteModal: false,
      invoiceModal: false,
      configModal: false,

      // Rango de consumo de la lista de inventario (arranca con lo que sirvió
      // el backend, para que recargar no borre lo que el usuario eligió).
      usageFrom: this.usageRange?.from ?? '',
      usageTo: this.usageRange?.to ?? '',

      // Adjuntos fuera del formulario: un File no es serializable y meterlo en
      // el objeto de datos lo convierte en "[object File]" al enviarlo.
      quoteFile: null,
      invoiceFile: null,

      quoteForm: {
        purchase_order_id: null, supplier_id: null, folio: '',
        quote_date: new Date().toISOString().substring(0, 10), valid_until: '', amount: '', notes: '',
      },
      invoiceForm: {
        supplier_id: null, purchase_order_id: null, invoice_number: '',
        invoice_date: new Date().toISOString().substring(0, 10), due_date: '', amount: '', notes: '',
      },
      configForm: {
        precio_venta_factor: this.inventoryConfig?.precio_venta_factor ?? 1.4,
        correo_almacen: this.inventoryConfig?.correo_almacen ?? '',
        oc_automatica_enabled: this.inventoryConfig?.oc_automatica_enabled ?? true,
        oc_factor_reposicion: this.inventoryConfig?.oc_factor_reposicion ?? 2,
      },

      // Form payloads
      entryFormPayload: {
        material_id: null,
        branch_id: null,
        warehouse_id: null,
        quantity: '',
        lot_number: '',
        expiry_date: '',
        invoice_number: '',
        notes: '',
        entry_date: new Date().toISOString().substring(0, 10),
      },
      supplierForm: {
        id: null, name: '', contact_name: '', phone: '', email: '', rfc: '', address: '', notes: '', active: true,
      },
      warehouseForm: { branch_id: null, name: '', type: 'general', active: true },
      poForm: {
        supplier_id: null, branch_id: null, order_date: new Date().toISOString().substring(0, 10),
        expected_date: '', notes: '', items: [],
      },
      poItemDraft: { material_id: null, quantity: '', unit_cost: '' },
      transferFormPayload: {
        material_id: null,
        from_branch_id: null,
        to_branch_id: null,
        quantity: '',
        notes: '',
      },
      // Alta y edición comparten formulario: `id` nulo = alta. TODOS los campos se
      // declaran de entrada porque Vue no hace reactivo lo que nace fuera de data:
      // un campo que aparece después se captura pero no se ve ni se envía.
      materialFormPayload: emptyMaterialForm(),
    };
  },
  computed: {
    // Capacidades por vista (Configuración → Usuarios y permisos). El backend bloquea con cap:.
    caps() {
      return this.$page.props.auth?.caps?.['menu.inventarios'] ?? {};
    },
    canCreate() {
      return this.caps.crear !== false;
    },
    canEdit() {
      return this.caps.editar !== false;
    },
    // Marcar PAGADA una factura de proveedor es de administración (Finanzas), no del almacén
    // (revisión 2026-11-25). El servidor lo exige; aquí solo se esconde el botón.
    canPayInvoices() {
      return this.canEdit && Boolean(this.$page.props.auth?.can?.finanzas);
    },
    canDelete() {
      return this.caps.eliminar === true;
    },

    // ── Tipo de uso del producto y piezas ─────────────────────────────────
    /** Solo el tipo de vida finita pide un máximo de usos. */
    exigeMaximoDeUsos() {
      return !!this.reuseTypes.find(t => t.value === this.materialFormPayload.reuse_type)?.exige_maximo;
    },
    /** Vista previa del costo por procedimiento (lo que se guarda lo decide el servidor). */
    costoPorUsoPreview() {
      const costo = parseFloat(this.materialFormPayload.cost) || 0;
      const tipo = this.materialFormPayload.reuse_type;
      if (tipo === 'reutilizable') return 0;
      const max = parseInt(this.materialFormPayload.max_uses, 10);
      if (tipo === 'reutilizable_limitado' && max > 0) return Math.round((costo / max) * 100) / 100;
      return costo;
    },
    /** Piezas que ya llegaron a su tope y siguen en circulación. */
    piezasAgotadas() {
      return (this.pieces || []).filter(p => p.agotada && p.status !== 'retirada');
    },
    poTotal() {
      return this.poForm.items.reduce((s, i) => s + i.quantity * i.unit_cost, 0);
    },

    // ── Factor de precio de venta («factor X» del documento) ──────────────
    //
    // La MISMA precedencia que resuelve el backend (producto → categoría →
    // configuración), aquí solo para la vista previa del formulario mientras se
    // captura. Lo que se guarda lo recalcula el servidor: la pantalla propone,
    // no decide.

    /** Factor vigente para el producto que se está capturando. */
    formPriceFactor() {
      const propio = parseFloat(this.materialFormPayload.price_factor);
      if (propio > 0) return propio;

      const cat = this.selectedCategory;
      const deCategoria = parseFloat(cat?.price_factor);
      if (deCategoria > 0) return deCategoria;

      return parseFloat(this.inventoryConfig?.precio_venta_factor) || 1.4;
    },

    /** De dónde viene ese factor, para decirlo en pantalla y no adivinar. */
    formPriceFactorSource() {
      if (parseFloat(this.materialFormPayload.price_factor) > 0) return 'de este producto';
      if (parseFloat(this.selectedCategory?.price_factor) > 0) return 'de la categoría';
      return 'de configuración';
    },

    /** Precio que propone el sistema: costo × factor. */
    formSuggestedSalePrice() {
      const costo = parseFloat(this.materialFormPayload.cost) || 0;
      return Math.round(costo * this.formPriceFactor * 100) / 100;
    },

    /** El precio que quedará: el escrito a mano si lo hay, el calculado si no. */
    formEffectiveSalePrice() {
      const manual = parseFloat(this.materialFormPayload.sale_price);
      return manual >= 0 && this.materialFormPayload.sale_price !== '' && this.materialFormPayload.sale_price !== null
        ? manual
        : this.formSuggestedSalePrice;
    },

    /** Facturas de proveedor todavía sin pagar (lo que se va a programar). */
    pendingInvoices() {
      return (this.supplierInvoices || []).filter(f => f.status === 'pendiente');
    },

    pendingInvoicesTotal() {
      return this.pendingInvoices.reduce((s, f) => s + parseFloat(f.amount || 0), 0);
    },
    ceyeWarehouses() {
      return (this.warehouses || []).filter(w => w.type === 'ceye');
    },
    criticalStockCount() {
      return this.materials.filter(m => this.isStockCritical(m)).length;
    },
    filteredStockMaterials() {
      const byGroup = this.materials.filter(m =>
        !this.controlFilter || (this.controlFilter === 'controlados') === this.isControlled(m));
      if (!this.stockSearch) return byGroup;
      const s = this.stockSearch.toLowerCase();
      return byGroup.filter(m =>
        (m.name || '').toLowerCase().includes(s) ||
        (m.provider || '').toLowerCase().includes(s)
      );
    },
    filteredCatalogMaterials() {
      if (!this.catalogSearch) return this.materials;
      const s = this.catalogSearch.toLowerCase();
      // El CÓDIGO DE BARRAS entra en la misma comparación que el nombre: la
      // pistola es un teclado que escribe aquí. Sin esta línea el campo promete
      // "escanear" y no encuentra nada, que es peor que no ofrecerlo.
      return this.materials.filter(m =>
        (m.name || '').toLowerCase().includes(s) ||
        (m.barcode || '').toLowerCase().includes(s) ||
        (m.provider || '').toLowerCase().includes(s) ||
        (m.measure_unit || '').toLowerCase().includes(s)
      );
    },

    // ── Clasificación de producto y COFEPRIS ──────────────────────────────

    /** Categoría elegida en el formulario (objeto completo, no solo el id). */
    selectedCategory() {
      // `Number()` es la red: aunque un <select> devuelva la cadena «1», el cajón se enciende.
      // La causa raíz se corrigió en `Components/ui/select/Select.vue`.
      const id = Number(this.materialFormPayload.product_category_id) || null;
      return id ? this.productCategories.find(c => Number(c.id) === id) || null : null;
    },
    /** Subcategorías que cuelgan de la categoría elegida (nivel 2). */
    subcategoryOptions() {
      return this.selectedCategory?.subcategories ?? [];
    },
    /** ¿Se encienden los campos clínicos? Lo decide la CATEGORÍA, no el nombre. */
    selectedCategoryIsMedication() {
      return !!this.selectedCategory?.is_medication;
    },
    /** Fracción del art. 226 elegida, con su consecuencia de mostrador. */
    selectedFraction() {
      const v = this.materialFormPayload.cofepris_fraction;
      return v ? this.cofeprisFractions.find(f => f.value === Number(v)) || null : null;
    },
    /** Lo que se tira si nadie usa a tiempo lo que está por caducar. */
    totalValueAtRisk() {
      return this.expiringMaterials.reduce((s, m) => s + Number(m.value_at_risk || 0), 0);
    },
    filteredEntries() {
      if (!this.entriesSearch) return this.recentEntries;
      const s = this.entriesSearch.toLowerCase();
      return this.recentEntries.filter(e => {
        const matName = e.material ? e.material.name.toLowerCase() : '';
        const invNum = e.invoice_number ? e.invoice_number.toLowerCase() : '';
        const notes = e.notes ? e.notes.toLowerCase() : '';
        const branchName = e.branch ? e.branch.name.toLowerCase() : '';
        return matName.includes(s) || invNum.includes(s) || notes.includes(s) || branchName.includes(s);
      });
    }
  },
  // (CEYE) almacenes tipo ceye para el alta de cargas

  methods: {
    saveBed() {
      router.post('/ward/beds', this.bedForm, {
        preserveScroll: true,
        onSuccess: () => { this.bedForm = { branch_id: null, name: '', area: 'recuperacion' }; },
      });
    },
    setBedStatus(bed, status) {
      router.post(`/ward/beds/${bed.id}/status`, { status }, { preserveScroll: true });
    },
    saveCart() {
      router.post('/ward/crash-carts', this.cartForm, {
        preserveScroll: true,
        onSuccess: () => { this.cartForm = { branch_id: null, location: '' }; },
      });
    },
    toggleCheck(cartId) {
      if (this.checkOpen === cartId) { this.checkOpen = null; return; }
      this.checkOpen = cartId;
      // checklist en blanco para esta revisión
      const draft = {};
      Object.keys(this.crashCartItems || {}).forEach((k) => {
        draft[k] = { ok: false, lote: '', caducidad: '', nota: '' };
      });
      this.checkDraft = draft;
      this.checkSeal = '';
    },
    submitCheck(cart) {
      router.post(`/ward/crash-carts/${cart.id}/check`, {
        items: this.checkDraft,
        new_seal_number: this.checkSeal || null,
      }, {
        preserveScroll: true,
        onSuccess: () => { this.checkOpen = null; },
      });
    },
    saveCeyeLoad() {
      router.post('/ceye/loads', this.ceyeForm, {
        preserveScroll: true,
        onSuccess: () => { this.ceyeForm = { warehouse_id: null, autoclave: '', cycle_number: '', load_date: '' }; },
      });
    },
    markIndicators(load, passed) {
      router.post(`/ceye/loads/${load.id}/status`, {
        chemical_indicator: passed,
        biological_indicator: passed,
      }, { preserveScroll: true });
    },
    linkLoadTray(load) {
      router.post(`/ceye/loads/${load.id}/link-tray`, { code: this.trayLinkDrafts[load.id] }, {
        preserveScroll: true,
        onSuccess: () => { this.trayLinkDrafts[load.id] = ''; },
      });
    },
    openTrayModal(t = null) {
      this.trayError = '';
      this.trayItemDraft = { kind: 'instrumental', material_id: null, quantity: 1 };
      this.trayForm = t
        ? { id: t.id, code: t.code, name: t.name, description: t.description || '', items: t.items.map(i => ({ ...i })) }
        : { id: null, code: '', name: '', description: '', items: [] };
      this.trayModal = true;
    },
    addTrayItem() {
      const m = this.materials.find(x => String(x.id) === String(this.trayItemDraft.material_id));
      if (!m) return;
      const ya = this.trayForm.items.find(i => i.kind === this.trayItemDraft.kind && String(i.material_id) === String(m.id));
      if (ya) ya.quantity = Number(ya.quantity) + Number(this.trayItemDraft.quantity || 1);
      else this.trayForm.items.push({ kind: this.trayItemDraft.kind, material_id: m.id, name: m.name, quantity: Number(this.trayItemDraft.quantity || 1) });
      this.trayItemDraft = { ...this.trayItemDraft, material_id: null, quantity: 1 };
    },
    saveTray() {
      this.trayError = '';
      const payload = { ...this.trayForm, items: this.trayForm.items.map(({ kind, material_id, quantity }) => ({ kind, material_id, quantity })) };
      const opts = {
        preserveScroll: true,
        onSuccess: () => { this.trayModal = false; },
        onError: (e) => { this.trayError = Object.values(e).map(v => (Array.isArray(v) ? v[0] : v)).join(' · '); },
      };
      if (this.trayForm.id) router.put(`/inventory/charolas/${this.trayForm.id}`, payload, opts);
      else router.post('/inventory/charolas', payload, opts);
    },
    setTrayStatus(t, status) {
      if (status === t.status) return;
      router.post(`/inventory/charolas/${t.id}/estado`, { status }, { preserveScroll: true });
    },
    deleteTray(t) {
      router.delete(`/inventory/charolas/${t.id}`, { preserveScroll: true });
    },
    linkLoadPiece(load) {
      router.post(`/ceye/loads/${load.id}/link-piece`, { code: this.pieceLinkDrafts[load.id] }, {
        preserveScroll: true,
        onSuccess: () => { this.pieceLinkDrafts[load.id] = ''; },
      });
    },
    openPieceModal() {
      this.pieceForm = { material_id: this.reusableMaterials[0]?.id ?? null, code: '', acquired_at: '', acquisition_cost: '', notes: '' };
      this.pieceModal = true;
    },
    savePiece() {
      router.post('/inventory/pieces', this.pieceForm, {
        preserveScroll: true,
        onSuccess: () => { this.pieceModal = false; },
      });
    },
    usarPieza(p) {
      router.post(`/inventory/pieces/${p.id}/uso`, {}, { preserveScroll: true });
    },
    moverPieza(p, destino) {
      router.post(`/inventory/pieces/${p.id}/mover`, { destino }, { preserveScroll: true });
    },
    openRetireModal(p) {
      this.retireForm = { id: p.id, code: p.code, motivo: p.agotada ? 'Agotada: llegó a su límite de usos.' : '' };
      this.retireModal = true;
    },
    retirarPieza() {
      router.post(`/inventory/pieces/${this.retireForm.id}/retirar`, { motivo: this.retireForm.motivo }, {
        preserveScroll: true,
        onSuccess: () => { this.retireModal = false; },
      });
    },
    pieceLabel(s) {
      return { disponible: 'Disponible', en_uso: 'En uso', en_ceye: 'En CEYE', retirada: 'Retirada' }[s] || s;
    },
    pieceTone(s) {
      return { disponible: 'emerald', en_uso: 'amber', en_ceye: 'sky', retirada: 'rose' }[s] || 'neutral';
    },
    /** Etiqueta del tipo de uso tal como la sirve el backend (fuente única). */
    reuseLabel(material) {
      const t = this.reuseTypes.find(x => x.value === material.reuse_type);
      const base = t?.label ?? material.reuse_type;
      return material.max_uses ? `${base} · ${material.max_uses} usos` : base;
    },
    linkLoadStudy(load) {
      router.post(`/ceye/loads/${load.id}/link-study`, { study_id: this.linkDrafts[load.id] }, {
        preserveScroll: true,
        onSuccess: () => { this.linkDrafts[load.id] = null; },
      });
    },
    getBranchQuantity(material, branchId) {
      const stock = material.stocks?.find(s => s.branch_id === branchId);
      return stock ? parseFloat(stock.quantity) : 0.00;
    },
    isStockCritical(material) {
      // El mínimo se evalúa contra las EXISTENCIAS TOTALES del hospital, no sucursal por
      // sucursal: antes usaba .some() y bastaba con que una unidad estuviera bajo el mínimo
      // para marcar "Crítico", aunque el almacén principal estuviera lleno. Como toda
      // sucursal nueva nace en cero, todo el catálogo aparecía crítico y el tablero de
      // reabastecimiento se volvía ruido (beta test 2026-07-24).
      const min = parseFloat(material.min_quantity);
      if (!Number.isFinite(min) || min <= 0) return false; // sin mínimo definido no hay alarma
      const total = (material.stocks || []).reduce((sum, s) => sum + (parseFloat(s.quantity) || 0), 0);
      return total < min;
    },
    getStockClass(quantity, minQuantity) {
      const q = parseFloat(quantity);
      const min = parseFloat(minQuantity);
      if (q < 0) return 'text-error font-semibold';
      if (q < min) return 'text-warning font-semibold';
      return 'text-teal font-semibold';
    },
    logout() {
      router.post('/logout');
    },
    formatDateTime(isoStr) {
      if (!isoStr) return '';
      const d = new Date(isoStr);
      return d.toLocaleDateString('es-MX', {
        year: 'numeric',
        month: 'short',
        day: 'numeric',
        hour: '2-digit',
        minute: '2-digit'
      });
    },
    // Solo fecha (sin hora): revisiones de carro rojo y cargas de CEYE.
    // Faltaba y reventaba el render de la pestaña Camas/Carro rojo en cuanto
    // se registraba la primera revisión (last_check_at dejaba de ser null).
    formatDate(isoStr) {
      if (!isoStr) return '';
      const d = new Date(isoStr);
      if (isNaN(d)) return '';
      return d.toLocaleDateString('es-MX', {
        year: 'numeric',
        month: 'short',
        day: 'numeric'
      });
    },

    // Modal triggers
    openEntryModal() {
      this.entryFormPayload.material_id = this.materials[0]?.id || null;
      this.entryFormPayload.branch_id = this.branches[0]?.id || null;
      this.entryFormPayload.warehouse_id = null;
      this.entryFormPayload.quantity = '';
      this.entryFormPayload.lot_number = '';
      this.entryFormPayload.expiry_date = '';
      this.entryFormPayload.invoice_number = '';
      this.entryFormPayload.notes = '';
      this.entryFormPayload.entry_date = new Date().toISOString().substring(0, 10);
      this.entryModal = true;
    },
    openTransferModal() {
      this.transferFormPayload.material_id = this.materials[0]?.id || null;
      this.transferFormPayload.from_branch_id = this.branches[0]?.id || null;
      this.transferFormPayload.to_branch_id = this.branches[1]?.id || null;
      this.transferFormPayload.quantity = '';
      this.transferFormPayload.notes = '';
      this.transferModal = true;
    },
    /**
     * Abre el formulario de material. Sin argumento = ALTA (formulario en blanco);
     * con el material = EDICIÓN, precargando lo que ya tiene.
     *
     * La edición es lo que permite clasificar el catálogo que YA existe (categoría,
     * fracción COFEPRIS, caducidad, código de barras). Sin precarga, "Editar" abría
     * un formulario vacío y guardar borraba todo lo capturado.
     */
    openMaterialModal(material = null) {
      const base = emptyMaterialForm();

      this.materialFormPayload = material
        ? {
          ...base,
          id: material.id,
          name: material.name ?? '',
          product_category_id: material.product_category_id ?? null,
          product_subcategory_id: material.product_subcategory_id ?? null,
          provider: material.provider ?? '',
          supplier_id: material.supplier_id ?? null,
          measure_unit: material.measure_unit ?? '',
          presentation: material.presentation ?? '',
          barcode: material.barcode ?? '',
          sanitary_reg: material.sanitary_reg ?? '',
          manufacturer_ref: material.manufacturer_ref ?? '',
          is_sterile: !!material.is_sterile,
          reuse_type: material.reuse_type ?? 'desechable',
          max_uses: material.max_uses ?? '',
          generic_name: material.generic_name ?? '',
          brand_name: material.brand_name ?? '',
          pharmaceutical_form: material.pharmaceutical_form ?? '',
          concentration: material.concentration ?? '',
          administration_route: material.administration_route ?? '',
          cofepris_fraction: material.cofepris_fraction ?? null,
          is_high_risk: !!material.is_high_risk,
          expiry_date: material.expiry_date ? String(material.expiry_date).substring(0, 10) : '',
          cost: material.cost ?? '',
          // NULL se carga como cadena vacía, no como 0: vacío significa
          // «hereda el factor» y «precio calculado», que no es lo mismo que
          // un factor de cero ni un precio de cero.
          price_factor: material.price_factor ?? '',
          sale_price: material.sale_price ?? '',
          min_quantity: material.min_quantity ?? '',
          active: !!material.active,
        }
        : base;

      this.materialModal = true;
    },

    /**
     * Cambiar de categoría suelta la subcategoría anterior: colgaba de la categoría
     * vieja y ahí ya no existe. El servidor la anula de todos modos
     * (InventoryController::assertSubcategoryBelongs), pero dejarla en pantalla hace
     * creer que se guardó.
     */
    onCategoryChange() {
      this.materialFormPayload.product_subcategory_id = null;
      // Si la categoría nueva no es de medicamento, los campos clínicos dejan de
      // aplicar: se limpian para no guardar una fracción del producto anterior.
      if (!this.selectedCategoryIsMedication) {
        this.materialFormPayload.cofepris_fraction = null;
        this.materialFormPayload.is_high_risk = false;
      }
    },

    /** ¿Exige LIBRO DE CONTROL? Fracciones I–III del art. 226 LGS. */
    isControlled(material) {
      const f = this.cofeprisFractions.find(x => x.value === Number(material?.cofepris_fraction));
      return !!f?.control_book;
    },

    /** Etiqueta de la fracción tal como la sirve el backend (fuente única). */
    fractionLabel(value) {
      return this.cofeprisFractions.find(f => f.value === Number(value))?.label ?? `Fracción ${value}`;
    },

    /**
     * Semáforo de caducidad. Los umbrales llegan de settings (`caducidadUmbrales`),
     * no van cableados: cada unidad negocia distinto la devolución con su proveedor.
     */
    expiryClass(date) {
      if (!date) return 'text-muted-foreground';
      const dias = Math.ceil((new Date(date) - new Date()) / 86400000);
      if (dias < 0) return 'text-rose-600 font-semibold';
      if (dias <= (this.caducidadUmbrales?.ambar ?? 30)) return 'text-amber-600 font-semibold';
      if (dias <= (this.caducidadUmbrales?.amarillo ?? 90)) return 'text-amber-600';
      return 'text-foreground';
    },

    // Save Handlers
    saveEntry() {
      router.post('/inventory/stock', this.entryFormPayload, {
        onSuccess: () => {
          this.entryModal = false;
        }
      });
    },
    saveTransfer() {
      router.post('/inventory/transfer', this.transferFormPayload, {
        onSuccess: () => {
          this.transferModal = false;
        }
      });
    },
    /**
     * Alta (POST) o edición (PUT sobre el id). Antes SIEMPRE hacía POST, así que el
     * botón «Guardar cambios» creaba un producto DUPLICADO en vez de corregir el
     * existente — y la ruta de edición quedaba inalcanzable desde la pantalla.
     */
    saveMaterial() {
      const payload = this.materialFormPayload;
      const done = { preserveScroll: true, onSuccess: () => { this.materialModal = false; } };

      if (payload.id) {
        router.put(`/inventory/materials/${payload.id}`, payload, done);
      } else {
        router.post('/inventory/materials', payload, done);
      }
    },

    // ── Inventario avanzado: proveedores ──
    openSupplierModal(s = null) {
      this.supplierForm = s
        ? { id: s.id, name: s.name, contact_name: s.contact_name ?? '', phone: s.phone ?? '', email: s.email ?? '', rfc: s.rfc ?? '', address: s.address ?? '', notes: s.notes ?? '', active: !!s.active }
        : { id: null, name: '', contact_name: '', phone: '', email: '', rfc: '', address: '', notes: '', active: true };
      this.supplierModal = true;
    },
    saveSupplier() {
      router.post('/inventory/suppliers', this.supplierForm, {
        preserveScroll: true, onSuccess: () => { this.supplierModal = false; },
      });
    },

    // ── Inventario avanzado: almacenes ──
    openWarehouseModal() {
      this.warehouseForm = { branch_id: this.branches[0]?.id || null, name: '', type: 'general', active: true };
      this.warehouseModal = true;
    },
    saveWarehouse() {
      router.post('/inventory/warehouses', this.warehouseForm, {
        preserveScroll: true, onSuccess: () => { this.warehouseModal = false; },
      });
    },

    // ── Inventario avanzado: órdenes de compra ──
    openPoModal() {
      this.poForm = {
        supplier_id: this.suppliers[0]?.id || null,
        branch_id: this.branches[0]?.id || null,
        order_date: new Date().toISOString().substring(0, 10),
        expected_date: '', notes: '', items: [],
      };
      this.poItemDraft = { material_id: this.materials[0]?.id || null, quantity: '', unit_cost: '' };
      this.poModal = true;
    },
    addPoItem() {
      if (!this.poItemDraft.material_id || !(parseFloat(this.poItemDraft.quantity) > 0)) return;
      const mat = this.materials.find(m => Number(m.id) === Number(this.poItemDraft.material_id));
      this.poForm.items.push({
        material_id: this.poItemDraft.material_id,
        name: mat?.name ?? `#${this.poItemDraft.material_id}`,
        quantity: parseFloat(this.poItemDraft.quantity),
        unit_cost: parseFloat(this.poItemDraft.unit_cost) || 0,
      });
      this.poItemDraft = { material_id: this.materials[0]?.id || null, quantity: '', unit_cost: '' };
    },
    removePoItem(i) { this.poForm.items.splice(i, 1); },
    savePo() {
      if (!this.poForm.items.length) return;
      router.post('/inventory/purchase-orders', this.poForm, {
        preserveScroll: true, onSuccess: () => { this.poModal = false; },
      });
    },
    setPoStatus(po, status) {
      router.post(`/inventory/purchase-orders/${po.id}/status`, { status }, { preserveScroll: true });
    },

    // ── Circuito de compra: autorizar, enviar, cotizar, facturar ──────────

    /** Etiqueta legible del estado (el guion bajo no se le enseña a nadie). */
    poLabel(status) {
      return this.poLabels?.[status] ?? status;
    },

    /** ¿El servidor aceptaría ese cambio de estado? Misma tabla que el backend. */
    canPoGoTo(po, status) {
      return (this.poTransitions?.[po.status] ?? []).includes(status);
    },

    /** Tono del semáforo del estado, sin repetir la cadena en la plantilla. */
    poTone(status) {
      if (status === 'recibida') return 'emerald';
      if (status === 'cancelada') return 'neutral';
      if (status === 'autorizada' || status === 'enviada') return 'teal';
      return 'amber';
    },

    /** Dispara la reposición por mínimo de existencias (mismo motor que el automático). */
    generateAutoPos() {
      router.post('/inventory/purchase-orders/auto', {}, { preserveScroll: true });
    },

    openQuoteModal(po) {
      this.quoteForm = {
        purchase_order_id: po.id,
        supplier_id: po.supplier_id ?? null,
        folio: '',
        quote_date: new Date().toISOString().substring(0, 10),
        valid_until: '',
        amount: po.total ?? '',
        notes: '',
      };
      this.quoteFile = null;
      this.quoteModal = true;
    },
    onQuoteFile(e) { this.quoteFile = e.target.files?.[0] ?? null; },
    saveQuote() {
      // `forceFormData` es obligatorio cuando va archivo: sin él Inertia manda
      // JSON y el adjunto se pierde en el camino sin decir nada.
      router.post(
        `/inventory/purchase-orders/${this.quoteForm.purchase_order_id}/quotes`,
        { ...this.quoteForm, file: this.quoteFile },
        { preserveScroll: true, forceFormData: true, onSuccess: () => { this.quoteModal = false; } },
      );
    },

    /** Envía al proveedor la orden AUTORIZADA, desde el correo del almacén. */
    sendPo(po) {
      router.post(`/inventory/purchase-orders/${po.id}/send`, {}, { preserveScroll: true });
    },

    openInvoiceModal(po = null) {
      this.invoiceForm = {
        supplier_id: po?.supplier_id ?? this.suppliers[0]?.id ?? null,
        purchase_order_id: po?.id ?? null,
        invoice_number: '',
        invoice_date: new Date().toISOString().substring(0, 10),
        due_date: '',
        amount: po?.total ?? '',
        notes: '',
      };
      this.invoiceFile = null;
      this.invoiceModal = true;
    },
    onInvoiceFile(e) { this.invoiceFile = e.target.files?.[0] ?? null; },
    saveInvoice() {
      router.post(
        '/inventory/supplier-invoices',
        { ...this.invoiceForm, file: this.invoiceFile },
        { preserveScroll: true, forceFormData: true, onSuccess: () => { this.invoiceModal = false; } },
      );
    },
    payInvoice(factura) {
      router.post(`/inventory/supplier-invoices/${factura.id}/pay`, {}, { preserveScroll: true });
    },

    // ── Configuración del módulo y consumo por fechas ─────────────────────

    openConfigModal() {
      this.configForm = {
        precio_venta_factor: this.inventoryConfig?.precio_venta_factor ?? 1.4,
        correo_almacen: this.inventoryConfig?.correo_almacen ?? '',
        oc_automatica_enabled: this.inventoryConfig?.oc_automatica_enabled ?? true,
        oc_factor_reposicion: this.inventoryConfig?.oc_factor_reposicion ?? 2,
      };
      this.configModal = true;
    },
    saveConfig() {
      router.post('/inventory/config', this.configForm, {
        preserveScroll: true, onSuccess: () => { this.configModal = false; },
      });
    },

    /**
     * Recarga la lista con otro rango de consumo. `only` para no volver a traer
     * camas, CEYE ni carros rojos por cambiar una fecha del inventario.
     */
    applyUsageRange() {
      router.get('/inventory', { used_from: this.usageFrom, used_to: this.usageTo }, {
        preserveScroll: true, preserveState: true,
        only: ['materials', 'usageRange'],
      });
    },

    /** Existencia total del producto (todas las unidades), para la lista. */
    totalQuantity(material) {
      return (material.stocks || []).reduce((s, st) => s + parseFloat(st.quantity || 0), 0);
    },
    money(n) {
      return '$' + Number(n || 0).toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    },
    shortDate(d) {
      return d ? new Date(d).toISOString().substring(0, 10) : '—';
    },
  },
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
/* Clases de color de stock devueltas por getStockClass() — tonos sobrios (DESIGN-SYSTEM §3). */
.text-teal {
  color: var(--primary);
}
.text-warning {
  color: #d97706; /* amber-600 */
}
.text-error {
  color: #e11d48; /* rose-600 */
}
</style>
