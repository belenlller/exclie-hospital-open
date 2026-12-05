<script setup>
import { computed, ref } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent } from '@/Components/ui/card';
import MaterialPicker from '@/Components/MaterialPicker.vue';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Textarea } from '@/Components/ui/textarea';
import { Dialog } from '@/Components/ui/dialog';
import { Tabs, TabsList, TabsTrigger, TabsContent } from '@/Components/ui/tabs';
import { Table, TableHeader, TableBody, TableRow, TableHead, TableCell } from '@/Components/ui/table';
import {
  Search, Plus, Pencil, Trash2, Landmark, Package, ShoppingCart,
  CheckCircle2, AlertTriangle, Save, ShieldAlert,
} from 'lucide-vue-next';

/**
 * PROVEEDORES (SPEC §3) — «datos generales, datos de facturación, datos bancarios,
 * qué insumos o medicamentos venden, compras realizadas».
 *
 * Tres cosas que esta pantalla NO hace, a propósito:
 *  · No calcula las COMPRAS: llegan del servidor leídas de las órdenes y las facturas.
 *    Un total sumado en el navegador sólo conoce lo que cupo en la página.
 *  · No enmascara los BANCARIOS con CSS: si el usuario no puede verlos, el servidor no
 *    los manda y aquí no hay nada que esconder.
 *  · No compara fechas contra el reloj del navegador: lo vencido viene marcado del
 *    servidor, que es el que sabe en qué zona horaria vive la clínica.
 */
const props = defineProps({
  suppliers: { type: Array, default: () => [] },
  purchases: { type: Array, default: () => [] },
  supplierInvoices: { type: Array, default: () => [] },
  materials: { type: Array, default: () => [] },
  puedeVerBancarios: { type: Boolean, default: false },
  caps: { type: Object, default: () => ({ crear: false, editar: false, eliminar: false }) },
});

const page = usePage();
const successMessage = computed(() => page.props.flash?.success);
const errorList = computed(() => Object.values(page.props.errors || {}));

const q = ref('');
const seleccionadoId = ref(props.suppliers.length ? props.suppliers[0].id : null);
const tab = ref('generales');

const modalProveedor = ref(false);
const modalBanco = ref(false);
const modalProducto = ref(false);

const vacio = () => ({
  id: null, name: '', legal_name: '', contact_name: '', phone: '', email: '', address: '',
  notes: '', active: true, rfc: '', tax_regime: '', billing_email: '', billing_address: '',
  billing_zip: '', payment_terms_days: null,
});
const form = ref(vacio());
const banco = ref({
  bank_name: '', bank_account_holder: '', bank_account: '', bank_clabe: '',
  bank_reference: '', bank_is_demo: false,
});
const producto = ref({ material_id: '', supplier_sku: '', last_price: null, lead_time_days: null, preferred: false, notes: '' });

const dinero = (v) => Number(v || 0).toLocaleString('es-MX', { style: 'currency', currency: 'MXN' });

const filtrados = computed(() => {
  const t = q.value.trim().toLowerCase();
  if (!t) return props.suppliers;
  return props.suppliers.filter((s) => [s.name, s.legal_name, s.rfc, s.contact_name]
    .some((campo) => (campo || '').toLowerCase().includes(t)));
});

const seleccionado = computed(() => props.suppliers.find((s) => s.id === seleccionadoId.value) || null);

// Compras realizadas del proveedor seleccionado: el servidor manda TODO el historial
// reciente y aquí sólo se filtra por proveedor. Ninguna suma se hace aquí.
const comprasDelProveedor = computed(() =>
  props.purchases.filter((p) => p.supplier_id === seleccionadoId.value));
const facturasDelProveedor = computed(() =>
  props.supplierInvoices.filter((f) => f.supplier_id === seleccionadoId.value));

const seleccionar = (s) => { seleccionadoId.value = s.id; tab.value = 'generales'; };

const abrirProveedor = (s = null) => {
  form.value = s ? { ...vacio(), ...s } : vacio();
  modalProveedor.value = true;
};

const guardarProveedor = () => {
  const datos = { ...form.value };
  const opciones = { preserveScroll: true, onSuccess: () => { modalProveedor.value = false; } };
  if (datos.id) router.put(`/proveedores/${datos.id}`, datos, opciones);
  else router.post('/proveedores', datos, opciones);
};

