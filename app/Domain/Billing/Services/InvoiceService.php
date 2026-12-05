<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Exceptions\BillingException;
use App\Enums\PaymentMethod;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Emisor;
use App\Models\IncomeEntry;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentCategory;
use App\Models\Study;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Orquesta la facturación CFDI. Reglas:
 *  - Todo PUE; solo se factura lo ya pagado (verdad del cobro = `payments`, nunca flags).
 *  - Totales/IVA recalculados server-side; jamás del cliente.
 *  - F2 · IVA POR RENGLÓN: la tasa sale de `payment_categories.iva_rate` (NULL = 16 %, cobros
 *    anteriores). Tasa 0 (medicamentos) va como IVA «Tasa 0.000000», NO como exento.
 *    TODO(contador): claves SAT de producto propias para medicamentos/insumos; hoy los cargos
 *    de la cuenta desglosada heredan la clave del servicio (o la default del emisor).
 *  - Factura timbrada = inmutable; cancelar = flujo CFDI.
 */
class InvoiceService
{
    public function __construct(private FacturapiClient $facturapi) {}

    private function disk(): string
    {
        return (string) config('filesystems.uploads_disk', 'local');
    }

    /** Asegura que el cliente exista en Facturapi; cachea su id en el modelo. */
    public function resolveCustomer(Client $client, Emisor $emisor): string
    {
        if ($client->facturapi_customer_id) {
            return $client->facturapi_customer_id;
        }

        $created = $this->facturapi->createCustomer([
            'legal_name' => $client->legal_name,
            'tax_id' => $client->tax_id,
            'tax_system' => $client->tax_system,
            'email' => $client->email,
            'address' => ['zip' => $client->zip],
        ], $this->secretKey($emisor));

        $client->forceFill(['facturapi_customer_id' => $created['id']])->save();

        return $created['id'];
    }

    /**
     * Construye los conceptos del CFDI a partir de categorías de pago (study_type + amount s/IVA).
     * Devuelve [items, subtotal, tax, total] con IVA 16% server-side.
     *
     * @param  Collection<int,PaymentCategory>  $categories
     * @return array{items:array,subtotal:float,tax:float,total:float}
     */
    private function buildItemsFromCategories(Collection $categories, Emisor $emisor): array
    {
        $items = [];
        $subtotal = 0.0;

        foreach ($categories as $cat) {
            // F2 · Un renglón de la cuenta en $0 (el servicio de una cuenta desglosada) no es
            // concepto del CFDI. Los cobros anteriores (kind NULL) se facturan como siempre.
            if ($cat->kind !== null && (float) $cat->amount <= 0) {
                continue;
            }
            $studyType = $cat->studyType;
            $unitPrice = (float) $cat->amount; // s/IVA, ya con descuento prorrateado
            $subtotal += $unitPrice;

            $items[] = [
                'quantity' => 1,
                'product' => [
                    'description' => $cat->description ?: ($studyType?->name ?? 'Servicio'),
                    'product_key' => $studyType?->sat_product_key ?: $emisor->default_sat_product_key,
                    'unit_key' => $emisor->default_sat_unit_key,
                    'price' => round($unitPrice, 2),
                    'tax_included' => false,
                    'taxes' => [['type' => 'IVA', 'rate' => $cat->ivaRate()]],
                ],
                'study_type_id' => $cat->study_type_id,
            ];
        }

        $subtotal = round($subtotal, 2);

        return ['items' => $items, 'subtotal' => $subtotal, ...$this->impuestos($items, $subtotal)];
    }

