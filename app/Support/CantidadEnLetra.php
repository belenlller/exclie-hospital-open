<?php

namespace App\Support;

/**
 * CANTIDAD CON LETRA para la receta de medicamento controlado.
 *
 * Por qué existe: en una receta de fracción I–III la cantidad va con número Y con letra. No es
 * un capricho de formato — es la defensa contra el renglón alterado. Un «2» al que se le
 * agrega un cero se vuelve «20»; «dos (2) tabletas» no se puede aumentar con un trazo.
 *
 * ALCANCE DELIBERADAMENTE CORTO. Convierte enteros de 0 a 999 999, que es el rango en el que
 * cabe cualquier cantidad de un medicamento controlado, y las fracciones de media unidad
 * («dos y media tabletas»), que sí ocurren. Nada de decimales arbitrarios, nada de centavos:
 * esto NO es un importe de factura y no debe reutilizarse como tal — el CFDI tiene sus propias
 * reglas de importe con letra y mezclarlas produciría textos legalmente equivocados en los dos.
 *
 * Ortografía del español de México, que es la que revisa un inspector:
 *   · «veintiuno» va junto; «treinta y uno» va separado.
 *   · «cien» a secas, «ciento uno» con complemento.
 *   · «un» (no «uno») cuando acompaña a un sustantivo masculino: «un frasco», «veintiún
 *     comprimidos». Por eso el apócope es un parámetro y no una suposición.
 */
final class CantidadEnLetra
{
    private const UNIDADES = [
        0 => 'cero', 1 => 'uno', 2 => 'dos', 3 => 'tres', 4 => 'cuatro', 5 => 'cinco',
        6 => 'seis', 7 => 'siete', 8 => 'ocho', 9 => 'nueve', 10 => 'diez',
        11 => 'once', 12 => 'doce', 13 => 'trece', 14 => 'catorce', 15 => 'quince',
        16 => 'dieciséis', 17 => 'diecisiete', 18 => 'dieciocho', 19 => 'diecinueve',
        20 => 'veinte', 21 => 'veintiuno', 22 => 'veintidós', 23 => 'veintitrés',
        24 => 'veinticuatro', 25 => 'veinticinco', 26 => 'veintiséis', 27 => 'veintisiete',
        28 => 'veintiocho', 29 => 'veintinueve',
    ];

    private const DECENAS = [
        3 => 'treinta', 4 => 'cuarenta', 5 => 'cincuenta', 6 => 'sesenta',
        7 => 'setenta', 8 => 'ochenta', 9 => 'noventa',
    ];

    private const CENTENAS = [
        1 => 'ciento', 2 => 'doscientos', 3 => 'trescientos', 4 => 'cuatrocientos',
        5 => 'quinientos', 6 => 'seiscientos', 7 => 'setecientos', 8 => 'ochocientos',
        9 => 'novecientos',
    ];

    /**
     * Cantidad con letra, lista para el renglón de la receta.
     *
     * @param  float  $cantidad  cantidad prescrita (admite .5 → «y media»)
     * @param  bool   $apocope   true = «un frasco» (delante de sustantivo); false = «uno»
     */
    public static function de(float $cantidad, bool $apocope = true): string
    {
        // Negativo no significa nada en una receta: se rotula, no se inventa un texto.
        if ($cantidad < 0) {
            return 'cantidad inválida';
        }

        $entero = (int) floor($cantidad);
        $resto = round($cantidad - $entero, 2);

        // Fuera del rango que este conversor sabe decir: NO se aproxima ni se inventa.
        // Antes que un texto legal equivocado, el número tal cual.
        if ($entero > 999999) {
            return (string) $cantidad;
        }

        $texto = self::entero($entero, $apocope);

        // La media unidad es la única fracción que aparece de verdad en una receta
        // («media tableta cada 8 horas»). Cualquier otro decimal se dice tal cual para no
        // fabricar un texto que el papel no admitiría.
        if (abs($resto - 0.5) < 0.001) {
            $texto = $entero === 0 ? 'media' : $texto.' y media';
        } elseif ($resto > 0.001) {
            $texto .= ' con '.rtrim(rtrim(number_format($resto, 2, '.', ''), '0'), '.');
        }

        return $texto;
    }

    /** Entero 0–999 999 con letra. */
    private static function entero(int $n, bool $apocope): string
    {
        if ($n < 1000) {
            return self::hasta999($n, $apocope);
        }

        $miles = intdiv($n, 1000);
        $resto = $n % 1000;

        // «mil», no «un mil». El millar en singular no lleva el uno delante.
        $prefijo = $miles === 1 ? 'mil' : self::hasta999($miles, true).' mil';

        return $resto === 0 ? $prefijo : $prefijo.' '.self::hasta999($resto, $apocope);
    }

    /** Entero 0–999 con letra. */
    private static function hasta999(int $n, bool $apocope): string
    {
        if ($n === 100) {
            return 'cien'; // «cien» a secas; con complemento es «ciento…»
        }

        if ($n >= 100) {
            $centena = self::CENTENAS[intdiv($n, 100)];
            $resto = $n % 100;

            return $resto === 0 ? $centena : $centena.' '.self::hasta999($resto, $apocope);
        }

        if ($n < 30) {
            $palabra = self::UNIDADES[$n];

            // Apócope: «un comprimido», «veintiún comprimidos».
            if ($apocope && $n === 1) {
                return 'un';
            }
            if ($apocope && $n === 21) {
                return 'veintiún';
            }

            return $palabra;
        }

        $decena = self::DECENAS[intdiv($n, 10)];
        $unidad = $n % 10;

        return $unidad === 0 ? $decena : $decena.' y '.self::hasta999($unidad, $apocope);
    }
}
