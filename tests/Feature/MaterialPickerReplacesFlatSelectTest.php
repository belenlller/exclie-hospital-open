<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * NADIE RECORRE 402 RENGLONES EN UNA LISTA DESPLEGABLE.
 *
 * ── DE DÓNDE SALE ──────────────────────────────────────────────────────────
 * Para agregar una gasa a la receta de un servicio había que recorrer un `<select>` plano con
 * los 402 insumos del catálogo real de la clínica. Con los seis insumos de demostración, esa
 * lista era perfectamente razonable y nadie notó nada; con el catálogo de verdad dejó de ser
 * usable de un día para otro.
 *
 * Y el lugar donde más duele no es Catálogos, que se toca una vez al mes: es **Procedimientos**,
 * buscando una sutura en quirófano con los guantes puestos. Ahí estaba el mismo control, y
 * también en Proveedores y en la receta.
 *
 * Esta prueba es un guardián, no una demostración: impide que el patrón vuelva por copiar y
 * pegar. Si alguien reintroduce un desplegable plano sobre `materials`, falla aquí y no en
 * quirófano.
 */
class MaterialPickerReplacesFlatSelectTest extends TestCase
{
    /** Pantallas donde el catálogo de insumos se elige. */
    private const PANTALLAS = [
        'js/Pages/Catalogs.vue',
        'js/Pages/Suppliers.vue',
        'js/Pages/Interpretations.vue',
    ];

    public function test_ninguna_pantalla_pinta_los_402_insumos_en_un_desplegable(): void
    {
        foreach (self::PANTALLAS as $pantalla) {
            $vista = file_get_contents(resource_path($pantalla));

            // Se busca el patrón exacto que hacía el daño: una <option> por cada insumo del
            // catálogo completo. Los comentarios se retiran para que la documentación de este
            // mismo arreglo no dispare la prueba.
            $sinComentarios = preg_replace('~(//[^\n]*|<!--.*?-->)~s', '', $vista);

            $this->assertFalse(
                (bool) preg_match('~<option\s+v-for="\s*\w+\s+in\s+materials~', $sinComentarios),
                "{$pantalla} vuelve a pintar el catálogo de insumos como lista desplegable plana.",
            );
        }
    }

    public function test_las_tres_pantallas_usan_el_buscador(): void
    {
        foreach (self::PANTALLAS as $pantalla) {
            $this->assertStringContainsString(
                'MaterialPicker',
                file_get_contents(resource_path($pantalla)),
                "{$pantalla} no usa el buscador de insumos.",
            );
        }
    }

    public function test_el_buscador_encuentra_sin_acentos_y_por_palabras_sueltas(): void
    {
        $componente = file_get_contents(resource_path('js/Components/MaterialPicker.vue'));

        // Sin normalizar, «gasa esteril» no encontraría «Gasa estéril 10x10» — que es
        // exactamente como lo va a escribir alguien con prisa.
        $this->assertStringContainsString('normalize(\'NFD\')', $componente);
        $this->assertStringContainsString('palabras.every', $componente,
            'El buscador exige el orden exacto de las palabras.');
        // Y busca también por presentación y categoría, no sólo por nombre.
        $this->assertStringContainsString('m.subcategory', $componente);
    }

    public function test_el_buscador_no_pinta_todo_el_catalogo_de_golpe(): void
    {
        $componente = file_get_contents(resource_path('js/Components/MaterialPicker.vue'));

        $this->assertStringContainsString('props.limit', $componente,
            'Sin tope, el buscador reproduce el problema que vino a resolver.');
        $this->assertStringContainsString('ocultas', $componente,
            'Hay que decir cuántos resultados quedan fuera, o el usuario cree que no existen.');
    }
}
