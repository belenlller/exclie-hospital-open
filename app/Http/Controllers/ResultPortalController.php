<?php

namespace App\Http\Controllers;

use App\Enums\StudyStatus;
use App\Mail\PortalAccessLinkMail;
use App\Models\AuditLog;
use App\Models\Interpretation;
use App\Models\Patient;
use App\Models\ResultToken;
use App\Models\Study;
use App\Services\InterpretationPdfService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Portal público de resultados (C-1 cerrado).
 *
 * Ya NO existe "login" de paciente con ID + fecha de nacimiento (credencial adivinable,
 * prohibida por las reglas del proyecto). El único acceso es por token opaco (`result_tokens`):
 *  - entregado por el staff (QR del PDF, correo, WhatsApp), o
 *  - solicitado por el propio paciente vía magic-link a su correo registrado.
 */
class ResultPortalController extends Controller
{
    /** Máximo de pacientes distintos a los que se envía enlace por un mismo correo. */
    private const MAX_LINKS_PER_REQUEST = 5;

    /**
     * Página pública del portal: explica el acceso por enlace/QR y ofrece el
     * formulario de "solicitar un nuevo enlace" por correo. Sin credenciales.
     */
    public function index(): Response|RedirectResponse
    {
        if (session()->has('patient_auth_id')) {
            return redirect()->route('results.dashboard');
        }

        return Inertia::render('ResultPortal', [
            'error' => session('error'),
            'success' => session('success'),
            'status' => session('status'),
            'clinic' => $this->marca(),
        ]);
    }

