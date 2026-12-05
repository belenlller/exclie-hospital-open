<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Material;
use App\Models\MaterialEntry;
use App\Models\MaterialLot;
use App\Models\MaterialStock;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Setting;
use App\Models\StudyMaterialConsumption;
use App\Models\Supplier;
use App\Models\Warehouse;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class InventoryController extends Controller
{
    /**
     * Display the inventory dashboard.
     */
    public function index(Request $request): Response
    {
        // Scoping por unidad (fuente única): el catálogo de materiales es global, pero las
        // existencias, movimientos, almacenes, lotes y OC se filtran por la unidad del usuario.
        $branchId = $request->user()->scopedBranch($request->input('branch_id'));

        // Existencias SIEMPRE completas: la tabla muestra una columna por unidad y el
        // semáforo compara contra el total del hospital. Cuando se filtraban los stocks por
        // sucursal, las demás columnas aparecían en 0 y parecía material perdido — con
        // implantes eso dispara recuentos y recompras (beta test 2026-07-24).
        $materials = Material::with([
            'stocks' => fn ($q) => $q->with('branch'),
            'supplier:id,name',
            'category:id,name,is_medication,price_factor',
            'subcategory:id,name',
        ])->orderBy('name')->get();
        $branches = Branch::all();

        // ── Cantidades UTILIZADAS POR FECHAS (lista de inventario, §3) ──
        // El documento pide ver «cantidades disponibles y utilizadas por fechas»:
        // sin el consumo del periodo, la lista dice qué hay pero no qué se mueve,
        // y sin eso el mínimo de existencias se fija a ojo.
        [$usoDesde, $usoHasta] = $this->rangoDeUso($request);
        $usoPorMaterial = $this->consumoPorMaterial($usoDesde, $usoHasta, $branchId);

        // Precio de venta y consumo del periodo viajan como atributos calculados.
        // Se resuelven en el SERVIDOR y no en la pantalla: el factor tiene tres
        // escalones (producto → categoría → configuración) y duplicar esa
        // precedencia en JavaScript es garantizar que un día digan distinto.
        $materials->each(function (Material $m) use ($usoPorMaterial) {
            $m->setAttribute('price_factor_effective', round($m->priceFactor(), 3));
            $m->setAttribute('price_factor_source', $m->priceFactorSource());
            $m->setAttribute('sale_price_suggested', $m->suggestedSalePrice());
            $m->setAttribute('sale_price_effective', $m->salePrice());
            $m->setAttribute('sale_price_manual', $m->salePriceIsManual());
            $m->setAttribute('used_in_period', round((float) ($usoPorMaterial[$m->id] ?? 0), 2));
        });

        // Clasificación de dos niveles (se administra en Catálogos) + fracciones
        // del art. 226 LGS. Solo lo ACTIVO llega al formulario de alta: lo dado de
        // baja se sigue viendo en los productos que ya lo usan, pero no se elige.
        $productCategories = \App\Models\ProductCategory::active()
            ->with(['subcategories' => fn ($q) => $q->active()])
            ->orderBy('sort')->orderBy('name')->get();

        // Umbrales del semáforo de caducidad — en settings, no cableados: cada
        // unidad negocia distinto la devolución con su proveedor.
        $caducidadUmbrales = [
            'ambar' => (int) Setting::get('caducidad_dias_ambar', 30),
            'amarillo' => (int) Setting::get('caducidad_dias_amarillo', 90),
        ];

        // Caducidad FASE 1 (siempre visible, no depende del inventario avanzado):
        // productos con fecha vencida o por vencer QUE TIENEN EXISTENCIA. Sin
        // existencia no hay pérdida posible y solo sería ruido.
        $expiringMaterials = $materials
            ->filter(fn ($m) => $m->active
                && $m->expiresWithin($caducidadUmbrales['amarillo'])
                && $m->stocks->sum(fn ($s) => (float) $s->quantity) > 0)
            ->sortBy(fn ($m) => $m->expiry_date?->toDateString())
            ->map(fn ($m) => [
                'id' => $m->id,
                'name' => $m->name,
                'measure_unit' => $m->measure_unit,
                'category' => $m->category?->name,
                'expiry_date' => $m->expiry_date?->toDateString(),
                'expired' => $m->isExpired(),
                'quantity' => round($m->stocks->sum(fn ($s) => (float) $s->quantity), 2),
                // Valor en riesgo: lo que se tira si nadie lo usa a tiempo.
                'value_at_risk' => round($m->stocks->sum(fn ($s) => (float) $s->quantity) * (float) $m->cost, 2),
            ])->values();

        $recentEntries = MaterialEntry::with(['material', 'branch', 'warehouse:id,name'])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->latest()
            ->limit(80)
            ->get();

        $warehouses = \App\Models\Warehouse::active()->with('branch:id,name')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->orderBy('branch_id')->get();

        // ── Inventario avanzado (flag propio): proveedores, lotes/caducidades, OC, costeo ──
        $inventarioAvanzado = (bool) Setting::get('inventario_avanzado_enabled', false);
        $suppliers = $purchaseOrders = $lots = $expiringLots = $costing = collect();
        $supplierInvoices = $comprasPorProveedor = collect();
        $poSummary = ['total' => 0, 'por_estado' => [], 'monto' => 0, 'automaticas' => 0];
        $reposicionSugerida = collect();

        if ($inventarioAvanzado) {
            // Solo lo que la pestaña pinta y edita (revisión 2026-11-25).
            // Antes viajaba la fila entera, banco, cuenta y CLABE incluidos, a cualquiera que
            // abriera Inventarios (la jefa de enfermería, por ejemplo). Lo bancario sale solo por
            // `/proveedores` y solo a quien pasa `gestionar-proveedores`.
            $suppliers = Supplier::orderBy('name')
                ->get(['id', 'name', 'contact_name', 'phone', 'email', 'rfc', 'address', 'notes', 'active']);

            $lots = MaterialLot::with(['material:id,name,measure_unit', 'branch:id,name', 'warehouse:id,name'])
                ->where('quantity', '>', 0)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->orderBy('expiry_date')->get();

            // Alertas: lotes con caducidad dentro de 90 días (o ya vencidos) con existencia.
            $expiringLots = $lots->filter(fn ($l) => $l->expiry_date
                && $l->expiry_date->lte(Carbon::now()->addDays(90)))->values();

            $purchaseOrders = PurchaseOrder::with([
                'supplier:id,name,email', 'branch:id,name', 'items.material:id,name,measure_unit',
                'creator:id,name', 'authorizer:id,name', 'sender:id,name',
                'quotes' => fn ($q) => $q->with('supplier:id,name')->latest('quote_date'),
                'invoices:id,purchase_order_id,invoice_number,amount,status',
            ])
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->latest()->limit(100)->get();

            // TOTAL DE ÓRDENES GENERADAS (lo pide el documento, textual). Cuenta
            // sobre TODAS las órdenes, no sobre las 100 que se pintan: un total
            // que depende de cuántas caben en pantalla no es un total.
            $poSummary = [
                'total' => PurchaseOrder::when($branchId, fn ($q) => $q->where('branch_id', $branchId))->count(),
                'monto' => round((float) PurchaseOrder::when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                    ->whereNotIn('status', ['cancelada'])->sum('total'), 2),
                'automaticas' => PurchaseOrder::when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                    ->where('auto_generated', true)->count(),
                'por_estado' => PurchaseOrder::when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                    ->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status'),
            ];

            // Facturas de proveedor pendientes de pago, ligadas a su orden.
            // Revisión 2026-11-25 (I2): las facturas de proveedor salían de TODAS las unidades. Una
            // factura es de la unidad de su orden de compra; sin orden, es compartida.
            $supplierInvoices = \App\Models\SupplierInvoice::with([
                'supplier:id,name', 'purchaseOrder:id,folio', 'payer:id,name',
            ])->when($branchId, fn ($q) => $this->facturaEnUnidad($q, $branchId))
                ->orderByRaw("CASE WHEN status = 'pendiente' THEN 0 ELSE 1 END")
                ->orderBy('due_date')->limit(200)->get()
                ->map(fn ($f) => array_merge($f->toArray(), ['vencida' => $f->estaVencida()]));

            // REPORTE de facturas de compra POR PROVEEDOR con estatus.
            $comprasPorProveedor = $this->reporteComprasPorProveedor($branchId);

            // Lo que el sistema propondría comprar AHORA MISMO por mínimo de
            // existencias, sin haberlo creado todavía: el botón se pulsa a
            // sabiendas de qué va a generar.
            $reposicionSugerida = app(\App\Services\PurchaseOrderAutomationService::class)
                ->detectarFaltantes($branchId);

            // Costeo por procedimiento: consumo real × COSTO POR USO, agrupado por
            // estudio. Un instrumento reutilizable no se consume: sumarlo a costo de
            // compra inflaba el procedimiento (ver App\Enums\ReuseType). El criterio
            // viejo viaja aparte (`purchase_cost`) para que la diferencia se vea.
            $costeo = app(\App\Services\SuppliesCostService::class);
            $costing = StudyMaterialConsumption::with([
                'study:id,patient_id,branch_id,study_date',
                'study.patient:id,first_name,paternal_last_name',
                'study.branch:id,name',
                'material:'.implode(',', \App\Services\SuppliesCostService::MATERIAL_COLUMNS),
            ])
                // Revisión 2026-11-25: el costeo lleva el NOMBRE de la paciente de cada
                // procedimiento y salía de todas las unidades; ahora, de la unidad en alcance.
                ->when($branchId, fn ($q) => $q->whereHas('study', fn ($s) => $s->where('branch_id', $branchId)))
                ->latest()->limit(400)->get()
                ->groupBy('study_id')
                ->map(function ($rows) use ($costeo) {
                    $study = $rows->first()->study;
                    return [
                        'study_id' => $study?->id,
                        'patient' => $study?->patient
                            ? trim("{$study->patient->first_name} {$study->patient->paternal_last_name}")
                            : '—',
                        'branch' => $study?->branch?->name ?? '—',
                        'date' => $study?->study_date,
                        'items' => $rows->count(),
                        'total_cost' => $costeo->forConsumptions($rows),
                        'purchase_cost' => $costeo->purchaseCostForConsumptions($rows),
                    ];
                })->values();
        }
        $ceyeLoads = \App\Models\SterilizationLoad::with([
            'warehouse.branch:id,name', 'studies:studies.id',
            // Qué instrumental iba dentro: sin esto una carga NO CONFORME no dice qué reprocesar.
            'pieces:material_pieces.id,material_pieces.code',
            'trays:surgical_trays.id,surgical_trays.code',
        ])
            // I2: cargas de CEYE de la unidad (por su almacén) y charolas de la unidad (o compartidas).
            ->when($branchId, fn ($q) => $q->whereHas('warehouse', fn ($w) => $w->where('branch_id', $branchId)))
            ->orderByDesc('load_date')->limit(50)->get();

        // Charolas quirúrgicas (19-oct): contenido + estado + última carga + último uso.
        $trays = \App\Models\SurgicalTray::with(['items.material:id,name', 'lastLoad:id,load_date,status'])
            ->when($branchId, fn ($q) => $q->where(fn ($w) => $w->where('branch_id', $branchId)->orWhereNull('branch_id')))
            ->whereNull('retired_at')->orderBy('code')->get()
            ->map(fn (\App\Models\SurgicalTray $t) => [
                'id' => $t->id, 'code' => $t->code, 'name' => $t->name, 'description' => $t->description,
                'branch_id' => $t->branch_id, 'status' => $t->status, 'provisional' => (bool) $t->provisional,
                'last_load' => $t->lastLoad ? ['id' => $t->lastLoad->id, 'date' => $t->lastLoad->load_date?->format('d/m/Y')] : null,
                'items' => $t->items->map(fn ($i) => ['kind' => $i->kind, 'material_id' => $i->material_id, 'name' => $i->material?->name, 'quantity' => (float) $i->quantity])->values(),
            ])->values();

        // Piezas del instrumental reutilizable, con sus usos restantes ya resueltos
        // en el servidor (la regla vive en el modelo, no se repite en JavaScript).
        $pieces = \App\Models\MaterialPiece::with(['material:id,name,reuse_type,max_uses,cost', 'branch:id,name'])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->orderByRaw("CASE WHEN status = 'retirada' THEN 1 ELSE 0 END")
            ->orderBy('code')->limit(500)->get()
            ->map(fn (\App\Models\MaterialPiece $p) => [
                'id' => $p->id,
                'code' => $p->code,
                'material' => $p->material?->name,
                'material_id' => $p->material_id,
                'tipo' => $p->material?->reuseType()->value,
                'branch' => $p->branch?->name,
                'status' => $p->status,
                'uses_count' => $p->uses_count,
                'cycles_count' => $p->cycles_count,
                'max_uses' => $p->material?->max_uses,
                'usos_restantes' => $p->usosRestantes(),
                'agotada' => $p->agotada(),
                'retired_at' => $p->retired_at?->toDateString(),
                'retired_reason' => $p->retired_reason,
            ]);

        // Solo los productos que de verdad llevan piezas pueden recibir un alta.
        $reusableMaterials = Material::where('active', true)
            ->whereIn('reuse_type', [\App\Enums\ReuseType::REUTILIZABLE_LIMITADO->value, \App\Enums\ReuseType::REUTILIZABLE->value])
            ->orderBy('name')->get(['id', 'name', 'reuse_type', 'max_uses']);

        $beds = \App\Models\Bed::active()->with(['branch:id,name', 'currentAssignment.patient:id,first_name,paternal_last_name'])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->orderBy('branch_id')->orderBy('name')->get();
        $crashCarts = \App\Models\CrashCart::active()->with(['branch:id,name', 'checks' => fn ($q) => $q->latest('check_date')->limit(1)->with('checker:id,name')])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->get();

        return Inertia::render('Inventory', [
            // Tipos de producto y piezas individuales del instrumental reutilizable.
            'reuseTypes' => \App\Enums\ReuseType::catalog(),
            'pieces' => $pieces,
            'reusableMaterials' => $reusableMaterials,
            'warehouses' => $warehouses,
            'ceyeLoads' => $ceyeLoads,
            'trays' => $trays,
            'trayStatuses' => \App\Models\SurgicalTray::STATUSES,
            'beds' => $beds,
            'crashCarts' => $crashCarts,
            'bedAreas' => \App\Models\Bed::AREAS,
            'bedStatuses' => \App\Models\Bed::STATUSES,
            'crashCartItems' => \App\Models\CrashCart::ITEMS,
            'materials' => $materials,
            'branches' => $branches,
            'recentEntries' => $recentEntries,
            // Clasificación de producto y COFEPRIS (fase 1: no depende del flag).
            'productCategories' => $productCategories,
            'cofeprisFractions' => \App\Enums\CofeprisFraction::catalog(),
            'caducidadUmbrales' => $caducidadUmbrales,
            'expiringMaterials' => $expiringMaterials,
            // Inventario avanzado (flag propio).
            'inventarioAvanzado' => $inventarioAvanzado,
            'suppliers' => $suppliers,
            'lots' => $lots,
            'expiringLots' => $expiringLots,
            'purchaseOrders' => $purchaseOrders,
            'poStatuses' => PurchaseOrder::STATUSES,
            'poLabels' => PurchaseOrder::LABELS,
            'poTransitions' => PurchaseOrder::TRANSITIONS,
            'poSummary' => $poSummary,
            'supplierInvoices' => $supplierInvoices,
            'comprasPorProveedor' => $comprasPorProveedor,
            'reposicionSugerida' => $reposicionSugerida,
            'costing' => $costing,
            // Consumo del periodo: rango vigente para la lista de inventario.
            'usageRange' => ['from' => $usoDesde, 'to' => $usoHasta],
            // Configuración del módulo, editable desde la propia pantalla.
            'inventoryConfig' => $this->configuracionActual(),
            'successMessage' => session('success'),
        ]);
    }

    // ─────────────────── Cantidades utilizadas por fechas ───────────────────

    /**
     * Rango de consulta del consumo. Por omisión, los últimos 30 días: es el
     * periodo con el que se decide una reposición, y arrancar sin rango dejaba
     * la columna vacía justo cuando más se necesita.
     *
     * @return array{0: string, 1: string}
     */
    private function rangoDeUso(Request $request): array
    {
        $hasta = $request->filled('used_to')
            ? Carbon::parse($request->input('used_to'))->toDateString()
            : Carbon::today()->toDateString();

        $desde = $request->filled('used_from')
            ? Carbon::parse($request->input('used_from'))->toDateString()
            : Carbon::parse($hasta)->subDays(30)->toDateString();

        // Un rango invertido no devuelve nada y parece que no hubo consumo: se
        // endereza en vez de mentir con una tabla vacía.
        return $desde <= $hasta ? [$desde, $hasta] : [$hasta, $desde];
    }

    /**
     * Consumo real por material entre dos fechas (inclusive en AMBOS extremos).
     *
     * Suma `applied_quantity` —lo que de verdad salió del almacén— y solo cae en
     * `quantity` cuando la línea es anterior a esa columna. Sumar lo registrado
     * sobrestimaría el consumo justo en las líneas que se aplicaron a medias.
     *
     * @return \Illuminate\Support\Collection<int, float>
     */
    private function consumoPorMaterial(string $desde, string $hasta, ?int $branchId)
    {
        return StudyMaterialConsumption::query()
            ->join('studies', 'studies.id', '=', 'study_material_consumptions.study_id')
            ->when($branchId, fn ($q) => $q->where('studies.branch_id', $branchId))
            // whereDate en los DOS extremos: contra un datetime, el `<=` simple
            // deja fuera el propio día del cierre del periodo.
            ->whereDate('studies.study_date', '>=', $desde)
            ->whereDate('studies.study_date', '<=', $hasta)
            ->groupBy('study_material_consumptions.material_id')
            // COALESCE es SQL estándar: idéntico en SQLite (pruebas) y MySQL (producción).
            ->selectRaw('study_material_consumptions.material_id as mid, '
                . 'SUM(COALESCE(study_material_consumptions.applied_quantity, study_material_consumptions.quantity)) as total')
            ->pluck('total', 'mid');
    }

    /**
     * Reporte de FACTURAS DE COMPRA POR PROVEEDOR con estatus (§3 del documento).
     * Se arma sobre la base completa, no sobre la página que se pinta.
     *
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    private function reporteComprasPorProveedor(?int $branchId = null)
    {
        $facturas = \App\Models\SupplierInvoice::with('supplier:id,name')
            ->when($branchId, fn ($q) => $this->facturaEnUnidad($q, $branchId))->get();
        $ordenes = PurchaseOrder::whereNotIn('status', ['cancelada'])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->selectRaw('supplier_id, COUNT(*) as n, SUM(total) as monto')
            ->groupBy('supplier_id')->get()->keyBy('supplier_id');

        return Supplier::orderBy('name')->get()->map(function (Supplier $s) use ($facturas, $ordenes) {
            $suyas = $facturas->where('supplier_id', $s->id);
            $oc = $ordenes[$s->id] ?? null;

            return [
                'supplier_id' => $s->id,
                'supplier' => $s->name,
                'ordenes' => (int) ($oc->n ?? 0),
                'ordenes_monto' => round((float) ($oc->monto ?? 0), 2),
                'facturas' => $suyas->count(),
                'pendientes' => $suyas->where('status', 'pendiente')->count(),
                'monto_pendiente' => round((float) $suyas->where('status', 'pendiente')->sum('amount'), 2),
                'pagadas' => $suyas->where('status', 'pagada')->count(),
                'monto_pagado' => round((float) $suyas->where('status', 'pagada')->sum('amount'), 2),
                'vencidas' => $suyas->filter(fn ($f) => $f->estaVencida())->count(),
            ];
        })->values();
    }

    /** Facturas de proveedor de una unidad: las de sus órdenes de compra y las que no tienen orden. */
    private function facturaEnUnidad($q, int $branchId)
    {
        return $q->where(fn ($w) => $w->whereNull('purchase_order_id')
            ->orWhereHas('purchaseOrder', fn ($po) => $po->where('branch_id', $branchId)));
    }

    /**
     * I3 (revisión 2026-11-25): el detalle de una excepción (SQL, rutas del servidor, host del
     * correo) iba a la pantalla. Se registra en la bitácora del sistema y la persona ve qué falló.
     */
    private function falloInterno(\Throwable $e, string $que): string
    {
        report($e);

        return "No se pudo {$que}. El detalle quedó en el registro del sistema; si se repite, avise a sistemas.";
    }

    /**
     * Disco de subidas del sistema (mismo que usa Configuración). NUNCA público:
     * una cotización y una factura llevan datos de proveedor y precios pactados;
     * si viven bajo `public/` cualquiera con la URL las lee.
     */
    private function uploadsDisk(): string
    {
        return (string) config('filesystems.uploads_disk', 'local');
    }

    /**
     * Descarga del PDF/imagen de una cotización o de una factura de proveedor.
     *
     * Sin esta ruta, «cargar cotizaciones» era un cajón sin llave: el archivo se
     * guardaba y nadie podía volver a verlo. Pasa por el controlador (no por una
     * URL de disco público) para que la capacidad del módulo siga aplicando.
     */
    public function downloadAttachment(Request $request, string $tipo, int $id)
    {
        abort_unless(in_array($tipo, ['quote', 'invoice'], true), 404);

        $registro = $tipo === 'quote'
            ? \App\Models\PurchaseQuote::findOrFail($id)
            : \App\Models\SupplierInvoice::findOrFail($id);
        \App\Support\UnitScope::autorizar(PurchaseOrder::whereKey($registro->purchase_order_id)->value('branch_id'));

        abort_unless((bool) $registro->file_path, 404);

        $disk = \Illuminate\Support\Facades\Storage::disk($this->uploadsDisk());
        abort_unless($disk->exists($registro->file_path), 404);

        $nombre = $tipo === 'quote'
            ? 'cotizacion-' . ($registro->folio ?: $registro->id)
            : 'factura-' . $registro->invoice_number;

        return $disk->download($registro->file_path, $nombre . '.' . pathinfo($registro->file_path, PATHINFO_EXTENSION));
    }

    /** El almacén elegido tiene que ser de la misma unidad de la entrada (o no elegirse). */
    private function almacenDeLaUnidad(?int $warehouseId, int $branchId): void
    {
        if ($warehouseId === null) {
            return;
        }
        abort_unless((int) Warehouse::whereKey($warehouseId)->value('branch_id') === $branchId, 422,
            'El almacén elegido no pertenece a esa unidad.');
    }

    /** Lo que la pantalla puede editar del módulo sin tocar código. */
    private function configuracionActual(): array
    {
        return [
            'precio_venta_factor' => Material::defaultPriceFactor(),
            'correo_almacen' => (string) Setting::get('correo_almacen', ''),
            'oc_automatica_enabled' => (bool) Setting::get('oc_automatica_enabled', true),
            'oc_factor_reposicion' => app(\App\Services\PurchaseOrderAutomationService::class)->factorReposicion(),
        ];
    }

    /**
     * Recalcula la existencia por lote/caducidad/almacén tras un movimiento.
     * Delega en MaterialLotService para que ENTRADA y SALIDA compartan la misma
     * mecánica: antes la entrada creaba lotes y ninguna salida los descontaba.
     */
    private function applyLot(int $materialId, int $branchId, ?int $warehouseId, ?string $lot, ?string $expiry, float $delta): void
    {
        app(\App\Services\MaterialLotService::class)
            ->registerLot($materialId, $branchId, $warehouseId, $lot, $expiry, $delta);
    }

    /**
     * Reglas compartidas del alta y la edición de materiales.
     *
     * Los campos clínicos son nullable SIEMPRE: la interfaz solo los muestra
     * cuando la categoría es de medicamento, pero un medicamento sin fracción
     * capturada no debe bloquear el alta. Lo que no consta en el empaque queda
     * nulo, nunca adivinado.
     */
    private function materialRules(): array
    {
        return [
            'name' => 'required|string|max:255',
            // Clasificación de dos niveles (Catálogos → Categorías de producto).
            'product_category_id' => 'nullable|exists:product_categories,id',
            'product_subcategory_id' => 'nullable|exists:product_subcategories,id',
            // El proveedor puede venir del catálogo (supplier_id) o como texto libre para
            // compras eventuales: se exige UNO de los dos, no ambos. Antes `provider` era
            // obligatorio aunque se eligiera del catálogo, y el usuario terminaba
            // capturándolo dos veces y con distinta ortografía (beta test 2026-07-24).
            'provider' => 'required_without:supplier_id|nullable|string|max:255',
            'supplier_id' => 'nullable|exists:suppliers,id',
            'measure_unit' => 'required|string|max:50',
            'presentation' => 'required|string|max:100',
            'barcode' => 'nullable|string|max:64',
            'sanitary_reg' => 'nullable|string|max:40',
            'manufacturer_ref' => 'nullable|string|max:60',
            'is_sterile' => 'nullable|boolean',
            // Cómo se consume: decide si lleva piezas individuales y cuánto le toca
            // del costo a cada procedimiento. El máximo solo vale en el de vida finita.
            'reuse_type' => ['nullable', 'string', Rule::enum(\App\Enums\ReuseType::class)],
            'max_uses' => 'nullable|integer|min:1|max:100000',
            'generic_name' => 'nullable|string|max:160',
            'brand_name' => 'nullable|string|max:120',
            'pharmaceutical_form' => 'nullable|string|max:80',
            'concentration' => 'nullable|string|max:80',
            'administration_route' => 'nullable|string|max:60',
            'cofepris_fraction' => 'nullable|integer|between:1,6',
            'is_high_risk' => 'nullable|boolean',
            'expiry_date' => 'nullable|date',
            'cost' => 'required|numeric|min:0',
            // Factor de venta PROPIO del producto: la excepción al de su
            // categoría. Nullable = «usa el de la familia», que es lo normal.
            'price_factor' => 'nullable|numeric|min:0.001|max:999',
            // Precio fijado A MANO. Nullable = calculado (costo × factor), y así
            // sigue al costo solo. Con valor, el cálculo ya no lo pisa.
            'sale_price' => 'nullable|numeric|min:0',
            'min_quantity' => 'required|numeric|min:0',
            'active' => 'boolean',
        ];
    }

    /**
     * Un campo de precio vaciado en pantalla llega como cadena vacía, no como
     * null, y `numeric` lo rechazaría: el usuario borraría el precio manual para
     * volver al calculado y el formulario le diría que el campo es inválido.
     * Vacío significa exactamente «sin valor propio»: se traduce a NULL.
     */
    private function normalizarPrecios(Request $request): void
    {
        foreach (['price_factor', 'sale_price', 'max_uses'] as $campo) {
            if ($request->has($campo) && trim((string) $request->input($campo)) === '') {
                $request->merge([$campo => null]);
            }
        }
    }

    /** La subcategoría tiene que colgar de la categoría elegida, o miente. */
    private function assertSubcategoryBelongs(array $validated): array
    {
        if (! empty($validated['product_subcategory_id'])) {
            $sub = \App\Models\ProductSubcategory::find($validated['product_subcategory_id']);
            if (! $sub || (int) $sub->product_category_id !== (int) ($validated['product_category_id'] ?? 0)) {
                $validated['product_subcategory_id'] = null;
            }
        }

        return $validated;
    }

    /**
     * Un máximo de usos solo significa algo en el tipo de vida finita. En los otros
     * dos MIENTE —una gasa no tiene 20 usos y unas pinzas no tienen tope—, así que
     * se anula al guardar. Sin tipo se asume desechable (el default de la columna).
     */
    private function assertReuseCoherente(array $validated): array
    {
        $tipo = \App\Enums\ReuseType::tryFrom((string) ($validated['reuse_type'] ?? ''))
            ?? \App\Enums\ReuseType::DESECHABLE;

        $validated['reuse_type'] = $tipo->value;

        if (! $tipo->exigeMaximoDeUsos()) {
            $validated['max_uses'] = null;
        }

        return $validated;
    }

    /**
     * Store a new material (catalogue entry).
     */
    public function storeMaterial(Request $request)
    {
        $this->normalizarPrecios($request);
        $validated = $this->assertReuseCoherente(
            $this->assertSubcategoryBelongs($request->validate($this->materialRules())),
        );

        // Si se eligió proveedor del catálogo, el texto libre se toma de ahí: así el nombre
        // queda siempre escrito igual y los reportes de compras por proveedor cuadran.
        if (! empty($validated['supplier_id']) && empty($validated['provider'])) {
            $validated['provider'] = \App\Models\Supplier::find($validated['supplier_id'])?->name ?? '';
        }

        DB::beginTransaction();

        try {
            $material = Material::create($validated);

            // Initialize stock as 0 for all branches
            $branches = Branch::all();
            foreach ($branches as $branch) {
                MaterialStock::firstOrCreate([
                    'material_id' => $material->id,
                    'branch_id' => $branch->id,
                ], [
                    'quantity' => 0.00,
                ]);
            }

            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'INVENTORY_MATERIAL_CREATE',
                'description' => "Material creado: {$material->name} (Proveedor: {$material->provider})",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            DB::commit();

            return redirect()->back()->with('success', 'Material creado exitosamente.');

        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()->withErrors(['error' => $this->falloInterno($e, 'crear el material')]);
        }
    }

    /**
     * Edita un material existente.
     *
     * Es el endpoint que le faltaba al módulo: sin él, el catálogo era de SOLO
     * ALTA y clasificar los productos que ya existen (categoría, fracción
     * COFEPRIS, caducidad, código de barras) era imposible sin tocar la base a
     * mano. Corregir un costo mal capturado obligaba a duplicar el producto.
     */
    public function updateMaterial(Request $request, int $id)
    {
        $material = Material::findOrFail($id);
        $this->normalizarPrecios($request);
        $validated = $this->assertSubcategoryBelongs($request->validate($this->materialRules()));

        // Un cliente que no conoce el campo NO debe reclasificar el producto a
        // desechable sin querer: si no viene, se conserva el tipo que tenía.
        if (! $request->has('reuse_type')) {
            $validated['reuse_type'] = $material->reuseType()->value;
            $validated['max_uses'] = $request->has('max_uses') ? ($validated['max_uses'] ?? null) : $material->max_uses;
        }
        $validated = $this->assertReuseCoherente($validated);

        if (! empty($validated['supplier_id']) && empty($validated['provider'])) {
            $validated['provider'] = \App\Models\Supplier::find($validated['supplier_id'])?->name ?? '';
        }

        $material->update($validated);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'INVENTORY_MATERIAL_UPDATE',
            'description' => "Material editado: {$material->name} (costo: \${$material->cost}, mínimo: {$material->min_quantity})",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Material actualizado.');
    }

    /** ¿El insumo de esta entrada es un medicamento? Lo dice su CATEGORÍA, no su nombre. */
    private function esMedicamento(Request $request): bool
    {
        return (bool) \App\Models\Material::with('category')
            ->find($request->input('material_id'))?->isMedication();
    }

    /**
     * Log a purchase / entry of material stock.
     */
    public function addStock(Request $request)
    {
        $validated = $request->validate([
            'material_id' => 'required|exists:materials,id',
            'branch_id' => 'required|exists:branches,id',
            'warehouse_id' => 'nullable|exists:warehouses,id',
            'quantity' => 'required|numeric',
            // LOTE Y CADUCIDAD SON OBLIGATORIOS EN MEDICAMENTOS.
            //
            // Eran opcionales para todo, también para los fármacos. Sin lote no hay
            // trazabilidad ante COFEPRIS —ni forma de atender un retiro de producto— y sin
            // caducidad el sistema no puede avisar de lo que está por vencer, que es medio
            // valor del módulo de inventario. Para gasas y guantes siguen siendo opcionales:
            // no todo insumo lleva lote.
            'lot_number' => [Rule::requiredIf(fn () => $this->esMedicamento($request)), 'nullable', 'string', 'max:100'],
            'expiry_date' => [Rule::requiredIf(fn () => $this->esMedicamento($request)), 'nullable', 'date'],
            'invoice_number' => 'nullable|string|max:100',
            'notes' => 'nullable|string',
            'entry_date' => 'required|date',
        ], [
            'lot_number.required' => 'Los medicamentos entran con número de lote: sin él no hay trazabilidad ante COFEPRIS.',
            'expiry_date.required' => 'Los medicamentos entran con fecha de caducidad.',
        ]);
        // Revisión 2026-11-25: la entrada va al almacén de una unidad en alcance.
        \App\Support\UnitScope::autorizar($validated['branch_id'], 'No puede registrar entradas en el almacén de otra unidad.');
        $this->almacenDeLaUnidad($validated['warehouse_id'] ?? null, (int) $validated['branch_id']);

        DB::beginTransaction();

        try {
            // Log the material entry
            $entry = MaterialEntry::create([
                'material_id' => $validated['material_id'],
                'branch_id' => $validated['branch_id'],
                'warehouse_id' => $validated['warehouse_id'] ?? null,
                'quantity' => $validated['quantity'],
                'lot_number' => $validated['lot_number'] ?? null,
                'expiry_date' => $validated['expiry_date'] ?? null,
                'invoice_number' => $validated['invoice_number'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'entry_date' => Carbon::parse($validated['entry_date']),
            ]);

            // Increment branch stock (supports positive or negative additions)
            $stock = MaterialStock::firstOrCreate([
                'material_id' => $validated['material_id'],
                'branch_id' => $validated['branch_id'],
            ], [
                'quantity' => 0.00,
            ]);

            $stock->quantity += (float) $validated['quantity'];
            $stock->save();

            // Existencia por lote/caducidad/almacén (si se especificó lote o caducidad).
            $this->applyLot(
                (int) $validated['material_id'], (int) $validated['branch_id'],
                $validated['warehouse_id'] ?? null, $validated['lot_number'] ?? null,
                $validated['expiry_date'] ?? null, (float) $validated['quantity'],
            );

            $material = Material::find($validated['material_id']);
            $branch = Branch::find($validated['branch_id']);

            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'INVENTORY_STOCK_ADD',
                'description' => "Entrada de stock: {$validated['quantity']} {$material->measure_unit} de {$material->name} a sucursal {$branch->name}",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            DB::commit();

            return redirect()->back()->with('success', 'Stock ingresado correctamente.');

        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()->withErrors(['error' => $this->falloInterno($e, 'registrar la entrada')]);
        }
    }

    /**
     * Transfer stock between branches.
     */
    public function transfer(Request $request)
    {
        $validated = $request->validate([
            'material_id' => 'required|exists:materials,id',
            'from_branch_id' => 'required|exists:branches,id',
            'to_branch_id' => 'required|exists:branches,id|different:from_branch_id',
            'quantity' => 'required|numeric|min:0.01',
            'notes' => 'nullable|string',
        ]);
        // Revisión 2026-11-25: se traspasa DESDE la unidad propia (mandar material a otra unidad
        // es legítimo; sacarlo del almacén de otra, no).
        \App\Support\UnitScope::autorizar($validated['from_branch_id'], 'No puede sacar material del almacén de otra unidad.');

        DB::beginTransaction();

        try {
            $material = Material::findOrFail($validated['material_id']);
            $fromBranch = Branch::findOrFail($validated['from_branch_id']);
            $toBranch = Branch::findOrFail($validated['to_branch_id']);
            $qty = (float) $validated['quantity'];

            // Decrement source stock
            $fromStock = MaterialStock::firstOrCreate([
                'material_id' => $material->id,
                'branch_id' => $fromBranch->id,
            ], [
                'quantity' => 0.00,
            ]);
            $fromStock->quantity -= $qty;
            $fromStock->save();

            // Increment destination stock
            $toStock = MaterialStock::firstOrCreate([
                'material_id' => $material->id,
                'branch_id' => $toBranch->id,
            ], [
                'quantity' => 0.00,
            ]);
            $toStock->quantity += $qty;
            $toStock->save();

            // Lotes: el traspaso CONSERVA lote y caducidad (FEFO en el origen).
            // Antes los traspasos no tocaban material_lots: las piezas cambiaban
            // de unidad en material_stock mientras el lote seguía contado en la
            // unidad de origen, y la caducidad se vigilaba donde ya no estaban.
            app(\App\Services\MaterialLotService::class)
                ->transferFefo((int) $material->id, (int) $fromBranch->id, (int) $toBranch->id, $qty);

            // Log entries (one outbound negative, one inbound positive)
            MaterialEntry::create([
                'material_id' => $material->id,
                'branch_id' => $fromBranch->id,
                'quantity' => -$qty,
                'invoice_number' => 'TRANSFER',
                'notes' => "Transferencia saliente hacia {$toBranch->name}. " . ($validated['notes'] ?? ''),
                'entry_date' => Carbon::now(),
            ]);

            MaterialEntry::create([
                'material_id' => $material->id,
                'branch_id' => $toBranch->id,
                'quantity' => $qty,
                'invoice_number' => 'TRANSFER',
                'notes' => "Transferencia entrante desde {$fromBranch->name}. " . ($validated['notes'] ?? ''),
                'entry_date' => Carbon::now(),
            ]);

            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'INVENTORY_TRANSFER',
                'description' => "Traspaso de inventario: {$qty} {$material->measure_unit} de {$material->name} transferidos de {$fromBranch->name} a {$toBranch->name}",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            DB::commit();

            return redirect()->back()->with('success', 'Traspaso de inventario completado con éxito.');

        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()->withErrors(['error' => $this->falloInterno($e, 'hacer el traspaso')]);
        }
    }

    // ─────────────────────────── Inventario avanzado ───────────────────────────

    /** Alta/edición de proveedor. */
    public function storeSupplier(Request $request)
    {
        $validated = $request->validate([
            'id' => 'nullable|exists:suppliers,id',
            'name' => 'required|string|max:255',
            'contact_name' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:50',
            'email' => 'nullable|email|max:255',
            'rfc' => 'nullable|string|max:13',
            'address' => 'nullable|string|max:255',
            'notes' => 'nullable|string',
            'active' => 'boolean',
        ]);

        // Revisión 2026-11-25: con `id` esto EDITA un proveedor existente (su correo es a donde
        // salen las órdenes de compra). Dar de alta no es editar: pide la capacidad de editar.
        abort_if(! empty($validated['id']) && ! \App\Support\ViewAccess::allowsCap($request->user(), 'menu.inventarios', 'editar'),
            403, 'Su puesto da de alta proveedores, pero no modifica los existentes.');

        $supplier = Supplier::updateOrCreate(
            ['id' => $validated['id'] ?? null],
            collect($validated)->except('id')->all(),
        );

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'INVENTORY_SUPPLIER_SAVE',
            'description' => "Proveedor guardado: {$supplier->name}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Proveedor guardado.');
    }

    /** Alta de almacén dentro de una sucursal. */
    public function storeWarehouse(Request $request)
    {
        $validated = $request->validate([
            'branch_id' => 'required|exists:branches,id',
            'name' => 'required|string|max:255',
            'type' => 'required|in:general,ceye,quirofano',
            'active' => 'boolean',
        ]);
        \App\Support\UnitScope::autorizar($validated['branch_id'], 'No puede crear almacenes en otra unidad.');

        Warehouse::firstOrCreate(
            ['branch_id' => $validated['branch_id'], 'name' => $validated['name']],
            ['type' => $validated['type'], 'active' => $validated['active'] ?? true],
        );

        return redirect()->back()->with('success', 'Almacén creado.');
    }

    /** Crea una orden de compra (estado borrador) con sus renglones. */
    public function storePurchaseOrder(Request $request)
    {
        $validated = $request->validate([
            'supplier_id' => 'nullable|exists:suppliers,id',
            'branch_id' => 'required|exists:branches,id',
            'order_date' => 'nullable|date',
            'expected_date' => 'nullable|date',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.material_id' => 'required|exists:materials,id',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.unit_cost' => 'nullable|numeric|min:0',
            // La recepción de la OC YA sabía leer lote y caducidad; lo que faltaba
            // era capturarlos. La rama estaba muerta por falta de formulario.
            'items.*.lot_number' => 'nullable|string|max:100',
            'items.*.expiry_date' => 'nullable|date',
        ]);
        \App\Support\UnitScope::autorizar($validated['branch_id'], 'No puede levantar órdenes de compra para otra unidad.');

        $po = DB::transaction(function () use ($validated, $request) {
            $folio = 'OC-' . str_pad((string) (PurchaseOrder::max('id') + 1), 5, '0', STR_PAD_LEFT);
            $total = collect($validated['items'])->sum(fn ($i) => (float) $i['quantity'] * (float) ($i['unit_cost'] ?? 0));

            $po = PurchaseOrder::create([
                'folio' => $folio,
                'supplier_id' => $validated['supplier_id'] ?? null,
                'branch_id' => $validated['branch_id'],
                'status' => 'borrador',
                'order_date' => $validated['order_date'] ?? Carbon::now()->toDateString(),
                'expected_date' => $validated['expected_date'] ?? null,
                'total' => $total,
                'notes' => $validated['notes'] ?? null,
                'created_by' => Auth::id(),
            ]);

            foreach ($validated['items'] as $it) {
                $po->items()->create([
                    'material_id' => $it['material_id'],
                    'quantity' => $it['quantity'],
                    'unit_cost' => $it['unit_cost'] ?? 0,
                    'lot_number' => $it['lot_number'] ?? null,
                    'expiry_date' => $it['expiry_date'] ?? null,
                ]);
            }

            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'PURCHASE_ORDER_CREATE',
                'description' => "Orden de compra {$po->folio} creada (" . count($validated['items']) . ' renglones)',
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return $po;
        });

        return redirect()->back()->with('success', "Orden de compra {$po->folio} creada.");
    }

    /**
     * Cambia el estado de la OC siguiendo el circuito del documento:
     *
     *   borrador → por autorizar → autorizada → enviada → recibida
     *
     * Las transiciones se validan contra `PurchaseOrder::TRANSITIONS`. Antes
     * cualquier estado podía saltar a cualquier otro, así que «autorizada» era
     * decorativa: bastaba con marcar «enviada» y el control desaparecía.
     *
     * Al pasar a "recibida", genera entradas de stock.
     */
    public function updatePurchaseOrderStatus(Request $request, int $id)
    {
        $validated = $request->validate([
            'status' => 'required|in:' . implode(',', PurchaseOrder::STATUSES),
        ]);

        $po = PurchaseOrder::with(['items', 'quotes'])->findOrFail($id);
        // Revisión 2026-11-25: autorizar o RECIBIR (meter existencia) la orden de otra unidad, no.
        \App\Support\UnitScope::autorizar($po->branch_id);

        if ($po->status === 'recibida') {
            return redirect()->back()->withErrors(['error' => 'La orden ya fue recibida.']);
        }

        if (! $po->puedePasarA($validated['status'])) {
            $etiqueta = PurchaseOrder::LABELS[$po->status] ?? $po->status;
            $destino = PurchaseOrder::LABELS[$validated['status']] ?? $validated['status'];

            return redirect()->back()->withErrors([
                'error' => "La orden {$po->folio} está en «{$etiqueta}» y no puede pasar a «{$destino}».",
            ]);
        }

        // COTIZACIÓN PREVIA, tal como lo pide el documento: no se manda a
        // autorizar un gasto sin un precio de proveedor a la vista. Autorizar sin
        // cotización es firmar en blanco.
        if ($validated['status'] === 'por_autorizar' && $po->quotes->isEmpty()) {
            return redirect()->back()->withErrors([
                'error' => "La orden {$po->folio} necesita al menos una cotización antes de mandarse a autorizar.",
            ]);
        }

        DB::transaction(function () use ($po, $validated, $request) {
            if ($validated['status'] === 'autorizada') {
                $po->authorized_by = Auth::id();
                $po->authorized_at = Carbon::now();
            }

            if ($validated['status'] === 'recibida') {
                foreach ($po->items as $item) {
                    $qty = (float) $item->quantity;

                    MaterialStock::firstOrCreate(
                        ['material_id' => $item->material_id, 'branch_id' => $po->branch_id],
                        ['quantity' => 0],
                    )->increment('quantity', $qty);

                    MaterialEntry::create([
                        'material_id' => $item->material_id,
                        'branch_id' => $po->branch_id,
                        'quantity' => $qty,
                        'lot_number' => $item->lot_number,
                        'expiry_date' => $item->expiry_date,
                        'invoice_number' => $po->folio,
                        'notes' => "Recepción de orden de compra {$po->folio}",
                        'entry_date' => Carbon::now(),
                    ]);

                    $this->applyLot((int) $item->material_id, (int) $po->branch_id, null,
                        $item->lot_number, $item->expiry_date?->toDateString(), $qty);

                    $item->update(['received_quantity' => $qty]);
                }
                $po->received_at = Carbon::now();
                $po->received_by = Auth::id();
            }

            $po->status = $validated['status'];
            $po->save();

            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'PURCHASE_ORDER_STATUS',
                'description' => "Orden de compra {$po->folio} → {$po->status}",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        $etiqueta = PurchaseOrder::LABELS[$po->status] ?? $po->status;

        return redirect()->back()->with('success', "Orden de compra {$po->folio}: {$etiqueta}.");
    }

    /**
     * Genera las órdenes de compra que faltan por MÍNIMO DE EXISTENCIAS.
     *
     * El botón manual del mismo motor que corre solo tras cada consumo y en el
     * comando programado. Existe porque almacén necesita poder disparar la
     * revisión cuando acaba de capturar entradas, sin esperar al siguiente
     * procedimiento.
     */
    public function generatePurchaseOrders(Request $request)
    {
        $branchId = $request->user()->scopedBranch($request->input('branch_id'));

        $ordenes = app(\App\Services\PurchaseOrderAutomationService::class)
            ->generateForLowStock($branchId, Auth::id());

        if ($ordenes->isEmpty()) {
            return redirect()->back()->with('success', 'No hay productos por debajo de su mínimo sin orden abierta.');
        }

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'PURCHASE_ORDER_AUTO',
            'description' => 'Reposición automática: ' . $ordenes->count() . ' orden(es) en borrador ('
                . $ordenes->pluck('folio')->implode(', ') . ')',
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success',
            $ordenes->count() . ' orden(es) de compra generadas en borrador por mínimo de existencias.');
    }

    /**
     * Carga una COTIZACIÓN del proveedor sobre la orden.
     *
     * Es el requisito para mandarla a autorizar. El archivo (PDF o imagen) es
     * opcional: llega cotización por teléfono, y perder el precio por no tener
     * el papel es peor que registrarlo sin adjunto.
     */
    public function storeQuote(Request $request, int $id)
    {
        $po = PurchaseOrder::findOrFail($id);
        \App\Support\UnitScope::autorizar($po->branch_id);

        $validated = $request->validate([
            'supplier_id' => 'nullable|exists:suppliers,id',
            'folio' => 'nullable|string|max:60',
            'quote_date' => 'nullable|date',
            'valid_until' => 'nullable|date',
            'amount' => 'required|numeric|min:0',
            'notes' => 'nullable|string',
            'file' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:8192',
        ]);

        $quote = \App\Models\PurchaseQuote::create([
            'purchase_order_id' => $po->id,
            'supplier_id' => $validated['supplier_id'] ?? $po->supplier_id,
            'folio' => $validated['folio'] ?? null,
            'quote_date' => $validated['quote_date'] ?? Carbon::today()->toDateString(),
            'valid_until' => $validated['valid_until'] ?? null,
            'amount' => $validated['amount'],
            'notes' => $validated['notes'] ?? null,
            'file_path' => $request->hasFile('file')
                ? $request->file('file')->store('purchase-quotes', $this->uploadsDisk())
                : null,
            'created_by' => Auth::id(),
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'PURCHASE_QUOTE_ADD',
            'description' => "Cotización de \${$quote->amount} cargada en la orden {$po->folio}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', "Cotización cargada en la orden {$po->folio}.");
    }

    /**
     * Envía al proveedor una orden YA AUTORIZADA, desde el correo de salida del
     * almacén (`Setting('correo_almacen')` — nunca cableado).
     *
     * El estado cambia aunque el correo falle, y el fallo se guarda en la orden:
     * lo contrario dejaría a almacén sin saber si el proveedor tiene el pedido.
     * Lo que NO pasa es enviar sin autorizar: eso lo bloquea la transición.
     */
    public function sendPurchaseOrder(Request $request, int $id)
    {
        $po = PurchaseOrder::with(['supplier', 'items.material'])->findOrFail($id);
        \App\Support\UnitScope::autorizar($po->branch_id);

        if (! $po->puedePasarA('enviada')) {
            $etiqueta = PurchaseOrder::LABELS[$po->status] ?? $po->status;

            return redirect()->back()->withErrors([
                'error' => "La orden {$po->folio} está en «{$etiqueta}»: solo se envía una orden autorizada.",
            ]);
        }

        // Revisión 2026-11-25 (I1): la orden sale SOLO al correo registrado del proveedor. Antes se
        // aceptaba cualquier destino en la petición (la pantalla nunca lo manda), y con él una orden
        // con precios pactados salía del correo del almacén a quien fuera. Cambiar el correo es
        // editar al proveedor, en Proveedores, con su permiso y su bitácora.
        $destino = $po->supplier?->email;
        if (! $destino) {
            return redirect()->back()->withErrors([
                'error' => "El proveedor de la orden {$po->folio} no tiene correo registrado. Captúrelo en Proveedores.",
            ]);
        }

        $error = null;
        try {
            \Illuminate\Support\Facades\Mail::to($destino)->send(new \App\Mail\PurchaseOrderMail($po));
        } catch (\Throwable $e) {
            // I3: el mensaje del transporte de correo (host, puerto, respuesta del servidor) no va a
            // la pantalla ni a la orden; se queda en la bitácora del sistema.
            report($e);
            $error = 'el servidor de correo no aceptó el envío (detalle en el registro del sistema)';
        }

        $po->update([
            'status' => 'enviada',
            'sent_by' => Auth::id(),
            'sent_at' => Carbon::now(),
            'sent_to' => $destino,
            'sent_from' => PurchaseOrder::correoDeSalida(),
            'send_error' => $error,
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'PURCHASE_ORDER_SEND',
            'description' => "Orden {$po->folio} enviada a {$destino} desde {$po->sent_from}"
                . ($error ? " (FALLO DE ENVÍO: {$error})" : ''),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return $error
            ? redirect()->back()->withErrors(['error' => "La orden {$po->folio} quedó marcada como enviada, pero el correo falló: {$error}"])
            : redirect()->back()->with('success', "Orden {$po->folio} enviada a {$destino}.");
    }

    /**
     * Carga una FACTURA DE PROVEEDOR, ligada a su orden, para programar el pago.
     *
     * `updateOrCreate` por (proveedor, número de factura): capturar dos veces la
     * misma factura es la puerta por la que se paga dos veces lo mismo, y la
     * columna única lo impediría con un error de base de datos ilegible.
     */
    public function storeSupplierInvoice(Request $request)
    {
        $validated = $request->validate([
            'supplier_id' => 'required|exists:suppliers,id',
            'purchase_order_id' => 'nullable|exists:purchase_orders,id',
            'invoice_number' => 'required|string|max:60',
            'invoice_date' => 'required|date',
            'due_date' => 'nullable|date',
            'amount' => 'required|numeric|min:0',
            'notes' => 'nullable|string',
            'file' => 'nullable|file|mimes:pdf,xml,jpg,jpeg,png|max:8192',
        ]);
        if (! empty($validated['purchase_order_id'])) {
            \App\Support\UnitScope::autorizar(PurchaseOrder::whereKey($validated['purchase_order_id'])->value('branch_id'));
        }

        // Revisión 2026-11-25: «registrar otra vez» la misma factura (mismo proveedor y número)
        // la ACTUALIZA. Sobre una factura ya PAGADA eso reescribía importe y archivo de lo que
        // administración ya pagó. Pagada, no se toca.
        $previa = \App\Models\SupplierInvoice::where('supplier_id', $validated['supplier_id'])
            ->where('invoice_number', $validated['invoice_number'])->first();
        if ($previa && $previa->status === 'pagada') {
            return redirect()->back()->withErrors([
                'invoice_number' => "La factura {$previa->invoice_number} de ese proveedor ya está pagada: no se modifica.",
            ]);
        }

        $factura = \App\Models\SupplierInvoice::updateOrCreate(
            [
                'supplier_id' => $validated['supplier_id'],
                'invoice_number' => $validated['invoice_number'],
            ],
            [
                'purchase_order_id' => $validated['purchase_order_id'] ?? null,
                'invoice_date' => $validated['invoice_date'],
                'due_date' => $validated['due_date'] ?? null,
                'amount' => $validated['amount'],
                'notes' => $validated['notes'] ?? null,
                'created_by' => Auth::id(),
            ] + ($request->hasFile('file')
                ? ['file_path' => $request->file('file')->store('supplier-invoices', $this->uploadsDisk())]
                : []),
        );

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'SUPPLIER_INVOICE_SAVE',
            'description' => "Factura de proveedor {$factura->invoice_number} por \${$factura->amount} registrada",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', "Factura {$factura->invoice_number} registrada como pendiente de pago.");
    }

    /** Marca pagada una factura de proveedor. Pagar dos veces no suma dos pagos. */
    public function paySupplierInvoice(Request $request, int $id)
    {
        $factura = \App\Models\SupplierInvoice::findOrFail($id);
        \App\Support\UnitScope::autorizar(PurchaseOrder::whereKey($factura->purchase_order_id)->value('branch_id'));

        if ($factura->status === 'pagada') {
            return redirect()->back()->withErrors(['error' => "La factura {$factura->invoice_number} ya estaba pagada."]);
        }

        $validated = $request->validate([
            'payment_reference' => 'nullable|string|max:100',
            'paid_at' => 'nullable|date',
        ]);

        $factura->update([
            'status' => 'pagada',
            'paid_at' => isset($validated['paid_at']) ? Carbon::parse($validated['paid_at']) : Carbon::now(),
            'paid_by' => Auth::id(),
            'payment_reference' => $validated['payment_reference'] ?? null,
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'SUPPLIER_INVOICE_PAID',
            'description' => "Factura de proveedor {$factura->invoice_number} marcada como PAGADA",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', "Factura {$factura->invoice_number} marcada como pagada.");
    }

    /**
     * Configuración del módulo desde la propia pantalla: factor de venta por
     * omisión, correo de salida del almacén y reposición automática.
     *
     * Vive aquí y no en Configuración general a propósito: es la mesa donde
     * trabaja almacén. Y va por SETTINGS, nunca por constantes — el correo
     * `almacen@hospital-demo.test` quemado en el código es exactamente el
     * hallazgo de auditoría que costó un clon hermano.
     */
    public function updateConfig(Request $request)
    {
        $validated = $request->validate([
            'precio_venta_factor' => 'required|numeric|min:0.001|max:999',
            'correo_almacen' => 'nullable|email|max:255',
            'oc_automatica_enabled' => 'required|boolean',
            'oc_factor_reposicion' => 'required|numeric|min:1|max:99',
        ]);

        Setting::set('precio_venta_factor', (float) $validated['precio_venta_factor']);
        Setting::set('correo_almacen', $validated['correo_almacen'] ?? '');
        Setting::set('oc_automatica_enabled', (bool) $validated['oc_automatica_enabled']);
        Setting::set('oc_factor_reposicion', (float) $validated['oc_factor_reposicion']);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'INVENTORY_CONFIG_SAVE',
            'description' => 'Configuración de inventario: factor de venta '
                . $validated['precio_venta_factor'] . ', correo de almacén '
                . ($validated['correo_almacen'] ?: '(sin definir)')
                . ', reposición automática ' . ($validated['oc_automatica_enabled'] ? 'ON' : 'OFF'),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Configuración de inventario guardada.');
    }
}
