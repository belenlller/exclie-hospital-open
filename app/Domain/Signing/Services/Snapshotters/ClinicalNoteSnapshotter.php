<?php

namespace App\Domain\Signing\Services\Snapshotters;

use App\Domain\Signing\Services\SnapshotParts;
use App\Http\Controllers\ProcedureClinicalController;
use App\Models\ClinicalNote;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Nota médica NOM-004 firmada (historia clínica, ingreso, pre/postoperatoria, evolución, interconsulta). NO la
 * recibe el paciente (patient_visible=false: "el paciente se queda copia de todo menos de las notas médicas") y la
 * verificación pública no muestra nada de su contenido. Se firma la versión FINALIZADA; firmar una versión nueva
 * del mismo note_group cancela con firma la anterior (una sola vigente).
 */
class ClinicalNoteSnapshotter extends StudyDocumentSnapshotter
{
    /** Tipos de nota que firma ESTA clase (las de egreso y referencia tienen la suya: sí se entregan). */
    protected const NOTE_TYPES = ['historia_clinica', 'ingreso', 'pre_operatoria', 'post_operatoria', 'evolucion', 'interconsulta'];

    public function type(): string
    {
        return 'clinical_note';
    }

    public function series(): string
    {
        return 'NM';
    }

    public function patientVisible(): bool
    {
        return false;
    }

    public static function handles(ClinicalNote $note): bool
    {
        return in_array($note->type, static::NOTE_TYPES, true);
    }

    public function supersededSources(Model $source): array
    {
        /** @var ClinicalNote $source */
        return ClinicalNote::where('note_group', $source->note_group)->where('study_id', $source->study_id)->get()->all() ?: [$source];
    }

    public function authorize(User $doctor, Model $source): void
    {
        $this->authorizeAuthor($doctor, $source, 'user_id');
    }

    protected function context(Model $source): array
    {
        /** @var ClinicalNote $source */
        return SnapshotParts::compact([
            'nota' => (int) $source->id,
            'tipo_nota' => ClinicalNote::TYPES[$source->type] ?? $source->type,
            'version' => (int) ($source->version ?? 1),
            'finalizada_utc' => SnapshotParts::utc($source->finalized_at),
        ]);
    }

    protected function content(User $doctor, Model $source, array $input): array
    {
        /** @var ClinicalNote $source */
        if (! static::handles($source)) {
            throw ValidationException::withMessages(['nota' => 'Este tipo de nota se firma desde su propio documento.']);
        }
        if (! $source->finalized_at) {
            throw ValidationException::withMessages(['nota' => 'Finaliza la nota antes de firmarla (NOM-004: la nota firmada no se edita).']);
        }
        $sections = $this->sections($source);
        if (! $sections) {
            throw ValidationException::withMessages(['nota' => 'La nota está vacía.']);
        }

        return SnapshotParts::compact([
            'titulo' => ClinicalNote::TYPES[$source->type] ?? 'Nota médica',
            'diagnosticos' => $this->diagnoses($this->studyOf($source)),
            'secciones' => $sections,
        ]);
    }

    /** Campos estructurados en el orden del esquema NOM-004; si la nota es de texto libre, su contenido. */
    protected function sections(ClinicalNote $note): array
    {
        $structured = is_array($note->structured) ? $note->structured : [];
        $out = [];
        foreach (ProcedureClinicalController::NOTE_SCHEMAS[$note->type] ?? [] as $field) {
            $val = $structured[$field['key']] ?? null;
            if ($field['type'] === 'vitals' && is_array($val)) {
                $val = collect(ProcedureClinicalController::VITALS_FIELDS)
                    ->filter(fn ($label, $k) => filled($val[$k] ?? null))
                    ->map(fn ($label, $k) => "{$label} {$val[$k]}")->implode(' · ');
            }
            $out[] = SnapshotParts::section($field['label'], is_string($val) ? $val : null);
        }
        $out = SnapshotParts::sections($out);

        return $out ?: SnapshotParts::sections([SnapshotParts::section('Nota', SnapshotParts::plain($note->content))]);
    }
}
