<?php

namespace App\Domain\Signing\Services;

use App\Enums\CofeprisFraction;
use App\Models\Material;
use Illuminate\Support\Str;

/**
 * Reparte los renglones de una receta por fracción del art. 226 LGS. La fracción vive en el PRODUCTO
 * (`materials.cofepris_fraction`, ver CofeprisFraction), no en la receta: el renglón se liga al catálogo por
 * nombre, genérico o marca (o por `cofepris_fraction` explícito si la captura lo trae). Sin coincidencia = receta
 * médica ordinaria. Psicotrópicos (II, III) y fracción IV van en receta propia (la farmacia los retiene/registra);
 * V, VI y los no catalogados comparten la receta general.
 */
final class CofeprisGrouper
{
    public const GENERAL = 'general';

    /** Orden de impresión de los grupos. */
    public const GROUPS = ['II', 'III', 'IV', self::GENERAL];

    public const LABELS = [
        'I' => 'Fracción I — Estupefacientes',
        'II' => 'Fracción II — Psicotrópicos (receta especial; la farmacia la retiene)',
        'III' => 'Fracción III — Psicotrópicos (se surte hasta 3 veces; se retiene en la tercera)',
        'IV' => 'Fracción IV — Receta médica (antibióticos: se retiene)',
        self::GENERAL => 'Receta médica',
    ];

    /**
     * @param  array<int, array>  $items  renglones de prescriptions.items
     * @return array<string, array<int, array>> grupo => renglones (con 'generico' resuelto)
     */
    public function group(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            $material = $this->material((string) ($item['medication'] ?? ''));
            $fraction = $this->fraction($item, $material);
            $group = match ($fraction) {
                CofeprisFraction::I => 'I',
                CofeprisFraction::II => 'II',
                CofeprisFraction::III => 'III',
                CofeprisFraction::IV => 'IV',
                default => self::GENERAL,
            };
            $out[$group][] = $item + ['generico' => (string) ($material?->generic_name ?? '')];
        }

        return $out;
    }

    private function fraction(array $item, ?Material $material): ?CofeprisFraction
    {
        $explicit = $item['cofepris_fraction'] ?? null;
        if ($explicit !== null && $explicit !== '') {
            return CofeprisFraction::tryFrom((int) $explicit);
        }
        $value = $material?->cofepris_fraction;

        return $value instanceof CofeprisFraction ? $value : ($value ? CofeprisFraction::tryFrom((int) $value) : null);
    }

    private function material(string $name): ?Material
    {
        $needle = Str::lower(trim($name));
        if ($needle === '') {
            return null;
        }

        return Material::query()->whereNotNull('cofepris_fraction')
            ->where(fn ($q) => $q->whereRaw('LOWER(name) = ?', [$needle])
                ->orWhereRaw('LOWER(generic_name) = ?', [$needle])
                ->orWhereRaw('LOWER(brand_name) = ?', [$needle]))
            ->orderBy('id')->first();
    }
}
