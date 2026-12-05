<?php

namespace App\Domain\Signing\Services;

use App\Models\ClinicalNote;
use App\Models\ConsentForm;
use App\Models\LabOrder;
use App\Models\Prescription;
use App\Models\Study;
use App\Models\SurgicalNote;
use Illuminate\Support\Collection;

/**
 * Lo firmable de un procedimiento: hojas de indicaciones y notas FINALIZADAS (NOM-004), notas quirúrgicas
 * finalizadas, solicitudes de laboratorio y consentimientos ya firmados por el paciente. Una sola lista para el panel
 * «Firmados» y para el seeder de demostración.
 */
final class SignableSources
{
    /** @return Collection<int, array{kind:string,label:string,model:\Illuminate\Database\Eloquent\Model}> */
    public static function forStudy(Study $study): Collection
    {
        return collect()
            ->merge(Prescription::where('study_id', $study->id)->where('is_current', true)->whereNotNull('finalized_at')->orderBy('id')->get()
                ->map(fn ($r) => ['kind' => 'receta', 'label' => $r->is_discharge ? 'Receta de egreso / indicaciones al alta' : 'Hoja de indicaciones (receta)', 'model' => $r]))
            ->merge(ClinicalNote::where('study_id', $study->id)->where('is_current', true)->whereNotNull('finalized_at')->orderBy('id')->get()
                ->map(fn ($n) => ['kind' => 'nota', 'label' => ClinicalNote::TYPES[$n->type] ?? 'Nota médica', 'model' => $n]))
            ->merge(SurgicalNote::where('study_id', $study->id)->whereNotNull('finalized_at')->orderBy('id')->get()
                ->map(fn ($n) => ['kind' => 'nota-quirurgica', 'label' => 'Nota quirúrgica', 'model' => $n]))
            ->merge(LabOrder::where('study_id', $study->id)->orderBy('id')->get()
                ->map(fn ($o) => ['kind' => 'laboratorio', 'label' => 'Solicitud de laboratorio #'.$o->id, 'model' => $o]))
            ->merge(ConsentForm::where('study_id', $study->id)->whereNotNull('signed_at')->orderBy('id')->get()
                ->map(fn ($c) => ['kind' => 'consentimiento', 'label' => 'Consentimiento: '.(ConsentForm::TYPES[$c->type] ?? $c->type), 'model' => $c]))
            ->values();
    }
}
