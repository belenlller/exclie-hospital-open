<?php

namespace App\Domain\Signing\Services\Snapshotters;

use App\Domain\Signing\Services\SnapshotParts;
use App\Models\LabOrder;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Solicitud de estudios de laboratorio/gabinete firmada (NOM-007-SSA3 4.6; NOM-229-SSA1 7.3.2): estudios con LOINC,
 * indicaciones y diagnóstico presuntivo. El diagnóstico va en el impreso (lo exige la solicitud) pero NO en la
 * verificación pública. Copia para el paciente (la lleva al laboratorio externo si aplica).
 */
final class LabOrderSnapshotter extends StudyDocumentSnapshotter
{
    public function type(): string
    {
        return 'lab_order';
    }

    public function series(): string
    {
        return 'SL';
    }

    protected function context(Model $source): array
    {
        return ['solicitud' => (int) $source->id];
    }

    protected function content(User $doctor, Model $source, array $input): array
    {
        /** @var LabOrder $source */
        $studies = $source->items()->orderBy('id')->get()->map(fn ($i) => SnapshotParts::compact([
            'estudio' => (string) $i->test_name,
            'loinc' => (string) $i->loinc,
        ]))->filter(fn ($s) => ($s['estudio'] ?? '') !== '')->values()->all();
        if (! $studies) {
            throw ValidationException::withMessages(['solicitud' => 'La solicitud no tiene estudios.']);
        }

        return SnapshotParts::compact([
            'titulo' => 'Solicitud de estudios de laboratorio y gabinete',
            'estudios' => $studies,
            'indicaciones' => trim((string) $source->notes),
            'diagnostico_presuntivo' => $this->diagnoses($source->study),
        ]);
    }
}
