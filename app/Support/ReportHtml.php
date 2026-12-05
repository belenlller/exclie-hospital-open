<?php

namespace App\Support;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Text;

/**
 * Texto del reporte de interpretación listo para imprimirse en el PDF.
 *
 * Un reporte capturado en la aplicación es texto plano: se escapa y sus saltos de línea pasan a
 * `<br />`. Un reporte importado de otro sistema puede venir en HTML; ese HTML NO se imprime tal
 * cual: se vuelve a armar desde cero con una lista cerrada de etiquetas de formato y sin un solo
 * atributo. Sale todo lo demás: `script`, `style`, `link`, `img`, `iframe`, `object`, `meta`, `base`,
 * `svg` y comentarios; y en las etiquetas que se quedan, `style`, `class`, `on*`, `src`, `href` y
 * cualquier otro atributo.
 *
 * Por qué importa en un PDF: dompdf aplica el CSS que encuentre, carga imágenes de rutas locales y,
 * con su configuración por omisión (`enable_javascript`), copia el contenido de
 * `<script type="text/javascript">` al PDF como JavaScript que ejecuta el visor del paciente. Quien
 * puede escribir una interpretación no debe poder meter nada de eso en el documento que se entrega.
 */
final class ReportHtml
{
    /** Etiquetas de formato que se conservan, siempre sin atributos. */
    public const ETIQUETAS_PERMITIDAS = [
        'p', 'br', 'b', 'strong', 'i', 'em', 'u', 'sub', 'sup',
        'ul', 'ol', 'li', 'h1', 'h2', 'h3', 'h4',
        'table', 'thead', 'tbody', 'tr', 'th', 'td',
    ];

    /** Etiquetas que salen junto con todo su contenido: código, estilos, recursos y controles. */
    private const ETIQUETAS_DESCARTADAS = [
        'script', 'style', 'link', 'meta', 'base', 'head', 'title',
        'img', 'picture', 'source', 'track', 'audio', 'video', 'canvas',
        'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'param',
        'svg', 'math', 'template', 'noscript', 'noembed', 'noframes', 'xmp', 'plaintext',
        'textarea', 'select', 'option', 'optgroup', 'button', 'input',
    ];

    /**
     * Bloques que no se conservan pero separan renglones: se quita la etiqueta, se queda el texto y
     * se agrega un salto para que dos valores no queden pegados («Glucosa 90Urea 30»).
     */
    private const BLOQUES_CON_SALTO = [
        'div', 'section', 'article', 'aside', 'header', 'footer', 'main', 'nav',
        'blockquote', 'pre', 'address', 'center', 'h5', 'h6', 'dt', 'dd',
        'figure', 'figcaption', 'hr',
    ];

    private const NS_HTML = 'http://www.w3.org/1999/xhtml';

    /**
     * Lo que imprime el PDF en el cuerpo del reporte: texto plano escapado o HTML limpio.
     */
    public static function paraPdf(?string $texto): string
    {
        $texto = (string) $texto;

        return self::pareceHtml($texto) ? self::limpiar($texto) : nl2br(e($texto));
    }

    /** Mismo criterio que usaba la vista: hay al menos una etiqueta que abre con letra. */
    public static function pareceHtml(string $texto): bool
    {
        return preg_match('/<[a-z][^>]*>/i', $texto) === 1;
    }

    /**
     * Rearma `$html` solo con ETIQUETAS_PERMITIDAS y sin atributos. El texto se escapa siempre, así
     * que una entidad como `&lt;script&gt;` vuelve a salir como texto y nunca como etiqueta.
     */
    public static function limpiar(string $html): string
    {
        // Analizador HTML5 nativo (PHP 8.4): interpreta el texto igual que un navegador o dompdf,
        // incluidas etiquetas sin cerrar, mayúsculas y atributos sin comillas.
        $documento = HTMLDocument::createFromString(
            '<!DOCTYPE html><html><head></head><body>'.$html.'</body></html>',
            LIBXML_NOERROR,
            'UTF-8',
        );
        $cuerpo = $documento->body;
        if ($cuerpo === null) {
            return '';
        }

        $permitidas = array_flip(self::ETIQUETAS_PERMITIDAS);
        $descartadas = array_flip(self::ETIQUETAS_DESCARTADAS);
        $bloques = array_flip(self::BLOQUES_CON_SALTO);

        // Recorrido con pila propia, sin recursión: un anidamiento de miles de niveles no agota la
        // pila de PHP. En la pila van nodos por visitar o cadenas ya listas (cierres de etiqueta).
        $salida = '';
        $pila = array_reverse(iterator_to_array($cuerpo->childNodes, false));

        while ($pila !== []) {
            $nodo = array_pop($pila);

            if (is_string($nodo)) {
                $salida .= $nodo;

                continue;
            }

            if ($nodo instanceof Text) {
                $salida .= e($nodo->data);

                continue;
            }

            // Comentarios, instrucciones de proceso y cualquier otro nodo que no sea texto ni elemento.
            if (! $nodo instanceof Element) {
                continue;
            }

            $etiqueta = strtolower($nodo->localName);

            // Lo que no es HTML (SVG, MathML) o está en la lista negra sale con todo su contenido.
            if ($nodo->namespaceURI !== self::NS_HTML || isset($descartadas[$etiqueta])) {
                continue;
            }

            if ($etiqueta === 'br') {
                $salida .= '<br>';

                continue;
            }

            if (isset($permitidas[$etiqueta])) {
                $salida .= '<'.$etiqueta.'>';
                $pila[] = '</'.$etiqueta.'>';
            } elseif (isset($bloques[$etiqueta])) {
                $pila[] = '<br>';
            }
            // Cualquier otra etiqueta (a, span, font, form…) se quita y se queda solo su contenido.

            foreach (array_reverse(iterator_to_array($nodo->childNodes, false)) as $hijo) {
                $pila[] = $hijo;
            }
        }

        return $salida;
    }
}
