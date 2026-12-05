<?php

namespace App\Domain\Signing\Services\Snapshotters;

use App\Models\ClinicalNote;
use App\Models\Study;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;

/**
 * Documentos de texto libre que redacta y firma el médico desde el procedimiento: informe médico (resumen para el
 * paciente, su aseguradora u otra institución) y constancia médica (asistencia, reposo). Conviven varios por
 * procedimiento. No sustituyen la incapacidad oficial del IMSS/ISSSTE.
 */
abstract class NarrativeSnapshotter extends StudyDocumentSnapshotter
{
    public function supersededSources(Model $source): array
    {
        return [];
    }

    /**
     * Revisión de seguridad 2026-11-25 (firma H6): un informe o una constancia con reposo los
     * emitía cualquier firmante que VIERA el procedimiento (cirujano, anestesiólogo o médico de
     * la unidad sin relación con el caso). Ahora además hay que tener vínculo con el caso: ser el
     * médico responsable, estar en el equipo de su cirugía (cuenta ligada al cirujano, ayudantes
     * o anestesiólogo) o haber escrito una nota clínica del procedimiento.
     */
    public function authorize(User $doctor, Model $source): void
    {
        $this->authorizeAccess($doctor, $source);
        $study = $this->studyOf($source);
        if (! $study || ! self::vinculado($doctor, $study)) {
            throw new AuthorizationException('Solo el médico responsable, el equipo de la cirugía o quien escribió una nota del caso emite informes y constancias.');
        }
    }

    public static function vinculado(User $doctor, Study $study): bool
    {
        if ((int) $study->radiologist_id === (int) $doctor->id) {
            return true;
        }
        $cirugia = $study->surgery;
        foreach (['surgeon', 'assistantSurgeon', 'secondAssistantSurgeon', 'anesthesiologist'] as $rel) {
            if ($cirugia && ($p = $cirugia->{$rel}) && (int) $p->user_id === (int) $doctor->id) {
                return true;
            }
        }

        return ClinicalNote::where('study_id', $study->id)->where('user_id', $doctor->id)->exists();
    }

    /** Reglas de validación del texto que captura el médico. */
    abstract public static function rules(): array;
}
