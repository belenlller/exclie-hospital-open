<?php

namespace App\Domain\Signing\Services\Snapshotters;

use App\Domain\Signing\Services\SnapshotParts;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** Informe médico firmado (resumen clínico a petición del paciente, su aseguradora u otra institución). */
final class MedicalReportSnapshotter extends NarrativeSnapshotter
{
    public function type(): string
    {
        return 'medical_report';
    }

    public function series(): string
    {
        return 'IM';
    }

    public static function rules(): array
    {
        return [
            'titulo' => ['nullable', 'string', 'max:150'],
            'destinatario' => ['nullable', 'string', 'max:200'],
            'cuerpo' => ['required', 'string', 'min:10', 'max:20000'],
        ];
    }

    protected function content(User $doctor, Model $source, array $input): array
    {
        return SnapshotParts::compact([
            'titulo' => trim((string) ($input['titulo'] ?? '')) ?: 'Informe médico',
            'destinatario' => trim((string) ($input['destinatario'] ?? '')),
            'diagnosticos' => $this->diagnoses($this->studyOf($source)),
            'secciones' => SnapshotParts::sections([SnapshotParts::section('Informe', $input['cuerpo'] ?? '')]),
        ]);
    }
}
