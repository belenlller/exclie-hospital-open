<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\MarketingPage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class MarketingPageController extends Controller
{
    /**
     * Display the marketing pages admin panel.
     */
    public function index(): Response
    {
        $pages = MarketingPage::orderBy('created_at', 'desc')->get();

        // CRM ligero: embudo de leads (cirugía electiva empieza en un lead).
        $leads = \App\Models\Lead::with(['studyType:id,name', 'convertedPatient:id,first_name,paternal_last_name'])
            ->orderByRaw("CASE WHEN status IN ('operada','no_convertida') THEN 1 ELSE 0 END")
            ->orderBy('next_action_at')->orderByDesc('id')->limit(300)->get();

        return Inertia::render('Marketing', [
            'pages' => $pages,
            'leads' => $leads,
            'leadSources' => \App\Models\Lead::SOURCES,
            'leadStatuses' => \App\Models\Lead::STATUSES,
            'leadServices' => \App\Models\StudyType::where('active', true)->orderBy('name')->get(['id', 'name']),
            'successMessage' => session('success'),
        ]);
    }

    /**
     * Store a newly created marketing page in storage.
     */
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'content' => 'required|string',
            'active' => 'boolean',
        ]);

        // Clean SEO-friendly slug generation with Spanish character support
        $slug = Str::slug($validated['title']);
        
        // Ensure slug uniqueness
        $originalSlug = $slug;
        $counter = 1;
        while (MarketingPage::where('slug', $slug)->exists()) {
            $slug = $originalSlug . '-' . $counter;
            $counter++;
        }

        // M4 (revisión 2026-11-25): una cuenta de demostración guarda borradores, no publica: la
        // página activa se sirve a cualquiera en el dominio del hospital (`/mk/ver/{slug}`).
        $demo = \App\Support\DemoOutbound::aplica($request->user());
        $page = MarketingPage::create([
            'title' => $validated['title'],
            'slug' => $slug,
            'content' => $validated['content'],
            'active' => ! $demo && ($validated['active'] ?? true),
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'MARKETING_PAGE_CREATE',
            'description' => "Se creó la página de marketing: {$page->title} con slug: {$page->slug}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Página de marketing creada correctamente.');
    }

    /**
     * Update the specified marketing page in storage.
     */
    public function update(Request $request, $id): RedirectResponse
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'content' => 'required|string',
            'active' => 'boolean',
            'slug' => 'required|string|max:255',
        ]);

        $page = MarketingPage::findOrFail($id);

        // M4: una cuenta de demostración no publica ni cambia lo que ya está publicado.
        if (\App\Support\DemoOutbound::aplica($request->user()) && ($page->active || ($validated['active'] ?? true))) {
            return redirect()->back()->withErrors(['active' => 'En la demostración las páginas se guardan como borrador: no se publican ni se cambia una publicada.']);
        }

        // Clean slug formatting
        $slug = Str::slug($validated['slug']);
        
        // Check uniqueness if the slug is changing
        if ($slug !== $page->slug) {
            $originalSlug = $slug;
            $counter = 1;
            while (MarketingPage::where('slug', $slug)->where('id', '!=', $id)->exists()) {
                $slug = $originalSlug . '-' . $counter;
                $counter++;
            }
            $page->slug = $slug;
        }

        $page->title = $validated['title'];
        $page->content = $validated['content'];
        $page->active = $validated['active'] ?? true;
        $page->save();

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'MARKETING_PAGE_UPDATE',
            'description' => "Se actualizó la página de marketing: {$page->title}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Página de marketing actualizada correctamente.');
    }

    /**
     * Remove the specified marketing page from storage.
     */
    public function destroy(Request $request, $id): RedirectResponse
    {
        $page = MarketingPage::findOrFail($id);
        $title = $page->title;
        $page->delete();

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'MARKETING_PAGE_DELETE',
            'description' => "Se eliminó la página de marketing: {$title}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Página de marketing eliminada correctamente.');
    }

    /**
     * Display the public campaign page for patients.
     */
    public function showPublic(string $slug): Response
    {
        $page = MarketingPage::where('slug', $slug)->where('active', true)->firstOrFail();

        // Marca blanca (revisión 2026-11-25): el nombre y el teléfono salen de la identidad de la
        // clínica (tabla `emisores` / ajustes), no del código. Sin teléfono no hay botón.
        $clinica = \App\Support\ClinicIdentity::current();
        $digitos = preg_replace('/\D+/', '', (string) $clinica->phone);

        return Inertia::render('MarketingPublic', [
            'page' => $page->only(['title', 'content', 'created_at']),
            'clinica' => $clinica->name,
            'whatsapp' => strlen($digitos) === 10 ? '52'.$digitos : (strlen($digitos) === 12 && str_starts_with($digitos, '52') ? $digitos : null),
        ]);
    }
}
