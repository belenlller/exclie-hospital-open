<?php

namespace App\Services;

use App\Models\Concerns\Sealable;
use App\Models\DocumentSeal;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Sellado criptográfico de documentos clínicos (NOM-004: integridad verificable).
 * - seal(): SHA-256 del payload canónico (JSON con claves ordenadas) encadenado
 *   al sello inmediatamente anterior (prev_hash) → tamper-evident.
 * - sealDocument(): sella un documento Sealable con lo que quedó GUARDADO en la BD.
 * - verify(): recalcula el hash del documento actual y lo compara con el sellado.
 */
class DocumentSealService
{
    /** Hash canónico: JSON con claves ordenadas y sin flotantes ambiguos. */
    public function contentHash(array $payload): string
    {
        ksort($payload);
        return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }

    /**
     * Sella el documento tal como quedó en la BD, no como está en memoria. El modelo recién
     * llenado desde el formulario trae `null` en columnas con default (p. ej. booleanos que la BD
     * guarda como `false`) y strings donde la BD devuelve enteros; sellar eso hacía que
     * `seals:verify` viera «contenido alterado» en un documento intacto.
     */
    public function sealDocument(Sealable&Model $document): DocumentSeal
    {
        return $this->seal($document, $document->fresh()->sealPayload());
    }

    public function seal(Model $document, array $payload): DocumentSeal
    {
        $contentHash = $this->contentHash($payload);
        $prev = DocumentSeal::orderByDesc('id')->first();
        $sealedAt = Carbon::now();

        $sealHash = hash('sha256', $this->sealMaterial(
            $contentHash,
            $prev?->seal_hash,
            $document::class,
            $document->getKey(),
            Auth::id(),
            $sealedAt,
        ));

        return DocumentSeal::create([
            'sealable_type' => $document::class,
            'sealable_id' => $document->getKey(),
            'algorithm' => 'sha256',
            'content_hash' => $contentHash,
            'prev_hash' => $prev?->seal_hash,
            'seal_hash' => $sealHash,
            'signed_by' => Auth::id(),
            'sealed_at' => $sealedAt,
        ]);
    }

    /**
     * Material canónico del sello. Fuente ÚNICA de la fórmula: la usa seal() al
     * generar y expectedSealHash() al re-verificar la cadena, para que no diverjan.
     */
    private function sealMaterial(
        string $contentHash,
        ?string $prevSealHash,
        string $sealableType,
        int|string|null $sealableId,
        int|string|null $signedBy,
        Carbon $sealedAt,
    ): string {
        return implode('|', [
            $contentHash,
            $prevSealHash ?? 'GENESIS',
            $sealableType,
            $sealableId,
            (string) $signedBy,
            $sealedAt->toIso8601String(),
        ]);
    }

    /**
     * Recalcula el seal_hash ESPERADO de un sello ya almacenado, a partir de sus
     * campos y del seal_hash del sello inmediatamente anterior en la cadena.
     * Base del comando `seals:verify`: si el resultado no coincide con el
     * seal_hash guardado, el sello fue alterado.
     */
    public function expectedSealHash(DocumentSeal $seal, ?string $prevSealHash): string
    {
        return hash('sha256', $this->sealMaterial(
            $seal->content_hash,
            $prevSealHash,
            $seal->sealable_type,
            $seal->sealable_id,
            $seal->signed_by,
            $seal->sealed_at,
        ));
    }

    /** ¿El documento actual coincide con lo que se selló? */
    public function verify(Model $document, array $payload): ?bool
    {
        $seal = DocumentSeal::where('sealable_type', $document::class)
            ->where('sealable_id', $document->getKey())
            ->orderByDesc('id')->first();

        if (! $seal) {
            return null; // sin sello (documento previo a esta capacidad)
        }

        return $this->matches($seal->content_hash, $payload);
    }

    /**
     * ¿El payload coincide con el content_hash sellado?
     *
     * Tolerancia ÚNICA para sellos anteriores a sealDocument() (2026-10-18): se sellaba el modelo
     * en memoria, donde un booleano que el formulario no mandó valía `null` y la BD lo guarda
     * como `false` (medido en SurgicalNote.smoking/alcoholism). Se prueba también el payload con
     * esos `false` vueltos `null` (todas las combinaciones, como mucho 4 campos). Ningún otro
     * cambio pasa: un `false` y un `null` dicen lo mismo en un campo de sí/no.
     */
    public function matches(string $contentHash, array $payload): bool
    {
        if (hash_equals($contentHash, $this->contentHash($payload))) {
            return true;
        }

        $falseFields = array_slice(array_keys(array_filter($payload, fn ($v) => $v === false)), 0, 4);
        for ($mask = 1; $mask < (1 << count($falseFields)); $mask++) {
            $variant = $payload;
            foreach ($falseFields as $i => $field) {
                if ($mask & (1 << $i)) {
                    $variant[$field] = null;
                }
            }
            if (hash_equals($contentHash, $this->contentHash($variant))) {
                return true;
            }
        }

        return false;
    }
}
