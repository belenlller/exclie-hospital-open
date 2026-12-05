<?php

namespace Tests\Feature;

use App\Support\ViewRegistry;
use Tests\TestCase;

/**
 * El vocabulario que ve el usuario (la clínica, 2026-08-29).
 *
 * Dos decisiones de producto, ancladas aquí para que no se deshagan solas:
 *
 *  1. **«Interpretación» → «Diagnóstico».** *«No me gusta que la clínica diga
 *     interpretación, es mejor que diga Diagnóstico.»* La clínica es una clínica
 *     quirúrgica; «interpretación» es herencia del RIS del que se forkeó.
 *
 *  2. **Un solo término del giro: «procedimiento».** La misma pantalla llamaba a la
 *     misma lista «Bandeja de estudios» y «Bandeja de Procedimientos» —las dos, en el
 *     mismo archivo— y titulaba el panel derecho «Estación de Trabajo Médica», que es
 *     vocabulario de radiología. El menú ya decía «Procedimientos»; ese es el término
 *     que gana, y ahora es el único.
 *
 * ── Qué NO cambió, y por qué esta prueba no lo persigue ──────────────────────
 * Las rutas (`/interpretations`), las tablas, las llaves del registro de vistas
 * (`proc.interpretacion`, `menu.interpretaciones`), los gates (`ver-interpretaciones`)
 * y los nombres de archivo/controlador SIGUEN diciendo «interpretation». Renombrarlos
 * es un refactor de otro tamaño: rompe URLs guardadas, invalida perfiles ya sembrados
 * y toca migraciones. Queda como DEUDA declarada.
 *
 * Por eso el barrido busca la forma ACENTUADA («interpretación», «Interpretación»,
 * «interpretaciones»): el acento solo aparece en prosa para el usuario, nunca en un
 * identificador técnico. Es un separador exacto entre etiqueta y código.
 */
class VocabularioPantallasTest extends TestCase
{
    /** Archivos que el usuario ve: pantallas Vue, impresos y correos. */
    private function archivosVisibles(): array
    {
        $patrones = [
            resource_path('js').'/**/*.vue',
            resource_path('js').'/**/*.js',
            resource_path('views').'/**/*.php',
        ];

        $archivos = [];
        foreach ($patrones as $patron) {
            $archivos = array_merge($archivos, glob($patron, GLOB_BRACE) ?: []);
        }

        // glob no recursa: se completa con un recorrido real de los dos árboles.
        foreach ([resource_path('js'), resource_path('views')] as $raiz) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($raiz));
            foreach ($it as $f) {
                if ($f->isFile() && preg_match('/\.(vue|js|php)$/', $f->getFilename())) {
                    $archivos[] = $f->getPathname();
                }
            }
        }

        return array_values(array_unique($archivos));
    }

    /**
     * 🔴 Ninguna etiqueta visible dice «interpretación». Barre resources/js y
     * resources/views completos: la pantalla, los impresos, los correos y los menús.
     */
    public function test_ninguna_pantalla_impreso_ni_correo_dice_interpretacion(): void
    {
        $ofensores = [];

        foreach ($this->archivosVisibles() as $archivo) {
            $contenido = file_get_contents($archivo);
            foreach (explode("\n", $contenido) as $n => $linea) {
                // El singular ACENTUADO es prosa siempre. El plural no lleva acento y
                // coincide con las llaves técnicas (`menu.interpretaciones`,
                // `ver-interpretaciones`), así que solo cuenta cuando arranca palabra:
                // precedido por punto, guion, raya baja o comilla es un identificador.
                if (preg_match('/[Ii]nterpretaci[óÓ]n|(?<![.\-_\/\'"a-zA-Z])[Ii]nterpretaciones/u', $linea)) {
                    $rel = str_replace(base_path().'/', '', $archivo);
                    $ofensores[] = $rel.':'.($n + 1).' → '.trim($linea);
                }
            }
        }

        $this->assertSame([], $ofensores,
            "Quedaron etiquetas visibles con el vocabulario viejo. La clínica dice «Diagnóstico»:\n"
            .implode("\n", $ofensores));
    }

    /**
     * Las etiquetas del registro de vistas también las lee un humano: son lo que el
     * administrador ve al armar un perfil de acceso.
     */
    public function test_el_registro_de_vistas_etiqueta_diagnostico_no_interpretacion(): void
    {
        $etiquetas = [];
        foreach (ViewRegistry::all() as $def) {
            $etiquetas[$def['key']] = $def['label'];
        }

        $this->assertSame('Diagnóstico', $etiquetas['proc.interpretacion'],
            'La pestaña conserva su LLAVE técnica, pero su etiqueta debe decir Diagnóstico.');
        $this->assertSame('Escribir diagnóstico', $etiquetas['accion.escribir_interpretacion']);
        $this->assertSame('Aprobar/firmar diagnóstico', $etiquetas['accion.aprobar_interpretacion']);

        foreach ($etiquetas as $key => $label) {
            $this->assertDoesNotMatchRegularExpression('/[Ii]nterpretaci[óÓ]n/u', $label,
                "La vista `{$key}` se etiqueta «{$label}»: sigue diciendo interpretación.");
        }
    }

    /**
     * 🔴 Un solo nombre para la bandeja. El defecto medido era que CONVIVÍAN dos
     * («Bandeja de estudios» y «Bandeja de Procedimientos») en el mismo archivo.
     */
    public function test_no_conviven_dos_nombres_para_la_bandeja_ni_queda_estacion_de_trabajo(): void
    {
        $prohibidos = [
            'Bandeja de estudios' => 'la bandeja tiene UN nombre: «Bandeja de Procedimientos».',
            'Bandeja de Estudios' => 'la bandeja tiene UN nombre: «Bandeja de Procedimientos».',
            'Estación de Trabajo' => '«Estación de Trabajo Médica» es vocabulario de radiología.',
            'estación médica' => 'se dice «Bandeja de Procedimientos».',
        ];

        $ofensores = [];
        foreach ($this->archivosVisibles() as $archivo) {
            $contenido = file_get_contents($archivo);
            foreach ($prohibidos as $frase => $porque) {
                if (str_contains($contenido, $frase)) {
                    $ofensores[] = str_replace(base_path().'/', '', $archivo).' → «'.$frase.'»: '.$porque;
                }
            }
        }

        $this->assertSame([], $ofensores, implode("\n", $ofensores));
    }

    /** Y el término que SÍ gana está puesto donde debe estar. */
    public function test_la_pantalla_de_procedimientos_usa_el_termino_del_giro(): void
    {
        $vue = file_get_contents(resource_path('js/Pages/Interpretations.vue'));

        $this->assertStringContainsString('Bandeja de Procedimientos', $vue);
        $this->assertStringContainsString('Expediente del procedimiento', $vue,
            'El panel derecho se llama por lo que es, no «Estación de Trabajo Médica».');
        // La pestaña del editor: la llave sigue siendo `interpretacion`, la etiqueta no.
        $this->assertMatchesRegularExpression(
            '/value="interpretacion">\s*<FileEdit[^>]*\/>\s*Diagnóstico/u',
            $vue,
            'La pestaña del editor debe rotularse «Diagnóstico» conservando su llave técnica.');
    }
}
