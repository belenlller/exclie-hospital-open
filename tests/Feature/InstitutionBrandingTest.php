<?php

namespace Tests\Feature;

use App\Domain\Ai\Services\DictationService;
use App\Domain\Ai\Services\FormDictationService;
use App\Domain\Ai\Services\InsuranceReportService;
use App\Domain\Ai\Services\ResidentChatService;
use App\Models\Emisor;
use App\Support\Institution;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * M-009 (white label): la marca del cliente sale de datos (Emisor), no de literales en
 * código; los prompts de IA no arrastran la especialidad de linaje (la clínica).
 */
class InstitutionBrandingTest extends TestCase
{
    use RefreshDatabase;

    private const AI_SERVICES = [
        DictationService::class,
        FormDictationService::class,
        InsuranceReportService::class,
        ResidentChatService::class,
    ];

    private function makeEmisor(array $attrs = []): Emisor
    {
        return Emisor::create($attrs + [
            'name' => 'Hospital Demo del Norte',
            'rfc' => 'EKU9003173C9',
            'default_sat_product_key' => '85121800',
            'default_sat_unit_key' => 'E48',
            'default_cfdi_use' => 'G03',
            'active' => true,
        ]);
    }

    private function prompt(string $class): string
    {
        $service = (new \ReflectionClass($class))->newInstanceWithoutConstructor();

        return (fn () => $this->systemPrompt())->call($service);
    }

    public function test_sin_emisor_el_contexto_es_neutro(): void
    {
        Emisor::query()->delete();

        $this->assertNull(Institution::brandedName());
        $this->assertSame(config('brand.product'), Institution::displayName());
        $this->assertSame('un hospital general en México', Institution::aiContext());
    }

    public function test_el_nombre_sale_del_emisor_raiz_activo(): void
    {
        Emisor::query()->delete();
        $raiz = $this->makeEmisor();
        $this->makeEmisor(['name' => 'Dr. Hijo del Grupo', 'rfc' => 'PERJ800101AAA', 'parent_id' => $raiz->id]);

        $this->assertSame('Hospital Demo del Norte', Institution::displayName());
        $this->assertSame('un hospital general (Hospital Demo del Norte, México)', Institution::aiContext());
    }

    public function test_demo_hide_branding_ignora_el_emisor(): void
    {
        Emisor::query()->delete();
        $this->makeEmisor();
        config(['app.demo_hide_branding' => true]);

        $this->assertSame(config('brand.product'), Institution::displayName());
        $this->assertSame('un hospital general en México', Institution::aiContext());
    }

    public function test_los_prompts_de_ia_no_llevan_marca_ni_linaje(): void
    {
        Emisor::query()->delete();

        foreach (self::AI_SERVICES as $class) {
            $prompt = $this->prompt($class);
            $this->assertStringNotContainsString('{{INSTITUCION}}', $prompt, $class);
            $this->assertStringContainsString('un hospital general en México', $prompt, $class);
            $this->assertDoesNotMatchRegularExpression('/hospital [áa]ngeles|cirug[íi]a de mama|mama y rostro/iu', $prompt, $class);
        }
    }
    public function test_login_toma_el_nombre_del_emisor_y_no_un_literal(): void
    {
        Emisor::query()->delete();
        $this->makeEmisor();

        $res = $this->get('/login')->assertOk();
        $res->assertSee('Hospital Demo del Norte', false);
        $this->assertSame([], \Tests\Support\ClientTraces::find((string) $res->getContent()));
        $this->assertSame('Hospital Demo del Norte', $res->viewData('page')['props']['settings']['institution_name']);
    }

    public function test_login_en_demo_sin_marca_comparte_null_y_titulo_neutro(): void
    {
        config(['app.demo_hide_branding' => true]);
        Emisor::query()->delete();
        $this->makeEmisor();

        $res = $this->get('/login')->assertOk();
        $res->assertSee('<title inertia>'.e(config('brand.product')).'</title>', false);
        $res->assertDontSee('Hospital Demo del Norte', false);
        $this->assertNull($res->viewData('page')['props']['settings']['institution_name']);
    }

