<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Emisor de CFDI = un RFC con su propia organización de Facturapi y su propio CSD.
 * La llave secreta NUNCA vive aquí: solo `secret_key_ref` (referencia a Secret Manager).
 *
 * MULTI-RFC (28-ago-2026): los emisores se agrupan en EMPRESAS de UN nivel.
 *  - `parent_id = NULL` → empresa MADRE, emisor por DEFAULT de su grupo (el RFC de la clínica).
 *  - `parent_id = <id>` → RFC HIJO del grupo (el RFC de cada médico), con sus propios datos
 *    fiscales y su propio CSD, porque los certificados van por RFC.
 * Pueden existir cuantas empresas (madres) se quieran; anidar un hijo bajo otro hijo NO.
 */
class Emisor extends Model
{
    protected $table = 'emisores';

    protected $fillable = [
        'parent_id',
        'name',
        'rfc',
        'razon_social',
        'regimen_fiscal',
        'codigo_postal',
        'calle',
        'num_ext',
        'num_int',
        'colonia',
        'municipio',
        'estado',
        'pais',
        'email',
        'telefono',
        'licencia_sanitaria',
        'logo_path',
        'facturapi_organization_id',
        'secret_key_ref',
        'default_sat_product_key',
        'default_sat_unit_key',
        'default_cfdi_use',
        'default_payment_form',
        'series',
        'active',
    ];

    protected $casts = [
        'active' => 'boolean',
        'parent_id' => 'integer',
    ];

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /** Empresa madre del grupo (null si este emisor ES la madre). */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** RFC hijos del grupo (vacío si este emisor ya es un hijo: la jerarquía es de un nivel). */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('name');
    }

    /** Solo empresas madre (raíces de grupo). */
    public function scopeRoots(Builder $query): Builder
    {
        return $query->whereNull('parent_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }

    /** ¿Es la empresa madre (emisor por default) de su grupo? */
    public function isGroupParent(): bool
    {
        return $this->parent_id === null;
    }

    /** Id de la empresa (grupo) a la que pertenece este RFC: la madre, o él mismo si lo es. */
    public function groupId(): int
    {
        return $this->parent_id ?? $this->id;
    }

    /** ¿Este RFC pertenece al mismo grupo que el otro? */
    public function inSameGroup(self $other): bool
    {
        return $this->groupId() === $other->groupId();
    }

    /**
     * Opciones para los selectores de facturación: cada RFC ACTIVO con su empresa.
     * La primera fila es la empresa madre por default (la misma que usa
     * `InvoiceService::defaultEmisor()`); los hijos vienen justo después de su madre.
     *
     * @return array<int, array{id:int, parent_id:?int, name:string, rfc:?string, razon_social:?string, is_parent:bool, group_name:string}>
     */
    public static function billingOptions(): array
    {
        $roots = static::query()->roots()->active()
            ->with(['children' => fn ($q) => $q->where('active', true)])
            ->orderBy('id')
            ->get();

        $options = [];
        foreach ($roots as $root) {
            $row = fn (self $e) => [
                'id' => $e->id,
                'parent_id' => $e->parent_id,
                'name' => $e->name,
                'rfc' => $e->rfc,
                'razon_social' => $e->razon_social,
                'is_parent' => $e->isGroupParent(),
                'group_name' => $root->name,
            ];

            $options[] = $row($root);
            foreach ($root->children as $child) {
                $options[] = $row($child);
            }
        }

        return $options;
    }
}
