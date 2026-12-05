<?php

namespace Tests\Feature;

use App\Models\Interpretation;
use App\Models\Patient;
use App\Models\ResultToken;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use App\Services\InterpretationPdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * EL PDF DE DIAGNÓSTICO — el documento que se le entrega a la paciente.
 *
 * Origen (02-sep-2026): en la clínica los 62 PDF daban 500. La plantilla llamaba
 * `route('results.portal')` sin guardar, y esa ruta no existe en este sistema. Lo delator es
 * que el servicio SÍ tenía la guarda (`Route::has('results.token')`), y también el controlador
 * de envío por correo y el de enlace de resultados: de cuatro lugares, tres estaban protegidos.
 * El cuarto era el único sin prueba. Por eso este archivo existe.
 *
 * No se prueba «el servicio no lanza excepción» en abstracto: se construye el PDF de verdad y
 * se comprueba que los bytes son un PDF, porque el 500 aparecía al renderizar la vista, no antes.
 */
class InterpretationPdfTest extends TestCase
{
    use RefreshDatabase;

    private function interpretacion(array $attrs = []): Interpretation
    {
        $study = Study::factory()
            ->for(Patient::factory()->state([
                'first_name' => 'Paciente',
                'paternal_last_name' => 'De',
                'maternal_last_name' => 'Prueba',
            ]))
            ->create();

        $medico = User::factory()->create(['active' => true]);

        return Interpretation::create(array_merge([
            'study_id' => $study->id,
            'study_type_id' => StudyType::factory()->create()->id,
            'user_id' => $medico->id,
            'text' => 'Hallazgos del procedimiento.',
            'tecnica' => 'Técnica quirúrgica.',
            'impresion' => 'Impresión diagnóstica.',
            'is_current' => true,
            'version' => 1,
            'status' => 11, // aprobada
            'approved_at' => now(),
            'approved_by' => $medico->id,
        ], $attrs));
    }

    public function test_el_pdf_de_una_interpretacion_aprobada_se_construye(): void
    {
        $pdf = app(InterpretationPdfService::class)->build($this->interpretacion());

        $this->assertStringStartsWith('%PDF', $pdf->output(), 'El PDF aprobado no salió como PDF');
    }

    public function test_el_pdf_de_un_borrador_tambien_se_construye(): void
    {
        // Un borrador no es un resultado entregable, pero la vista previa debe abrir:
        // que no se pueda entregar es una regla de negocio, no una excusa para reventar.
        $pdf = app(InterpretationPdfService::class)->build(
            $this->interpretacion(['status' => 1, 'approved_at' => null, 'approved_by' => null])
        );

        $this->assertStringStartsWith('%PDF', $pdf->output(), 'El PDF en borrador no salió como PDF');
    }

    public function test_con_portal_el_pdf_lleva_su_qr_y_emite_el_token_de_acceso(): void
    {
        // Este caso nació invertido: mientras el portal no existía, el PDF NO debía prometerlo
        // ni emitir tokens que nadie podía canjear. El portal llegó con M-018, así que
        // ahora se exige lo contrario — que es justo lo que decía la versión anterior que
        // había que hacer llegado el día.
        $this->assertTrue(
            \Illuminate\Support\Facades\Route::has('results.token'),
            'Sin portal, este caso debe volver a su forma anterior: sin QR y sin tokens.'
        );

        $interpretacion = $this->interpretacion();
        $tokensAntes = ResultToken::count();

        $pdf = app(InterpretationPdfService::class)->build($interpretacion);
        $this->assertStringStartsWith('%PDF', $pdf->output());

        // Un token por estudio, reutilizado mientras siga vigente.
        $this->assertSame($tokensAntes + 1, ResultToken::count());

        $html = $this->htmlDe($interpretacion);
        $this->assertStringContainsString('PORTAL DE RESULTADOS', $html);
        $this->assertStringContainsString('data:image/svg+xml;base64,', $html, 'Falta el QR');
        $this->assertStringNotContainsString('ENTREGA DE ESTE RESULTADO', $html);
    }

    public function test_el_pdf_no_reemite_token_si_ya_hay_uno_vigente(): void
    {
        // Cada vista previa creaba una fila nueva en `result_tokens`. Un enlace por estudio
        // mientras esté vigente: los de más son enlaces vivos que nadie controla.
        $interpretacion = $this->interpretacion();
        $servicio = app(InterpretationPdfService::class);

        $servicio->build($interpretacion);
        $despuesDelPrimero = ResultToken::count();
        $servicio->build($interpretacion);

        $this->assertSame($despuesDelPrimero, ResultToken::count());
    }

    public function test_el_pdf_imprime_el_sexo_real_y_no_femenino_a_todo_el_mundo(): void
    {
        // El parcial del PDF leía `$patient->sex`, columna que NO existe (la buena es `gender`),
        // así que la comparación siempre daba falso y el documento decía «Femenino» a todos —
        // incluido el paciente masculino que se vio en la clínica. El mismo error ya se había
        // corregido en el parcial de impresión y aquí se quedó.
        $hombre = $this->interpretacion();
        $hombre->study->patient->update(['gender' => 'M']);

        $html = $this->htmlDe($hombre->fresh());

        $this->assertStringContainsString('Masculino', $html);
        $this->assertStringNotContainsString('Femenino', $html);
    }

    public function test_el_nombre_del_archivo_lleva_fecha_y_paciente(): void
    {
        $servicio = app(InterpretationPdfService::class);
        $interpretacion = $this->interpretacion();

        $nombre = $servicio->filename($interpretacion);

        $this->assertStringEndsWith('.pdf', $nombre);
        $this->assertStringContainsString('De Prueba Paciente', $nombre);
        $this->assertStringContainsString(now()->format('Y-m-d'), $nombre);
    }

    /**
     * El HTML que el servicio le entrega a dompdf. Se pide al propio documento construido, no se
     * reconstruye el arreglo de variables a mano: si el servicio cambiara lo que pasa a la vista,
     * esta prueba lo vería. En el PDF ya comprimido el texto no es legible, y aquí lo que importa
     * es qué DICE el documento.
     */
    private function htmlDe(Interpretation $interpretacion): string
    {
        return app(InterpretationPdfService::class)->build($interpretacion)->getDomPDF()->outputHtml();
    }
}
