<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * EL SELECTOR DEBE EMITIR EL VALOR CON SU TIPO.
 *
 * ── DE DÓNDE SALE ────────────────────────────────────────────────────────────────────
 * Beta test del 03-sep-2026. En «Editar material» se elegía la categoría
 * «Medicamento» y no pasaba NADA: ni subcategorías, ni campos clínicos, ni el campo de la
 * fracción del art. 226. Reproducido con teclado real, no sólo con automatización.
 *
 * La causa no estaba en la pantalla de inventarios sino en el componente compartido:
 * `@change="$emit('update:modelValue', $event.target.value)"`. El `value` de un `<select>`
 * nativo es SIEMPRE una cadena, aunque la opción se haya escrito `<option :value="c.id">` con
 * un número. Quien recibía comparaba estricto (`c.id === id`) y `"1" === 1` es falso.
 *
 * El costo: sin subcategoría no hay fracción COFEPRIS; sin fracción, el libro de control de
 * medicamentos (art. 226 LGS) se queda vacío para siempre y la receta controlada sale sin
 * renglones aunque la receta lleve Midazolam. Una línea de un componente de UI apagaba una
 * obligación sanitaria.
 *
 * ── QUÉ COMPRUEBA ────────────────────────────────────────────────────────────────────
 * Que el componente no vuelva a emitir la cadena cruda del DOM, y que lea el valor original
 * que Vue guarda en `_value`. Es una prueba de ARCHIVO porque este repo no tiene corredor de
 * pruebas de JavaScript (`package.json` sólo trae `vite build`): más vale una guardia que
 * lee el archivo que ninguna guardia.
 */
class SelectEmitsTypedValueTest extends TestCase
{
    private function select(): string
    {
        $ruta = resource_path('js/Components/ui/select/Select.vue');

        $this->assertFileExists($ruta, 'El componente Select del sistema de diseño no está donde se esperaba.');

        return (string) file_get_contents($ruta);
    }

    public function test_el_select_no_emite_la_cadena_cruda_del_dom(): void
    {
        $this->assertStringNotContainsString(
            "\$emit('update:modelValue', \$event.target.value)",
            $this->select(),
            "El selector volvió a emitir `\$event.target.value`, que SIEMPRE es una cadena.\n".
            "Quien compare con `===` contra un id numérico dejará de funcionar en silencio\n".
            '(sin subcategoría no hay fracción COFEPRIS ni libro de controlados).'
        );
    }

    public function test_el_select_lee_el_valor_original_de_la_opcion(): void
    {
        $this->assertStringContainsString(
            '_value',
            $this->select(),
            'El selector debe leer `_value` de la opción seleccionada: ahí guarda Vue el valor '.
            'con su tipo cuando la opción se declaró con `:value` no-cadena.'
        );
    }

    /**
     * La red de seguridad de la pantalla que sufrió el defecto.
     *
     * No basta con arreglar el componente: la pantalla de inventarios es la que la clínica usa
     * para completar M-021 (175 insumos sin cajón, 0 con fracción declarada), y su comparación
     * debe tolerar que el valor llegue como cadena por cualquier otro camino.
     */
    public function test_el_editor_de_materiales_compara_categorias_por_numero(): void
    {
        $inventario = (string) file_get_contents(resource_path('js/Pages/Inventory.vue'));

        $this->assertStringNotContainsString(
            'this.productCategories.find(c => c.id === id)',
            $inventario,
            'La comparación estricta contra el id de la categoría volvió a `Inventory.vue`.'
        );
        $this->assertMatchesRegularExpression(
            '/productCategories\.find\(c => Number\(c\.id\) === id\)/',
            $inventario,
            'El editor de materiales debe comparar la categoría por número.'
        );
    }
}
