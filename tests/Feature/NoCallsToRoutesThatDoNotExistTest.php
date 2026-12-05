<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Interpretation;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LA PANTALLA NO LLAMA A RUTAS QUE NO EXISTEN.
 *
 * ── DE DÓNDE SALE ────────────────────────────────────────────────────────────────────
 * Beta test del 03-sep-2026. Un refactor retiró el RIS —DICOM, PACS, portal
 * de resultados, IA radiológica— y después el portal se reconstruyó con otros nombres. La
 * pantalla se quedó con TRES llamadas huérfanas que nadie repuso:
 *
 *  · `POST /studies/{id}/token` — el botón «Compartir por WhatsApp» pedía el teléfono del
 *    paciente y luego fallaba en silencio. La entrega por portal es obligación transversal
 *    del contrato y WhatsApp es el canal que una clínica de estética usa de verdad.
 *  · `GET /interpretations/{id}/ai-analyses` y `GET /studies/{id}/dicom` — dos 404 en cada
 *    clic sobre un procedimiento.
 *
 * Ninguna se notaba: las tres fallaban calladas.
 */
class NoCallsToRoutesThatDoNotExistTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_enlace_de_resultados_para_whatsapp_responde(): void
    {
        $admin = User::factory()->create(['role' => UserRole::ADMIN]);
        $study = Study::create([
            'patient_id' => Patient::factory()->create()->id,
            'branch_id' => Branch::factory()->create()->id,
            'payer_id' => Payer::factory()->create()->id,
            'study_date' => now(),
            'status' => StudyStatus::APROBADO,
        ]);
        $study->studyTypes()->attach(StudyType::factory()->create()->id);

        // El enlace sólo se emite con reporte aprobado: es lo que la paciente va a leer.
        Interpretation::create([
            'study_id' => $study->id,
            'study_type_id' => $study->studyTypes()->first()->id,
            'user_id' => $admin->id,
            'findings' => 'Postoperatorio sin complicaciones.',
            'status' => 11,
            'is_current' => true,
        ]);

        $respuesta = $this->actingAs($admin)->getJson("/studies/{$study->id}/result-link");

        $respuesta->assertOk()
            ->assertJsonStructure(['url', 'expires_at'])
            ->assertJsonPath('url', fn ($url) => str_contains((string) $url, '/resultados/ver/'));
    }

    /**
     * Guardia de archivo sobre la vista (no hay corredor de JS en este repo).
     *
     * Cada `fetch` de una ruta inexistente es un 404 silencioso: la pantalla se ve bien y el
     * trabajo no se hace. Los tres casos quedan fijados por su URL.
     */
    public function test_la_vista_no_conserva_las_llamadas_huerfanas(): void
    {
        $vista = (string) file_get_contents(resource_path('js/Pages/Interpretations.vue'));

        // Se busca la LLAMADA, no la palabra: el comentario que explica el defecto también
        // menciona la ruta, y una prueba que se rompe con su propia documentación no sirve.
        // `assertFalse` en vez de `assertStringNotContainsString` a propósito: PHPUnit
        // imprimiría el archivo entero como «haystack» y el fallo sería ilegible.
        $this->assertFalse(
            (bool) preg_match('~fetch\(`/studies/\$\{[^}]+\}/token`~', $vista),
            'Volvió la llamada a `POST /studies/{id}/token`, que no existe desde el refactor del RIS.'
        );
        $this->assertTrue(
            (bool) preg_match('~fetch\(`/studies/\$\{[^}]+\}/result-link`~', $vista),
            'El botón de WhatsApp debe pedir el enlace a `/studies/{id}/result-link`, que sí existe.'
        );

        // Las funciones de radiología se conservan —el módulo puede volver— pero no se llaman
        // en un sistema que no tiene sus rutas.
        $this->assertTrue(
            str_contains($vista, 'RADIOLOGIA_DISPONIBLE'),
            'Las llamadas a DICOM / análisis de IA deben quedar tras la bandera del módulo.'
        );

        foreach (['dicom', 'ai-analyses'] as $ruta) {
            $this->assertSame(
                0,
                collect(app('router')->getRoutes()->getRoutes())
                    ->filter(fn ($r) => str_contains($r->uri(), $ruta))
                    ->count(),
                "Existe una ruta «{$ruta}»: si el módulo volvió, quita la bandera de la vista."
            );
        }
    }
}
