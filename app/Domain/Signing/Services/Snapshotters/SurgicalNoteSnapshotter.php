<?php

namespace App\Domain\Signing\Services\Snapshotters;

use App\Domain\Signing\Services\SnapshotParts;
use App\Models\SurgicalNote;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Nota quirúrgica / postoperatoria (NOM-004 §8.8) firmada. Nota médica: NO la recibe el paciente y la verificación
 * pública no muestra su contenido. Se firma finalizada; una sola versión vigente por nota.
 */
final class SurgicalNoteSnapshotter extends StudyDocumentSnapshotter
{
    public function type(): string
    {
        return 'surgical_note';
    }

    public function series(): string
    {
        return 'NQ';
    }

    public function patientVisible(): bool
    {
        return false;
    }

    public function authorize(User $doctor, Model $source): void
    {
        $this->authorizeAuthor($doctor, $source, 'created_by');
    }

    protected function context(Model $source): array
    {
        return SnapshotParts::compact(['nota_quirurgica' => (int) $source->id, 'finalizada_utc' => SnapshotParts::utc($source->finalized_at)]);
    }

    protected function content(User $doctor, Model $source, array $input): array
    {
        /** @var SurgicalNote $source */
        if (! $source->finalized_at) {
            throw ValidationException::withMessages(['nota' => 'Finaliza la nota quirúrgica antes de firmarla.']);
        }
        $source->loadMissing(['surgeonRef', 'assistantSurgeon', 'anesthesiologistRef']);
        $team = collect([
            'Cirujano' => $source->surgeonRef?->name ?? $source->surgeon,
            'Ayudante' => $source->assistantSurgeon?->name ?? $source->assistants,
            'Anestesiólogo' => $source->anesthesiologistRef?->name ?? $source->anesthesiologist,
        ])->filter(fn ($v) => filled($v))->map(fn ($v, $k) => "{$k}: {$v}")->implode(' · ');

        return SnapshotParts::compact([
            'titulo' => 'Nota quirúrgica',
            'diagnosticos' => $this->diagnoses($source->study),
            'secciones' => SnapshotParts::sections([
                SnapshotParts::section('Equipo quirúrgico', $team),
                SnapshotParts::section('Diagnóstico preoperatorio', $source->diagnosis_pre_op),
                SnapshotParts::section('Diagnóstico postoperatorio', $source->diagnosis_post_op),
                SnapshotParts::section('Operación planeada', $source->operacion_planeada),
                SnapshotParts::section('Operación realizada', $source->operacion_realizada),
                SnapshotParts::section('Tiempo quirúrgico (min)', $source->surgery_time),
                SnapshotParts::section('Hallazgos', $source->findings),
                SnapshotParts::section('Descripción de la técnica', $source->procedure_description),
                SnapshotParts::section('Clasificación de la herida', SurgicalNote::WOUND_CLASSIFICATIONS[$source->wound_classification] ?? $source->wound_classification),
                SnapshotParts::section('Sangrado (ml)', $source->bleeding_ml),
                SnapshotParts::section('Cuenta de gasas', $source->gauze_count),
                SnapshotParts::section('Piezas a patología', $source->pathology_specimens),
                SnapshotParts::section('Incidentes y accidentes', $source->incidents),
                SnapshotParts::section('Plan postoperatorio', $source->plan_postoperatorio),
                SnapshotParts::section('Pronóstico', $source->pronostico),
            ]),
        ]);
    }
}
