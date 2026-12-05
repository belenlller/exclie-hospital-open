<?php

namespace App\Http\Controllers;

use App\Support\Manuals\Manual;
use App\Support\Manuals\ManualLibrary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * ZONA «ENTRENAMIENTO» — la casa del manual dentro del sistema.
 *
 * Decisiones del responsable del producto que este controlador ejecuta (plan del 29-ago-2026 §0.2 y §5):
 *
 *  · La zona va ARRIBA A LA IZQUIERDA de la interfaz (eso lo pone `AppLayout.vue`).
 *  · Dos formas del MISMO manual: **PDF descargable** y **versión web con buscador**. No son
 *    dos contenidos: los dos salen del mismo `manual.json`, así que no pueden desincronizarse
 *    — el PDF se regenera del mismo archivo con `resources/manuales/generar-manual.py`.
 *  · Los manuales son POR PERFIL, no por persona. Cada quien ve el suyo; el administrador ve
 *    todos.
 *  · La hojita del checador es TRANSVERSAL: la ve cualquier usuario autenticado, incluido el
 *    médico. Por eso `show`, `pdf` y `capture` NO llevan el middleware `view:menu.entrenamiento`
 *    y autorizan manual por manual: si colgaran de la capacidad de la zona, quitarle
 *    «Entrenamiento» a un perfil también le quitaría el «cómo checo mi entrada».
 *
 * ── POR QUÉ EL PDF NO SE GENERA AQUÍ ─────────────────────────────────────────────────────
 * El PDF viene ya generado y commiteado (método de la casa: Chrome headless, offline). Este
 * controlador solo lo entrega. Generarlo por petición obligaría a llevar un navegador dentro
 * del contenedor de producción para producir un archivo que solo cambia cuando cambia el
 * manual — y el manual cambia en un commit, no en una visita.
 *
 * ── LAS CAPTURAS NO SON PÚBLICAS ─────────────────────────────────────────────────────────
 * Son fotos del sistema por dentro (aunque hoy con pacientes demo). No viven en `public/`:
 * se sirven por `capture()`, que exige sesión, aplica el mismo permiso que el manual y solo
 * entrega archivos DECLARADOS en `manual.json` — lista blanca, no saneamiento de rutas.
 */
class TrainingController extends Controller
{
    /** Lista de manuales del perfil de quien está conectado + las hojitas transversales. */
    public function index(Request $request): Response
    {
        $user = Auth::user();
        $manuales = ManualLibrary::visibleFor($user);

        return Inertia::render('Training', [
            'manuals' => array_map(fn (Manual $m) => $m->toArray(false), $manuales),
            'profileName' => ManualLibrary::profileNameFor($user),
            'isAdmin' => ManualLibrary::isAdmin($user),
            'searchUrl' => '/entrenamiento/buscar',
        ]);
    }

    /** Versión WEB del manual: se lee en pantalla y se busca por texto. */
    public function show(Request $request, string $manual): Response
    {
        $m = $this->autorizado($manual);

        return Inertia::render('TrainingManual', [
            'manual' => $m->toArray(),
            'pdfAvailable' => $m->pdfExists(),
        ]);
    }

    /** Descarga del PDF del manual. */
    public function pdf(Request $request, string $manual): BinaryFileResponse
    {
        $m = $this->autorizado($manual);

        // Todavía no lo genera nadie: 404 honesto. La pantalla ya no ofrece el botón cuando
        // `pdf_disponible` viene en falso, así que llegar aquí es entrar por URL a pelo.
        abort_unless($m->pdfExists(), 404);

        return response()->download($m->pdfPath(), $m->pdfFileName(), [
            'Content-Type' => 'application/pdf',
        ]);
    }

    /** Captura de un capítulo. Mismo permiso que el manual; solo archivos declarados. */
    public function capture(Request $request, string $manual, string $archivo): HttpResponse
    {
        $m = $this->autorizado($manual);

        $ruta = $m->capturaPath($archivo);
        $mime = Manual::mimeDe($archivo);
        abort_if($ruta === null || $mime === null, 404);

        return response()->file($ruta, [
            'Content-Type' => $mime,
            // Privado: es material interno, no debe quedar en caches compartidos.
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    /**
     * Buscador de la zona: busca en TODOS los manuales que quien pregunta puede abrir y
     * contesta en qué capítulo está cada coincidencia.
     */
    public function search(Request $request): JsonResponse
    {
        // Una consulta con bytes que no son UTF-8 válido no debe tumbar la respuesta
        // JSON con un 500: se sanea y se busca lo que quede.
        $q = mb_scrub((string) $request->query('q', ''), 'UTF-8');
        $resultados = ManualLibrary::search(Auth::user(), $q);

        return response()->json([
            'q' => $q,
            'total' => count($resultados),
            'results' => $resultados,
        ]);
    }

    /** Resuelve el manual y aplica el permiso. 404 si no existe, 403 si es ajeno. */
    private function autorizado(string $slug): Manual
    {
        $m = ManualLibrary::find($slug);
        abort_if($m === null, 404);

        // 403 y no 404 a propósito: que el manual del puesto de al lado existe no es un
        // secreto — la lista de perfiles está a la vista en la pantalla de Perfiles. Lo que
        // importa es que no se pueda LEER, y un 403 lo dice sin ambigüedad.
        abort_unless(ManualLibrary::allows(Auth::user(), $m), 403);

        return $m;
    }
}
