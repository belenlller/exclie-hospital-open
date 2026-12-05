<?php

namespace Tests\Support;

/**
 * Detector de rastros de clientes por HUELLAS (sin la lista en claro).
 *
 * La prueba de rastros necesita saber qué nombres buscar, pero escribirlos aquí revelaría justo lo
 * que se quiere ocultar. Por eso el repositorio solo guarda la huella SHA-256 de cada término ya
 * normalizado (minúsculas, sin acentos, sin espacios ni signos), con una sal fija. La lista en claro
 * vive fuera del repositorio, con quien mantiene el producto.
 *
 * Cómo busca:
 *  - Parte el texto en palabras (letras y dígitos), separando también camelCase y el paso de letra a
 *    dígito: «ClinicaNorte», «clínica-norte» y «Clínica Norte» dan la misma secuencia.
 *  - COMPLETOS: una o varias palabras seguidas cuya unión normalizada es exactamente el término.
 *  - PREFIJOS_FRASE: el inicio de una o varias palabras seguidas («Clínica del Nor…»).
 *  - PREFIJOS_PALABRA: el inicio de una sola palabra escrita sin separadores («Ejemplom…»).
 *
 * Límite conocido: una huella no resiste un ataque de diccionario. Quien pruebe candidatos puede
 * confirmar un término corto o adivinable. Sirve para no publicar la lista, no para hacerla secreta.
 *
 * Para agregar un término: `php tools/rastros/huella.php completo "Nombre"` imprime su huella y su
 * longitud; se pegan aquí sin el texto.
 */
final class ClientTraces
{
    /** Sal fija: cambia todas las huellas si se cambia (hay que regenerarlas con tools/rastros/huella.php). */
    public const SAL = 'exclie-hospital-rastros-v1|';

    /** Palabras seguidas que se unen como máximo para comparar. */
    private const MAX_PALABRAS = 8;

