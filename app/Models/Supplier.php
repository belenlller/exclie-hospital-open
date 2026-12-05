<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * PROVEEDOR (§3 de la spec de la clínica): «datos generales, datos de facturación,
 * datos bancarios, qué insumos o medicamentos venden, compras realizadas».
 *
 * Las cuatro piezas viven aquí, pero NO todas se guardan igual:
 *
 *  · Generales y facturación son campos.
 *  · Los BANCARIOS son campos aparte, con su propia fecha, su propio autor y su
 *    bandera de dato demo. Se editan por una ruta distinta con su propio permiso:
 *    cambiar una CLABE no es lo mismo que corregir un teléfono, y la bitácora tiene
 *    que poder distinguirlos. El número NUNCA se escribe en la bitácora.
 *  · Lo que VENDE es una relación N:N (`supplier_materials`): un insumo puede tener
 *    dos proveedores y sólo así se puede comparar precio. La vieja
 *    `materials.supplier_id` (1:N) se conserva porque Inventarios la usa, pero
 *    responde otra pregunta.
 *  · Las COMPRAS REALIZADAS no son un campo: se leen de las órdenes de compra y de
 *    las facturas de proveedor. Un total tecleado a mano es un dato que miente en
 *    cuanto alguien recibe mercancía y no lo actualiza.
 */
class Supplier extends Model
{
    protected $fillable = [
        'name', 'contact_name', 'phone', 'email', 'rfc', 'address', 'notes', 'active',
        // Facturación
        'legal_name', 'tax_regime', 'billing_email', 'billing_address', 'billing_zip',
        'payment_terms_days',
        // Bancarios (se escriben por su propia ruta; van al fillable para poder
        // asignarlos en masa DESDE esa ruta, no desde el alta general).
        'bank_name', 'bank_account_holder', 'bank_account', 'bank_clabe', 'bank_reference',
        'bank_is_demo', 'bank_updated_at', 'bank_updated_by',
    ];

    /** Campos bancarios: la lista que se oculta a quien sólo puede mirar proveedores. */
    public const CAMPOS_BANCARIOS = [
        'bank_name', 'bank_account_holder', 'bank_account', 'bank_clabe', 'bank_reference',
    ];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'bank_is_demo' => 'boolean',
            'bank_updated_at' => 'datetime',
            'payment_terms_days' => 'integer',
        ];
    }

    /** Productos que el catálogo apunta a este proveedor (1:N heredada de Inventarios). */
    public function materials(): HasMany
    {
        return $this->hasMany(Material::class);
    }

    /** QUÉ VENDE: catálogo del proveedor, con su clave y su último precio. */
    public function productos(): BelongsToMany
    {
        return $this->belongsToMany(Material::class, 'supplier_materials')
            ->withPivot(['id', 'supplier_sku', 'last_price', 'currency', 'lead_time_days', 'preferred', 'active', 'notes'])
            ->withTimestamps();
    }

    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class);
    }

    public function supplierInvoices(): HasMany
    {
        return $this->hasMany(SupplierInvoice::class);
    }

    public function quotes(): HasMany
    {
        return $this->hasMany(PurchaseQuote::class);
    }

    public function bankEditor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'bank_updated_by');
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->where('active', true);
    }

    /** ¿Hay con qué pagarle? Banco y CLABE (o cuenta): menos que eso no es una cuenta. */
    public function tieneDatosBancarios(): bool
    {
        return trim((string) $this->bank_name) !== ''
            && (trim((string) $this->bank_clabe) !== '' || trim((string) $this->bank_account) !== '');
    }

    /**
     * CLABE enmascarada: últimos 4 dígitos. Para confirmar por teléfono «¿termina en
     * 4321?» sin que la pantalla enseñe los 18 dígitos a media recepción.
     */
    public function clabeEnmascarada(): ?string
    {
        $clabe = preg_replace('/\D/', '', (string) $this->bank_clabe);

        if ($clabe === null || strlen($clabe) < 4) {
            return null;
        }

        return str_repeat('•', max(0, strlen($clabe) - 4)) . substr($clabe, -4);
    }
}
