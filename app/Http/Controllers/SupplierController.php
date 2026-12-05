<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Material;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Support\ViewAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/**
 * PROVEEDORES — pantalla propia (§3 de la spec de la clínica).
 *
 * Por qué no vive dentro de Inventarios, donde ya había un alta de proveedor:
 * el documento pide que ADMISIÓN y la ENFERMERA QUIRÚRGICA puedan *visualizar*
 * proveedores, y ninguna de las dos entra al almacén. Colgado de Inventarios, «ver
 * proveedores» obligaba a abrirles existencias, costos y órdenes de compra.
 * Además el alta de Inventarios sólo guarda lo general: aquí viven facturación,
 * banco, qué vende y qué se le ha comprado.
 *
 * Dos permisos, no uno:
 *  · `ver-proveedores`   → quién ve la pantalla (incluye enfermería quirúrgica).
 *  · `gestionar-proveedores` → quién escribe **y quién ve los datos bancarios**.
 *
 * Los BANCARIOS no se sirven a quien sólo mira: no se mandan al navegador
 * enmascarados «por CSS», simplemente no salen del servidor. Y no se escriben en la
 * bitácora: ahí queda que la cuenta cambió y quién la cambió, nunca el número.
 */
class SupplierController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $puedeGestionar = $user?->can('gestionar-proveedores') ?? false;

        // ── Compras realizadas: se LEEN de las órdenes y las facturas ─────────
        // No hay un campo «total comprado» en el proveedor a propósito: ese número
        // envejece mal. Estos agregados corren sobre TODA la base, no sobre la
        // página que se pinta — un total que depende del scroll no es un total.
        // COUNT/SUM/MAX y CASE WHEN son SQL estándar: idénticos en SQLite (pruebas)
        // y en MySQL (producción). Nada de `||` ni de funciones de un solo motor.
        // Revisión 2026-11-25 (I5): órdenes de compra y facturas de proveedor (con montos y costos
        // unitarios) salían de TODAS las unidades a quien solo ve proveedores (Admisión, enfermería
        // quirúrgica). Se acotan a la unidad, como en Inventarios; sin orden, la factura es compartida.
        $unidad = $user?->scopedBranch(null);
        $resumenOrdenes = PurchaseOrder::whereNotIn('status', ['cancelada'])
            ->when($unidad !== null, fn ($q) => $q->where('branch_id', $unidad))
            ->selectRaw('supplier_id, COUNT(*) as ordenes, SUM(total) as monto, MAX(order_date) as ultima')
            ->groupBy('supplier_id')->get()->keyBy('supplier_id');

        $resumenFacturas = SupplierInvoice::selectRaw(
            'supplier_id, COUNT(*) as facturas, SUM(amount) as monto, '
            . "SUM(CASE WHEN status = 'pendiente' THEN amount ELSE 0 END) as pendiente"
        )->when($unidad !== null, fn ($q) => $this->facturaEnUnidad($q, $unidad))
            ->groupBy('supplier_id')->get()->keyBy('supplier_id');

        $suppliers = Supplier::with(['productos' => fn ($q) => $q->orderBy('materials.name'), 'bankEditor:id,name'])
            ->orderBy('name')->get()
            ->map(fn (Supplier $s) => $this->presentar($s, $puedeGestionar, $resumenOrdenes, $resumenFacturas));

        // Historial de compras: las órdenes con sus renglones. La pantalla filtra por
        // proveedor sobre esta lista; el servidor manda las fechas ya formateadas
        // (el navegador de recepción no decide en qué zona horaria se recibió algo).
        $purchases = PurchaseOrder::with(['items.material:id,name,measure_unit'])
            ->when($unidad !== null, fn ($q) => $q->where('branch_id', $unidad))
            ->orderByDesc('order_date')->orderByDesc('id')->limit(200)->get()
            ->map(fn (PurchaseOrder $po) => [
                'id' => $po->id,
                'supplier_id' => $po->supplier_id,
                'folio' => $po->folio,
                'status' => $po->status,
                'status_label' => PurchaseOrder::LABELS[$po->status] ?? $po->status,
                'order_date' => $po->order_date?->toDateString(),
                'received_at' => $po->received_at?->timezone(config('app.timezone'))->format('d/m/Y H:i'),
                'total' => (float) $po->total,
                'auto_generated' => (bool) $po->auto_generated,
                'items' => $po->items->map(fn ($i) => [
                    'material' => $i->material?->name ?? '—',
                    'measure_unit' => $i->material?->measure_unit,
                    'quantity' => (float) $i->quantity,
                    'received_quantity' => (float) $i->received_quantity,
                    'unit_cost' => (float) $i->unit_cost,
                ])->values(),
            ]);

        $invoices = SupplierInvoice::when($unidad !== null, fn ($q) => $this->facturaEnUnidad($q, $unidad))
            ->orderByDesc('invoice_date')->orderByDesc('id')->limit(200)->get()
            ->map(fn (SupplierInvoice $f) => [
                'id' => $f->id,
                'supplier_id' => $f->supplier_id,
                'purchase_order_id' => $f->purchase_order_id,
                'invoice_number' => $f->invoice_number,
                'invoice_date' => $f->invoice_date?->toDateString(),
                'due_date' => $f->due_date?->toDateString(),
                'amount' => (float) $f->amount,
                'status' => $f->status,
                'vencida' => $f->estaVencida(),
            ]);

        return Inertia::render('Suppliers', [
            'suppliers' => $suppliers,
            'purchases' => $purchases,
            'supplierInvoices' => $invoices,
            // Catálogo de productos (el ya clasificado) para decir qué vende
            // cada quién. Sólo activos: no se ofrece dar de alta lo que se dio de baja.
            'materials' => Material::where('active', true)->orderBy('name')
                ->get(['id', 'name', 'measure_unit', 'presentation', 'product_category_id'])
                ->map(fn (Material $m) => [
                    'id' => $m->id,
                    'name' => $m->name,
                    'measure_unit' => $m->measure_unit,
                    'presentation' => $m->presentation,
                ]),
            'puedeVerBancarios' => $puedeGestionar,
            'caps' => [
                'crear' => ViewAccess::allowsCap($user, 'menu.proveedores', 'crear') && $puedeGestionar,
                'editar' => ViewAccess::allowsCap($user, 'menu.proveedores', 'editar') && $puedeGestionar,
                'eliminar' => ViewAccess::allowsCap($user, 'menu.proveedores', 'eliminar') && $puedeGestionar,
            ],
        ]);
    }

    /** Alta de proveedor: generales + facturación. Los bancarios van por su ruta. */
    public function store(Request $request)
    {
        $data = $this->validarGenerales($request);
        $supplier = Supplier::create($data);
        $this->bitacora($request, 'SUPPLIER_CREATE', "Proveedor dado de alta: {$supplier->name}", $supplier);

        return back()->with('success', 'Proveedor guardado.');
    }

    /** Edición de generales + facturación de un proveedor existente. */
    public function update(Request $request, Supplier $supplier)
    {
        $supplier->update($this->validarGenerales($request));
        $this->bitacora($request, 'SUPPLIER_UPDATE', "Proveedor actualizado: {$supplier->name}", $supplier);

        return back()->with('success', 'Proveedor actualizado.');
    }

    /**
     * DATOS BANCARIOS. Ruta aparte, permiso aparte, bitácora aparte — y el número
     * NUNCA entra a la bitácora. Quien audita necesita saber que la cuenta cambió y
     * quién la cambió; si además guardamos la CLABE, la tabla de bitácora se vuelve
     * una segunda copia del dato sensible, sin control de acceso propio.
     */
    public function updateBank(Request $request, Supplier $supplier)
    {
        $data = $request->validate([
            'bank_name' => ['nullable', 'string', 'max:120'],
            'bank_account_holder' => ['nullable', 'string', 'max:255'],
            // Dígitos y nada más: una cuenta con espacios copiada de un correo es la
            // que después no cuadra al capturarla en el banco.
            'bank_account' => ['nullable', 'string', 'max:30', 'regex:/^\d*$/'],
            'bank_clabe' => ['nullable', 'string', 'size:18', 'regex:/^\d{18}$/'],
            'bank_reference' => ['nullable', 'string', 'max:60'],
            'bank_is_demo' => ['required', 'boolean'],
        ], [
            'bank_clabe.size' => 'La CLABE interbancaria tiene exactamente 18 dígitos.',
            'bank_clabe.regex' => 'La CLABE sólo lleva dígitos.',
            'bank_account.regex' => 'El número de cuenta sólo lleva dígitos.',
        ]);

        $cambio = collect(Supplier::CAMPOS_BANCARIOS)
            ->contains(fn ($c) => (string) ($data[$c] ?? '') !== (string) ($supplier->{$c} ?? ''));

        $supplier->update($data + [
            'bank_updated_at' => $cambio ? now() : $supplier->bank_updated_at,
            'bank_updated_by' => $cambio ? Auth::id() : $supplier->bank_updated_by,
        ]);

        $this->bitacora(
            $request,
            'SUPPLIER_BANK_UPDATE',
            // Sin números: sólo el banco (que no identifica una cuenta) y si es demo.
            "Datos bancarios de {$supplier->name}: " . ($cambio ? 'modificados' : 'sin cambio')
                . ' · banco ' . (trim((string) $supplier->bank_name) !== '' ? $supplier->bank_name : 'sin capturar')
                . ($supplier->bank_is_demo ? ' · MARCADOS COMO DEMO' : ''),
            $supplier
        );

        return back()->with('success', 'Datos bancarios guardados.');
    }

    /**
     * QUÉ VENDE: agrega o actualiza un producto del catálogo del proveedor.
     * Idempotente por (proveedor, producto) — la unicidad está en la base, así que
     * repetir el alta corrige el renglón en vez de duplicarlo.
     */
    public function storeProduct(Request $request, Supplier $supplier)
    {
        $data = $request->validate([
            'material_id' => ['required', 'exists:materials,id'],
            'supplier_sku' => ['nullable', 'string', 'max:60'],
            'last_price' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'lead_time_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'preferred' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        DB::transaction(function () use ($supplier, $data) {
            $supplier->productos()->syncWithoutDetaching([
                $data['material_id'] => [
                    'supplier_sku' => $data['supplier_sku'] ?? null,
                    'last_price' => $data['last_price'] ?? null,
                    'lead_time_days' => $data['lead_time_days'] ?? null,
                    'preferred' => (bool) ($data['preferred'] ?? false),
                    'notes' => $data['notes'] ?? null,
                    'active' => true,
                ],
            ]);

            // Un producto tiene UN preferente: marcar a éste desmarca a los demás.
            // Si no, la reposición automática tendría dos «primeros» y elegiría por id.
            if (! empty($data['preferred'])) {
                DB::table('supplier_materials')
                    ->where('material_id', $data['material_id'])
                    ->where('supplier_id', '!=', $supplier->id)
                    ->update(['preferred' => false]);
            }
        });

        $material = Material::find($data['material_id']);
        $this->bitacora($request, 'SUPPLIER_PRODUCT_SAVE', "Catálogo de {$supplier->name}: {$material?->name}", $supplier);

        return back()->with('success', 'Producto del proveedor guardado.');
    }

    /** Baja de un producto del catálogo del proveedor. */
    public function destroyProduct(Request $request, Supplier $supplier, Material $material)
    {
        $supplier->productos()->detach($material->id);
        $this->bitacora($request, 'SUPPLIER_PRODUCT_REMOVE', "Retirado de {$supplier->name}: {$material->name}", $supplier);

        return back()->with('success', 'Producto retirado del proveedor.');
    }

    // ───────────────────────────── privados ─────────────────────────────

    /** @return array<string, mixed> */
    private function validarGenerales(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'legal_name' => ['nullable', 'string', 'max:255'],
            'contact_name' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'active' => ['required', 'boolean'],
            'rfc' => ['nullable', 'string', 'max:13'],
            'tax_regime' => ['nullable', 'string', 'max:120'],
            'billing_email' => ['nullable', 'email', 'max:255'],
            'billing_address' => ['nullable', 'string', 'max:255'],
            'billing_zip' => ['nullable', 'string', 'max:10'],
            'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:365'],
        ]);
    }

    /**
     * Arma el proveedor para la pantalla. El bloque bancario SÓLO se incluye si quien
     * pregunta puede verlo; para los demás no viaja ni enmascarado.
     */
    private function presentar(Supplier $s, bool $puedeGestionar, $ordenes, $facturas): array
    {
        $oc = $ordenes[$s->id] ?? null;
        $fa = $facturas[$s->id] ?? null;

        $base = [
            'id' => $s->id,
            'name' => $s->name,
            'legal_name' => $s->legal_name,
            'contact_name' => $s->contact_name,
            'phone' => $s->phone,
            'email' => $s->email,
            'address' => $s->address,
            'notes' => $s->notes,
            'active' => (bool) $s->active,
            'rfc' => $s->rfc,
            'tax_regime' => $s->tax_regime,
            'billing_email' => $s->billing_email,
            'billing_address' => $s->billing_address,
            'billing_zip' => $s->billing_zip,
            'payment_terms_days' => $s->payment_terms_days,
            // Se dice SIEMPRE si hay cuenta o no (eso no es el dato sensible): sin
            // esto, quien programa pagos no sabe a quién le falta ficha bancaria.
            'tiene_bancarios' => $s->tieneDatosBancarios(),
            'bank_is_demo' => (bool) $s->bank_is_demo,
            'productos' => $s->productos->map(fn (Material $m) => [
                'id' => $m->id,
                'name' => $m->name,
                'measure_unit' => $m->measure_unit,
                'supplier_sku' => $m->pivot->supplier_sku,
                'last_price' => $m->pivot->last_price !== null ? (float) $m->pivot->last_price : null,
                'lead_time_days' => $m->pivot->lead_time_days,
                'preferred' => (bool) $m->pivot->preferred,
                'notes' => $m->pivot->notes,
            ])->values(),
            'compras' => [
                'ordenes' => (int) ($oc->ordenes ?? 0),
                'monto' => round((float) ($oc->monto ?? 0), 2),
                'ultima' => $oc->ultima ?? null,
                'facturas' => (int) ($fa->facturas ?? 0),
                'facturado' => round((float) ($fa->monto ?? 0), 2),
                'pendiente' => round((float) ($fa->pendiente ?? 0), 2),
            ],
        ];

        if (! $puedeGestionar) {
            return $base;
        }

        return $base + [
            'bank_name' => $s->bank_name,
            'bank_account_holder' => $s->bank_account_holder,
            'bank_account' => $s->bank_account,
            'bank_clabe' => $s->bank_clabe,
            'bank_clabe_masked' => $s->clabeEnmascarada(),
            'bank_reference' => $s->bank_reference,
            'bank_updated_at' => $s->bank_updated_at?->timezone(config('app.timezone'))->format('d/m/Y H:i'),
            'bank_updated_by' => $s->bankEditor?->name,
        ];
    }

    /** Facturas de proveedor de una unidad: las de sus órdenes de compra y las que no tienen orden. */
    private function facturaEnUnidad($q, int $unidad)
    {
        return $q->where(fn ($w) => $w->whereNull('purchase_order_id')
            ->orWhereHas('purchaseOrder', fn ($po) => $po->where('branch_id', $unidad)));
    }

    private function bitacora(Request $request, string $accion, string $descripcion, Supplier $supplier): void
    {
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => $accion,
            'description' => $descripcion,
            'model_type' => Supplier::class,
            'model_id' => $supplier->id,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
