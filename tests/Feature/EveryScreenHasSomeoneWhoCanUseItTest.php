<?php

namespace Tests\Feature;

use App\Models\AccessProfile;
use App\Support\ViewRegistry;
use Database\Seeders\AccessProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * TODA PANTALLA DE TRABAJO TIENE A ALGUIEN QUE PUEDE USARLA.
 *
 * ── DE DÓNDE SALE ────────────────────────────────────────────────────────────────────
 * Beta test del 03-sep-2026. `menu.agenda_qx` estaba en 'ver' para Admisión y para
 * Médico, y en 'editar' para NADIE: la única cuenta capaz de programar una cirugía era el
 * administrador del sistema. Nadie lo notó porque cada perfil, mirado por separado, se veía
 * razonable — el hueco sólo aparece mirando la matriz COMPLETA y preguntando «¿quién hace
 * este trabajo?».
 *
 * Y el precio era doble: el manual entregado a la clínica entrenaba a Admisión para agendar,
 * así que el material de entrenamiento enseñaba un flujo que el sistema prohibía.
 *
 * ── QUÉ COMPRUEBA ────────────────────────────────────────────────────────────────────
 * Que las pantallas donde la clínica TRABAJA tengan al menos un puesto no-administrador que
 * pueda crear. Que el administrador pueda todo no cuenta: si la respuesta a «¿quién agenda?»
 * es «el dueño del sistema», el sistema no está repartido, está centralizado en una persona.
 *
 * ── LO QUE NO COMPRUEBA ──────────────────────────────────────────────────────────────
 * La lista de abajo es de pantallas de OPERACIÓN diaria, no todo el registro: hay vistas que
 * legítimamente son sólo del administrador (perfiles de acceso, configuración) y otras que
 * son de consulta (reportes, corte). Agregar una llave aquí es afirmar «este trabajo lo hace
 * alguien de la clínica todos los días», y esa afirmación se toma a propósito.
 */
class EveryScreenHasSomeoneWhoCanUseItTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Pantallas de trabajo diario y quién se espera que las use.
     *
     * @var array<string, string>
     */
    private const OPERACION = [
        'menu.agenda_qx' => 'programar una cirugía',
        'menu.worklist' => 'recibir y cobrar al paciente del día',
        'menu.pacientes' => 'dar de alta a una paciente',
        // `menu.interpretaciones` NO va en la lista: su 'crear' no gatea ninguna ruta. El
        // trabajo del expediente se reparte por pestaña (`proc.interpretacion`,
        // `proc.materiales`, `proc.recetas`…), y esas llaves sí están en los perfiles que
        // hacen ese trabajo. Exigirlo aquí sería pedir un permiso que no abre nada.
        'menu.inventarios' => 'mover existencias del almacén',
        'menu.bitacoras' => 'llevar la bitácora del turno',
    ];

    public function test_ningun_trabajo_diario_depende_solo_del_administrador(): void
    {
        $this->seed(AccessProfileSeeder::class);

        $huerfanas = [];

        foreach (self::OPERACION as $vista => $trabajo) {
            if (! in_array('crear', ViewRegistry::capsFor($vista), true)) {
                continue; // vista de sólo lectura por diseño: no hay nada que crear
            }

            $puestos = AccessProfile::query()
                ->where('is_admin', false)
                ->whereHas('capabilities', fn ($c) => $c
                    ->where('view_key', $vista)
                    ->where('capability', 'crear')
                    ->where('enabled', true))
                ->pluck('name');

            if ($puestos->isEmpty()) {
                $huerfanas[] = "  · {$vista} — nadie puede {$trabajo}";
            }
        }

        $this->assertSame([], $huerfanas, implode("\n", array_merge(
            ['Hay trabajo diario que SOLO puede hacer el administrador del sistema:'],
            $huerfanas,
            ['',
                'El día que la clínica opere con sus perfiles reales, ese trabajo se detiene y',
                'la pantalla ni siquiera explica por qué (así se encontró BT-020: Admisión llenó',
                'trece campos de una cirugía y recibió un 403 en blanco).',
                'Decide: dale la capacidad al puesto que hace el trabajo, o quita la llave de',
                'la lista de esta prueba con el motivo.'],
        )));
    }

    /**
     * El caso concreto que lo destapó, fijado aparte: el manual de Admisión dice «agendar».
     * Si alguien vuelve a bajar `menu.agenda_qx` a sólo lectura, esto lo dice con nombre.
     */
    public function test_admision_puede_agendar_como_promete_su_manual(): void
    {
        $this->seed(AccessProfileSeeder::class);

        $admision = AccessProfile::where('slug', 'admision')->firstOrFail();

        $this->assertTrue(
            $admision->capabilities()
                ->where('view_key', 'menu.agenda_qx')
                ->where('capability', 'crear')
                ->where('enabled', true)
                ->exists(),
            'Admisión no puede agendar, y su manual la entrena para hacerlo.'
        );
    }
}
