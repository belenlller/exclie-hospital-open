<?php

namespace App\Domain\Signing\Services\Snapshotters;

/**
 * Nota de referencia / traslado (NOM-004 §7.3): la lleva el paciente al establecimiento que lo recibe, que la
 * verifica por el QR. Copia para el paciente; la verificación pública no muestra el resumen clínico.
 */
final class ReferralNoteSnapshotter extends ClinicalNoteSnapshotter
{
    protected const NOTE_TYPES = ['referencia_traslado'];

    public function type(): string
    {
        return 'referral';
    }

    public function series(): string
    {
        return 'REF';
    }

    public function patientVisible(): bool
    {
        return true;
    }
}