    /** @var array<string, true> huella => true */
    private const COMPLETOS = [
        '66698d3f4eaca6280d6fc3226ba9e9d2f975715817e341634603db296e33002f' => true,
        'ea8927765b9e7ad5fbe74eccf1eaafa31172abcd91c0e8734497fae0b5b293b9' => true,
        '25ac5904507c52b871d808b6ce1037bc7f8e82052c784f4dbe65b2fc73ec0def' => true,
        '3c5e39eec4b659dd6949617be59b9db0e3e4bbf3a85c20376e51350972307661' => true,
        'f1144f7eba568e88200e7924d3a76413d069b8f57aedfce0fb5ecf598574fcf4' => true,
        '434011510573ab7ecb622d9a6efe3d9776400154305be35ab4b5638668bff6e3' => true,
        '49fd84e31d11466b473f14e2390fa94b929ef1e7390785536557b3a6b7ec99d1' => true,
        '86fd013d0e0c8f19d6e05d8d847391fdc6cb41ca8cfee817ea17ca72a91b8347' => true,
        '70ad910493852cf07824951f716d8fecad804e332c20818c1c8249920e5511e0' => true,
        '48b30279d8e5f7ec71d0cc6f4b87446e7f5fed0b5942672bdfa1a3a7c48b1675' => true,
        '5f57ba39195f14253597742a4d2427a3775f2ed1329bb340af397898ad05f712' => true,
        'bd1bb6537d7ea407841d1118fca70f9bf0bba96b13160af04815b80b28589511' => true,
        'e2e727e887ecf5a485eee75fb50295b30acbd4b5800e47f77413fa67f828c70d' => true,
        'ea0040909bddaa85bc066a18cd2f59b494678ae2a819cf5d024ffabc538358f7' => true,
        '67398a42ae726c418773834d70f973c0c763bcb4ec98b91039b506a2a886ba63' => true,
        '08e7d919574fb620f0665ffd66623b6819e27927173ca268920e22311a32d1f7' => true,
        '6c8de52b8b8119e0bec2ddaebb4816188b33c400d7081f5970517f8478db6c66' => true,
        'be39b436289476b9b0f3df2e91eb0ebd4d9f5c7822bc8eb924e06a673cf479e0' => true,
        '692d5e3970593e75ced6f3d56b199b0879425d2ac5deb3d4fea5024a936f1092' => true,
        'e2d588e3b975fa78acdf03fbcb83cb51126983d516ab2572f291bdd66182935c' => true,
        'e5fc15d02d2b9c67117c9fd3b66db2f8420fc7861f10d1f8e9d2192d82143737' => true,
        'd29522bd38d143704bc9daf2798ab158c846373f9691a85523cb2e6de0176194' => true,
        'db2441a60e5c0302e41c7f4ece7aa31cbb791db7dc07f309512948211fc1bda6' => true,
        'd77209b503f1f4ed2d195b5071a092296b62cec7819878672010607009cc0d51' => true,
        '388ba268ec5f5f66234ac18feb532f66aaf77a408d4a674c4ca05d996cdf8ad2' => true,
        'dcd7d95524d1d86d360fdaf7a28311338669a5678cd728675a3ea2283e1c0402' => true,
        '0547547dd08d2ef7860f67fe1ae5651882bb6c8fd1dbf4ab02db0f6597b76baf' => true,
        '0403be8ae99fef3f57048dd88d6c04acd3da8fb12b587396483eb2dfd06ad335' => true,
        '03aa135234a8c2d0cf9d7d8c780fb84f67b92a977e46e51a6dd2f2554282fbd0' => true,
        '316346172afa74d9fe6ea3fbf913619a95b4274c940eb24abcbf636b4344b6e6' => true,
        'b229150156f1adb0a135f07e636b26eaed1aa6b3e19ba33e3693b58a0ddcf251' => true,
        'e05cdb4d1491fa11732212a320fde383cc7d80ea04dc40abffcc119adacd1190' => true,
        '53516ffd8697936dc53fb03e374bd1094d1b4035d48e285fe26598dae2582906' => true,
        'e0bf434ae9b611ae65c8a86cd8f4749cc05629099b106c3a7e518612ac344086' => true,
        'e4a465bea1a24d2bae1e1127c3df54240cdedf406dfdf532a3c63b49058aa5cb' => true,
        '77c683f78aacc1443d9f3fbf9635dfe4b25bb4f83011c909b77b99af074cb417' => true,
        '6c10313e3bfff563cc420901a4fc6c96e4c54a6210c29797eb837997f8d2f82b' => true,
        '7e0bf764f0f14bcb9723c0f06b4474eca6ff64323b81bf3302547a44c0eab94c' => true,
        '55d1300f1a6142e1999b0f5da7cbf6aafebe418adbb9e09547fa58c3ee074208' => true,
        'd09b166096565e1968a93818bb0af4733822631040852fe0c623d5bdc3e4c17c' => true,
        '24f854137b2467ab188786d51a406f8ff260ed03870182ae481c51a7762ea7fd' => true,
        '31a7857d3ebfc04f19102bcb8af3502bc30d09f86649c9c55af0e9fdb98cdc11' => true,
        'b025ed2e6f32fa087e9e5af0efe9f3f4694bda85a2b0c3d011c4a8cf088b79e6' => true,
        '4c752e35c61fadba2d3939f3ee91a465c426980cca58f48659837576ab8768a3' => true,
        '612817ca2e2a7ae9dd677ceb6dd3a13d3e76a91ad0bb164b81eedb529b1e6e4b' => true,
        'f2da7a3146cd8437cc84f9ff98c007a5b1582278a7b54557151056ee908193ee' => true,
        '79012b43da096fd1c13d42bb63c4cf28dad733caae4b38bc58bf2e8261bc3626' => true,
        'b07e7a9363cccb69c70434da8f8bc3be15847df093b749167770d1c67e265836' => true,
        '5df7c2a2c486455b4ba87e0dff4c9f67b6550b6f4857e0d8b1e1cb5f3a60cd14' => true,
        'f4a6bbe41b6cec871d40efcb9507f934ecb51f5a8cda4c7449f35e4389731acf' => true,
        '493a7929a5fa72e02c52798adb023acb96901ad14558c0bed4067fe1c9b69f55' => true,
        'fd58ce33a1ea339622b126d7cc4a6d87cbfd3d50f07627c073801a3186c9d82e' => true,
        '78ae0d300c995ce5ed8bee24dad143d47a47528ce1e533b218b524fd1d69c247' => true,
        'a2aa8c66b69a30aef8934628415e0fe14bb2642df6fb67bd1291abc7c94d95b4' => true,
        'd162cef4f064dc2be52260f1493e905d8e6a99923237758095dffdf5995c0f05' => true,
        'ba87cfa57ac52fa503c4dbc6e4369004dacdf1bc35ec8bc48bddc38a050995b8' => true,
        '5e07ab10adcae76faa12c5bca9bbb4df4facbe44d0a87fafba174f0a02590aff' => true,
        'bacc1eae274e15bc745a968b57139977e9b065d83dc6980a152000b17b9557d3' => true,
        '84aa5446b1227eeb3327c227d5eb6a474a83cf39abbc8423d167870a6c7481db' => true,
        'eef78cedcf4d8be519d5df330162999643ba89d588a956983acd37bcae5e1a89' => true,
        '09d81a5ff3221b1fabbbfadb7d79ae26dd7b46d7309092affabae6e17e56c3f4' => true,
        'e771bd6899fb4f0ffa1ef4fca00f515c46e5f75f00dbb6ea885cbd8641ba3d62' => true,
        '822ab34f3586bee504dfca8b8a845a9c94a94a70675f0a74b0468acf40d258b5' => true,
        'ebcdf3373dd0266eaf8f13c149cc0e6625f611c3989ee50e32c9247701f9fabc' => true,
        '8846ef7afa50115d23b3c65237385effdcc859ba67ac16f83cdffab8de7d35b2' => true,
        'f209986cecc09e9d23b4fc520d05ee9b048fc7e9c7a66fbb33180a100cb3d83d' => true,
        '61546cf19abb28ac890905066b96d3069bddafdc4d69f86af58d67fb87118fba' => true,
        'b373391f8e92416890629e9ead533396784f717349ebc296e28be4e6ff634d85' => true,
        'ca3e6d2eea2aa6b5a6891ce1bd168a903b3e3991d02cdda2034c85d4fe3ec0dc' => true,
        'a76aa42be8f5a6310dd379911c0d6d7c8e3cc6f164b718bc8c6abd1387a3ac66' => true,
        'a76aa42be8f5a6310dd379911c0d6d7c8e3cc6f164b718bc8c6abd1387a3ac66' => true,
        'd6af4a058a24ee21a706d38b0cfa3a950361aebf965033c98411f97edd004ee6' => true,
    ];

