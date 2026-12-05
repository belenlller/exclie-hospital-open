<?php

namespace Tests\Feature\Security;

use App\Models\Interpretation;
use App\Models\Patient;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use App\Services\InterpretationPdfService;
use Barryvdh\DomPDF\PDF as DomPdfWrapper;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * EL PDF DE DIAGNÓSTICO NO LLEVA EL HTML QUE ALGUIEN ESCRIBA EN LA INTERPRETACIÓN.
 *
 * Antes, si el texto «parecía HTML», la vista lo imprimía tal cual (`{!! $interpretation->text !!}`)
 * y la captura solo pide `required|string`: quien podía escribir una interpretación metía en el PDF
 * que se entrega a la paciente scripts (dompdf, por omisión, los copia como JavaScript que ejecuta el
 * visor), estilos, imágenes de rutas locales o remotas y enlaces `javascript:`. Esta prueba mira el
 * HTML exacto que recibe dompdf: el formato permitido se conserva sin atributos, lo demás no llega, y
 * el texto plano sigue escapado con sus saltos de línea. Datos ficticios.
 */
class InterpretationPdfReportHtmlTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> HTML que recibió dompdf en cada `loadHTML`. */
    private array $html = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Envoltura de `dompdf.wrapper` que guarda el HTML que recibe el motor sin cambiar lo que se genera.
        $registrar = function (string $html): void {
            $this->html[] = $html;
        };
        $this->app->bind('dompdf.wrapper', fn ($app) => new class($registrar, $app['dompdf'], $app['config'], $app['files'], $app['view']) extends DomPdfWrapper
        {
            public function __construct(private Closure $registrar, ...$argumentos)
            {
                parent::__construct(...$argumentos);
            }

            public function loadHTML(string $string, ?string $encoding = null): DomPdfWrapper
            {
                ($this->registrar)($string);

                return parent::loadHTML($string, $encoding);
            }
        });
    }

    public function test_el_pdf_no_lleva_script_imagen_manejador_enlace_ni_estilo_y_conserva_el_formato(): void
    {
        $texto = '<p onclick="alert(1)">Hallazgos: <strong>herida limpia</strong> y <em>sin sangrado</em></p>'
            .'<script type="text/javascript">app.alert("xss-script")</script>'
            .'<img src="http://atacante.example/rastreo.png">'
            .'<a href="javascript:alert(\'xss-enlace\')">ver detalle</a>'
            .'<style>.report-content { color: #ff0000 }</style>'
            .'<ul><li>uno</li><li>dos</li></ul>';

        $html = $this->htmlDelPdf($texto);

        // Primero el documento completo (la plantilla tiene su propio <style> e <img> del membrete y del QR):
        // ninguna marca del texto capturado llega a dompdf.
        foreach (['xss-script', 'xss-enlace', 'atacante.example', '#ff0000', 'onclick'] as $marca) {
            $this->assertStringNotContainsString($marca, $html, "El PDF lleva «{$marca}».");
        }

        $reporte = $this->cuerpoDelReporte($html);

        $this->assertSame(
            '<p>Hallazgos: <strong>herida limpia</strong> y <em>sin sangrado</em></p>ver detalle<ul><li>uno</li><li>dos</li></ul>',
            $reporte,
        );
        foreach (['<script', 'xss-script', '<img', 'atacante.example', 'onclick', 'javascript:', '<style', '#ff0000', '<a ', 'href'] as $prohibido) {
            $this->assertStringNotContainsStringIgnoringCase($prohibido, $reporte, "El reporte del PDF lleva «{$prohibido}».");
        }
    }

    public function test_el_texto_plano_sigue_escapado_con_sus_saltos_de_linea(): void
    {
        $reporte = $this->cuerpoDelReporte($this->htmlDelPdf("Línea 1\nValor <5 & \"normal\"\nLínea 3"));

        $this->assertSame("Línea 1<br />\nValor &lt;5 &amp; &quot;normal&quot;<br />\nLínea 3", $reporte);
    }

    /** Genera el PDF de una interpretación con `$texto` y devuelve el HTML que recibió dompdf. */
    private function htmlDelPdf(string $texto): string
    {
        $study = Study::factory()
            ->for(Patient::factory()->state(['first_name' => 'Paciente', 'paternal_last_name' => 'De', 'maternal_last_name' => 'Prueba']))
            ->create();
        $medico = User::factory()->create(['active' => true]);
        $interpretation = Interpretation::create([
            'study_id' => $study->id,
            'study_type_id' => StudyType::factory()->create()->id,
            'user_id' => $medico->id,
            'text' => $texto,
            'is_current' => true,
            'version' => 1,
            'status' => 11, // aprobada
            'approved_at' => now(),
            'approved_by' => $medico->id,
        ]);

        app(InterpretationPdfService::class)->build($interpretation);

        $this->assertCount(1, $this->html, 'dompdf debía recibir un solo documento.');

        return $this->html[0];
    }

    /** Lo que quedó dentro del bloque de hallazgos (`<div class="section-body report-content">`). */
    private function cuerpoDelReporte(string $html): string
    {
        $apertura = '<div class="section-body report-content">';
        $inicio = strpos($html, $apertura);
        $this->assertNotFalse($inicio, 'El PDF no trae el bloque de hallazgos.');
        $inicio += strlen($apertura);
        $fin = strpos($html, '</div>', $inicio);
        $this->assertNotFalse($fin);

        return trim(substr($html, $inicio, $fin - $inicio));
    }
}