    /**
     * FLUJO A — Factura normal. El cobro ya existe (PUE). Solo mes en curso.
     *
     * `$emisor`: con qué RFC del grupo se timbra. Null = la empresa madre (default).
     */
    public function createNormalInvoice(Payment $payment, Client $client, User $user, ?Emisor $emisor = null): Invoice
    {
        $emisor = $emisor ?: $this->defaultEmisor();

        // Regla: solo se factura el mes en curso (la fecha del CFDI = hoy, no se retrocede).
        if (! Carbon::parse($payment->created_at)->isSameMonth(Carbon::now())) {
            throw new BillingException('Solo se puede facturar un cobro del mes en curso.', 422);
        }

        $payment->loadMissing('categories.studyType', 'studies');
        if ($payment->categories->isEmpty()) {
            throw new BillingException('El cobro no tiene conceptos para facturar.', 422);
        }

        $built = $this->buildItemsFromCategories($payment->categories, $emisor);

        // 🔴 REGLA FISCAL DE LOS PUNTOS (P2): el canje es un DESCUENTO, no un pago.
        // Bloquea el timbrado si el cobro se pagó íntegro con puntos y, si no, reparte
        // el descuento entre los conceptos ANTES de impuestos.
        $built = $this->aplicarDescuentoPorPuntos($payment, $built);

        $studyIds = $payment->studies->pluck('id')->all();

        $invoice = new Invoice([
            'type' => Invoice::TYPE_NORMAL,
            'emisor_id' => $emisor->id,
            'client_id' => $client->id,
            'branch_id' => $payment->branch_id,
            'status' => Invoice::STATUS_DRAFT,
            'subtotal' => $built['subtotal'],
            'tax' => $built['tax'],
            'total' => $built['total'],
            'payment_form' => $this->formaPagoSat($payment),
            'payment_method' => 'PUE',
            'cfdi_use' => $client->default_cfdi_use ?: $emisor->default_cfdi_use,
            'created_by' => $user->id,
        ]);

        return $this->stampAndPersist($invoice, $client, $emisor, $built['items'], $studyIds, [$payment->id], $user);
    }

    /**
     * FLUJO C — Factura GLOBAL de Público en General (CFDI 4.0 + Información Global). Consolida
     * cobros YA pagados de público general que no pidieron factura. Un renglón por concepto, con
     * el paciente en la descripción (trazabilidad). Candado: no re-factura cobros ya timbrados.
     *
     * @param  int[]  $paymentIds
     */
    public function createGlobal(array $paymentIds, Carbon $date, User $user, ?Emisor $emisor = null): Invoice
    {
        $emisor = $emisor ?: $this->defaultEmisor();
        $client = $this->publicoGeneralClient($emisor);

        $payments = Payment::with(['categories.studyType', 'studies.patient'])
            ->whereIn('id', $paymentIds)
            ->whereDoesntHave('invoices', fn ($q) => $q->where('status', Invoice::STATUS_STAMPED))
            ->get();
        if ($payments->isEmpty()) {
            throw new BillingException('No hay cobros válidos sin factura en la selección.', 422);
        }

        $items = [];
        $studyIds = [];
        $subtotal = 0.0;
        foreach ($payments as $payment) {
            $patient = optional($payment->studies->first())->patient;
            $pacName = $patient?->full_name ?? '';
            $studyId = optional($payment->studies->first())->id;

            // Los conceptos de ESTE cobro, aparte: el canje de puntos es de un cobro, no
            // de la factura, y su descuento tiene que repartirse solo entre los suyos.
            $delCobro = [];
            foreach ($payment->categories as $cat) {
                $price = (float) $cat->amount;
                if ($price <= 0) {
                    continue;
                }
                $sn = $cat->description ?: ($cat->studyType?->name ?? 'Servicio');
                $delCobro[] = [
                    'quantity' => 1,
                    'product' => [
                        'description' => ($pacName !== '' ? $pacName.' - ' : '').$sn,
                        'product_key' => $cat->studyType?->sat_product_key ?: $emisor->default_sat_product_key,
                        'unit_key' => $emisor->default_sat_unit_key,
                        'price' => round($price, 2),
                        'tax_included' => false,
                        'taxes' => [['type' => 'IVA', 'rate' => $cat->ivaRate()]],
                    ],
                    'study_type_id' => $cat->study_type_id,
                ];
                $studyIds[] = $studyId;
            }

            // 🔴 LA MISMA REGLA FISCAL QUE LA FACTURA NORMAL. La global consolida cobros
            // de PÚBLICO EN GENERAL, que es exactamente la población del programa de
            // puntos: sin esto, el canje se declaraba al SAT como si hubiera entrado
            // dinero — y por la vía más transitada, la del cliente que no pidió factura.
            $subtotal += $this->descontarPuntosEnGlobal($payment, $delCobro);

            $items = array_merge($items, $delCobro);
        }
        if (! count($items)) {
            throw new BillingException('Los cobros seleccionados no tienen conceptos facturables.', 422);
        }

        $subtotal = round($subtotal, 2);
        $impuestos = $this->impuestos($items, $subtotal);
        $invoice = new Invoice([
            'type' => Invoice::TYPE_GLOBAL,
            'emisor_id' => $emisor->id,
            'client_id' => $client->id,
            'branch_id' => $user->branch_id,
            'status' => Invoice::STATUS_DRAFT,
            'subtotal' => $subtotal,
            'tax' => $impuestos['tax'],
            'total' => $impuestos['total'],
            'payment_form' => '01',   // efectivo (convención de la factura global)
            'payment_method' => 'PUE',
            'cfdi_use' => 'S01',      // Sin efectos fiscales (público en general)
            'period_start' => $date->copy()->startOfDay(),
            'period_end' => $date->copy()->startOfDay(),
            'created_by' => $user->id,
        ]);

        // Nodo Información Global: Periodicidad Diaria + mes + año del corte.
        $global = ['periodicity' => 'day', 'months' => $date->format('m'), 'year' => (int) $date->format('Y')];

        return $this->stampAndPersist($invoice, $client, $emisor, $items, $studyIds, $payments->pluck('id')->all(), $user, ['global' => $global]);
    }

