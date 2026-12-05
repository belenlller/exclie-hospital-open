<?php

namespace Tests\Unit;

use App\Domain\Loyalty\Services\Code128SvgService;
use PHPUnit\Framework\TestCase;

/**
 * El código de barras de la Tarjeta Cliente Frecuente se genera en casa, así que la
 * tabla de patrones tiene que estar cubierta: una sola fila mal copiada produce un
 * código que NINGÚN lector acepta, y eso no se ve hasta que alguien pistolea una
 * tarjeta ya impresa en PVC.
 *
 * La tabla NO se prueba contra una copia —una copia mala se compara igual de bien
 * contra sí misma—. Se prueba por CONSTRUCCIÓN: el test enumera desde cero el
 * conjunto de patrones que el estándar permite y exige que la tabla sea exactamente
 * ese conjunto.
 *
 * No es hipotético: la versión de este servicio en los árboles hermanos trae tres
 * patrones inventados en los índices 83..85 (`112142`, `112241`, `122141`), que
 * recorren +3 los valores 83..102. Su prueba no lo detecta porque solo verifica «6
 * anchos que suman 11», y los tres falsos cumplen las dos cosas. Por eso aquí la
 * verificación es de conjunto y de PARIDAD, no de forma.
 */
class Code128SvgServiceTest extends TestCase
{
    private Code128SvgService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = new Code128SvgService;
    }

    /** @return list<int> */
    private function encode(string $value): array
    {
        $m = (new \ReflectionClass(Code128SvgService::class))->getMethod('encode');

        return $m->invoke($this->svc, $value);
    }

    /** @return list<string> */
    private function patterns(): array
    {
        return (new \ReflectionClass(Code128SvgService::class))->getConstant('PATTERNS');
    }

    /**
     * Los 108 patrones que Code 128 admite, ENUMERADOS AQUÍ y no copiados: 6 elementos
     * de ancho 1..4 que suman 11 módulos, con la propiedad autoverificadora del
     * estándar — la suma de los anchos de BARRA (elementos 1º, 3º y 5º) es PAR.
     *
     * @return array<string,true>
     */
    private function conjuntoValidoDelEstandar(): array
    {
        $valid = [];
        for ($a = 1; $a <= 4; $a++) {
            for ($b = 1; $b <= 4; $b++) {
                for ($c = 1; $c <= 4; $c++) {
                    for ($d = 1; $d <= 4; $d++) {
                        for ($e = 1; $e <= 4; $e++) {
                            for ($f = 1; $f <= 4; $f++) {
                                if ($a + $b + $c + $d + $e + $f !== 11) {
                                    continue;
                                }
                                if (($a + $c + $e) % 2 !== 0) {
                                    continue;   // paridad de barras: no es Code 128
                                }
                                $valid["$a$b$c$d$e$f"] = true;
                            }
                        }
                    }
                }
            }
        }

        return $valid;
    }

    /**
     * Forma: 106 símbolos de 11 módulos en 6 anchos, y el STOP de 13 en 7.
     * Es la verificación DÉBIL (la que el árbol de origen tenía sola); aquí es el piso.
     */
    public function test_la_tabla_de_patrones_cumple_la_forma_del_estandar(): void
    {
        $patterns = $this->patterns();

        $this->assertCount(107, $patterns, 'Code 128 define exactamente 107 símbolos (0..106).');

        foreach ($patterns as $i => $pattern) {
            $expectedLen = $i < 106 ? 6 : 7;
            $expectedSum = $i < 106 ? 11 : 13;

            $this->assertSame($expectedLen, strlen($pattern), "El símbolo $i no tiene $expectedLen anchos.");
            $this->assertSame($expectedSum, array_sum(str_split($pattern)), "El símbolo $i no mide $expectedSum módulos.");

            foreach (str_split($pattern) as $w) {
                $this->assertGreaterThanOrEqual(1, (int) $w, "El símbolo $i tiene un ancho menor a 1.");
                $this->assertLessThanOrEqual(4, (int) $w, "El símbolo $i tiene un ancho mayor a 4.");
            }
        }
    }

    /**
     * PARIDAD — la propiedad autoverificadora de Code 128: en todo símbolo la suma de
     * los anchos de barra es PAR. Es la que caza los tres patrones inventados que
     * traen los árboles hermanos en 83..85, porque esos suman 7.
     */
    public function test_todo_simbolo_cumple_la_paridad_autoverificadora(): void
    {
        foreach ($this->patterns() as $i => $pattern) {
            if ($i >= 106) {
                continue;   // el STOP tiene 7 elementos y queda fuera de la regla
            }

            $barras = (int) $pattern[0] + (int) $pattern[2] + (int) $pattern[4];

            $this->assertSame(
                0,
                $barras % 2,
                "El símbolo $i ($pattern) tiene suma de barras IMPAR ($barras): no es un patrón de Code 128."
            );
        }
    }

    /**
     * La prueba fuerte: la tabla ES el conjunto que el estándar permite. Se enumeran
     * los 108 patrones válidos desde cero y se exige que los 106 símbolos sean
     * exactamente esos menos los dos reservados.
     *
     * `233111` se reserva porque es el prefijo del STOP `2331112` — un lector que lo
     * encontrara seguido de un `2` no podría distinguirlo del fin del código.
     */
    public function test_la_tabla_es_exactamente_el_conjunto_del_estandar(): void
    {
        $valid = $this->conjuntoValidoDelEstandar();
        $this->assertCount(108, $valid, 'Code 128 admite 108 patrones; el estándar usa 106.');

        $simbolos = array_slice($this->patterns(), 0, 106);

        $inventados = array_values(array_diff($simbolos, array_keys($valid)));
        $this->assertSame([], $inventados, 'Hay patrones que NO existen en Code 128: '.implode(', ', $inventados));

        $this->assertCount(106, array_unique($simbolos), 'Hay patrones repetidos en la tabla.');

        // `array_keys` devuelve enteros: PHP convierte las claves numéricas. Se
        // vuelven a string para comparar patrones con patrones.
        $reservados = array_map('strval', array_values(array_diff(array_keys($valid), $simbolos)));
        sort($reservados);
        $this->assertSame(
            ['211133', '233111'],
            $reservados,
            'Los dos patrones que el estándar NO usa deben ser exactamente esos.'
        );
    }

    /** Anclas conocidas: START A/B/C y STOP no dependen de ninguna copia. */
    public function test_los_simbolos_de_control_son_los_del_estandar(): void
    {
        $p = $this->patterns();

        $this->assertSame('212222', $p[0], 'Símbolo 0.');
        $this->assertSame('211412', $p[103], 'START A.');
        $this->assertSame('211214', $p[104], 'START B.');
        $this->assertSame('211232', $p[105], 'START C.');
        $this->assertSame('2331112', $p[106], 'STOP.');
    }

    /**
     * Vector conocido: "1234" en subconjunto C.
     * START C(105) · 12 · 34 · checksum · STOP(106),
     * con checksum = (105 + 12×1 + 34×2) mod 103 = 185 mod 103 = 82.
     */
    public function test_codifica_el_vector_conocido_con_su_digito_de_control(): void
    {
        $this->assertSame([105, 12, 34, 82, 106], $this->encode('1234'));
    }

    /**
     * Segundo vector, en subconjunto B y con el checksum en la zona que los árboles
     * hermanos tienen corrida: "s" es ASCII 115 → símbolo 83.
     * START B(104) · 83 · checksum · STOP, checksum = (104 + 83×1) mod 103 = 84.
     */
    public function test_vector_en_la_zona_que_los_arboles_hermanos_tienen_corrida(): void
    {
        $this->assertSame([104, 83, 84, 106], $this->encode('s'));
    }

    /** Un expediente de longitud par y todo dígitos debe usar C (mitad de ancho). */
    public function test_usa_subconjunto_c_para_expedientes_numericos_pares(): void
    {
        $codes = $this->encode('48472');   // impar → B
        $this->assertSame(104, $codes[0], 'Longitud impar: debe caer a subconjunto B.');

        $codes = $this->encode('484720');  // par → C
        $this->assertSame(105, $codes[0], 'Longitud par y numérica: debe usar subconjunto C.');
        // START + 3 pares + checksum + STOP
        $this->assertCount(6, $codes);
    }

    /** En subconjunto B el símbolo es ASCII − 32. */
    public function test_subconjunto_b_codifica_ascii_imprimible(): void
    {
        $codes = $this->encode('A1');
        $this->assertSame(104, $codes[0]);
        $this->assertSame(ord('A') - 32, $codes[1]);
        $this->assertSame(ord('1') - 32, $codes[2]);
    }

    public function test_el_svg_trae_barras_y_zona_muda(): void
    {
        $svg = $this->svc->svg('48472', height: 70, moduleW: 2, quietZone: 10);

        $this->assertStringStartsWith('<svg', $svg);
        $this->assertStringContainsString('shape-rendering="crispEdges"', $svg);
        $this->assertStringContainsString('<rect', $svg);
        // La primera barra no puede arrancar en x=0: ahí va la zona muda.
        $this->assertStringContainsString('<rect x="20" y="0"', $svg);
    }

    public function test_data_uri_es_svg_base64(): void
    {
        $uri = $this->svc->dataUri('48472');

        $this->assertStringStartsWith('data:image/svg+xml;base64,', $uri);
        $this->assertStringContainsString('<svg', base64_decode(substr($uri, strlen('data:image/svg+xml;base64,'))));
    }

    public function test_rechaza_cadena_vacia(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->svc->svg('   ');
    }

    public function test_rechaza_caracteres_fuera_de_ascii_imprimible(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->svc->svg("exp\x01");
    }
}
