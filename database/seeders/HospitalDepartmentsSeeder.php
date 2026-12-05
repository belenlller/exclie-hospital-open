<?php

namespace Database\Seeders;

use App\Models\Bed;
use App\Models\Branch;
use App\Models\ClinicalPhoto;
use App\Models\Equipment;
use App\Models\Modality;
use App\Models\PathologyStudy;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\PriceList;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;

/**
 * Departamentos del hospital real (demo B1–B7 + servicios B9 del
 * recorrido de la demostración): áreas de camas y SILLONES (UCI/UCIN/Intermedia, Hemodiálisis,
 * Quimioterapia, Urgencias, Maternidad), modalidades y servicios (Medicina Nuclear,
 * Laboratorio, Hemodinamia, Rehabilitación...), equipos/salas, Farmacia
 * intrahospitalaria, y el caso DEMO de histopatología con fotos macro/micro.
 * Precios PLACEHOLDER. 100% idempotente (firstOrCreate).
 */
class HospitalDepartmentsSeeder extends Seeder
{
    public function run(): void
    {
        $branch = Branch::first();
        $publico = Payer::where('name', 'Público en General')->first();
        if (! $branch || ! $publico) {
            return;
        }

        // ── Modalidades (departamentos de servicio) ──────────────────────────
        $mods = [];
        foreach ([
            'MN' => 'Medicina Nuclear',
            'LAB' => 'Laboratorio Clínico',
            'HD' => 'Hemodiálisis',
            'ONC' => 'Oncología / Quimioterapia',
            'HMD' => 'Hemodinamia',
            'MAT' => 'Maternidad',
            'REH' => 'Rehabilitación',
            'URG' => 'Urgencias',
        ] as $code => $name) {
            $mods[$code] = Modality::firstOrCreate(['code' => $code], ['name' => $name]);
        }

        // ── Servicios por departamento (precios placeholder) ─────────────────
        $servicios = [
            // Medicina Nuclear / PET-CT (B6) — mismo RIS/PACS de la familia
            ['mod' => 'MN', 'name' => 'PET-CT con FDG', 'price' => 28500, 'interp' => true],
            ['mod' => 'MN', 'name' => 'Gammagrama óseo', 'price' => 8900, 'interp' => true],
            ['mod' => 'MN', 'name' => 'Gammagrama renal (DTPA)', 'price' => 7800, 'interp' => true],
            // Laboratorio (B2)
            ['mod' => 'LAB', 'name' => 'Biometría hemática completa', 'price' => 380, 'interp' => true],
            ['mod' => 'LAB', 'name' => 'Química sanguínea (6 elementos)', 'price' => 520, 'interp' => true],
            ['mod' => 'LAB', 'name' => 'Examen general de orina', 'price' => 220, 'interp' => true],
            ['mod' => 'LAB', 'name' => 'Perfil lipídico', 'price' => 640, 'interp' => true],
            ['mod' => 'LAB', 'name' => 'Hemoglobina glucosilada (HbA1c)', 'price' => 480, 'interp' => true],
            // Hemodiálisis (B4)
            ['mod' => 'HD', 'name' => 'Sesión de hemodiálisis', 'price' => 3200, 'interp' => false],
            // Quimioterapia (B5)
            ['mod' => 'ONC', 'name' => 'Sesión de quimioterapia ambulatoria', 'price' => 6800, 'interp' => false],
            ['mod' => 'ONC', 'name' => 'Aplicación de inmunoterapia', 'price' => 9500, 'interp' => false],
            // Hemodinamia (B9)
            ['mod' => 'HMD', 'name' => 'Cateterismo cardiaco diagnóstico', 'price' => 48000, 'interp' => true],
            ['mod' => 'HMD', 'name' => 'Angioplastia coronaria con stent', 'price' => 125000, 'interp' => true],
            // Maternidad (B9)
            ['mod' => 'MAT', 'name' => 'Paquete de parto', 'price' => 42000, 'interp' => false],
            ['mod' => 'MAT', 'name' => 'Paquete de cesárea', 'price' => 55000, 'interp' => false],
            // Rehabilitación (B9)
            ['mod' => 'REH', 'name' => 'Sesión de rehabilitación física', 'price' => 750, 'interp' => false],
            // Urgencias (B8)
            ['mod' => 'URG', 'name' => 'Consulta de urgencias', 'price' => 1500, 'interp' => false],
        ];
        foreach ($servicios as $sv) {
            $st = StudyType::firstOrCreate(
                ['name' => $sv['name']],
                ['modality_id' => $mods[$sv['mod']]->id, 'is_interpretable' => $sv['interp'], 'active' => true],
            );
            PriceList::firstOrCreate(
                ['study_type_id' => $st->id, 'payer_id' => $publico->id],
                ['price' => $sv['price']],
            );
        }

        // ── Camas y SILLONES por área (la variante clave del hospital real) ──
        $areas = [
            'Terapia Intensiva (UCI)' => ['UCI-1', 'UCI-2', 'UCI-3', 'UCI-4'],
            'Terapia Intensiva Neonatal (UCIN)' => ['UCIN-1', 'UCIN-2', 'UCIN-3'],
            'Terapia Intermedia' => ['TI-1', 'TI-2', 'TI-3'],
            'Hemodiálisis' => ['Sillón HD-1', 'Sillón HD-2', 'Sillón HD-3', 'Sillón HD-4', 'Sillón HD-5', 'Sillón HD-6'],
            'Quimioterapia (infusión)' => ['Sillón QT-1', 'Sillón QT-2', 'Sillón QT-3', 'Sillón QT-4'],
            'Urgencias' => ['URG-1', 'URG-2', 'URG-3', 'Observación-1', 'Observación-2'],
            'Maternidad' => ['MAT-1', 'MAT-2', 'MAT-3'],
        ];
        foreach ($areas as $area => $beds) {
            foreach ($beds as $bed) {
                Bed::firstOrCreate(
                    ['branch_id' => $branch->id, 'name' => $bed],
                    ['area' => $area, 'status' => 'disponible', 'active' => true],
                );
            }
        }

        // ── Equipos / salas (recursos de agenda) por departamento ────────────
        $equipos = [
            ['mod' => 'MN', 'name' => 'PET-CT', 'sort' => 60],
            ['mod' => 'MN', 'name' => 'Gamacámara SPECT', 'sort' => 61],
            ['mod' => 'HMD', 'name' => 'Sala de Hemodinamia', 'sort' => 62],
            ['mod' => 'LAB', 'name' => 'Toma de muestras', 'sort' => 63],
            ['mod' => 'REH', 'name' => 'Gimnasio de Rehabilitación', 'sort' => 64],
        ];
        foreach ($equipos as $eq) {
            Equipment::firstOrCreate(
                ['branch_id' => $branch->id, 'name' => $eq['name']],
                ['modality_id' => $mods[$eq['mod']]->id, 'code' => $eq['name'], 'capacity' => 1, 'sort_order' => $eq['sort'], 'active' => true],
            );
        }

        // ── Farmacia intrahospitalaria (B7) ──────────────────────────────────
        Warehouse::firstOrCreate(
            ['branch_id' => $branch->id, 'name' => 'Farmacia Intrahospitalaria'],
            ['type' => 'general', 'active' => true],
        );

        // ── Caso DEMO de histopatología con FOTOS macro/micro (B1) ──────────
        $this->seedPathologyDemo();
    }

