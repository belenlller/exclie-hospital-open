<?php

namespace App\Domain\Signing\Services\Snapshotters;

/**
 * Nota de egreso / resumen clínico de egreso (NOM-004 §8.9). A diferencia de las demás notas, el paciente SÍ se
 * queda copia: es el resumen que se entrega al alta. La verificación pública solo muestra el tipo de documento.
 */
final class DischargeNoteSnapshotter extends ClinicalNoteSnapshotter
{
    protected const NOTE_TYPES = ['egreso'];

    public function type(): string
    {
        return 'discharge_note';
    }

    public function series(): string
    {
        return 'NE';
    }

    public function patientVisible(): bool
    {
        return true;
    }
}
