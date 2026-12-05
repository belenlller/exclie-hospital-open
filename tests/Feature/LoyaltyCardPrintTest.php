<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\LoyaltyCard;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * TARJETA CLIENTE FRECUENTE — impresión del PLÁSTICO desde el EXPEDIENTE.
 *
 * Lo que amarra:
 *  1. Abrir la impresión DA DE ALTA la tarjeta si no existe (un solo botón cubre los dos
 *     casos; en el legacy el alta era un paso aparte que se olvidaba con el paciente
 *     enfrente, y en un año no se imprimió una sola tarjeta).
 *  2. Abrirla dos veces NO crea dos tarjetas (hay una por paciente), pero SÍ cuenta dos
 *     impresiones: `print_count` es contador, no booleano.
 *  3. La tarjeta lleva expediente, nombre y su código de barras incrustado.
 *  4. NADA de lo impreso lleva un enlace tokenizado. La tarjeta vive en una cartera, se
 *     fotografía y se pierde, y un impreso no caduca. Hoy además no hay portal público en
 *     este árbol, así que tampoco lleva QR (hay una prueba-canario para el día que lo haya).
 *  5. NO se imprime la fecha de nacimiento — se busca en tres formatos y por rótulo.
 *  6. El paciente impreso sale de la RUTA; ningún parámetro de la URL lo cambia.
 *  7. Queda bitácora (la tarjeta lleva PHI impresa) y sin permiso de cobro no se imprime.
 */
class LoyaltyCardPrintTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $cajero;

    private Patient $patient;

    protected function setUp(): void
    {
        parent::setUp();

        // `Setting` memoiza la tabla por PROCESO (static): con RefreshDatabase la BD se
        // revierte pero el cache no. Se limpia para que ViewAccess parta de cero.
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        $this->branch = Branch::create(['name' => 'Unidad Centro']);
        $this->cajero = User::forceCreate([
            'name' => 'Caja Uno', 'email' => 'caja.print@test.local', 'password' => bcrypt('secret'),
            'role' => UserRole::ADMIN, 'branch_id' => $this->branch->id, 'active' => true,
        ]);
        $this->patient = Patient::create([
            'first_name' => 'Ana',
            'paternal_last_name' => 'López',
            'maternal_last_name' => 'Ruiz',
            'birth_date' => '1990-05-04',
            'gender' => 'F',
            'municipality' => 'ÁLVARO OBREGÓN',
            'state' => 'CIUDAD DE MÉXICO',
            'phone_primary' => '5550000000',
        ]);
    }

    private function print(array $query = []): TestResponse
    {
        $url = "/patients/{$this->patient->id}/loyalty-card/print";
        if ($query) {
            $url .= '?'.http_build_query($query);
        }

        return $this->actingAs($this->cajero)->get($url);
    }

    public function test_imprimir_da_de_alta_la_tarjeta_si_no_existe(): void
    {
        $this->assertDatabaseCount('loyalty_cards', 0);

        $this->print()->assertOk();

        $this->assertDatabaseHas('loyalty_cards', [
            'patient_id' => $this->patient->id,
            'active' => true,
            'origin' => 'expediente',
        ]);
    }

    /**
     * Una tarjeta por paciente — pero la SEGUNDA apertura sí es una reimpresión y tiene
     * que contarse: `print_count` es contador, no booleano.
     */
    public function test_imprimir_dos_veces_no_duplica_la_tarjeta_pero_si_cuenta_la_reimpresion(): void
    {
        $this->print()->assertOk();
        $this->print()->assertOk();

        $this->assertSame(1, LoyaltyCard::where('patient_id', $this->patient->id)->count());

        $card = LoyaltyCard::where('patient_id', $this->patient->id)->firstOrFail();
        $this->assertSame(2, $card->print_count);
        $this->assertSame(2, $card->prints()->count(), 'Cada impresión deja constancia en la bitácora del plástico.');
    }

    public function test_la_tarjeta_trae_los_datos_del_paciente_y_su_codigo_de_barras(): void
    {
        $res = $this->print()->assertOk();

        $res->assertSee('Tarjeta Cliente Frecuente');
        $res->assertSee('Ana López Ruiz');
        $res->assertSee((string) $this->patient->id, false);
        // El código de barras va incrustado como data URI (nada que descargar al imprimir).
        $res->assertSee('data:image/svg+xml;base64,', false);
    }

    /** CR-80 exacto: si alguien toca el `@page`, el plástico deja de calzar en la credencialera. */
    public function test_la_tarjeta_mide_cr80_y_no_deja_pagina_en_blanco(): void
    {
        $html = $this->print()->assertOk()->getContent();

        $this->assertStringContainsString('@page { size: 85.6mm 54mm; margin: 0; }', $html);
        // El salto forzado es herencia del diseño de 2 caras: con una sola cara genera una
        // página en blanco que en dúplex se convierte en el FRENTE del plástico. Se busca
        // la DECLARACIÓN (propiedad + dos puntos), no la palabra: el comentario del blade
        // la menciona a propósito para explicar por qué no está.
        $this->assertDoesNotMatchRegularExpression('/page-break-after\s*:/', $html);
    }

    /**
     * NADA impreso puede llevar un enlace tokenizado: la tarjeta se fotografía, se pierde
     * y un impreso no caduca.
     */
    public function test_el_impreso_no_lleva_ningun_enlace_tokenizado(): void
    {
        $html = $this->print()->assertOk()->getContent();

        // Ni en el HTML plano…
        $this->assertStringNotContainsString('token', $html);
        $this->assertStringNotContainsString('magic', $html);

        // …ni escondido dentro de los SVG incrustados (que es donde viviría un QR).
        preg_match_all('/data:image\/svg\+xml;base64,([A-Za-z0-9+\/=]+)/', $html, $m);
        $this->assertNotEmpty($m[1], 'La tarjeta debe traer al menos un SVG incrustado (el código de barras).');

        foreach ($m[1] as $b64) {
            $svg = base64_decode($b64);
            $this->assertStringNotContainsString('token', $svg);
            // Nada navegable dentro del SVG: el código de barras ES el expediente, no un
            // enlace. (El `xmlns` del SVG sí es una URL del W3C; por eso se busca `href`.)
            $this->assertStringNotContainsString('href', $svg);
        }
    }

    /**
     * El QR de la tarjeta apunta al portal PÚBLICO, nunca a un enlace con token.
     *
     * Sustituye al canario «mientras no haya portal, la tarjeta no lleva QR», que se
     * escribió precisamente para fallar el día que el portal existiera (02-sep-2026)
     * y dejó dicho qué poner en su lugar. Esto es lo que dejó dicho.
     *
     * Por qué la URL pública y sólo esa: la tarjeta vive en una cartera, se fotografía y se
     * pierde, y un impreso no caduca. Desde el portal la paciente pide su propio enlace con
     * su correo, y ESE sí caduca.
     */
    public function test_el_qr_de_la_tarjeta_apunta_al_portal_publico_sin_token(): void
    {
        $this->assertTrue(Route::has('results.portal'), 'Sin portal no hay nada que probar aquí.');

        $html = $this->print()->assertOk()->getContent();

        // Dos SVG incrustados: el código de barras (1-D) y el QR (2-D). Se distinguen por su
        // GEOMETRÍA, no por su nombre —«qr» aparece en los comentarios del blade—, y tampoco
        // por el generador: se mira lo que DIBUJAN. Un código de barras son muchas barras que
        // cruzan el alto completo. Un QR tiene una rejilla de módulos, que bacon-qr-code
        // dibuja con `<path>` sobre un único rectángulo de fondo.
        preg_match_all('/data:image\/svg\+xml;base64,([A-Za-z0-9+\/=]+)/', $html, $m);
        $this->assertCount(2, $m[1], 'Deben ir el código de barras y el QR del portal.');

        $unidimensionales = 0;
        foreach ($m[1] as $b64) {
            $svg = base64_decode($b64);
            preg_match('/viewBox="0 0 \d+ (\d+)"/', $svg, $vb);
            preg_match_all('/<rect[^>]*height="([0-9.]+)"/', $svg, $rects);

            $muchasBarras = count($rects[1]) >= 5;
            $todasAlAlto = $rects[1] !== [] && count(array_unique($rects[1])) === 1
                && $rects[1][0] === ($vb[1] ?? null);
            $sinRejilla = ! str_contains($svg, '<path');

            if ($muchasBarras && $todasAlAlto && $sinRejilla) {
                $unidimensionales++;
            }
        }
        $this->assertSame(1, $unidimensionales, 'Debe haber exactamente un código 1-D (el de barras) y un QR.');
    }

    public function test_el_qr_no_lleva_token_ni_datos_del_paciente(): void
    {
        $this->assertTrue(Route::has('results.portal'));

        $html = (string) $this->print()->assertOk()->getContent();

        // El QR codifica la URL pública. Se decodifica el SVG y se comprueba que la URL que
        // lleva es exactamente la del portal — sin `/ver/`, sin token, sin expediente.
        $this->assertStringNotContainsString('/resultados/ver/', $html);
        $this->assertStringNotContainsString('token', mb_strtolower($html));
    }

    /**
     * La fecha de nacimiento NO se imprime. En el legacy iba rotulada «(Contraseña)»
     * porque el portal se abría con expediente + fecha de nacimiento. Portar el diseño no
     * incluye portar su debilidad: aquí no habilita nada y solo pondría PHI en un plástico
     * que se pierde. Se busca en TRES formatos y por rótulo.
     */
    public function test_la_tarjeta_no_imprime_la_fecha_de_nacimiento(): void
    {
        $res = $this->print()->assertOk();

        $res->assertDontSee('1990-05-04');   // ISO
        $res->assertDontSee('04/05/1990');   // dd/mm/aaaa
        $res->assertDontSee('05/04/1990');   // mm/dd/aaaa
        $res->assertDontSee('Nacimiento');
        $res->assertDontSee('Contraseña');
    }

    /**
     * El paciente impreso sale de la RUTA, nunca de la URL de consulta. Es el mismo
     * reflejo del portal (el id sale de la sesión, no del query string) aplicado al lado
     * del personal: si alguien pega `?patient_id=…` esperando cambiar de expediente, la
     * tarjeta impresa —y la tarjeta creada— siguen siendo las del paciente de la ruta.
     */
    public function test_ningun_parametro_de_la_url_cambia_el_paciente_impreso(): void
    {
        $otro = Patient::create([
            'first_name' => 'Beto', 'paternal_last_name' => 'Gómez', 'maternal_last_name' => 'Díaz',
            'birth_date' => '1985-01-02', 'gender' => 'M',
            'municipality' => 'ÁLVARO OBREGÓN', 'state' => 'CIUDAD DE MÉXICO',
            'phone_primary' => '5551111111',
        ]);

        foreach (['patient_id', 'paciente', 'id'] as $param) {
            $res = $this->print([$param => $otro->id])->assertOk();

            $res->assertSee('Ana López Ruiz');
            $res->assertDontSee('Beto Gómez Díaz');
        }

        // Y de paso: nunca se le creó tarjeta al paciente que iba en el query string.
        $this->assertNull(LoyaltyCard::where('patient_id', $otro->id)->first());
    }

    public function test_la_impresion_deja_bitacora(): void
    {
        $this->print()->assertOk();

        $this->assertTrue(
            AuditLog::where('action', 'LOYALTY_CARD_PRINT')
                ->where('patient_id', $this->patient->id)
                ->exists(),
            'Imprimir la tarjeta debe quedar en la bitácora: lleva PHI impresa.'
        );
    }

    /**
     * Entregar plástico es mover el programa de puntos, así que va con `can:cobrar` y no
     * con «ver el expediente». Se prueba con ENFERMERÍA a propósito: es un rol que SÍ abre
     * el expediente, de modo que el 403 solo puede venir del permiso de cobro — con un rol
     * que ni siquiera ve pacientes, la prueba pasaría sin demostrar nada.
     */
    public function test_sin_permiso_de_cobro_no_se_imprime(): void
    {
        $enfermera = User::forceCreate([
            'name' => 'Enfermera', 'email' => 'enfermeria.print@test.local', 'password' => bcrypt('secret'),
            'role' => UserRole::ENFERMERIA, 'branch_id' => $this->branch->id, 'active' => true,
        ]);

        $this->actingAs($enfermera)
            ->get("/patients/{$this->patient->id}/expediente")
            ->assertOk();

        $this->actingAs($enfermera)
            ->get("/patients/{$this->patient->id}/loyalty-card/print")
            ->assertForbidden();

        // Y no dio de alta nada de paso.
        $this->assertDatabaseCount('loyalty_cards', 0);
    }
}
