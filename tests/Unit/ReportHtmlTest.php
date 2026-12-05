<?php

namespace Tests\Unit;

use App\Support\ReportHtml;
use PHPUnit\Framework\TestCase;

/**
 * El texto del reporte que llega al PDF: formato sí, código y recursos no.
 *
 * `ReportHtml` rearma el HTML importado con una lista cerrada de etiquetas y sin atributos, y
 * escapa el texto plano. La prueba de punta a punta, sobre el HTML que recibe dompdf, está en
 * `Tests\Feature\InterpretationPdfReportHtmlTest`.
 */
class ReportHtmlTest extends TestCase
{
    public function test_conserva_el_formato_permitido_y_le_quita_todos_los_atributos(): void
    {
        $entrada = '<h2 id="t" class="x">Biometría</h2>'
            .'<p style="color:red" title="t">Hemoglobina <b data-x="1">14.2</b> <strong>g/dL</strong>, '
            .'<i>ver</i> <em>nota</em> <u>subrayado</u>, 10<sup lang="es">3</sup>/µL, H<sub>2</sub>O</p>'
            .'<ol start="3"><li value="9">uno</li></ol><ul type="disc"><li>dos</li></ul>'
            .'<table border="1" width="100%"><thead><tr><th colspan="2">Analito</th></tr></thead>'
            .'<tbody><tr><td class="c" bgcolor="red">Glucosa</td><td>90</td></tr></tbody></table>'
            .'<h1>A</h1><h3>B</h3><h4>C</h4>línea<br class="x">otra';

        $this->assertSame(
            '<h2>Biometría</h2>'
            .'<p>Hemoglobina <b>14.2</b> <strong>g/dL</strong>, '
            .'<i>ver</i> <em>nota</em> <u>subrayado</u>, 10<sup>3</sup>/µL, H<sub>2</sub>O</p>'
            .'<ol><li>uno</li></ol><ul><li>dos</li></ul>'
            .'<table><thead><tr><th>Analito</th></tr></thead>'
            .'<tbody><tr><td>Glucosa</td><td>90</td></tr></tbody></table>'
            .'<h1>A</h1><h3>B</h3><h4>C</h4>línea<br>otra',
            ReportHtml::limpiar($entrada),
        );
    }

    public function test_la_lista_permitida_no_incluye_etiquetas_con_riesgo(): void
    {
        foreach (['a', 'img', 'script', 'style', 'link', 'iframe', 'object', 'embed', 'meta', 'base',
            'svg', 'math', 'form', 'input', 'div', 'span', 'font', 'video', 'audio'] as $etiqueta) {
            $this->assertNotContains($etiqueta, ReportHtml::ETIQUETAS_PERMITIDAS, "«{$etiqueta}» no debe estar permitida.");
        }
    }

    public function test_quita_codigo_estilos_recursos_y_comentarios_con_todo_su_contenido(): void
    {
        $entrada = 'antes'
            .'<script>alert("xss-1")</script>'
            .'<SCRIPT type="text/javascript">app.alert("xss-2")</SCRIPT>'
            .'<style>.report-content { color: #ff0000 }</style>'
            .'<link rel="stylesheet" href="http://atacante.example/a.css">'
            .'<meta http-equiv="refresh" content="0;url=http://atacante.example/">'
            .'<base href="http://atacante.example/">'
            .'<img src="http://atacante.example/rastreo.png" onerror="alert(3)">'
            .'<img src=file:///etc/passwd>'
            .'<iframe src="http://atacante.example/">marco</iframe>'
            .'<object data="http://atacante.example/x.swf">objeto</object>'
            .'<embed src="http://atacante.example/x.swf">'
            .'<svg onload="alert(4)"><text>vector</text><foreignObject><p>dentro</p></foreignObject></svg>'
            .'<math><mi>m</mi></math>'
            .'<!-- comentario interno -->'
            .'<textarea><script>alert(5)</script></textarea>'
            .'<template><p>plantilla</p></template>'
            .'<noscript><p>sin js</p></noscript>'
            .'después';

        $this->assertSame('antesdespués', ReportHtml::limpiar($entrada));
    }

    public function test_quita_atributos_manejadores_y_enlaces_pero_conserva_el_texto(): void
    {
        $this->assertSame(
            '<p>texto</p>ver detalle y archivo y <b>marcado</b>',
            ReportHtml::limpiar(
                '<P OnClick=alert(1) STYLE="background:url(http://atacante.example/x)" class=x>texto</P>'
                .'<a href="javascript:alert(\'xss-a\')">ver detalle</a> y '
                .'<a href=file:///etc/passwd target=_blank>archivo</a> y '
                .'<span style="color:red"><b onmouseover="alert(2)">marcado</b></span>'
            ),
        );
    }

    public function test_las_entidades_siguen_siendo_texto_y_nunca_vuelven_a_ser_etiquetas(): void
    {
        $this->assertSame(
            '<p>5 &lt; 7 &amp; &lt;script&gt;alert(1)&lt;/script&gt; &quot;comillas&quot;</p>',
            ReportHtml::limpiar('<p>5 &lt; 7 &amp; &lt;script&gt;alert(1)&lt;/script&gt; "comillas"</p>'),
        );
    }

    public function test_los_bloques_que_no_se_conservan_separan_renglones(): void
    {
        $this->assertSame(
            'Glucosa 90<br>Urea 30<br><br>fin',
            ReportHtml::limpiar('<div>Glucosa 90</div><div class="x">Urea 30</div><hr>fin'),
        );
    }

    public function test_html_mal_formado_o_muy_anidado_sale_bien_formado_y_sin_agotar_la_pila(): void
    {
        $this->assertSame('<p>abierto <b>negrita</b></p>', ReportHtml::limpiar('<p>abierto <b>negrita'));
        $this->assertSame('<p>despues</p><p>mas</p>', ReportHtml::limpiar('</body><body onload=alert(1)><p>despues</p></html><p>mas</p>'));

        $niveles = 20000;
        $salida = ReportHtml::limpiar(str_repeat('<b>', $niveles).'x'.str_repeat('</b>', $niveles));
        $this->assertSame(str_repeat('<b>', $niveles).'x'.str_repeat('</b>', $niveles), $salida);
    }

    public function test_el_texto_plano_se_escapa_y_conserva_sus_saltos_de_linea(): void
    {
        // Sin una etiqueta que abra con letra es texto plano: «<5» no la abre.
        $this->assertSame(
            "Línea 1<br />\nValor &lt;5 &amp; &quot;normal&quot;<br />\nLínea 3",
            ReportHtml::paraPdf("Línea 1\nValor <5 & \"normal\"\nLínea 3"),
        );
        $this->assertSame('', ReportHtml::paraPdf(null));
        $this->assertSame('', ReportHtml::paraPdf(''));
    }

    public function test_para_pdf_limpia_cuando_el_texto_parece_html(): void
    {
        $this->assertSame('<p>ok</p>', ReportHtml::paraPdf('<p onclick="x()">ok</p><script>x()</script>'));
    }
}
