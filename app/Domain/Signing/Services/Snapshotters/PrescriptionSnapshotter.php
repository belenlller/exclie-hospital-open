<?php

namespace App\Domain\Signing\Services\Snapshotters;

use App\Domain\Signing\Services\CofeprisGrouper;
use App\Domain\Signing\Services\SnapshotParts;
use App\Models\Prescription;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Receta / hoja de indicaciones firmada (RAM arts. 64-65; RIS arts. 29-31), incluida la de egreso. Se emite UN
 * documento por grupo COFEPRIS (CofeprisGrouper); las soluciones, indicaciones generales y la Hoja de Indicaciones
 * al Alta viajan en la receta general. Sin diagnóstico (no es requisito de la receta y la verificación es pública).
 * La fracción I (estupefacientes) NO se emite: requiere el recetario especial con código de barras de COFEPRIS.
 * El paciente se queda copia. Todo como texto/enteros: CanonicalJson no admite decimales.
 */
final class PrescriptionSnapshotter extends StudyDocumentSnapshotter
{
    private ?string $group = null;

    public function __construct(private readonly CofeprisGrouper $grouper) {}

    public function type(): string
    {
        return 'prescription';
    }

    public function series(): string
    {
        return 'R';
    }

    /** Un snapshotter por grupo: la emisión pide los grupos y luego firma cada uno. */
    public function forGroup(string $group): self
    {
        $clone = clone $this;
        $clone->group = $group;

        return $clone;
    }

    /** @return array<string, array<int, array>> */
    public function groups(Prescription $rx): array
    {
        if (! $rx->finalized_at) {
            throw ValidationException::withMessages(['receta' => 'Finaliza la hoja de indicaciones antes de firmarla.']);
        }
        $groups = $this->grouper->group(array_values(array_filter(is_array($rx->items) ? $rx->items : [],
            fn ($i) => trim((string) ($i['medication'] ?? '')) !== '')));
        if (isset($groups['I'])) {
            throw ValidationException::withMessages(['receta' => 'Los estupefacientes (fracción I: '.collect($groups['I'])->pluck('medication')->implode(', ')
                .') requieren el recetario especial con código de barras de COFEPRIS; no se emiten como receta electrónica. Quítalos de esta hoja y emítelos en ese recetario.']);
        }
        if ($this->generalExtras($rx) && ! isset($groups[CofeprisGrouper::GENERAL])) {
            $groups[CofeprisGrouper::GENERAL] = [];
        }
        if (! $groups) {
            throw ValidationException::withMessages(['receta' => 'La hoja no tiene medicamentos ni indicaciones.']);
        }

        return array_filter(array_replace(array_fill_keys(CofeprisGrouper::GROUPS, null), $groups), fn ($v) => $v !== null);
    }

    public function supersededSources(Model $source): array
    {
        /** @var Prescription $source */
        return $source->note_group
            ? Prescription::where('note_group', $source->note_group)->where('study_id', $source->study_id)->get()->all()
            : [$source];
    }

    public function authorize(User $doctor, Model $source): void
    {
        $this->authorizeAuthor($doctor, $source, 'user_id');
    }

    protected function context(Model $source): array
    {
        return SnapshotParts::compact([
            'hoja' => (int) $source->id,
            'egreso' => $source->is_discharge ? 'si' : null,
            'grupo' => $this->group,
        ]);
    }

    protected function content(User $doctor, Model $source, array $input): array
    {
        /** @var Prescription $source */
        $group = $this->group ?? CofeprisGrouper::GENERAL;
        $items = $this->groups($source)[$group] ?? [];
        $general = $group === CofeprisGrouper::GENERAL ? $this->generalExtras($source) : [];

        return SnapshotParts::compact([
            'titulo' => $source->is_discharge ? 'Receta médica de egreso' : 'Receta médica',
            'grupo_cofepris' => $group === CofeprisGrouper::GENERAL ? null : $group,
            'leyenda' => CofeprisGrouper::LABELS[$group],
            'medicamentos' => array_map(fn ($i) => SnapshotParts::compact([
                'medicamento' => trim((string) ($i['medication'] ?? '')),
                'generico' => trim((string) ($i['generico'] ?? '')),
                'presentacion' => trim((string) ($i['presentation'] ?? '')),
                'dosis' => trim((string) ($i['dose'] ?? '')),
                'via' => trim((string) ($i['route'] ?? '')),
                'frecuencia' => trim((string) ($i['frequency'] ?? '')),
                'duracion' => trim((string) ($i['duration'] ?? '')),
                'cantidad' => trim((string) ($i['quantity'] ?? '')),
                'indicaciones' => trim((string) ($i['instructions'] ?? '')),
            ]), $items),
        ] + $general);
    }

    /** Soluciones, indicaciones generales y Hoja de Indicaciones al Alta (solo en la receta general). */
    private function generalExtras(Prescription $rx): array
    {
        $labels = ['diet' => 'Dieta', 'activity' => 'Actividad física', 'wound_care' => 'Cuidado de la herida',
            'warning_signs' => 'Signos de alarma — acudir a Urgencias si presenta', 'follow_up' => 'Próxima cita',
            'emergency_contact' => 'Contacto de urgencia'];
        $di = $rx->is_discharge && is_array($rx->discharge_instructions) ? $rx->discharge_instructions : [];

        return SnapshotParts::compact([
            'soluciones' => array_values(array_filter(array_map(fn ($s) => SnapshotParts::compact([
                'solucion' => trim((string) ($s['solution'] ?? '')),
                'volumen' => trim((string) ($s['volume'] ?? '')),
                'tiempo' => trim((string) ($s['duration'] ?? '')),
                'velocidad' => trim((string) ($s['rate'] ?? '')),
                'aditivos' => trim((string) ($s['additives'] ?? '')),
                'indicaciones' => trim((string) ($s['instructions'] ?? '')),
            ]), is_array($rx->solutions) ? $rx->solutions : []), fn ($s) => isset($s['solucion']))),
            'indicaciones_generales' => trim((string) $rx->indications),
            'indicaciones_alta' => SnapshotParts::sections(array_map(
                fn ($k) => SnapshotParts::section($labels[$k], $di[$k] ?? null), array_keys($labels))),
        ]);
    }
}
