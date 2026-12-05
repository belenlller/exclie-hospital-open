<?php

namespace Database\Seeders;

use App\Models\TherapyType;
use Illuminate\Database\Seeder;

/**
 * Punto de partida del catálogo de TERAPIAS DE REHABILITACIÓN (especificación de la clínica, §3).
 *
 * Esto es ESTRUCTURA, no datos del cliente: siembra las técnicas de rehabilitación
 * posquirúrgica más comunes para que el consultorio tenga dónde capturar desde el día uno.
 * La lista es SUYA: se edita, se amplía y se da de baja desde Catálogos → Terapias.
 *
 * Idempotente POR LÍNEA (`firstOrCreate` por nombre): NUNCA pisa un renombre, una duración
 * ajustada ni una baja hecha por la unidad. Correrlo diez veces deja la base igual que
 * correrlo una — que es la única forma de poder llamarlo desde `DatabaseSeeder` sin miedo.
 */
class TherapyTypeSeeder extends Seeder
{
    /** nombre => [minutos típicos, para qué sirve] */
    private const TERAPIAS = [
        'Drenaje linfático manual' => [60, 'Reducción de edema posquirúrgico; sesiones seriadas.'],
        'Masaje reductivo / modelador' => [45, 'Modelado de contorno en el posoperatorio tardío.'],
        'Ultracavitación' => [45, 'Aparatología para tejido adiposo residual.'],
        'Radiofrecuencia corporal' => [45, 'Tensado cutáneo posquirúrgico.'],
        'Presoterapia' => [30, 'Compresión secuencial para retorno venoso y linfático.'],
        'Carboxiterapia' => [30, 'Manejo de fibrosis y adherencias.'],
        'Ejercicio terapéutico / movilidad' => [45, 'Recuperación de arco de movimiento y fuerza.'],
        'Rehabilitación de cicatriz' => [30, 'Manejo de fibrosis, adherencias y sensibilidad de la cicatriz.'],
    ];

    public function run(): void
    {
        $sort = 0;
        foreach (self::TERAPIAS as $nombre => [$minutos, $descripcion]) {
            $sort += 10;
            TherapyType::firstOrCreate(
                ['name' => $nombre],
                [
                    'description' => $descripcion,
                    'default_minutes' => $minutos,
                    'sort' => $sort,
                    'active' => true,
                ],
            );
        }
    }
}