    /** Cliente receptor "Público en General" (RFC genérico XAXX010101000). Siempre debe existir. */
    public function publicoGeneralClient(?Emisor $emisor = null): Client
    {
        $emisor = $emisor ?: $this->defaultEmisor();

        return Client::firstOrCreate(
            ['tax_id' => 'XAXX010101000', 'legal_name' => 'PUBLICO EN GENERAL'],
            ['tax_system' => '616', 'zip' => $emisor->codigo_postal ?? '', 'default_cfdi_use' => 'S01'],
        );
    }

    /**
     * FLUJO B — Factura concentradora (dependencia). Los estudios NO estaban pagados; al facturar se
     * generan sus pagos (verdad del cobro) y se timbra una sola factura PUE. Cualquier periodo.
     *
     * @param  int[]  $studyIds
     */
    public function createConcentradora(
        int $payerId,
        array $studyIds,
        Client $client,
        string $paymentMethod,
        User $user,
        ?string $notes = null,
        ?Emisor $emisor = null,
    ): Invoice {
        $emisor = $emisor ?: $this->defaultEmisor();

        // FASE 1 — COBRO. La dependencia ya pagó: registramos el pago y la factura en
        // borrador con sus conceptos. Esta transacción commitea SIEMPRE, independiente del
        // timbrado: la verdad del cobro (payments) no puede perderse porque Facturapi falle.
        $ctx = DB::transaction(function () use ($payerId, $studyIds, $client, $paymentMethod, $user, $notes, $emisor) {
            // 1. Validar estudios: de la dependencia, no pagados.
            $studies = Study::whereIn('id', $studyIds)->where('payer_id', $payerId)->with('costs')->get();
            if ($studies->count() !== count($studyIds)) {
                throw new BillingException('Algún estudio no pertenece a la dependencia seleccionada.', 422);
            }
            foreach ($studies as $study) {
                if ($study->isPaid()) {
                    throw new BillingException("El estudio #{$study->id} ya tiene pago registrado.", 422);
                }
            }

            // 2. Recalcular server-side desde la CUENTA de cada estudio (F2: StudyAccountService,
            //    paquete = study_costs de siempre), s/IVA y con su tasa. Sin descuento (precio convenido).
            $account = app(\App\Services\StudyAccountService::class);
            $subtotal = 0.0;
            $costLines = collect();
            foreach ($studies as $study) {
                foreach ($account->lines($study) as $line) {
                    $subtotal += (float) $line['amount'];
                    $costLines->push($line);
                }
            }
            if ($subtotal <= 0) {
                throw new BillingException('El subtotal de los estudios seleccionados es $0.00.', 422);
            }
            $totales = \App\Support\Iva::totales($account->basesByRate($costLines));
            $tax = $totales['tax'];
            $total = $totales['total'];
            $branchId = $user->branch_id ?? $studies->first()->branch_id;

            // 3. Generar el PAGO (la dependencia ya pagó) — VERDAD DEL COBRO, no flag.
            $payment = Payment::create([
                'branch_id' => $branchId,
                'collected_by' => $user->id,
                'payment_method' => $paymentMethod,
                'subtotal' => round($subtotal, 2),
                'tax' => $tax,
                'discount_amount' => 0,
                'discount_type' => 'pesos',
                'total' => $total,
                'receipt_folio' => app(ReceiptFolioService::class)->next(),
                'notes' => $notes ?? 'Factura concentradora dependencia #'.$payerId,
                'tax_breakdown' => $totales['breakdown'],
            ]);
            $payment->studies()->attach($studyIds);

            foreach ($costLines as $line) {
                PaymentCategory::create([
                    'payment_id' => $payment->id,
                    'study_type_id' => $line['study_type_id'],
                    'amount' => round($line['amount'], 2),
                    'study_id' => $line['study_id'],
                    'kind' => $line['kind'],
                    'study_charge_id' => $line['study_charge_id'],
                    'description' => mb_substr($line['description'], 0, 255),
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'iva_rate' => $line['iva_rate'],
                    'tax' => round($line['amount'] * $line['iva_rate'], 2),
                ]);
            }

            IncomeEntry::create([
                'payment_id' => $payment->id,
                'branch_id' => $branchId,
                'user_id' => $user->id,
                'amount' => $total,
                'concept' => 'Factura concentradora dependencia #'.$payerId.' - estudios #'.implode(', #', $studyIds),
                'type' => 3,
                'entry_date' => Carbon::now(),
            ]);

            // 4. Construir conceptos desde las categorías recién creadas y guardar la factura
            //    en borrador con sus snapshots (estudios/conceptos/pago ligados).
            $payment->load('categories.studyType');
            $built = $this->buildItemsFromCategories($payment->categories, $emisor);

            $period = $studies->pluck('study_date')->filter()->sort();

            $invoice = new Invoice([
                'type' => Invoice::TYPE_CONCENTRADORA,
                'emisor_id' => $emisor->id,
                'client_id' => $client->id,
                'payer_id' => $payerId,
                'branch_id' => $branchId,
                'status' => Invoice::STATUS_DRAFT,
                'subtotal' => $built['subtotal'],
                'tax' => $built['tax'],
                'total' => $built['total'],
                'payment_form' => PaymentMethod::tryFrom($paymentMethod)?->satFormaPago() ?? '99',
                'payment_method' => 'PUE',
                'cfdi_use' => $client->default_cfdi_use ?: $emisor->default_cfdi_use,
                'period_start' => $period->first() ? Carbon::parse($period->first()) : null,
                'period_end' => $period->last() ? Carbon::parse($period->last()) : null,
                'created_by' => $user->id,
            ]);
            $invoice->save();
            $this->syncRelations($invoice, $built['items'], $studyIds, [$payment->id]);

            return ['invoice_id' => $invoice->id, 'items' => $built['items'], 'study_ids' => $studyIds];
        });

        // FASE 2 — TIMBRADO (best-effort). Si Facturapi no está configurado o falla, la
        // factura queda en estado 'error' con el detalle, PERO el cobro ya quedó firme: los
        // estudios aparecen pagados. Luego se puede retimbrar cuando exista la llave.
        $invoice = Invoice::findOrFail($ctx['invoice_id']);
        $this->tryStampConcentradora($invoice, $client, $emisor, $ctx['items'], $ctx['study_ids'], $user);

        return $invoice->refresh();
    }

