<?php

namespace App\Domain\Signing\Services;

use App\Models\DocumentFolioCounter;
use App\Models\User;

/** Folio consecutivo por médico y serie (R = receta, O = orden…). Llamar dentro de una transacción. */
final class FolioAllocator
{
    public function next(User $user, string $series): int
    {
        DocumentFolioCounter::firstOrCreate(['user_id' => $user->id, 'series' => $series], ['next_value' => 1]);
        $counter = DocumentFolioCounter::where('user_id', $user->id)->where('series', $series)->lockForUpdate()->firstOrFail();
        $folio = (int) $counter->next_value;
        $counter->update(['next_value' => $folio + 1]);

        return $folio;
    }
}