    /** @var array<int, array<string, true>> longitud del prefijo => [huella => true] */
    private const PREFIJOS_FRASE = [
        18 => ['56f68c3e75a74cb6ec8e1f987e0f6b84dd11f5329f1b4af0852df89ece285917' => true],
        26 => ['ac5b2d36e77e064a9d2072415ccfa00669fbe94c936565a5bab3602435eb1146' => true],
    ];

    /** @var array<int, array<string, true>> longitud del prefijo => [huella => true] */
    private const PREFIJOS_PALABRA = [
        9 => ['a629ad113fe44bcc7470df578c7e73c29b0e4ce9e630814a02c55274816422c4' => true],
    ];

    /** @var array<int, true> longitudes (caracteres normalizados) de los términos completos; filtra antes de calcular huellas */
    private const LONGITUDES = [
        3 => true, 4 => true, 5 => true, 6 => true, 7 => true, 8 => true, 9 => true, 10 => true, 12 => true, 13 => true, 14 => true, 15 => true, 16 => true, 17 => true, 18 => true, 21 => true, 22 => true,
    ];

    /** Minúsculas y sin acentos (á → a, ñ → n, ü → u). */
    public static function fold(string $text): string
    {
        $text = mb_strtolower(mb_scrub($text, 'UTF-8'), 'UTF-8');
        if (class_exists(\Normalizer::class)) {
            $text = (string) \Normalizer::normalize($text, \Normalizer::FORM_D);

            return (string) preg_replace('/\p{Mn}+/u', '', $text);
        }

        return strtr($text, [
            'á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a', 'ã' => 'a', 'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e',
            'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i', 'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o', 'õ' => 'o',
            'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u', 'ñ' => 'n', 'ç' => 'c',
        ]);
    }

