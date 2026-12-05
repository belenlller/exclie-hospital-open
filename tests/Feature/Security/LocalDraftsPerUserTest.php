<?php

namespace Tests\Feature\Security;

use Tests\TestCase;

/**
 * Revisión de seguridad 2026-11-25 (segunda mitad): datos clínicos en el almacenamiento del
 * navegador.
 *
 * `useAutosave` guarda el borrador del diagnóstico, de la nota del expediente y de la nota
 * quirúrgica también en localStorage. La llave no llevaba usuario y nada la borraba al salir:
 * en un equipo compartido, la siguiente persona que abría ese formulario recibía «hay un
 * borrador» con el texto clínico de la anterior. No hay pruebas de JavaScript en este repo
 * (y `package.json` no se toca), así que se vigila el código fuente, igual que
 * `QuickAccessLoginTest` vigila el JS del login.
 */
class LocalDraftsPerUserTest extends TestCase
{
    public function test_el_respaldo_local_lleva_el_usuario_en_la_llave(): void
    {
        $js = file_get_contents(resource_path('js/composables/useAutosave.js'));

        $this->assertDoesNotMatchRegularExpression('/const localKey = `his\.draft\.\$\{formKey\}`/', $js, 'la llave sin usuario volvió');
        $this->assertMatchesRegularExpression('/const localKey = `\$\{prefijoDe\(usePage\(\)\.props\.auth\?\.user\?\.id\)\}\$\{formKey\}`/', $js);
        $this->assertStringContainsString('export function limpiarBorradoresLocales(', $js);
    }

    public function test_al_salir_y_al_entrar_se_limpian_los_borradores_locales(): void
    {
        $layout = file_get_contents(resource_path('js/Layouts/AppLayout.vue'));

        $this->assertMatchesRegularExpression('/const logout = \(\) => \{\s*limpiarBorradoresLocales\(\);\s*router\.post\(\'\/logout\'\);/', $layout);
        $this->assertMatchesRegularExpression('/onMounted\(\(\) => \{[^}]*limpiarBorradoresLocales\(user\.value\?\.id \?\? null\);/s', $layout);
    }
}