    /** Solicitud de histopatología resuelta (con resultado) + fotos macro/micro. */
    private function seedPathologyDemo(): void
    {
        $patient = Patient::where('paternal_last_name', 'Demo')->where('maternal_last_name', 'Quirúrgico')->first();
        $study = $patient?->studies()->first();
        $medico = User::where('email', 'medico@his.test')->first();
        if (! $study || PathologyStudy::where('study_id', $study->id)->exists()) {
            return;
        }

        PathologyStudy::create([
            'study_id' => $study->id,
            'patient_id' => $patient->id,
            'pathologist_name' => 'Dra. Elena Robles (Patología)',
            'specimen' => 'Fragmentos de cartílago septal y mucosa nasal',
            'type' => 'biopsia',
            'status' => 'resultado',
            'sample_date' => now()->subDay()->toDateString(),
            'diagnosis' => 'Cartílago hialino y mucosa respiratoria con inflamación crónica leve. Sin evidencia de malignidad.',
            'observations' => 'Se procesaron 3 fragmentos. Tinción H&E.',
            'result' => 'Negativo para células neoplásicas.',
            'requested_by' => $medico?->id,
            'registered_by' => $medico?->id,
        ]);

        // Fotos demo (macro/micro) desde los assets empaquetados → disk de uploads.
        $disk = (string) config('filesystems.uploads_disk', 'local');
        foreach ([
            ['file' => 'demo/patologia-macro.jpg', 'cat' => 'patologia_macro', 'nota' => 'Pieza en fresco, 3 fragmentos'],
            ['file' => 'demo/patologia-micro.jpg', 'cat' => 'patologia_micro', 'nota' => 'H&E 40x'],
        ] as $ph) {
            $src = public_path('img/'.$ph['file']);
            if (! is_file($src)) {
                continue;
            }
            $dest = "studies/{$study->id}/clinical-photos/".basename($ph['file']);
            try {
                Storage::disk($disk)->put($dest, (string) file_get_contents($src));
            } catch (\Throwable $e) {
                continue;
            }
            ClinicalPhoto::firstOrCreate(
                ['study_id' => $study->id, 'category' => $ph['cat'], 'original_name' => basename($ph['file'])],
                [
                    'patient_id' => $patient->id,
                    'path' => $dest,
                    'mime' => 'image/jpeg',
                    'size' => @filesize($src) ?: null,
                    'captured_at' => now()->subDay(),
                    'notes' => $ph['nota'],
                    'uploaded_by' => $medico?->id,
                ],
            );
        }
    }
}