    /** Forma normalizada de un término: sin acentos, minúsculas y solo [a-z0-9]. */
    public static function normalize(string $term): string
    {
        return (string) preg_replace('/[^a-z0-9]+/', '', self::fold($term));
    }

    /** Huella de un término ya escrito como se escribe («Clínica Norte»). */
    public static function fingerprint(string $term): string
    {
        return self::hash(self::normalize($term));
    }

    private static function hash(string $normalized): string
    {
        return hash('sha256', self::SAL.$normalized);
    }

    /**
     * Rastros en un texto. Devuelve «línea N: «texto»» por cada coincidencia (el texto es la forma
     * normalizada de lo que se encontró, para poder corregirlo); lista vacía si no hay.
     *
     * @return list<string>
     */
    public static function find(string $text): array
    {
        $hallazgos = [];
        $palabras = [];   // palabras normalizadas, en orden
        $lineas = [];     // línea de cada palabra
        $prefijos = self::PREFIJOS_PALABRA !== [];

        // Línea por línea para no cargar en memoria un arreglo por palabra (los archivos de bloqueo pesan).
        foreach (preg_split('/\n/', mb_scrub($text, 'UTF-8')) ?: [] as $numero => $linea) {
            if ($linea === '' || ! preg_match('/[\p{L}\p{N}]/u', $linea)) {
                continue;
            }
            // Separa camelCase y letra/dígito antes de normalizar: «ClinicaNorte» y «Clínica Norte» quedan iguales.
            $partida = (string) preg_replace('/(?<=\p{Ll})(?=\p{Lu})|(?<=\p{L})(?=\p{N})|(?<=\p{N})(?=\p{L})/u', ' ', $linea);
            preg_match_all('/[a-z0-9]+/', self::fold($partida), $m);
            foreach ($m[0] as $palabra) {
                $palabras[] = $palabra;
                $lineas[] = $numero + 1;
            }

            // Prefijos dentro de una sola palabra escrita sin separadores (sin partir camelCase).
            if ($prefijos) {
                preg_match_all('/[a-z0-9]+/', self::fold($linea), $m2);
                foreach ($m2[0] as $palabra) {
                    foreach (self::PREFIJOS_PALABRA as $l => $huellas) {
                        if (strlen($palabra) >= $l && isset($huellas[self::hash(substr($palabra, 0, $l))])) {
                            $hallazgos[] = self::donde($numero + 1, substr($palabra, 0, $l).'…');
                        }
                    }
                }
            }
        }

        // Una o varias palabras seguidas (pueden cruzar el salto de línea, como un nombre partido).
        $maxLongitud = max(array_merge(array_keys(self::LONGITUDES), array_keys(self::PREFIJOS_FRASE), [0]));
        $n = count($palabras);
        for ($i = 0; $i < $n; $i++) {
            $union = '';
            for ($j = $i; $j < $n && $j < $i + self::MAX_PALABRAS; $j++) {
                $antes = strlen($union);
                $union .= $palabras[$j];
                $largo = strlen($union);

                if (isset(self::LONGITUDES[$largo]) && isset(self::COMPLETOS[self::hash($union)])) {
                    $hallazgos[] = self::donde($lineas[$i], $union);
                }
                foreach (self::PREFIJOS_FRASE as $l => $huellas) {
                    if ($antes < $l && $l <= $largo && isset($huellas[self::hash(substr($union, 0, $l))])) {
                        $hallazgos[] = self::donde($lineas[$i], substr($union, 0, $l).'…');
                    }
                }
                if ($largo >= $maxLongitud) {
                    break;
                }
            }
        }

        return $hallazgos;
    }

    private static function donde(int $linea, string $encontrado): string
    {
        return 'línea '.$linea.': «'.$encontrado.'»';
    }
}
