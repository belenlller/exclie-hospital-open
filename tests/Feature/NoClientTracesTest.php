<?php

namespace Tests\Feature;

use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\Support\ClientTraces;
use Tests\TestCase;

/**
 * NINGÚN RASTRO DE CLIENTES REALES EN EL PRODUCTO.
 *
 * El sistema es de marca blanca y se enseña a clínicas y hospitales que compiten entre sí: en el
 * repositorio no puede quedar el nombre de ningún cliente ni prospecto, sus sedes, convenios,
 * direcciones o datos fiscales, ni nombres de personas del equipo o rutas internas de servidores. Falla en cuanto reaparece uno, en
 * el contenido o en el nombre de un archivo, en cualquier carpeta del repositorio (también en tests/).
 *
 * La lista no está aquí en claro: son huellas (Tests\Support\ClientTraces). Para agregar un término,
 * `php tools/rastros/huella.php completo "Nombre"` y pegar la huella en ClientTraces.
 *
 * Única excepción: las líneas de aviso de derechos de autor («Copyright (C) 2026 Titular»), que
 * nombran al titular a propósito. Fuera de esas líneas su nombre sigue prohibido.
 */
class NoClientTracesTest extends TestCase
{
    /** Carpetas y archivos que no se revisan: dependencias, compilados y datos locales. */
    private const EXCLUIDAS = ['.git', 'vendor', 'node_modules', 'storage', 'bootstrap/cache', 'public/build',
        '.phpunit.result.cache', '.phpunit.cache'];

    /**
     * Catálogos OFICIALES de dominio público, copiados tal cual de su fuente (ver
     * docs/compliance/catalogos-dgis/README.md): traen los 2,478 municipios del país, y entre ellos
     * nombres de lugar que en esta lista son rastro de una dirección. No son datos de clientes.
     */
    private const CATALOGOS_OFICIALES = ['resources/data/sinba/catalogos_dgis.php'];

    /** Línea de aviso de derechos de autor: se vacía antes de buscar (conserva la numeración). */
    private const AVISO_DE_DERECHOS = '/^Copyright \(C\) \d{4}(?:-\d{4})? [^\n]*$/m';

    /** Binarios: solo se revisa su nombre. */
    private const BINARIOS = ['png', 'jpg', 'jpeg', 'gif', 'ico', 'webp', 'ttf', 'otf', 'woff', 'woff2', 'wasm', 'sqlite', 'zip', 'pdf', 'xlsx'];

    public function test_no_reaparecen_nombres_ni_datos_de_clientes(): void
    {
        $hallazgos = [];

        foreach ($this->archivos() as $relativo => $ruta) {
            foreach (ClientTraces::find($relativo) as $h) {
                $hallazgos[] = "{$relativo} (nombre del archivo): {$h}";
            }
            if (in_array(strtolower(pathinfo($relativo, PATHINFO_EXTENSION)), self::BINARIOS, true)
                || in_array($relativo, self::CATALOGOS_OFICIALES, true)) {
                continue;
            }
            $contenido = (string) preg_replace(self::AVISO_DE_DERECHOS, '', (string) file_get_contents($ruta));
            foreach (ClientTraces::find($contenido) as $h) {
                $hallazgos[] = "{$relativo}, {$h}";
            }
        }

        $this->assertSame([], $hallazgos, implode("\n", array_merge(
            ['Reapareció un rastro de clientes reales:'],
            array_map(fn ($h) => "  · {$h}", $hallazgos),
            ['',
                'Usa la identidad de la clínica (Configuración → Datos de la empresa, config/brand.php) para',
                'nombres visibles y datos ficticios en los seeders y en las pruebas (Hospital de Demostración,',
                'Unidad Principal, cuentas *@his.test, ...).'],
        )));
    }

    public function test_no_hay_logotipos_de_clientes_en_public(): void
    {
        $imagenes = [];
        foreach ($this->archivos() as $relativo => $ruta) {
            if (! str_starts_with($relativo, 'public/')) {
                continue;
            }
            $nombre = basename($relativo);
            if (preg_match('/membrete/i', $nombre) || ClientTraces::find($nombre) !== []) {
                $imagenes[] = $relativo;
            }
        }

        $this->assertSame([], $imagenes);
    }

    public function test_la_huella_encuentra_un_termino_aunque_cambie_la_forma_de_escribirlo(): void
    {
        // Comprueba el detector con un término ficticio (no está en la lista): la normalización debe
        // dar la misma forma para todas las variantes, y una huella ajena no debe coincidir.
        $base = ClientTraces::normalize('Clínica Ficticia Norte');
        foreach (['clinica-ficticia-norte', 'ClinicaFicticiaNorte', 'CLÍNICA  FICTICIA NORTE', 'clinica_ficticia_norte'] as $variante) {
            $this->assertSame($base, ClientTraces::normalize($variante), $variante);
        }
        $this->assertSame(ClientTraces::fingerprint('Clínica Ficticia Norte'), ClientTraces::fingerprint('clinica ficticia-norte'));
        $this->assertSame([], ClientTraces::find('Clínica Ficticia Norte en una nota de prueba'));
    }

    /** @return array<string, string> ruta relativa => ruta absoluta */
    private function archivos(): array
    {
        $raiz = base_path();
        $relativa = fn (\SplFileInfo $f): string => str_replace(DIRECTORY_SEPARATOR, '/', substr($f->getPathname(), strlen($raiz) + 1));
        // Poda carpetas enteras (vendor, node_modules...) sin recorrerlas.
        $filtro = new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($raiz, RecursiveDirectoryIterator::SKIP_DOTS),
            fn (\SplFileInfo $f): bool => ! in_array($relativa($f), self::EXCLUIDAS, true),
        );
        $lista = [];
        foreach (new RecursiveIteratorIterator($filtro) as $archivo) {
            $relativo = $relativa($archivo);
            if ($relativo === '.env' || str_starts_with($relativo, 'database/') && str_ends_with($relativo, '.sqlite')) {
                continue;
            }
            $lista[$relativo] = $archivo->getPathname();
        }
        ksort($lista);

        return $lista;
    }
}
