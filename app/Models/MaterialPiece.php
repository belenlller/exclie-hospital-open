<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Una pieza física de instrumental reutilizable: su código, su cuenta de usos y
 * de ciclos de CEYE, y su estado. El porqué está en el docblock de la migración
 * `2026_09_23_100100_create_material_pieces_table`.
 *
 * Estados: disponible → en_uso → en_ceye → disponible; `retirada` es terminal.
 */
class MaterialPiece extends Model
{
    public const STATUSES = [
        'disponible' => 'Disponible',
        'en_uso' => 'En uso',
        'en_ceye' => 'En CEYE',
        'retirada' => 'Retirada',
    ];

    protected $fillable = [
        'material_id', 'code', 'branch_id', 'warehouse_id', 'status',
        'uses_count', 'cycles_count', 'acquired_at', 'acquisition_cost',
        'retired_at', 'retired_reason', 'notes',
    ];

    protected $casts = [
        'acquired_at' => 'date',
        'retired_at' => 'datetime',
        'acquisition_cost' => 'decimal:2',
        'uses_count' => 'integer',
        'cycles_count' => 'integer',
    ];

    /** Mientras no se diga otra cosa, una pieza nueva está disponible y sin uso. */
    protected $attributes = [
        'status' => 'disponible',
        'uses_count' => 0,
        'cycles_count' => 0,
    ];

    public function estaRetirada(): bool
    {
        return $this->status === 'retirada';
    }

    /** Usos que le quedan. Null si el producto no declara un máximo. */
    public function usosRestantes(): ?int
    {
        $max = $this->material?->max_uses;

        if (! $max || $max <= 0) {
            return null;
        }

        return max(0, $max - (int) $this->uses_count);
    }

    /** ¿Ya llegó (o pasó) su límite de usos? */
    public function agotada(): bool
    {
        $restantes = $this->usosRestantes();

        return $restantes !== null && $restantes <= 0;
    }

    /**
     * Usar la pieza en un procedimiento.
     *
     * AVISA, NO BLOQUEA cuando ya pasó su límite — misma regla que el consumo de
     * producto caducado: frenar un procedimiento por un contador mal capturado es
     * peor que el riesgo que evita. La advertencia y la bitácora las pone el
     * controlador, que tiene el contexto de la petición.
     */
    public function registrarUso(): void
    {
        $this->uses_count = (int) $this->uses_count + 1;
        $this->status = 'en_uso';
        $this->save();
    }

    /** Sale del piso hacia el CEYE. */
    public function enviarACeye(): void
    {
        $this->update(['status' => 'en_ceye']);
    }

    /**
     * Regresa del CEYE lista para usarse. El ciclo de autoclave se cuenta aparte de
     * los usos: una pieza puede esterilizarse sin haberse usado.
     */
    public function regresarDeCeye(): void
    {
        $this->cycles_count = (int) $this->cycles_count + 1;
        $this->status = 'disponible';
        $this->save();
    }

    /** Sale del inventario para siempre, pero conserva su historia. */
    public function retirar(string $motivo): void
    {
        $this->update([
            'status' => 'retirada',
            'retired_at' => now(),
            'retired_reason' => $motivo,
        ]);
    }

    public function scopeActivas(Builder $query): Builder
    {
        return $query->where('status', '!=', 'retirada');
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function sterilizationLoads(): BelongsToMany
    {
        return $this->belongsToMany(SterilizationLoad::class, 'sterilization_load_piece')->withTimestamps();
    }
}
