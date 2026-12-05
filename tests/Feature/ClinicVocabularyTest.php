<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * EL VOCABULARIO DE LA CLÍNICA.
 *
 * La clínica es una clínica de cirugía plástica. El sistema nació como RIS de radiología y el
 * lenguaje se quedó pegado en las pantallas: «Interpretados hoy», «Estudios cancelados»,
 * «Demanda por modalidad», «Fecha del estudio». el responsable del producto lo dijo claro el 29-ago-2026: el manual
 * no debe explicar un nombre mal puesto, se arregla el nombre.
 *
 * La limpieza se hizo dos veces (P-045 en agosto y F-05 el 02-sep) porque nada impedía que
 * volviera a entrar. Esta prueba es lo que faltaba: no revisa que el texto sea bonito, revisa
 * que las palabras de OTRO dominio no reaparezcan en lo que la clínica lee.
 */
class ClinicVocabularyTest extends TestCase
{
    /**
     * Palabras de radiología / hospital escuela que no van en las pantallas de esta clínica.
     * La clave es la palabra; el valor, con qué se dice aquí.
     */
    private const PROHIBIDAS = [
        'interpretados' => '«diagnósticos firmados»',
        'interpretación' => '«diagnóstico»',
        'radiólogo' => '«médico»',
        'radióloga' => '«médica»',
    ];

    /**
     * Lo que se revisa: los rótulos que el usuario LEE. No el código, que puede seguir
     * usando `interpretations` en rutas y tablas — renombrar eso rompería URLs guardadas y
     * es un refactor de otro tamaño (deuda anotada).
     *
     * @return array<int, string>
     */
    private function archivosDePantalla(): array
    {
        return array_merge(
            glob(resource_path('js/Pages/*.vue')) ?: [],
            glob(resource_path('js/charts/*.vue')) ?: [],
            glob(app_path('Support/DashboardWidgets.php')) ?: [],
        );
    }

    public function test_las_pantallas_no_usan_vocabulario_de_radiologia(): void
    {
        // `Interpretations.vue` es la pantalla cuyo nombre de archivo y rutas siguen siendo
        // los de origen; sus ETIQUETAS ya dicen «Procedimientos» y «Diagnóstico». Se excluye
        // del barrido de nombres de archivo, no de la regla.
        $hallazgos = [];

        foreach ($this->archivosDePantalla() as $archivo) {
            $contenido = (string) file_get_contents($archivo);
            $nombre = basename($archivo);

            foreach (self::PROHIBIDAS as $palabra => $enSuLugar) {
                // Sólo texto que se RENDERIZA. Dos formas, y las dos exigen que el texto
                // esté CERRADO: entre `>` y `<` sin nada raro en medio (un nodo de texto), o
                // dentro de un `label`/`desc` del catálogo de widgets. Una versión anterior
                // aceptaba cualquier cosa tras un `>` y señalaba comentarios de JavaScript —
                // un aviso en falso enseña a ignorar la prueba.
                $patrones = [
                    '/>\s*([^<>{}\n]*'.preg_quote($palabra, '/').'[^<>{}\n]*?)\s*</iu',
                    '/\'(?:label|desc)\' => \'([^\']*'.preg_quote($palabra, '/').'[^\']*)\'/iu',
                ];

                foreach ($patrones as $patron) {
                    preg_match_all($patron, $contenido, $m);
                    foreach ($m[1] as $texto) {
                        $hallazgos[] = "{$nombre}: “".trim($texto)."” → use {$enSuLugar}";
                    }
                }
            }
        }

        $this->assertSame([], $hallazgos, implode("\n", array_merge(
            ['Vocabulario de otro dominio en pantallas de la clínica.',
             'Se arregla el nombre, no se explica en el manual (decisión de producto, 29-ago-2026):'],
            $hallazgos,
        )));
    }

    public function test_el_tablero_no_ofrece_indicadores_de_un_modulo_que_la_clinica_no_usa(): void
    {
        // «Residentes activos» y «Prácticas por calificar» son del Hospital Escuela. En una
        // clínica sin programa de residentes marcan cero para siempre, y un cero permanente en
        // pantalla hace dudar de los demás números.
        $catalogo = \App\Support\DashboardWidgets::all();

        foreach (['residentes_activos', 'practicas_por_calificar'] as $clave) {
            $widget = collect($catalogo)->firstWhere('key', $clave);
            if ($widget === null) {
                continue; // si algún día se retira del catálogo, mejor
            }

            $this->assertSame(
                ['admin'],
                $widget['profiles'] ?? [],
                "«{$widget['label']}» le está tocando por omisión a un puesto de la clínica"
            );
        }
    }
}
