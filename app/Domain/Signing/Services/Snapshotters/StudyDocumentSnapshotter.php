<?php

namespace App\Domain\Signing\Services\Snapshotters;

use App\Domain\Signing\Contracts\DocumentSnapshotter;
use App\Domain\Signing\DTOs\DocumentDraft;
use App\Domain\Signing\Services\SnapshotParts;
use App\Models\Study;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;

/**
 * Base de los documentos que cuelgan de un procedimiento (Study): el contexto es el procedimiento y la
 * autorización mínima es poder ver ese procedimiento (StudyPolicy: unidad y médico asignado). Las notas sin
 * procedimiento (p. ej. una interconsulta de piso) se autorizan contra el expediente (PatientPolicy).
 */
abstract class StudyDocumentSnapshotter implements DocumentSnapshotter
{
    public function patientVisible(): bool
    {
        return true;
    }

    public function supersededSources(Model $source): array
    {
        return [$source];
    }

    public function authorize(User $doctor, Model $source): void
    {
        $this->authorizeAccess($doctor, $source);
    }

    /** Acceso al procedimiento (o al expediente, si la fuente no cuelga de uno). */
    protected function authorizeAccess(User $doctor, Model $source): void
    {
        $target = $this->studyOf($source) ?? $source->patient;
        if (! $target || ! Gate::forUser($doctor)->allows('view', $target)) {
            throw new AuthorizationException('No tienes acceso a este expediente.');
        }
    }

    public function draft(User $doctor, Model $source, array $input): DocumentDraft
    {
        $study = $this->studyOf($source);

        return new DocumentDraft($source, $study?->patient ?? $source->patient, $study, SnapshotParts::compact([
            'procedimiento' => $study ? (int) $study->id : null,
            'fecha_procedimiento' => $study?->study_date ? Carbon::parse($study->study_date)->format('Y-m-d') : null,
        ]) + $this->context($source), $this->content($doctor, $source, $input));
    }

    abstract protected function content(User $doctor, Model $source, array $input): array;

    protected function context(Model $source): array
    {
        return [];
    }

    protected function studyOf(Model $source): ?Study
    {
        return $source instanceof Study ? $source : ($source->study_id ? $source->study : null);
    }

    /** NOM-004: la nota la firma su autor o quien la aprobó. */
    protected function authorizeAuthor(User $doctor, Model $source, string $authorColumn): void
    {
        $this->authorizeAccess($doctor, $source);
        $authors = array_filter([(int) $source->{$authorColumn}, (int) ($source->approved_by ?? 0)]);
        if (! in_array((int) $doctor->id, $authors, true)) {
            throw new AuthorizationException('Solo el autor del documento o quien lo aprobó lo firma.');
        }
    }

    /** Diagnósticos CIE del procedimiento como texto ("CIE — descripción (principal)"). */
    protected function diagnoses(?Study $study): array
    {
        return ! $study ? [] : $study->diagnoses()->get()
            ->map(fn ($d) => trim(($d->cie_code ? "{$d->cie_code} — " : '').$d->cie_title).($d->is_primary ? ' (principal)' : ''))
            ->filter(fn ($t) => $t !== '')->values()->all();
    }
}
