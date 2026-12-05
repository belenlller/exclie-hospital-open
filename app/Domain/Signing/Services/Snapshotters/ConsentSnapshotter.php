<?php

namespace App\Domain\Signing\Services\Snapshotters;

use App\Domain\Signing\Services\SnapshotParts;
use App\Models\ConsentForm;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Carta de consentimiento informado (NOM-004 §10.1) con la e.firma del médico que informó. Se firma DESPUÉS de que
 * el paciente (o su representante) firmó: el documento emitido ampara el texto exacto que se le explicó, la fecha de
 * su firma y los testigos. Copia para el paciente (NOM-004 10.1.1).
 */
final class ConsentSnapshotter extends StudyDocumentSnapshotter
{
    public function type(): string
    {
        return 'consent';
    }

    public function series(): string
    {
        return 'CI';
    }

    protected function context(Model $source): array
    {
        return ['consentimiento' => (int) $source->id];
    }

    protected function content(User $doctor, Model $source, array $input): array
    {
        /** @var ConsentForm $source */
        if (! $source->signed_at) {
            throw ValidationException::withMessages(['consentimiento' => 'Registra primero la firma del paciente o su representante.']);
        }
        if (trim((string) $source->content) === '') {
            throw ValidationException::withMessages(['consentimiento' => 'El consentimiento no tiene texto.']);
        }

        return SnapshotParts::compact([
            'titulo' => 'Carta de consentimiento informado — '.(ConsentForm::TYPES[$source->type] ?? $source->type),
            'tipo_consentimiento' => ConsentForm::TYPES[$source->type] ?? (string) $source->type,
            'secciones' => SnapshotParts::sections([SnapshotParts::section('Declaración', SnapshotParts::plain($source->content))]),
            'firmado_por_paciente_utc' => SnapshotParts::utc($source->signed_at),
            'testigos' => array_values(array_filter([(string) $source->witness, (string) $source->witness2])),
        ]);
    }
}
