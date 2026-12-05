<?php

namespace Database\Seeders;

use App\Models\Material;
use App\Models\Setting;
use App\Models\SurgicalTray;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Schema;

/**
 * Dos charolas de EJEMPLO (19-oct-2026) para que la pantalla no nazca vacía y CEYE vea cómo se
 * arma una. Van marcadas `provisional`: el contenido real lo define CEYE (al editarlas pierden
 * la marca). Se siembran UNA sola vez (bandera en settings): si la clínica las borra, no vuelven.
 * Solo usa insumos que existan en el catálogo; lo que no encuentra, lo omite.
 */
class SurgicalTrayExampleSeeder extends Seeder
{
    private const EJEMPLOS = [
        'CH-EJ-01' => ['Charola básica de cirugía menor (ejemplo)', [
            ['consumible', 'Gasas estériles 10x10', 10], ['consumible', 'Compresa esteril', 5],
            ['consumible', 'Hoja de bisturí del 15', 2], ['consumible', 'Sutura nylon 4-0', 2],
            ['consumible', 'Guantes estériles par', 4],
        ]],
        'CH-EJ-02' => ['Charola de rinoplastia (ejemplo)', [
            ['consumible', 'Gasas estériles 10x10', 20], ['consumible', 'Hoja de bisturí del 15', 2],
            ['consumible', 'Hoja de bisturi 11', 1], ['consumible', 'Sutura nylon 5-0', 2],
            ['consumible', 'Jeringa Plastipak 10 mL', 2], ['consumible', 'Guantes estériles par', 4],
        ]],
    ];

    public function run(): void
    {
        if (! Schema::hasTable('surgical_trays') || Setting::get('charolas_ejemplo_sembradas', false)) {
            return;
        }
        foreach (self::EJEMPLOS as $code => [$name, $items]) {
            if (SurgicalTray::where('code', $code)->exists()) {
                continue;
            }
            $tray = SurgicalTray::create([
                'code' => $code, 'name' => $name, 'status' => 'por_esterilizar', 'provisional' => true, 'active' => true,
                'description' => 'Ejemplo del sistema: CEYE define el contenido real (instrumental y consumibles).',
            ]);
            foreach ($items as [$kind, $like, $qty]) {
                $mid = Material::where('name', 'like', $like.'%')->orderBy('id')->value('id');
                if ($mid && ! $tray->items()->where('material_id', $mid)->where('kind', $kind)->exists()) {
                    $tray->items()->create(['kind' => $kind, 'material_id' => $mid, 'quantity' => $qty]);
                }
            }
        }
        Setting::set('charolas_ejemplo_sembradas', true);
    }
}