    /**
     * Magic-link de autoservicio: el paciente escribe su correo y, si existe un
     * paciente con ese correo y al menos un estudio, se le envía un enlace
     * tokenizado nuevo (7 días). La respuesta es SIEMPRE neutra — nunca revela si
     * el correo está registrado (anti-enumeración) — y la ruta lleva throttle:3,1.
     *
     * Si varios pacientes comparten el correo (p. ej. familiares), se envía un
     * correo con su enlace POR CADA paciente (máx. 5, los de registro más
     * reciente): cada enlace abre solo el expediente de ese paciente.
     */
    public function requestLink(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'email' => 'required|email:rfc',
        ]);

        $email = mb_strtolower(trim($validated['email']));

        // Bitácora del intento (append-only). Se registra SIEMPRE, exista o no el
        // correo; el detalle va en new_values porque audit_log no tiene description.
        AuditLog::create([
            'user_id' => null, // solicitud anónima desde el portal público
            'action' => 'PORTAL_LINK_REQUESTED',
            'new_values' => ['email' => $email],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        $patients = Patient::where('email', $email)
            ->whereHas('studies')
            ->orderByDesc('id')
            ->limit(self::MAX_LINKS_PER_REQUEST)
            ->get();

        foreach ($patients as $patient) {
            $study = $patient->studies()->orderByDesc('study_date')->orderByDesc('id')->first();

            // 7 días de vigencia para comodidad del paciente; los QR/correos del
            // staff conservan 72 h (parámetro de issueFor, no cambio global).
            $token = ResultToken::issueFor($study, ResultToken::SELF_SERVICE_TTL_HOURS);
            $portalUrl = \App\Support\PublicUrl::route('results.token', ['token' => $token->token]);

            try {
                Mail::to($email)->send(new PortalAccessLinkMail($patient, $portalUrl, $token->expires_at));

                AuditLog::create([
                    'user_id' => null,
                    'action' => 'PORTAL_LINK_SENT',
                    'patient_id' => $patient->id,
                    'study_id' => $study->id,
                    'model_type' => ResultToken::class,
                    'model_id' => $token->id,
                    'new_values' => [
                        'email' => $email,
                        'expires_at' => $token->expires_at->toIso8601String(),
                    ],
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);
            } catch (\Throwable $e) {
                // Falla de SMTP: no romper la respuesta neutra ni filtrar existencia.
                Log::error('Fallo al enviar magic-link del portal de resultados', [
                    'patient_id' => $patient->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Respuesta neutra SIEMPRE (haya o no coincidencias, falle o no el envío).
        return redirect()->route('results.portal')->with(
            'status',
            'Si encontramos tus datos, en unos minutos recibirás un correo con tu enlace de acceso. Revisa también tu bandeja de spam.'
        );
    }

    /**
     * La marca de ESTA clínica, para las tres pantallas del portal.
     *
     * Sale de `ClinicIdentity`, la misma fuente que el membrete de los impresos. Al portar el
     * portal venía QUEMADO el nombre del consultorio de origen en las tres pantallas y en el
     * correo, y se publicó así: cualquiera que abriera el portal leía el nombre de otra
     * clínica. Es el defecto de auditoría, y en la cara pública al paciente es más caro que en un
     * impreso. Con esto, además, el mismo código sirve de demo de Exclie sin tocar una línea:
     * `ClinicIdentity` ya devuelve la marca genérica cuando la instalación corre en modo demo.
     *
     * @return array{name: string, tagline: ?string, footer: ?string}
     */
    private function marca(): array
    {
        $org = \App\Support\ClinicIdentity::current();

        return [
            'name' => $org->name,
            'tagline' => $org->addressLines[0] ?? null,
            'footer' => trim(implode(' · ', array_filter([
                $org->name,
                implode(', ', $org->addressLines),
                $org->phone ? "Tel. {$org->phone}" : null,
            ]))) ?: null,
        ];
    }

    /**
     * Abre un magic-link: valida el token opaco y, en vez de dar acceso directo,
     * exige un SEGUNDO FACTOR (fecha de nacimiento) antes de mostrar PHI.
     *
     * El token (alta entropía, reutilizable dentro de su vigencia, caducidad) es el factor primario; el 2º
     * factor es defensa en profundidad — NO es "fecha de nacimiento como contraseña"
     * (eso era el patrón C-1 ya cerrado, con IDs enumerables y sin token). Ver Actualizaciones.md §2.1.
     */
    public function accessByToken(Request $request, string $token): RedirectResponse
    {
        $resultToken = ResultToken::where('token', $token)->first();

        if (! $resultToken || ! $resultToken->isValid()) {
            return redirect()->route('results.portal')->with('error', 'El enlace de acceso ya no es válido o ha expirado. Puedes solicitar un enlace nuevo aquí mismo con tu correo registrado.');
        }

        // Guardar el token como "pendiente de 2º factor"; NO se crea sesión de paciente aún.
        // Los intentos del 2º factor NO viven aquí: se cuentan en el propio enlace
        // (`result_tokens.failed_attempts`), así que reabrirlo no los reinicia (M6).
        session([
            'pending_token_id' => $resultToken->id,
            'pending_study_id' => $resultToken->study_id,
            'pending_patient_id' => $resultToken->study->patient_id,
        ]);

        return redirect()->route('results.verify');
    }

    /** Muestra el formulario del 2º factor (sin revelar PHI del paciente todavía). */
    public function verifyForm(Request $request): Response|RedirectResponse
    {
        if (! session()->has('pending_token_id')) {
            return redirect()->route('results.portal')->with('error', 'Abre de nuevo tu enlace de acceso.');
        }

        return Inertia::render('ResultPortalVerify', [
            'error' => session('error'),
            'clinic' => $this->marca(),
        ]);
    }

    /**
     * Valida el 2º factor (fecha de nacimiento) contra el paciente del token pendiente.
     * Al acertar, crea la sesión del paciente y registra el acceso. Bloquea tras N intentos.
     */
    public function verify(Request $request): RedirectResponse
    {
        if (! session()->has('pending_token_id')) {
            return redirect()->route('results.portal')->with('error', 'Abre de nuevo tu enlace de acceso.');
        }

        $data = $request->validate(['birth_date' => 'required|date']);

        $resultToken = ResultToken::find(session('pending_token_id'));
        if (! $resultToken || ! $resultToken->isValid()) {
            session()->forget(['pending_token_id', 'pending_study_id', 'pending_patient_id']);

            return redirect()->route('results.portal')->with('error', 'El enlace ya no es válido. Solicita uno nuevo.');
        }

        $patient = Patient::findOrFail(session('pending_patient_id'));
        $expected = $patient->birth_date instanceof Carbon ? $patient->birth_date->format('Y-m-d') : (string) $patient->birth_date;
        $given = Carbon::parse($data['birth_date'])->format('Y-m-d');

        if (! hash_equals($expected, $given)) {
            // El contador vive en el enlace, no en la sesión (M6, revisión 2026-11-23): antes volver
            // a abrir el enlace lo reiniciaba y daba otros cinco intentos cada vez.
            $attempts = $resultToken->registrarIntentoFallido();

            AuditLog::create([
                'user_id' => null,
                'action' => 'PATIENT_PORTAL_2FA_FAILED',
                'patient_id' => $patient->id,
                'study_id' => session('pending_study_id'),
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            if ($attempts >= ResultToken::MAX_2FA_ATTEMPTS) {
                session()->forget(['pending_token_id', 'pending_study_id', 'pending_patient_id']);
                AuditLog::create([
                    'user_id' => null,
                    'action' => 'PATIENT_PORTAL_TOKEN_LOCKED',
                    'patient_id' => $patient->id,
                    'study_id' => $resultToken->study_id,
                    'model_type' => ResultToken::class,
                    'model_id' => $resultToken->id,
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);

                return redirect()->route('results.portal')->with('error', 'Demasiados intentos. Por seguridad, solicita un enlace nuevo con tu correo.');
            }

            return redirect()->route('results.verify')->with('error', 'La fecha no coincide. Verifica e intenta de nuevo.');
        }

        // 2º factor correcto → crear sesión de paciente.
        session([
            'patient_auth_id' => $patient->id,
            'highlight_study_id' => session('pending_study_id'),
        ]);
        session()->forget(['pending_token_id', 'pending_study_id', 'pending_patient_id']);
        // Identificador de sesión nuevo en el momento en que la sesión gana acceso a PHI
        // (fijación de sesión; revisión de seguridad 2026-11-23). El login del personal y el
        // del portal del paciente ya lo hacían; este no.
        $request->session()->regenerate();

        AuditLog::create([
            'user_id' => null,
            'action' => 'PATIENT_PORTAL_TOKEN_ACCESS',
            'patient_id' => $patient->id,
            'study_id' => $resultToken->study_id,
            'model_type' => ResultToken::class,
            'model_id' => $resultToken->id,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->route('results.dashboard')->with('success', 'Se cargó tu expediente de manera segura.');
    }

    /**
     * Display patient's clinical studies and approved reports.
     */
    public function dashboard(): Response|RedirectResponse
    {
        if (! session()->has('patient_auth_id')) {
            return redirect()->route('results.portal')->with('error', 'Tu sesión expiró. Abre de nuevo tu enlace de acceso o solicita uno nuevo con tu correo.');
        }

        $patient = Patient::findOrFail(session('patient_auth_id'));

        // Load studies with approved interpretations, services, and branches
        $studies = Study::with([
            'studyTypes',
            'branch',
            'interpretations' => function ($query) {
                $query->where('status', StudyStatus::APROBADO);
            },
        ])
            ->where('patient_id', $patient->id)
            ->orderBy('study_date', 'desc')
            ->get();

        $studyIds = $studies->pluck('id');

        // Próxima cita: lo primero que un paciente espera de su portal.
        $proxima = Study::with('studyTypes', 'branch')
            ->where('patient_id', $patient->id)
            ->where('status', StudyStatus::AGENDADO)
            ->where('study_date', '>=', now())
            ->orderBy('study_date')
            ->first();

        // NOTA DE ALCANCE (02-sep-2026): el portal de otro sistema de la familia además comparte fotografías de
        // avance, simulaciones y videos. Aquí NO se portan: el responsable del producto decidió el 29-ago que
        // La clínica omite «Resultados esperados» y «Videos», y el set comparativo antes/después
        // es dato sensible que no se comparte por decisión del propio módulo. El portal de esta
        // clínica entrega lo que la obligación transversal pide: el resultado y su PDF.

        // Saldo de la Tarjeta Cliente Frecuente: la paciente ve lo que ha acumulado.
        $loyalty = app(\App\Domain\Loyalty\Services\LoyaltyService::class)->statementFor($patient);

        return Inertia::render('ResultPortalDashboard', [
            'loyalty' => $loyalty,
            'patient' => [
                'id' => $patient->id,
                'full_name' => $patient->fullName,
                'birth_date' => $patient->birth_date instanceof Carbon ? $patient->birth_date->format('Y-m-d') : $patient->birth_date,
                'email' => $patient->email,
            ],
            // Solo lo que la pantalla pinta (revisión de seguridad 2026-11-23). Antes viajaban
            // los modelos completos al navegador de la paciente: notas internas y motivo de
            // cancelación del procedimiento, borrador de insumos, honorarios y comisión
            // sugeridos del catálogo, plantilla de consentimiento, y de cada reporte la
            // calificación docente, la nota correctiva y los ids del personal.
            'studies' => $studies->map(fn (Study $s) => [
                'id' => $s->id,
                'study_date' => optional($s->study_date)->toIso8601String(),
                'branch' => $s->branch ? ['name' => $s->branch->name] : null,
                'study_types' => $s->studyTypes->map(fn ($t) => ['name' => $t->name])->values(),
                // La pantalla solo necesita saber si hay reporte aprobado (PDF descargable).
                'interpretations' => $s->interpretations->map(fn ($i) => ['id' => $i->id])->values(),
            ])->values(),
            'nextAppointment' => $proxima ? [
                'date' => optional($proxima->study_date)->toIso8601String(),
                'services' => $proxima->studyTypes->pluck('name')->values(),
                'branch' => optional($proxima->branch)->name,
            ] : null,
            'clinic' => $this->marca(),
            'highlightStudyId' => session('highlight_study_id'),
            'successMessage' => session('success'),
        ]);
    }

    /**
     * Terminate patient portal session.
     */
    public function logout(): RedirectResponse
    {
        session()->forget(['patient_auth_id', 'highlight_study_id']);

        return redirect()->route('results.portal');
    }

    /**
     * Genera y transmite el PDF de resultados de un estudio para el portal del paciente.
     * Antes redirigía a interpretations.pdf (ruta con middleware auth), lo que dejaba
     * fuera al paciente con sesión de portal; ahora el PDF se genera aquí directamente.
     */
    public function downloadPdf(Request $request, $studyId, InterpretationPdfService $pdfService)
    {
        $study = Study::findOrFail($studyId);

        // Control de acceso: el paciente dueño (sesión de portal) o un usuario
        // de clínica cuyo PERFIL lo permita (StudyPolicy::viewResults) — nunca basta
        // Auth::check(): el studyId es enumerable.
        $isOwningPatient = session('patient_auth_id') == $study->patient_id;

        if (! $isOwningPatient && (Auth::user() === null || Auth::user()->cannot('viewResults', $study))) {
            abort(403, 'No tiene autorización para ver este reporte clínico.');
        }

        // Find the approved interpretation (versión vigente)
        $interpretation = $study->interpretations()
            ->where('status', StudyStatus::APROBADO)
            ->where('is_current', true)
            ->first();

        if (! $interpretation) {
            abort(404, 'No se ha publicado la interpretación de este estudio clínico.');
        }

        $pdf = $pdfService->build($interpretation);

        // Bitácora de acceso a PHI (append-only).
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'RESULT_PDF_DOWNLOAD',
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'model_type' => Interpretation::class,
            'model_id' => $interpretation->id,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return $pdf->stream($pdfService->filename($interpretation));
    }

    /**
     * Create or retrieve an existing secure access token for a study.
     */
    public function generateToken(Request $request, $studyId)
    {
        // Require active clinic user session to generate tokens
        if (! Auth::check()) {
            return response()->json(['error' => 'No autorizado'], 403);
        }

        $study = Study::findOrFail($studyId);

        // Reutiliza el token vigente o emite uno nuevo (mecanismo único en ResultToken::issueFor).
        $token = ResultToken::issueFor($study);

        $url = \App\Support\PublicUrl::route('results.token', ['token' => $token->token]);

        return response()->json([
            'success' => true,
            'url' => $url,
            'token' => $token->token,
            'expires_at' => $token->expires_at->toIso8601String(),
        ]);
    }
}
