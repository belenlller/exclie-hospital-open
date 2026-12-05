<?php

namespace App\Domain\Loyalty\Services;

/**
 * Generador de códigos de barras **Code 128** en SVG, en PHP puro.
 *
 * Existe para que la Tarjeta Cliente Frecuente se pueda imprimir sin sumar una
 * dependencia nueva: Code 128 es un estándar cerrado y su tabla de anchos cabe en
 * este archivo. Sale en SVG porque el mismo string sirve para el print del
 * navegador y para dompdf, y no se pixela al escalar — un código borroso no lo lee
 * el escáner de ventanilla.
 *
 * Se usa el subconjunto **C** cuando la entrada es numérica de longitud par —el
 * caso de un expediente— y **B** en cualquier otro caso. C empaqueta dos dígitos
 * por símbolo: el código sale a la mitad de ancho, que es lo que permite que quepa
 * en los milímetros de una CR-80.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * POR QUÉ LA TABLA NO SE COPIÓ DE OTRO ÁRBOL
 *
 * La versión de este mismo servicio que corre en los sistemas hermanos trae la
 * tabla CORROMPIDA: en los índices 83, 84 y 85 tiene `112142`, `112241` y `122141`,
 * que **no son patrones de Code 128**. Esas tres inserciones recorren +3 todos los
 * valores 83..102 y dejan fuera `114131`, `311141` y `411131`. Como el dígito de
 * control es mod 103, alrededor de **1 de cada 5 tarjetas** saldría con un símbolo
 * inválido — en PVC ya pagado, y sin que nadie lo note hasta pistolear.
 *
 * La prueba del árbol de origen no lo detecta porque solo verifica «6 anchos que
 * suman 11 módulos», y los tres patrones falsos cumplen las dos cosas.
 *
 * Esta tabla se validó por CONSTRUCCIÓN, no contra una copia: de los 216 patrones
 * posibles de 11 módulos en 6 elementos de ancho 1..4, exactamente **108** cumplen
 * la propiedad autoverificadora de Code 128 (la suma de los anchos de BARRA es
 * siempre PAR). El estándar usa 106 de esos 108; los dos reservados resultan ser
 * `211133` y `233111` — y `233111` es literalmente el prefijo del STOP `2331112`,
 * que es justo la razón por la que se reserva. `Code128SvgServiceTest` vuelve a
 * hacer esa enumeración desde cero en cada corrida, así que una tabla mal editada
 * no puede volver a pasar inadvertida.
 * ─────────────────────────────────────────────────────────────────────────────
 *
 * @see https://en.wikipedia.org/wiki/Code_128
 */
final class Code128SvgService
{
    /**
     * Anchos de barra/espacio de los 107 símbolos de Code 128 (0..106).
     * Cada string son 6 dígitos: barra, espacio, barra, espacio, barra, espacio.
     * Los índices 103..105 son START A/B/C y el 106 es el STOP (7 anchos, 13 módulos).
     */
    private const PATTERNS = [
        '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
        '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
        '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
        '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
        '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
        '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
        '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
        '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
        '111242', '121142', '121241', '114212', '124112', '124211', '411212',
        '421112', '421211', '212141', '214121', '412121', '111143', '111341', '131141', '114113', '114311',
        // 100..106 — los tres últimos antes de STOP son START A, START B y START C.
        '411113', '411311', '113141', '114131', '311141', '411131', '211412', '211214', '211232', '2331112',
    ];

    private const START_B = 104;

    private const START_C = 105;

    private const STOP = 106;

    /**
     * Devuelve el código de barras como data URI de SVG, listo para un `<img src="…">`.
     *
     * @param  string  $value  lo que se codifica (para nosotros: el expediente)
     * @param  int  $height  alto del área de barras, en px del viewBox
     * @param  int  $moduleW  ancho del módulo más angosto, en px del viewBox
     * @param  int  $quietZone  zona muda a cada lado, en módulos (el estándar pide
     *                          10; sin ella muchos lectores no enganchan)
     */
    public function dataUri(string $value, int $height = 70, int $moduleW = 2, int $quietZone = 10): string
    {
        return 'data:image/svg+xml;base64,'.base64_encode($this->svg($value, $height, $moduleW, $quietZone));
    }

    /** El SVG en crudo (útil para pruebas y para incrustarlo inline). */
    public function svg(string $value, int $height = 70, int $moduleW = 2, int $quietZone = 10): string
    {
        $codes = $this->encode($value);
        $bars = '';
        $x = $quietZone * $moduleW;

        foreach ($codes as $code) {
            $pattern = self::PATTERNS[$code];
            $isBar = true;               // todo símbolo arranca con barra
            foreach (str_split($pattern) as $width) {
                $w = (int) $width * $moduleW;
                if ($isBar) {
                    $bars .= '<rect x="'.$x.'" y="0" width="'.$w.'" height="'.$height.'"/>';
                }
                $x += $w;
                $isBar = ! $isBar;
            }
        }

        $total = $x + ($quietZone * $moduleW);

        // shape-rendering=crispEdges: sin antialias las barras quedan con borde
        // limpio, que es lo que necesita el lector láser.
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.$total.' '.$height.'" '
            .'width="'.$total.'" height="'.$height.'" shape-rendering="crispEdges">'
            .'<rect x="0" y="0" width="'.$total.'" height="'.$height.'" fill="#ffffff"/>'
            .'<g fill="#000000">'.$bars.'</g>'
            .'</svg>';
    }

    /**
     * Traduce el texto a la lista de símbolos, incluido el dígito de control.
     *
     * @return list<int>
     */
    private function encode(string $value): array
    {
        $value = trim($value);
        if ($value === '') {
            throw new \InvalidArgumentException('Code128: no se puede codificar una cadena vacía.');
        }

        // Subconjunto C solo si es todo dígitos Y de longitud par: si es impar, C no
        // puede representarlo sin cambiar de subconjunto a media cadena, y no vale la
        // pena esa complejidad para el ahorro de un símbolo.
        $useC = ctype_digit($value) && strlen($value) % 2 === 0;

        $codes = [$useC ? self::START_C : self::START_B];

        if ($useC) {
            foreach (str_split($value, 2) as $pair) {
                $codes[] = (int) $pair;          // en C, el valor del símbolo ES el par de dígitos
            }
        } else {
            foreach (str_split($value) as $char) {
                $ord = ord($char);
                if ($ord < 32 || $ord > 126) {
                    throw new \InvalidArgumentException('Code128 (B): carácter fuera del rango imprimible ASCII.');
                }
                $codes[] = $ord - 32;            // en B, el símbolo es ASCII − 32
            }
        }

        // Dígito de control: suma ponderada por la posición (el START pesa 1),
        // módulo 103. Sin él ningún lector acepta el código.
        $sum = $codes[0];
        for ($i = 1, $n = count($codes); $i < $n; $i++) {
            $sum += $codes[$i] * $i;
        }
        $codes[] = $sum % 103;
        $codes[] = self::STOP;

        return $codes;
    }
}