    public function test_los_membretes_no_traen_dominio_ni_eslogan_del_cliente_como_default(): void
    {
        // Criterio 2-ter: el contacto del membrete sale del Emisor; sin datos, vacío.
        foreach (['print/layout.blade.php', 'pdf/clinical-layout.blade.php'] as $view) {
            $source = file_get_contents(resource_path('views/'.$view));
            $this->assertSame([], \Tests\Support\ClientTraces::find($source), $view);
            $this->assertStringNotContainsString('TuHospital', $source, $view);
        }
    }

    public function test_criterio_3_membretes_en_demo_levantan_con_identidad_exclie(): void
    {
        // Criterio 3: con DEMO_HIDE_BRANDING=true el despliegue Exclie levanta sin editar
        // código aunque la BD traiga un Emisor con marca: ni nombre, ni licencia, ni logos del cliente.
        config(['app.demo_hide_branding' => true]);
        Emisor::query()->delete();
        $this->makeEmisor(['licencia_sanitaria' => 'LIC-CLIENTE-123']);

        foreach (['print.layout', 'pdf.clinical-layout'] as $layout) {
            $html = \Illuminate\Support\Facades\Blade::render(
                "@extends('{$layout}') @section('doc_type', 'Nota') @section('content') cuerpo @endsection"
            );
            $this->assertStringContainsString(e(config('brand.product')), $html, $layout);
            $this->assertStringNotContainsString('Hospital Demo del Norte', $html, $layout);
            $this->assertStringNotContainsString('LIC-CLIENTE-123', $html, $layout);
            $this->assertSame([], \Tests\Support\ClientTraces::find($html), $layout);
        }
    }

    public function test_criterio_3_los_logos_salen_de_configuracion_y_quedan_tras_el_interruptor(): void
    {
        // Los logotipos salen de config/brand.php (App\Support\Brand, BrandLogo.vue): ninguna vista
        // apunta a una imagen escrita en el código, y las que pintan la marca consultan el interruptor
        // de demostración; así el despliegue sin marca nunca la sirve.
        $vistas = \Symfony\Component\Finder\Finder::create()->files()->in(resource_path())->name(['*.blade.php', '*.vue']);
        foreach ($vistas as $file) {
            $this->assertDoesNotMatchRegularExpression('#img/[a-z0-9_-]+\.(png|jpe?g|svg|webp)#i', $file->getContents(), $file->getRelativePathname());
        }

        $conMarca = \Symfony\Component\Finder\Finder::create()->files()->in(resource_path())
            ->name(['*.blade.php', '*.vue'])->contains('/Brand::url|Brand::path|<BrandLogo/');
        $this->assertNotEmpty(iterator_to_array($conMarca));
        foreach ($conMarca as $file) {
            $this->assertMatchesRegularExpression(
                '/hideBranding|demo_hide_branding/', $file->getContents(), $file->getRelativePathname()
            );
        }
    }

    public function test_criterios_2_bis_y_ter_el_arbol_no_trae_marca_linaje_ni_eslogan_del_cliente(): void
    {
        // Los greps de aceptación de M-009 (2, 2-bis, 2-ter) como guardia de regresión sobre el
        // árbol completo. Única excepción: el Aviso de Privacidad, cuyo texto neutro espera la
        // decisión 4 del responsable del producto; al reescribirlo, vaciar ALLOWED y esta prueba exige 0.
        $allowed = ['app/Http/Controllers/LegalDocumentController.php'];
        // Los nombres de clientes se revisan por huellas (Tests\Support\ClientTraces); aquí, el linaje.
        $pattern = '/cirug[íi]a de mama|mama y rostro|TuHospital/iu';

        $files = \Symfony\Component\Finder\Finder::create()->files()
            ->in([app_path(), resource_path(), public_path()])->exclude('build')
            ->name(['*.php', '*.vue', '*.js', '*.ts', '*.css', '*.json', '*.txt', '*.md']);

        $leaks = [];
        foreach ($files as $file) {
            $path = str_replace(base_path().'/', '', $file->getRealPath());
            if (! in_array($path, $allowed, true) && (preg_match($pattern, $file->getContents()) || \Tests\Support\ClientTraces::find($file->getContents()) !== [])) {
                $leaks[] = $path;
            }
        }

        $this->assertSame([], $leaks);
    }
}