    /**
     * Timbra una concentradora ya persistida (cobro firme). NO lanza si falla: deja la
     * factura en 'error' con el detalle para reintentar. Las relaciones ya se ligaron en la fase 1.
     */
    private function tryStampConcentradora(Invoice $invoice, Client $client, Emisor $emisor, array $items, array $studyIds, User $user): void
    {
        try {
            $customerId = $this->resolveCustomer($client, $emisor);

            $cfdiItems = array_map(function ($it) {
                unset($it['study_type_id']);

                return $it;
            }, $items);

            $payload = [
                'customer' => $customerId,
                'use' => $invoice->cfdi_use,
                'payment_form' => $invoice->payment_form,
                'payment_method' => 'PUE',
                'items' => $cfdiItems,
            ];
            if ($invoice->series) {
                $payload['series'] = $invoice->series;
            }

            $stamped = $this->facturapi->createInvoice($payload, $this->secretKey($emisor));
        } catch (BillingException $e) {
            // El cobro ya está firme (fase 1). Solo marcamos el timbrado pendiente/fallido.
            $invoice->update([
                'status' => Invoice::STATUS_ERROR,
                'last_error' => 'Cobro registrado. Timbrado CFDI pendiente: '.$e->getMessage(),
            ]);

            return;
        }

        $invoice->fill([
            'status' => Invoice::STATUS_STAMPED,
            'facturapi_invoice_id' => $stamped['id'] ?? null,
            'uuid' => $stamped['uuid'] ?? null,
            'folio' => $stamped['folio_number'] ?? null,
            'total' => $stamped['total'] ?? $invoice->total,
            'stamped_at' => Carbon::now(),
            'last_error' => null,
        ])->save();

        $this->storeArtifacts($invoice, $emisor);

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'CFDI_STAMP',
            'study_id' => $studyIds[0] ?? null,
            'description' => "CFDI {$invoice->type} timbrado #{$invoice->id} (UUID {$invoice->uuid}) por $".number_format((float) $invoice->total, 2),
        ]);
    }

    /**
     * Timbra en Facturapi y persiste invoice + conceptos (snapshots) + pagos + XML/PDF.
     *
     * @param  array  $items  conceptos con clave extra 'study_type_id' (se quita antes de enviar)
     * @param  int[]  $studyIds
     * @param  int[]  $paymentIds
     */
    private function stampAndPersist(
        Invoice $invoice,
        Client $client,
        Emisor $emisor,
        array $items,
        array $studyIds,
        array $paymentIds,
        User $user,
        array $extra = [],
    ): Invoice {
        $customerId = $this->resolveCustomer($client, $emisor);

        // Quitar el study_type_id antes de enviar a Facturapi (no es parte del payload CFDI).
        $cfdiItems = array_map(function ($it) {
            unset($it['study_type_id']);

            return $it;
        }, $items);

        $payload = [
            'customer' => $customerId,
            'use' => $invoice->cfdi_use,
            'payment_form' => $invoice->payment_form,
            'payment_method' => 'PUE',
            'items' => $cfdiItems,
        ];
        if ($invoice->series) {
            $payload['series'] = $invoice->series;
        }
        // $extra: payload adicional (p.ej. el nodo 'global' = Información Global de la factura global).
        $payload = array_merge($payload, $extra);

        try {
            $stamped = $this->facturapi->createInvoice($payload, $this->secretKey($emisor));
        } catch (BillingException $e) {
            // Normal: registra el intento fallido (status error) para reintentar.
            // Concentradora: corre dentro de DB::transaction → este save se revierte junto con el pago.
            $invoice->status = Invoice::STATUS_ERROR;
            $invoice->last_error = $e->getMessage();
            $invoice->save();
            throw $e;
        }

        $invoice->fill([
            'status' => Invoice::STATUS_STAMPED,
            'facturapi_invoice_id' => $stamped['id'] ?? null,
            'uuid' => $stamped['uuid'] ?? null,
            'folio' => $stamped['folio_number'] ?? null,
            'total' => $stamped['total'] ?? $invoice->total,
            'stamped_at' => Carbon::now(),
            'last_error' => null,
        ])->save();

        $this->syncRelations($invoice, $items, $studyIds, $paymentIds);
        $this->storeArtifacts($invoice, $emisor);

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'CFDI_STAMP',
            'study_id' => $studyIds[0] ?? null,
            'description' => "CFDI {$invoice->type} timbrado #{$invoice->id} (UUID {$invoice->uuid}) por $".number_format((float) $invoice->total, 2),
        ]);

        return $invoice;
    }

    /** Liga conceptos (snapshots fiscales), estudios y pagos a la factura. */
    private function syncRelations(Invoice $invoice, array $items, array $studyIds, array $paymentIds): void
    {
        // Un estudio puede tener varias categorías → se adjunta una fila de concepto por item.
        foreach ($items as $i => $it) {
            $studyId = $studyIds[$i] ?? $studyIds[0];
            $invoice->studies()->attach($studyId, [
                'study_type_id' => $it['study_type_id'],
                'description' => $it['product']['description'],
                'sat_product_key' => $it['product']['product_key'],
                'sat_unit_key' => $it['product']['unit_key'],
                'quantity' => $it['quantity'],
                'unit_price' => $it['product']['price'],
                'amount' => round($it['product']['price'] * $it['quantity'], 2),
                'tax' => round($it['product']['price'] * $it['quantity'] * $this->tasa($it), 2),
            ]);
        }
        $invoice->payments()->syncWithoutDetaching($paymentIds);
    }

    /** Descarga y guarda XML + PDF del CFDI en el disco de uploads. */
    private function storeArtifacts(Invoice $invoice, Emisor $emisor): void
    {
        if (! $invoice->facturapi_invoice_id) {
            return;
        }
        try {
            $key = $this->secretKey($emisor);
            $xml = $this->facturapi->downloadInvoiceXml($invoice->facturapi_invoice_id, $key);
            $pdf = $this->facturapi->downloadInvoicePdf($invoice->facturapi_invoice_id, $key);
            $base = "cfdi/{$invoice->id}/{$invoice->uuid}";
            Storage::disk($this->disk())->put("{$base}.xml", $xml);
            Storage::disk($this->disk())->put("{$base}.pdf", $pdf);
            $invoice->forceFill(['xml_path' => "{$base}.xml", 'pdf_path' => "{$base}.pdf"])->save();
        } catch (\Throwable $e) {
            // El CFDI ya está timbrado; si falla la descarga, se puede reintentar luego.
            \Illuminate\Support\Facades\Log::warning('CFDI: no se pudieron guardar XML/PDF', ['invoice' => $invoice->id, 'e' => $e->getMessage()]);
        }
    }

    /** Cancela el CFDI ante el SAT y marca la factura. */
    public function cancel(Invoice $invoice, string $motive, User $user, ?string $substitution = null): Invoice
    {
        if (! $invoice->isStamped()) {
            throw new BillingException('Solo se puede cancelar una factura timbrada.', 422);
        }
        $emisor = $invoice->emisor;
        $this->facturapi->cancelInvoice($invoice->facturapi_invoice_id, $motive, $substitution, $this->secretKey($emisor));

        $invoice->forceFill([
            'status' => Invoice::STATUS_CANCELED,
            'canceled_at' => Carbon::now(),
            'cancellation_reason' => $motive,
        ])->save();

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'CFDI_CANCEL',
            'description' => "CFDI cancelado #{$invoice->id} (UUID {$invoice->uuid}) motivo {$motive}",
        ]);

        return $invoice;
    }

    /**
     * Emisor por DEFAULT = la primera EMPRESA MADRE activa (`parent_id = NULL`).
     * Los RFC hijos del grupo (el de cada médico) nunca se eligen solos: se piden
     * explícitamente al facturar, vía `resolveEmisor()`.
     */
    public function defaultEmisor(): Emisor
    {
        $emisor = Emisor::query()->roots()->active()->orderBy('id')->first();
        if (! $emisor) {
            throw new BillingException('No hay un emisor de facturación configurado.', 500);
        }

        return $emisor;
    }

    /**
     * Con qué RFC se timbra. Sin selección explícita → la empresa madre (default del
     * grupo); con selección → ese RFC, siempre que exista y esté ACTIVO. La compuerta
     * vive aquí, en el servidor: el `<select>` de la pantalla no es una garantía.
     */
    public function resolveEmisor(?int $emisorId = null): Emisor
    {
        if (! $emisorId) {
            return $this->defaultEmisor();
        }

        $emisor = Emisor::find($emisorId);
        if (! $emisor) {
            throw new BillingException('El RFC emisor seleccionado no existe.', 422);
        }
        if (! $emisor->active) {
            throw new BillingException("El RFC emisor \"{$emisor->name}\" está inactivo.", 422);
        }

        return $emisor;
    }

    /** Llave secreta del emisor. v1: la de config (test). Multi-emisor: resolver de Secret Manager por ref. */
    private function secretKey(Emisor $emisor): ?string
    {
        return null; // usa config('services.facturapi.api_key') por defecto en FacturapiClient
    }

    /**
     * P2 · Clave SAT de forma de pago, SALTÁNDOSE el tender de puntos.
     *
     * El canje es un descuento, no una forma de pago. Si el CFDI declarara
     * «99 · Por definir» solo porque los puntos fueron el importe mayor —cosa normal en
     * un cobro chico: $360 en efectivo y $800 en puntos—, le estaría diciendo al SAT que
     * no se sabe cómo pagó el cliente cuando sí se sabe.
     *
     * SEGUNDA CAPA a propósito: se relee el DESGLOSE (`payment_tenders`) en vez de
     * confiar en `payment->payment_method`, para que los cobros guardados ANTES de este
     * arreglo —con «puntos» como forma dominante— también timbren bien.
     *
     * Sin desglose se cae a la forma del propio pago; y si ésa es puntos o no se
     * reconoce, a «99», que es lo honesto: no hay de dónde deducirla.
     */
    private function formaPagoSat(Payment $payment): string
    {
        $real = $payment->tenders()
            ->where('method', '!=', PaymentMethod::PUNTOS->value)
            ->orderByDesc('amount')
            ->first();

        $metodo = $real?->method ?? $payment->payment_method;

        if ($metodo === PaymentMethod::PUNTOS->value) {
            return '99';
        }

        return PaymentMethod::tryFrom($metodo)?->satFormaPago() ?? '99';
    }

    /**
     * 🔴 P2 · LO PAGADO CON PUNTOS NO SE FACTURA: el canje entra al CFDI como DESCUENTO.
     *
     * El CFDI sale por el importe que el cliente realmente pagó, y el canje viaja como
     * nodo Descuento prorrateado entre los conceptos. Tres decisiones que hay que
     * entender antes de tocar esto:
     *
     *  1. El descuento va ANTES de impuestos, así que el importe en pesos del canje
     *     —que viene CON IVA, porque así se cobró— se convierte a base gravable
     *     dividiendo entre 1.16 (F2: entre el factor con IVA PONDERADO de los conceptos,
     *     `factorConIva()`, que es exactamente 1.16 cuando todo va al 16 %). Es la ÚNICA
     *     conversión de todo el flujo de puntos: una segunda haría chico el descuento.
     *  2. El ÚLTIMO concepto absorbe el residuo del redondeo en vez de repartirlo.
     *     Repartir centavos deja el CFDI descuadrado contra el cobro; concentrarlo en
     *     uno lo deja exacto.
     *  3. Si el descuento se come los conceptos facturables se RECHAZA con aviso, en
     *     vez de timbrar algo raro. Pasa cuando el cobro incluye cargos que no son
     *     conceptos del CFDI y el total del cobro supera la suma de conceptos.
     *
     * El descuento NO se persiste en el modelo local: viaja en el cuerpo del timbrado.
     * Por eso sus pruebas asertan sobre lo ENVIADO al PAC.
     *
     * @param  array{items:array,subtotal:float,tax:float,total:float}  $built
     * @return array{items:array,subtotal:float,tax:float,total:float}
     */
    private function aplicarDescuentoPorPuntos(Payment $payment, array $built): array
    {
        $canje = $this->montoCanjeadoEnPuntos($payment);

        if ($canje <= 0) {
            return $built;
        }

        $total = round((float) $payment->total, 2);

        // Cobro íntegro con puntos: no hay importe facturable. No se timbra, y se dice
        // POR QUÉ — no con un error genérico que mande a la caja a adivinar.
        if ($canje >= $total - 0.009) {
            throw new BillingException(
                'Este cobro se pagó COMPLETO con puntos de la Tarjeta Cliente Frecuente. '
                .'El canje de puntos es un descuento, no un pago: no hay importe facturable '
                .'y no se timbra.',
                422,
            );
        }

        $descuentoSinIva = round($canje / $this->factorConIva($built['items']), 2);
        $totalItems = round(array_sum(array_map(
            fn ($it) => (float) $it['product']['price'],
            $built['items'],
        )), 2);

        if ($descuentoSinIva >= $totalItems - 0.009) {
            throw new BillingException(
                'El canje de puntos ($'.number_format($canje, 2).') cubre prácticamente todos los '
                .'conceptos facturables de este cobro. Revísalo antes de timbrar: el CFDI quedaría '
                .'en cero o en negativo.',
                422,
            );
        }

        $this->prorratearDescuento($built['items'], $descuentoSinIva, $totalItems);

        // Los totales del CFDI bajan por el descuento: el subtotal gravable es lo que
        // queda después de descontarlo.
        $built['subtotal'] = round($totalItems - $descuentoSinIva, 2);
        ['tax' => $built['tax'], 'total' => $built['total']] = $this->impuestos($built['items'], $built['subtotal']);

        return $built;
    }

    /**
     * 🔴 P2 · LA MISMA REGLA, EN LA FACTURA GLOBAL. Aplica el canje de UN cobro como
     * descuento sobre SUS conceptos y devuelve lo que ese cobro aporta al subtotal
     * gravable de la global (ya neto del canje).
     *
     * Por qué existe aparte de `aplicarDescuentoPorPuntos`: la global consolida MUCHOS
     * cobros y el canje pertenece a uno solo, así que el prorrateo no puede hacerse
     * sobre la factura entera. Y cuando un cobro no se puede facturar, el mensaje tiene
     * que decir CUÁL quitar de la selección — si no, la caja se queda con un error que
     * no puede resolver.
     *
     * @param  array<int,array>  $items  conceptos de ESTE cobro (se modifican en sitio)
     */
    private function descontarPuntosEnGlobal(Payment $payment, array &$items): float
    {
        $totalItems = round(array_sum(array_map(
            fn ($it) => (float) $it['product']['price'],
            $items,
        )), 2);

        $canje = $this->montoCanjeadoEnPuntos($payment);
        if ($canje <= 0 || ! count($items)) {
            return $totalItems;
        }

        if ($canje >= round((float) $payment->total, 2) - 0.009) {
            throw new BillingException(
                "El cobro #{$payment->id} se pagó COMPLETO con puntos de la Tarjeta Cliente "
                .'Frecuente: no hay importe facturable y no puede ir en la factura global. '
                .'Quítalo de la selección.',
                422,
            );
        }

        $descuentoSinIva = round($canje / $this->factorConIva($items), 2);

        if ($descuentoSinIva >= $totalItems - 0.009) {
            throw new BillingException(
                "El canje de puntos del cobro #{$payment->id} ($".number_format($canje, 2).') cubre '
                .'prácticamente todos sus conceptos facturables: dejaría su parte de la factura '
                .'global en cero o en negativo. Quítalo de la selección y revísalo.',
                422,
            );
        }

        $this->prorratearDescuento($items, $descuentoSinIva, $totalItems);

        return round($totalItems - $descuentoSinIva, 2);
    }

    /**
     * Reparte un descuento (base sin IVA) entre conceptos, EN PROPORCIÓN a su precio y
     * con el ÚLTIMO absorbiendo el residuo del redondeo. Una sola definición para la
     * factura normal y para la global: si fueran dos, una acabaría descuadrando.
     *
     * @param  array<int,array>  $items  se modifican en sitio (les nace `discount`)
     */
    private function prorratearDescuento(array &$items, float $descuentoSinIva, float $totalItems): void
    {
        $ultimo = count($items) - 1;
        $aplicado = 0.0;

        foreach ($items as $k => $item) {
            $precio = (float) $item['product']['price'];

            $d = $k === $ultimo
                ? round($descuentoSinIva - $aplicado, 2)   // el ÚLTIMO absorbe el residuo
                : round($descuentoSinIva * ($precio / $totalItems), 2);

            if ($k !== $ultimo) {
                $aplicado = round($aplicado + $d, 2);
            }

            if ($d > 0) {
                $items[$k]['discount'] = $d;
            }
        }
    }

    /** Tasa de IVA de un concepto ya armado para Facturapi. */
    private function tasa(array $item): float
    {
        return (float) ($item['product']['taxes'][0]['rate'] ?? 0.16);
    }

    /**
     * F2 · IVA y total de unos conceptos (precio − descuento de cada uno), por tasa. Con UNA
     * sola tasa se usa la fórmula de siempre sobre el subtotal ya redondeado (mismos centavos
     * que antes de F2); con varias, un redondeo por tasa (`App\Support\Iva::totales`).
     *
     * @return array{tax: float, total: float}
     */
    private function impuestos(array $items, float $subtotal): array
    {
        $bases = [];
        foreach ($items as $it) {
            $k = \App\Support\Iva::key($this->tasa($it));
            $bases[$k] = ($bases[$k] ?? 0.0) + (float) $it['product']['price'] * (float) $it['quantity'] - (float) ($it['discount'] ?? 0);
        }

        if (count($bases) <= 1) {
            $rate = (float) (array_key_first($bases) ?? 0.16);

            return ['tax' => round($subtotal * $rate, 2), 'total' => round($subtotal * (1 + $rate), 2)];
        }

        $tax = \App\Support\Iva::totales($bases)['tax'];

        return ['tax' => $tax, 'total' => round($subtotal + $tax, 2)];
    }

    /**
     * F2 · 1 + tasa PONDERADA de unos conceptos: convierte un importe con IVA a base. Todo al
     * 16 % ⇒ exactamente 1.16, como antes.
     */
    private function factorConIva(array $items): float
    {
        $tasas = array_unique(array_map(fn ($it) => \App\Support\Iva::key($this->tasa($it)), $items));
        if (count($tasas) <= 1) {
            return 1 + (float) ($tasas ? reset($tasas) : 0.16);
        }

        $base = 0.0;
        $conIva = 0.0;
        foreach ($items as $it) {
            $importe = (float) $it['product']['price'] * (float) $it['quantity'];
            $base += $importe;
            $conIva += $importe * (1 + $this->tasa($it));
        }

        return $base > 0 ? $conIva / $base : 1.16;
    }

    /**
     * Pesos cobrados con puntos en este pago. Sale del DESGLOSE (`payment_tenders`),
     * que es donde vive la verdad de con qué se pagó.
     */
    private function montoCanjeadoEnPuntos(Payment $payment): float
    {
        return round((float) $payment->tenders()
            ->where('method', PaymentMethod::PUNTOS->value)
            ->sum('amount'), 2);
    }
}