const abrirBanco = () => {
  const s = seleccionado.value;
  banco.value = {
    bank_name: s?.bank_name || '',
    bank_account_holder: s?.bank_account_holder || '',
    bank_account: s?.bank_account || '',
    bank_clabe: s?.bank_clabe || '',
    bank_reference: s?.bank_reference || '',
    bank_is_demo: !!s?.bank_is_demo,
  };
  modalBanco.value = true;
};

const guardarBanco = () => {
  router.put(`/proveedores/${seleccionadoId.value}/bancarios`, banco.value, {
    preserveScroll: true,
    onSuccess: () => { modalBanco.value = false; },
  });
};

const abrirProducto = () => {
  producto.value = { material_id: '', supplier_sku: '', last_price: null, lead_time_days: null, preferred: false, notes: '' };
  modalProducto.value = true;
};

const guardarProducto = () => {
  router.post(`/proveedores/${seleccionadoId.value}/productos`, producto.value, {
    preserveScroll: true,
    onSuccess: () => { modalProducto.value = false; },
  });
};

const quitarProducto = (p) => {
  if (!window.confirm(`¿Retirar "${p.name}" del catálogo de este proveedor?`)) return;
  router.delete(`/proveedores/${seleccionadoId.value}/productos/${p.id}`, { preserveScroll: true });
};
</script>

