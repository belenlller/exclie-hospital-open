<?php

namespace Database\Seeders;

use App\Models\IncidenceType;
use App\Models\ScheduleTemplate;
use App\Models\ScheduleTemplateDay;
use Illuminate\Database\Seeder;

/**
 * Módulo de Personal: SOLO los catálogos que el módulo necesita para arrancar.
 *
 * ── Lo que este seeder NO hace, y por qué ─────────────────────────────────────
 *
 * 1. 🔴 NO enciende `personal_enabled`. Ni esta bandera ni ninguna otra.
 *
 *    Los seeders corren en CADA arranque del contenedor (ver `docker/entrypoint.sh`:
 *    `SEED_BASE=true` → `ProductionBaseSeeder` en cada boot). Un `Setting::set(...,
 *    true)` aquí no sería «un default de demo»: sería la bandera volviendo a
 *    encenderse sola cada vez que alguien reinicia el servicio, incluso después de
 *    que administración la apagara a mano.
 *
 *    Eso ya pasó en un clon hermano: su `DatabaseSeeder` prendía
 *    `personal_enabled` y el auditor midió `/checador` respondiendo 200 PÚBLICO en
 *    producción. Allá se aceptó —es demo sin PHI—. Aquí NO: el HIS base sirve
 *    his.example.com con personal REAL, y `/checador` es una ruta sin sesión
 *    contra PINes de 4 dígitos (10 000 combinaciones).
 *
 *    El módulo se enciende por MIGRACIÓN (una sola vez) o A MANO desde Configuración
 *    → «Personal y checador». Desde el 29-ago-2026 viene encendido de fábrica en este
 *    repo (`2026_08_29_170100_enable_personal_module`), por decisión de producto; lo que
 *    sigue prohibido para siempre es que lo haga un SEEDER.
 *
 * 2. NO siembra empleados, PINes, NSS, CURP, RFC ni checadas de ejemplo.
 *    Este repo es de un cliente vivo: un dato de prueba con formato válido acaba
 *    pareciendo real, y NSS/CURP/RFC son datos personales con el mismo trato que la
 *    PHI del expediente. La plantilla la captura administración.
 *
 * IDEMPOTENTE POR LÍNEA (no por un candado global): puede encontrarse la siembra
 * completa, a medias o vacía, y en ninguno de los tres casos pisa lo que ya haya —
 * si administración corrigió una hora de la plantilla, se queda corregida.
 */
class PersonalCatalogSeeder extends Seeder
{
    public function run(): void
    {
        // ── Catálogo de incidencias ─────────────────────────────────────────────
        // Genérico y legal, no específico de la clínica: son las figuras de la LFT y
        // del IMSS. `pagada` = cuenta como jornada para el registro aunque no se labore.
        foreach ([
            ['Vacaciones', true],
            ['Incapacidad IMSS', true],
            ['Permiso con goce', true],
            ['Permiso sin goce', false],
            ['Día festivo', true],
            ['Falta justificada', false],
        ] as [$nombre, $pagada]) {
            IncidenceType::firstOrCreate(['nombre' => $nombre], ['pagada' => $pagada, 'activo' => true]);
        }

        // ── Plantillas de horario ───────────────────────────────────────────────
        // ⚠️ PENDIENTE DE VALIDACIÓN con administración: son un punto de partida
        // genérico para que el módulo sirva desde el primer día, NO los turnos
        // acordados de la clínica. Se corrigen desde la BD sin volver a sembrarlas
        // (firstOrCreate no pisa lo ya capturado) y se asignan empleado por empleado.
        $this->plantilla('Matutino administrativo 8-16', [1, 2, 3, 4, 5], '08:00', '16:00', 30);
        $this->plantilla('Vespertino 14-22', [1, 2, 3, 4, 5], '14:00', '22:00', 30);
        // Turno que cruza medianoche: el motor lo soporta y el catálogo lo demuestra.
        $this->plantilla('Turno nocturno 20-08', [1, 3, 5], '20:00', '08:00', 60);
    }

    /** Plantilla + sus días, idempotentes por (nombre) y (plantilla, weekday). */
    private function plantilla(string $nombre, array $weekdays, string $entrada, string $salida, int $descanso): ScheduleTemplate
    {
        $tpl = ScheduleTemplate::firstOrCreate(['nombre' => $nombre], ['activo' => true]);

        foreach ($weekdays as $weekday) {
            ScheduleTemplateDay::firstOrCreate(
                ['template_id' => $tpl->id, 'weekday' => $weekday],
                ['entrada' => $entrada, 'salida' => $salida, 'descanso_min' => $descanso],
            );
        }

        return $tpl->load('days');
    }
}
