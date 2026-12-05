<?php

namespace Database\Seeders;

use App\Models\Bed;
use App\Models\DietOrder;
use App\Models\DietType;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * DIETAS (porte del EMR): catálogo de dietas hospitalarias estándar
 * (white label: el hospital lo edita a su gusto) + órdenes demo sobre las camas
 * ocupadas, dejando al menos una cama SIN dieta activa para que el tablero
 * muestre el aviso (el aviso habitual de "pacientes sin dieta activa").
 * Idempotente: catálogo por nombre; órdenes solo si no existe ninguna.
 */
class HospitalDietSeeder extends Seeder
{
    public function run(): void
    {
        // ── Catálogo estándar (orientación NOM-043; indicaciones editables) ──
        $types = [
            ['Ayuno (NPO)', 'Nada por vía oral: preanestésico o posquirúrgico inmediato', true, 'No administrar alimentos ni líquidos por vía oral. Verificar indicación de líquidos IV.', ['post-qx', 'pre-qx']],
            ['Líquidos claros', 'Inicio de vía oral posquirúrgica', false, 'Agua, té claro, gelatina y caldo desgrasado colado. Progresar según tolerancia.', ['post-qx']],
            ['Líquidos generales', 'Transición tras líquidos claros', false, 'Incluye leche, jugos colados, sopas licuadas y complementos líquidos.', ['post-qx']],
            ['Dieta blanda', 'Posquirúrgico en progresión o intolerancia digestiva', false, 'Alimentos suaves, no irritantes, bajos en grasa. Evitar picantes, cafeína y bebidas con gas.', ['post-qx']],
            ['Dieta blanda mecánica', 'Dificultad para masticar/deglutir', false, 'Alimentos picados o en puré, textura homogénea.', []],
            ['Dieta normal', 'Sin restricción terapéutica', false, 'Alimentación habitual conforme al menú del día.', []],
            ['Dieta para diabético (1,800 kcal)', 'Control glucémico', false, 'Distribución de hidratos de carbono en 5 tiempos. Sin azúcares simples.', ['diabetes']],
            ['Dieta hiposódica', 'Hipertensión, cardiopatía o retención hídrica', false, 'Máximo 2 g de sodio al día; sin sal de mesa ni embutidos ni enlatados.', ['cardio']],
            ['Dieta renal', 'Enfermedad renal / protección nefrológica', false, 'Restricción de sodio, potasio, fósforo y proteínas según indicación de nefrología.', ['renal']],
            ['Dieta hiperproteica', 'Cicatrización y recuperación posquirúrgica', false, 'Refuerzo proteico en cada tiempo de comida (huevo, pollo, queso fresco, leguminosas).', ['post-qx']],
        ];
        foreach ($types as $i => [$name, $description, $isNpo, $indications, $tags]) {
            DietType::updateOrCreate(['name' => $name], [
                'description' => $description,
                'is_npo' => $isNpo,
                'default_indications' => $indications,
                'tags' => $tags,
                'sort_order' => $i,
                'active' => true,
            ]);
        }

        // Una alergia alimentaria demo en el primer paciente encamado: alimenta el
        // aviso rojo del censo, la lista de cocina y la pestaña Dieta del folio.
        // Va ANTES del guard de órdenes: corre aunque las órdenes ya existan.
        $firstAssignment = Bed::query()->active()->where('status', 'ocupada')
            ->with('currentAssignment')->orderBy('id')->get()
            ->pluck('currentAssignment')->filter()->first();
        if ($firstAssignment?->patient_id) {
            \App\Models\PatientAllergy::firstOrCreate(
                ['patient_id' => $firstAssignment->patient_id, 'substance' => 'Mariscos'],
                ['severity' => 'grave', 'reaction' => 'Anafilaxia'],
            );
        }

        // ── Órdenes demo sobre camas ocupadas ──
        if (DietOrder::exists()) {
            return;
        }

        $medico = User::where('email', 'medico@his.test')->first() ?? User::first();
        $rotation = ['Líquidos claros', 'Dieta blanda', 'Ayuno (NPO)', 'Dieta para diabético (1,800 kcal)', 'Dieta hiposódica'];

        // El ingreso a cama es interactivo (Urgencias); si el demo arranca sin camas
        // ocupadas, se ocupan algunas con episodios recientes para que el censo de
        // dietas (y el de camas) se vea vivo desde el primer boot.
        if (! Bed::query()->active()->where('status', 'ocupada')->exists()) {
            $beds = Bed::query()->active()->where('status', 'disponible')
                ->whereIn('area', ['recuperacion', 'observacion', 'Terapia Intensiva (UCI)'])
                ->orderBy('id')->limit(5)->get();
            $studies = \App\Models\Study::query()->whereNotNull('patient_id')
                ->orderByDesc('id')->limit($beds->count())->get();
            foreach ($beds as $i => $bed) {
                $study = $studies->get($i);
                if (! $study) {
                    break;
                }
                $bed->assignments()->create([
                    'study_id' => $study->id,
                    'patient_id' => $study->patient_id,
                    'assigned_by' => $medico?->id,
                    'assigned_at' => now()->subHours(6 + $i),
                ]);
                $bed->update(['status' => 'ocupada']);
            }
        }

        $occupied = Bed::query()->active()->where('status', 'ocupada')
            ->with('currentAssignment.study')->orderBy('id')->get()
            ->filter(fn (Bed $b) => $b->currentAssignment?->study !== null)
            ->values();

        foreach ($occupied as $i => $bed) {
            // La última cama ocupada queda SIN dieta: alimenta el aviso del tablero.
            if ($i === $occupied->count() - 1 && $occupied->count() > 1) {
                continue;
            }
            $study = $bed->currentAssignment->study;
            $type = DietType::where('name', $rotation[$i % count($rotation)])->first();
            DietOrder::create([
                'study_id' => $study->id,
                'patient_id' => $study->patient_id,
                'diet_type_id' => $type->id,
                'status' => 'activa',
                'restrictions' => $type->name === 'Dieta blanda' ? 'Sin irritantes, sin lácteos' : null,
                'indications' => $type->default_indications,
                'starts_at' => now()->subHours(2 + $i),
                'ordered_by' => $medico?->id,
            ]);
        }
    }
}