<template>
  <AppLayout title="Proveedores">
    <div class="space-y-4">
      <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div>
          <h1 class="text-lg font-semibold text-foreground">Proveedores</h1>
          <p class="text-sm text-muted-foreground">
            Datos generales, facturación, banco, qué venden y qué se les ha comprado.
          </p>
        </div>
        <div class="flex items-center gap-2">
          <div class="relative w-full sm:w-64">
            <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--text-subtle)]" />
            <Input v-model="q" class="pl-9" placeholder="Buscar proveedor, RFC..." />
          </div>
          <Button v-if="caps.crear" variant="primary" @click="abrirProveedor()">
            <Plus class="h-4 w-4" /> Nuevo proveedor
          </Button>
        </div>
      </div>

      <div v-if="successMessage" class="flex items-center gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-800">
        <CheckCircle2 class="h-4 w-4" /> {{ successMessage }}
      </div>
      <div v-if="errorList.length" class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-800">
        <div v-for="(e, i) in errorList" :key="i" class="flex items-center gap-2">
          <AlertTriangle class="h-4 w-4" /> {{ e }}
        </div>
      </div>

      <div class="grid gap-4 lg:grid-cols-[320px_1fr]">
        <!-- Lista -->
        <Card class="overflow-hidden">
          <CardContent class="p-0">
            <ul class="divide-y divide-border">
              <li v-for="s in filtrados" :key="s.id">
                <button
                  class="flex w-full flex-col gap-1 px-4 py-3 text-left transition-colors hover:bg-muted/60"
                  :class="s.id === seleccionadoId ? 'bg-muted' : ''"
                  @click="seleccionar(s)"
                >
                  <span class="flex items-center gap-2">
                    <span class="font-medium text-foreground">{{ s.name }}</span>
                    <Badge v-if="!s.active" tone="rose">Inactivo</Badge>
                  </span>
                  <span class="text-xs text-muted-foreground">
                    {{ s.rfc || 'Sin RFC' }} · {{ s.productos.length }} producto(s)
                  </span>
                  <span class="flex items-center gap-2 text-[11px]">
                    <span v-if="s.bank_is_demo" class="font-semibold text-amber-600">Banco DEMO</span>
                    <span v-else-if="s.tiene_bancarios" class="text-emerald-700">Con cuenta</span>
                    <span v-else class="text-muted-foreground">Sin cuenta bancaria</span>
                  </span>
                </button>
              </li>
              <li v-if="!filtrados.length" class="px-4 py-6 text-center text-sm text-muted-foreground">
                No hay proveedores que coincidan.
              </li>
            </ul>
          </CardContent>
        </Card>

        <!-- Detalle -->
        <Card v-if="seleccionado">
          <CardContent class="space-y-4 p-5">
            <div class="flex flex-wrap items-start justify-between gap-3">
              <div>
                <h2 class="text-base font-semibold text-foreground">{{ seleccionado.name }}</h2>
                <p class="text-xs text-muted-foreground">
                  {{ seleccionado.legal_name || 'Sin razón social capturada' }}
                </p>
              </div>
              <Button v-if="caps.editar" variant="secondary" size="sm" @click="abrirProveedor(seleccionado)">
                <Pencil class="h-4 w-4" /> Editar
              </Button>
            </div>

            <!-- Compras realizadas: leídas del dato, no capturadas -->
            <div class="grid gap-3 sm:grid-cols-4">
              <div class="rounded-md border border-border px-3 py-2">
                <div class="text-[11px] uppercase tracking-wide text-muted-foreground">Órdenes</div>
                <div class="text-lg font-semibold text-foreground">{{ seleccionado.compras.ordenes }}</div>
              </div>
              <div class="rounded-md border border-border px-3 py-2">
                <div class="text-[11px] uppercase tracking-wide text-muted-foreground">Comprado</div>
                <div class="text-lg font-semibold text-foreground">{{ dinero(seleccionado.compras.monto) }}</div>
              </div>
              <div class="rounded-md border border-border px-3 py-2">
                <div class="text-[11px] uppercase tracking-wide text-muted-foreground">Facturas</div>
                <div class="text-lg font-semibold text-foreground">{{ seleccionado.compras.facturas }}</div>
              </div>
              <div class="rounded-md border border-border px-3 py-2">
                <div class="text-[11px] uppercase tracking-wide text-muted-foreground">Por pagar</div>
                <div class="text-lg font-semibold text-foreground">{{ dinero(seleccionado.compras.pendiente) }}</div>
              </div>
            </div>

            <Tabs v-model="tab">
              <TabsList>
                <TabsTrigger value="generales">Generales y facturación</TabsTrigger>
                <TabsTrigger value="banco">Datos bancarios</TabsTrigger>
                <TabsTrigger value="productos">Qué vende</TabsTrigger>
                <TabsTrigger value="compras">Compras realizadas</TabsTrigger>
              </TabsList>

              <!-- 1. Generales + facturación -->
              <TabsContent value="generales" class="space-y-4">
                <div class="grid gap-x-6 gap-y-2 sm:grid-cols-2">
                  <div><span class="text-xs text-muted-foreground">Contacto</span><div class="text-sm text-foreground">{{ seleccionado.contact_name || '—' }}</div></div>
                  <div><span class="text-xs text-muted-foreground">Teléfono</span><div class="text-sm text-foreground">{{ seleccionado.phone || '—' }}</div></div>
                  <div><span class="text-xs text-muted-foreground">Correo</span><div class="text-sm text-foreground">{{ seleccionado.email || '—' }}</div></div>
                  <div><span class="text-xs text-muted-foreground">Dirección</span><div class="text-sm text-foreground">{{ seleccionado.address || '—' }}</div></div>
                  <div><span class="text-xs text-muted-foreground">RFC</span><div class="text-sm text-foreground">{{ seleccionado.rfc || '—' }}</div></div>
                  <div><span class="text-xs text-muted-foreground">Régimen fiscal</span><div class="text-sm text-foreground">{{ seleccionado.tax_regime || '—' }}</div></div>
                  <div><span class="text-xs text-muted-foreground">Correo de facturación</span><div class="text-sm text-foreground">{{ seleccionado.billing_email || '—' }}</div></div>
                  <div><span class="text-xs text-muted-foreground">Domicilio fiscal</span><div class="text-sm text-foreground">{{ seleccionado.billing_address || '—' }} {{ seleccionado.billing_zip ? `· C.P. ${seleccionado.billing_zip}` : '' }}</div></div>
                  <div><span class="text-xs text-muted-foreground">Días de crédito</span><div class="text-sm text-foreground">{{ seleccionado.payment_terms_days ?? '—' }}</div></div>
                </div>
                <p v-if="seleccionado.notes" class="rounded-md bg-muted/60 px-3 py-2 text-sm text-foreground">{{ seleccionado.notes }}</p>
              </TabsContent>

              <!-- 2. Bancarios -->
              <TabsContent value="banco" class="space-y-3">
                <div v-if="!puedeVerBancarios" class="flex items-start gap-2 rounded-md border border-border bg-muted/60 px-3 py-3 text-sm text-muted-foreground">
                  <ShieldAlert class="mt-0.5 h-4 w-4 shrink-0" />
                  <span>
                    Los datos bancarios están reservados a quien administra proveedores.
                    Este proveedor <strong>{{ seleccionado.tiene_bancarios ? 'sí tiene' : 'no tiene' }}</strong> cuenta capturada.
                  </span>
                </div>
                <template v-else>
                  <div v-if="seleccionado.bank_is_demo" class="flex items-center gap-2 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm font-semibold text-amber-800">
                    <AlertTriangle class="h-4 w-4" />
                    Cuenta marcada como DEMO — no programar pagos contra estos datos.
                  </div>
                  <div class="grid gap-x-6 gap-y-2 sm:grid-cols-2">
                    <div><span class="text-xs text-muted-foreground">Banco</span><div class="text-sm text-foreground">{{ seleccionado.bank_name || '—' }}</div></div>
                    <div><span class="text-xs text-muted-foreground">Titular</span><div class="text-sm text-foreground">{{ seleccionado.bank_account_holder || '—' }}</div></div>
                    <div><span class="text-xs text-muted-foreground">Cuenta</span><div class="text-sm text-foreground">{{ seleccionado.bank_account || '—' }}</div></div>
                    <div><span class="text-xs text-muted-foreground">CLABE</span><div class="text-sm text-foreground">{{ seleccionado.bank_clabe || '—' }}</div></div>
                    <div><span class="text-xs text-muted-foreground">CLABE (para confirmar por teléfono)</span><div class="text-sm text-foreground">{{ seleccionado.bank_clabe_masked || '—' }}</div></div>
                    <div><span class="text-xs text-muted-foreground">Referencia</span><div class="text-sm text-foreground">{{ seleccionado.bank_reference || '—' }}</div></div>
                    <div class="sm:col-span-2 text-xs text-muted-foreground">
                      Última captura: {{ seleccionado.bank_updated_at || '—' }}
                      <span v-if="seleccionado.bank_updated_by">· {{ seleccionado.bank_updated_by }}</span>
                    </div>
                  </div>
                  <Button v-if="caps.editar" variant="secondary" size="sm" @click="abrirBanco()">
                    <Landmark class="h-4 w-4" /> Capturar datos bancarios
                  </Button>
                </template>
              </TabsContent>

              <!-- 3. Qué vende -->
              <TabsContent value="productos" class="space-y-3">
                <div class="flex justify-end">
                  <Button v-if="caps.crear" variant="secondary" size="sm" @click="abrirProducto()">
                    <Package class="h-4 w-4" /> Agregar producto
                  </Button>
                </div>
                <Table>
                  <TableHeader>
                    <TableRow class="hover:bg-transparent">
                      <TableHead>Producto</TableHead>
                      <TableHead>Clave del proveedor</TableHead>
                      <TableHead class="text-right">Último precio</TableHead>
                      <TableHead class="text-center">Entrega</TableHead>
                      <TableHead class="text-center">Preferente</TableHead>
                      <TableHead class="text-right">Acciones</TableHead>
                    </TableRow>
                  </TableHeader>
                  <TableBody>
                    <TableRow v-for="p in seleccionado.productos" :key="p.id">
                      <TableCell class="font-medium text-foreground">{{ p.name }} <span class="text-xs text-muted-foreground">{{ p.measure_unit }}</span></TableCell>
                      <TableCell class="text-muted-foreground">{{ p.supplier_sku || '—' }}</TableCell>
                      <TableCell class="text-right">{{ p.last_price !== null ? dinero(p.last_price) : '—' }}</TableCell>
                      <TableCell class="text-center">{{ p.lead_time_days !== null ? `${p.lead_time_days} d` : '—' }}</TableCell>
                      <TableCell class="text-center">
                        <Badge v-if="p.preferred" tone="emerald">Sí</Badge>
                        <span v-else class="text-xs text-muted-foreground">—</span>
                      </TableCell>
                      <TableCell class="text-right">
                        <Button v-if="caps.eliminar" variant="ghost" size="icon" class="h-8 w-8 text-destructive" title="Retirar del catálogo" @click="quitarProducto(p)">
                          <Trash2 class="h-4 w-4" />
                        </Button>
                      </TableCell>
                    </TableRow>
                    <TableRow v-if="!seleccionado.productos.length">
                      <TableCell colspan="6" class="py-6 text-center text-sm text-muted-foreground">
                        Todavía no se ha registrado qué vende este proveedor.
                      </TableCell>
                    </TableRow>
                  </TableBody>
                </Table>
              </TabsContent>

              <!-- 4. Compras realizadas -->
              <TabsContent value="compras" class="space-y-4">
                <div>
                  <h3 class="mb-2 flex items-center gap-2 text-sm font-semibold text-foreground">
                    <ShoppingCart class="h-4 w-4" /> Órdenes de compra
                  </h3>
                  <Table>
                    <TableHeader>
                      <TableRow class="hover:bg-transparent">
                        <TableHead>Folio</TableHead>
                        <TableHead>Fecha</TableHead>
                        <TableHead>Estado</TableHead>
                        <TableHead>Renglones</TableHead>
                        <TableHead class="text-right">Total</TableHead>
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      <TableRow v-for="o in comprasDelProveedor" :key="o.id">
                        <TableCell class="font-medium text-foreground">
                          {{ o.folio }}
                          <span v-if="o.auto_generated" class="ml-1 text-[11px] text-muted-foreground">(automática)</span>
                        </TableCell>
                        <TableCell class="text-muted-foreground">{{ o.order_date || '—' }}</TableCell>
                        <TableCell><Badge tone="neutral">{{ o.status_label }}</Badge></TableCell>
                        <TableCell class="text-xs text-muted-foreground">
                          <div v-for="(i, idx) in o.items" :key="idx">
                            {{ i.material }} — {{ i.quantity }} {{ i.measure_unit }}
                            <span v-if="i.received_quantity"> · recibido {{ i.received_quantity }}</span>
                          </div>
                          <span v-if="!o.items.length">—</span>
                        </TableCell>
                        <TableCell class="text-right">{{ dinero(o.total) }}</TableCell>
                      </TableRow>
                      <TableRow v-if="!comprasDelProveedor.length">
                        <TableCell colspan="5" class="py-6 text-center text-sm text-muted-foreground">
                          Sin órdenes de compra registradas.
                        </TableCell>
                      </TableRow>
                    </TableBody>
                  </Table>
                </div>

                <div>
                  <h3 class="mb-2 text-sm font-semibold text-foreground">Facturas del proveedor</h3>
                  <Table>
                    <TableHeader>
                      <TableRow class="hover:bg-transparent">
                        <TableHead>Factura</TableHead>
                        <TableHead>Fecha</TableHead>
                        <TableHead>Vence</TableHead>
                        <TableHead class="text-right">Importe</TableHead>
                        <TableHead class="text-center">Estatus</TableHead>
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      <TableRow v-for="f in facturasDelProveedor" :key="f.id">
                        <TableCell class="font-medium text-foreground">{{ f.invoice_number }}</TableCell>
                        <TableCell class="text-muted-foreground">{{ f.invoice_date || '—' }}</TableCell>
                        <TableCell class="text-muted-foreground">{{ f.due_date || '—' }}</TableCell>
                        <TableCell class="text-right">{{ dinero(f.amount) }}</TableCell>
                        <TableCell class="text-center">
                          <Badge :tone="f.status === 'pagada' ? 'emerald' : (f.vencida ? 'rose' : 'amber')">
                            {{ f.status === 'pagada' ? 'Pagada' : (f.vencida ? 'Vencida' : 'Pendiente') }}
                          </Badge>
                        </TableCell>
                      </TableRow>
                      <TableRow v-if="!facturasDelProveedor.length">
                        <TableCell colspan="5" class="py-6 text-center text-sm text-muted-foreground">
                          Sin facturas registradas.
                        </TableCell>
                      </TableRow>
                    </TableBody>
                  </Table>
                </div>
              </TabsContent>
            </Tabs>
          </CardContent>
        </Card>

        <Card v-else>
          <CardContent class="p-8 text-center text-sm text-muted-foreground">
            Selecciona un proveedor de la lista.
          </CardContent>
        </Card>
      </div>
    </div>

    <!-- DIÁLOGO: alta / edición (generales + facturación) -->
    <Dialog v-model:open="modalProveedor" variant="drawer" :title="form.id ? 'Editar proveedor' : 'Nuevo proveedor'">
      <template #default="{ close }">
        <div class="flex h-full flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">{{ form.id ? 'Editar proveedor' : 'Nuevo proveedor' }}</h2>
            <p class="text-xs text-muted-foreground">Los datos bancarios se capturan aparte.</p>
          </div>
          <div class="flex-1 space-y-3 overflow-y-auto px-6 py-5">
            <div class="space-y-1.5"><Label>Nombre comercial</Label><Input v-model="form.name" /></div>
            <div class="space-y-1.5"><Label>Razón social</Label><Input v-model="form.legal_name" /></div>
            <div class="grid gap-3 sm:grid-cols-2">
              <div class="space-y-1.5"><Label>Contacto</Label><Input v-model="form.contact_name" /></div>
              <div class="space-y-1.5"><Label>Teléfono</Label><Input v-model="form.phone" /></div>
              <div class="space-y-1.5"><Label>Correo</Label><Input v-model="form.email" type="email" /></div>
              <div class="space-y-1.5"><Label>RFC</Label><Input v-model="form.rfc" /></div>
            </div>
            <div class="space-y-1.5"><Label>Dirección</Label><Input v-model="form.address" /></div>
            <div class="border-t border-border pt-3 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Facturación</div>
            <div class="grid gap-3 sm:grid-cols-2">
              <div class="space-y-1.5"><Label>Régimen fiscal</Label><Input v-model="form.tax_regime" /></div>
              <div class="space-y-1.5"><Label>Correo de facturación</Label><Input v-model="form.billing_email" type="email" /></div>
              <div class="space-y-1.5"><Label>Domicilio fiscal</Label><Input v-model="form.billing_address" /></div>
              <div class="space-y-1.5"><Label>C.P. fiscal</Label><Input v-model="form.billing_zip" /></div>
              <div class="space-y-1.5"><Label>Días de crédito</Label><Input v-model="form.payment_terms_days" type="number" min="0" /></div>
            </div>
            <div class="space-y-1.5"><Label>Notas</Label><Textarea v-model="form.notes" class="min-h-20" /></div>
            <label class="flex items-center gap-2">
              <input v-model="form.active" type="checkbox" class="h-4 w-4 rounded border-border text-primary" />
              <span class="text-sm text-foreground">Proveedor activo</span>
            </label>
          </div>
          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="guardarProveedor"><Save class="h-4 w-4" /> Guardar</Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO: datos bancarios -->
    <Dialog v-model:open="modalBanco" variant="modal" title="Datos bancarios">
      <template #default="{ close }">
        <div class="flex flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">Datos bancarios</h2>
            <p class="text-xs text-muted-foreground">
              Queda registrado quién capturó la cuenta y cuándo. El número no se escribe en la bitácora.
            </p>
          </div>
          <div class="flex-1 space-y-3 px-6 py-5">
            <div class="space-y-1.5"><Label>Banco</Label><Input v-model="banco.bank_name" /></div>
            <div class="space-y-1.5"><Label>Titular de la cuenta</Label><Input v-model="banco.bank_account_holder" /></div>
            <div class="space-y-1.5"><Label>Número de cuenta</Label><Input v-model="banco.bank_account" inputmode="numeric" /></div>
            <div class="space-y-1.5"><Label>CLABE (18 dígitos)</Label><Input v-model="banco.bank_clabe" inputmode="numeric" maxlength="18" /></div>
            <div class="space-y-1.5"><Label>Referencia</Label><Input v-model="banco.bank_reference" /></div>
            <label class="flex items-start gap-2 rounded-md border border-amber-300 bg-amber-50 px-3 py-2">
              <input v-model="banco.bank_is_demo" type="checkbox" class="mt-0.5 h-4 w-4 rounded border-border" />
              <span class="text-sm text-amber-900">
                Estos datos son de <strong>demostración</strong> (no son la cuenta real del proveedor).
              </span>
            </label>
          </div>
          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="guardarBanco"><Save class="h-4 w-4" /> Guardar</Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO: producto que vende el proveedor -->
    <Dialog v-model:open="modalProducto" variant="modal" title="Producto del proveedor">
      <template #default="{ close }">
        <div class="flex flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">¿Qué vende este proveedor?</h2>
          </div>
          <div class="flex-1 space-y-3 px-6 py-5">
            <div class="space-y-1.5">
              <Label>Producto del catálogo</Label>
              <MaterialPicker v-model="producto.material_id" :materials="materials"
                              placeholder="Buscar el producto en el catálogo…" />
            </div>
            <div class="grid gap-3 sm:grid-cols-2">
              <div class="space-y-1.5"><Label>Clave del proveedor</Label><Input v-model="producto.supplier_sku" /></div>
              <div class="space-y-1.5"><Label>Último precio</Label><Input v-model="producto.last_price" type="number" step="0.01" min="0" /></div>
              <div class="space-y-1.5"><Label>Días de entrega</Label><Input v-model="producto.lead_time_days" type="number" min="0" /></div>
            </div>
            <div class="space-y-1.5"><Label>Notas</Label><Input v-model="producto.notes" /></div>
            <label class="flex items-center gap-2">
              <input v-model="producto.preferred" type="checkbox" class="h-4 w-4 rounded border-border" />
              <span class="text-sm text-foreground">Proveedor preferente para este producto</span>
            </label>
          </div>
          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" :disabled="!producto.material_id" @click="guardarProducto"><Save class="h-4 w-4" /> Guardar</Button>
          </div>
        </div>
      </template>
    </Dialog>
  </AppLayout>
</template>
