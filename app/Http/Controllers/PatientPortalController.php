<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\ClinicalFile;
use App\Models\LegalDocument;
use App\Models\Patient;
use App\Models\PatientRegistration;
use App\Models\PatientRegistrationFile;
use App\Models\PatientUser;
use App\Support\ClinicIdentity;
use App\Support\LoginThrottle;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

/**
 * PORTAL DEL PACIENTE — auto-registro para que el paciente llegue con su ficha, su cuestionario
 * clínico y sus estudios ya capturados, y recepción no tenga que transcribir.
 *
 * ── LO QUE ESTA PUERTA HACE, Y LO QUE NO ──────────────────────────────────────────────
 * Crea una CUENTA del portal (PatientUser, guard `patient`) y un PRE-REGISTRO. No crea
 * expedientes, no aparece en Pacientes ni en la agenda, y no da acceso a nada del sistema.
 * Admisión revisa el pre-registro y lo vincula a un expediente (PatientRegistrationController):
 * hasta entonces es lo que la persona DECLARA, no un dato clínico del expediente (NOM-004).
 *
 * ── DEFENSAS ─────────────────────────────────────────────────────────────────────────
 *  · Ritmo por IP en alta y entrada (throttle en la ruta) y campo trampa `sitio_web`.
 *  · Consentimiento EXPRESO para datos sensibles de salud (LFPDPPP art. 9): se guarda la
 *    versión del aviso de privacidad aceptada, el momento, la IP y el navegador.
 *  · Cada quien ve solo SU pre-registro y SUS archivos: todo se resuelve desde la cuenta en
 *    sesión, nunca desde un id que llegue en la URL.
 *  · Archivos en el disco PRIVADO de subidas, PDF o imagen, hasta el tope de `config/subidas.php`
 *    (1 GB desde el 05-nov-2026), con cuota por pre-registro, por IP y piso de disco libre.
 *  · Cabeceras noindex/no-store (`portal.secure`).
 */
class PatientPortalController extends Controller
{
    private const MAX_FILES = 30;

    // ── Entrada y alta ───────────────────────────────────────────────────────────────

    public function showRegister(): Response
    {
        return Inertia::render('Portal/Registro', ['clinica' => ClinicIdentity::current()->name]);
    }

    public function register(Request $request)
    {
        // Campo trampa: se responde como éxito aparente para no enseñarle al robot.
        if (filled($request->input('sitio_web'))) {
            return redirect()->route('portal.login');
        }

        $data = $this->validateOrReturn($request, 'portal.register', [
            'first_name' => ['required', 'string', 'max:100'],
            'paternal_last_name' => ['required', 'string', 'max:100'],
            'maternal_last_name' => ['nullable', 'string', 'max:100'],
            'birth_date' => ['required', 'date', 'before_or_equal:today', 'after:1900-01-01'],
            'phone_primary' => ['required', 'string', 'max:20'],
            'email' => ['required', 'email', 'max:255', Rule::unique('patient_users', 'email')],
            'password' => ['required', 'confirmed', Password::min(8)],
            'acepta_aviso' => ['accepted'],
            'acepta_datos_sensibles' => ['accepted'],
        ], [
            'email.unique' => 'Ese correo ya tiene una cuenta. Entra con tu contraseña.',
            'acepta_aviso.accepted' => 'Para crear tu cuenta hay que aceptar el aviso de privacidad.',
            'acepta_datos_sensibles.accepted' => 'Necesitamos tu consentimiento expreso para guardar tus datos de salud.',
            'birth_date.before_or_equal' => 'La fecha de nacimiento no puede ser futura.',
        ]);

        $email = mb_strtolower(trim($data['email']));
        $aviso = LegalDocument::where('code', 'privacy_notice')->first();

        $account = DB::transaction(function () use ($data, $email, $aviso, $request) {
            $account = PatientUser::create([
                'name' => trim("{$data['first_name']} {$data['paternal_last_name']} " . ($data['maternal_last_name'] ?? '')),
                'email' => $email,
                'password' => $data['password'],
            ]);

            $reg = $account->registration()->create([
                'status' => 'borrador',
                'first_name' => $data['first_name'],
                'paternal_last_name' => $data['paternal_last_name'],
                'maternal_last_name' => $data['maternal_last_name'] ?? null,
                'birth_date' => $data['birth_date'],
                'phone_primary' => $data['phone_primary'],
                'email' => $email,
                'privacy_notice_version' => $aviso?->version,
                'privacy_accepted_at' => now(),
                'ip_address' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 255),
            ]);

            AuditLog::create([
                'action' => 'PATIENT_PORTAL_ACCOUNT_CREATED',
                'model_type' => PatientRegistration::class,
                'model_id' => $reg->id,
                'description' => sprintf(
                    'Cuenta del portal del paciente creada (pre-registro #%d). Aviso de privacidad v%s aceptado, con consentimiento expreso para datos de salud.',
                    $reg->id, $aviso?->version ?? '—',
                ),
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return $account;
        });

        Auth::guard('patient')->login($account);
        $request->session()->regenerate();
        $account->forceFill(['last_login_at' => now()])->save();

        return redirect()->route('portal.home')->with('success', 'Tu cuenta quedó creada. Completa tus datos cuando quieras: se guardan solos al pulsar «Guardar».');
    }

    public function showLogin(): Response
    {
        return Inertia::render('Portal/Login', ['clinica' => ClinicIdentity::current()->name]);
    }

    public function login(Request $request)
    {
        $data = $this->validateOrReturn($request, 'portal.login', [
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);
        $email = mb_strtolower(trim($data['email']));
        $ip = (string) $request->ip();

        // Revisión de seguridad 2026-11-25: la ruta solo frenaba por IP (throttle:10,1), así que
        // repartir los intentos entre IP o ir despacio adivinaba la contraseña de una paciente sin
        // fin. Mismo límite que el login del personal (LoginThrottle: correo + IP con bloqueo
        // creciente, y presupuesto por IP), con contadores propios. Se revisa ANTES de tocar la
        // contraseña y el aviso es el mismo exista o no la cuenta.
        $throttle = LoginThrottle::portal();
        if ($espera = $throttle->segundosDeEspera($email, $ip)) {
            return redirect()->route('portal.login')->withErrors(['email' => LoginThrottle::mensaje($espera)])->onlyInput('email');
        }

        if (! Auth::guard('patient')->attempt(['email' => $email, 'password' => $data['password']], $request->boolean('remember'))) {
            if ($bloqueo = $throttle->registrarFallo($email, $ip)) {
                // El correo no va en claro: es dato de una paciente (o de quien la suplanta).
                AuditLog::create([
                    'action' => 'PATIENT_PORTAL_LOCKOUT',
                    'description' => $bloqueo.' Portal del paciente, correo '.self::correoEnmascarado($email).'.',
                    'ip_address' => $ip,
                    'user_agent' => $request->userAgent(),
                ]);

                return redirect()->route('portal.login')->withErrors(['email' => LoginThrottle::mensaje($throttle->segundosDeEspera($email, $ip))])->onlyInput('email');
            }

            // Mensaje neutro: no dice si el correo existe.
            return redirect()->route('portal.login')->withErrors(['email' => 'Correo o contraseña incorrectos.'])->onlyInput('email');
        }

        $throttle->registrarAcierto($email, $ip);
        $request->session()->regenerate();
        $account = Auth::guard('patient')->user();
        $account->forceFill(['last_login_at' => now()])->save();

        AuditLog::create([
            'action' => 'PATIENT_PORTAL_LOGIN',
            'patient_id' => $account->registration?->patient_id,
            'model_type' => PatientUser::class,
            'model_id' => $account->id,
            'description' => "Entrada al portal del paciente (cuenta #{$account->id}).",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->intended(route('portal.home'));
    }

    public function logout(Request $request)
    {
        Auth::guard('patient')->logout();
        $request->session()->regenerateToken();

        return redirect()->route('portal.login');
    }

    /** Aviso de privacidad vigente, público: el paciente lo lee ANTES de crear su cuenta. */
    public function privacyNotice(): Response
    {
        $doc = LegalDocument::where('code', 'privacy_notice')->first();

        return Inertia::render('Portal/Aviso', [
            'clinica' => ClinicIdentity::current()->name,
            'titulo' => $doc?->title ?? 'Aviso de privacidad',
            'contenido' => $doc?->content ?? '',
            'version' => $doc?->version,
        ]);
    }

    // ── Mi registro ──────────────────────────────────────────────────────────────────

    public function home(Request $request): Response
    {
        $reg = $this->registration($request)->load('files', 'patient');

        return Inertia::render('Portal/Inicio', [
            'clinica' => ClinicIdentity::current()->name,
            'cuenta' => ['name' => $request->user('patient')->name, 'email' => $request->user('patient')->email],
            'registro' => [
                'status' => $reg->status,
                'status_label' => PatientRegistration::STATUSES[$reg->status] ?? $reg->status,
                'editable' => $reg->editable(),
                'faltan' => $reg->missingToSubmit(),
                'enviado' => $reg->submitted_at?->format('d/m/Y H:i'),
                'notas_revision' => $reg->status === 'rechazado' ? $reg->review_notes : null,
                'expediente' => $reg->patient ? ['id' => $reg->patient->id, 'nombre' => $reg->patient->full_name] : null,
            ],
            'datos' => $reg->formData(),
            'archivos' => $reg->files->map->forScreen()->values(),
            'cuestionario' => PatientRegistration::questionnaireFields(),
            'catalogos' => [
                'tiposDeSangre' => Patient::BLOOD_TYPES,
                'regimenes' => \App\Domain\Billing\SatCatalog::regimes(),
                'usosCfdi' => \App\Domain\Billing\SatCatalog::cfdiUses(),
                'tiposDeArchivo' => collect(PatientRegistrationFile::KINDS)->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
            ],
            'maxMb' => \App\Support\Subidas::maxMb(),
            'maxTexto' => \App\Support\Subidas::maxTexto(),
        ]);
    }

    // Las respuestas van a `portal.home` explícito, nunca `back()`: el portal manda
    // `Referrer-Policy: no-referrer` (PHI) y sin Referer `back()` cae a la última página
    // completa vista — la de registro —, no a donde estaba el paciente.
    public function save(Request $request)
    {
        $reg = $this->registration($request);
        if (! $reg->editable()) {
            return redirect()->route('portal.home')->with('error', 'Tus datos ya están en tu expediente. Si algo cambió, avísale a recepción.');
        }

        $reg->update($this->validateData($request));

        return redirect()->route('portal.home')->with('success', 'Guardado.');
    }

    /** Guarda y lo manda a recepción. Exige lo mínimo para abrir un expediente. */
    public function submit(Request $request)
    {
        $reg = $this->registration($request);
        if (! $reg->editable()) {
            return redirect()->route('portal.home')->with('error', 'Tus datos ya están en tu expediente.');
        }

        $reg->fill($this->validateData($request));
        if ($faltan = $reg->missingToSubmit()) {
            $reg->save();

            return redirect()->route('portal.home')->with('error', 'Para enviarlo falta: ' . implode(', ', $faltan) . '.');
        }

        $reg->forceFill(['status' => 'enviado', 'submitted_at' => now(), 'review_notes' => null])->save();

        AuditLog::create([
            'action' => 'PATIENT_PREREGISTRATION_SUBMITTED',
            'model_type' => PatientRegistration::class,
            'model_id' => $reg->id,
            'description' => "Pre-registro #{$reg->id} enviado a recepción desde el portal ({$reg->files()->count()} archivo(s)).",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->route('portal.home')->with('success', 'Listo: recepción ya tiene tus datos. Te avisarán si falta algo.');
    }

    // ── Estudios y análisis ──────────────────────────────────────────────────────────

    /** Un archivo por petición (el balanceador de Cloud Run corta a 32 MB). JSON siempre. */
    public function uploadFile(Request $request)
    {
        $reg = $this->registration($request);

        $v = Validator::make($request->all(), [
            'kind' => ['required', Rule::in(array_keys(PatientRegistrationFile::KINDS))],
            'title' => ['required', 'string', 'max:255'],
            'file' => ['required', 'file', 'mimes:pdf,png,jpg,jpeg,webp', 'max:'.\App\Support\Subidas::maxKb()],
        ], \App\Support\Subidas::mensajes('file', 'Toma la foto con menos resolución o divídelo.') + [
            'title.required' => 'Escribe qué estudio es (por ejemplo «Biometría hemática, agosto»).',
            'file.mimes' => 'Formato no admitido. Sube PDF o una foto (JPG, PNG, WEBP).',
        ]);
        if ($v->fails()) {
            return response()->json(['message' => $v->errors()->first(), 'errors' => $v->errors()->toArray()], 422);
        }
        if ($reg->files()->count() >= self::MAX_FILES) {
            return response()->json(['message' => 'Llegaste al máximo de ' . self::MAX_FILES . ' archivos. Lleva los demás a recepción.'], 422);
        }

        $data = $v->validated();
        $archivo = $request->file('file');
        // Revisión 2026-11-25: la cuota se revisa y se APARTA en un paso (Subidas::reservar), así
        // varias subidas en paralelo del mismo pre-registro o de la misma IP no pasan juntas.
        $reserva = \App\Support\Subidas::reservar($archivo, $request->ip(), (int) $reg->files()->sum('size'), "portal:{$reg->id}");
        if (is_string($reserva)) {
            return response()->json(['message' => $reserva, 'errors' => ['file' => [$reserva]]], 422);
        }
        $disk = (string) config('filesystems.uploads_disk', 'local');
        try {
            $path = $archivo->store("portal-pacientes/{$reg->id}", $disk);
        } catch (\Throwable $e) {
            $reserva->cancelar();
            throw $e;
        }
        if (! $path) {
            $reserva->cancelar();
            \Illuminate\Support\Facades\Log::error('Portal del paciente: no se pudo guardar un archivo', ['disco' => $disk, 'pre_registro' => $reg->id]);

            return response()->json(['message' => 'No se pudo guardar el archivo en el servidor. Intenta de nuevo; si sigue, avisa a recepción.'], 500);
        }

        try {
            $file = $this->registrarArchivo($reg, $data, $archivo, $path, $request);
        } catch (\Throwable $e) {
            $reserva->cancelar();
            try { Storage::disk($disk)->delete($path); } catch (\Throwable) {}
            throw $e;
        }
        $reserva->confirmar();

        return response()->json($file->fresh()->forScreen(), 201);
    }

    private function registrarArchivo(PatientRegistration $reg, array $data, \Illuminate\Http\UploadedFile $archivo, string $path, Request $request): PatientRegistrationFile
    {
        return DB::transaction(function () use ($reg, $data, $archivo, $path, $request) {
            $file = $reg->files()->create([
                'kind' => $data['kind'],
                'title' => $data['title'],
                'file_path' => $path,
                'original_name' => mb_substr($archivo->getClientOriginalName(), 0, 255),
                // A1: el tipo detectado en el servidor, no el que declara el navegador.
                'mime' => $archivo->getMimeType(),
                'size' => $archivo->getSize(),
            ]);

            // Ya hay expediente: Admisión validó a la persona, así que el estudio entra directo.
            if ($reg->status === 'vinculado' && $reg->patient_id) {
                self::copyToRecord($file, $reg->patient_id);
            }

            AuditLog::create([
                'action' => 'PATIENT_PORTAL_FILE_UPLOAD',
                'patient_id' => $reg->patient_id,
                'model_type' => PatientRegistration::class,
                'model_id' => $reg->id,
                'description' => "El paciente subió «{$file->title}» ({$file->kind}) desde el portal (pre-registro #{$reg->id}).",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return $file;
        });
    }

    public function deleteFile(Request $request, int $fileId)
    {
        $reg = $this->registration($request);
        $file = $reg->files()->whereKey($fileId)->firstOrFail();
        if ($file->clinical_file_id) {
            return response()->json(['message' => 'Este estudio ya está en tu expediente; para quitarlo, pídelo en recepción.'], 422);
        }

        try { Storage::disk((string) config('filesystems.uploads_disk', 'local'))->delete($file->file_path); } catch (\Throwable) {}
        $file->delete();

        return response()->json(['ok' => true]);
    }

    public function downloadFile(Request $request, int $fileId)
    {
        $file = $this->registration($request)->files()->whereKey($fileId)->firstOrFail();
        $disk = Storage::disk((string) config('filesystems.uploads_disk', 'local'));
        abort_unless($disk->exists($file->file_path), 404);

        // A1 (revisión 2026-11-25): el tipo sale del contenido, no del navegador que lo subió.
        return \App\Support\ArchivoServido::responder($disk, $file->file_path, $file->original_name ?: basename($file->file_path));
    }

    // ── Apoyo ────────────────────────────────────────────────────────────────────────

    /** «a•••@dominio»: basta para reconocer un ataque en la bitácora sin escribir el correo. */
    private static function correoEnmascarado(string $email): string
    {
        [$local, $dominio] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($local, 0, 1).'•••@'.$dominio;
    }

    /** El pre-registro de la cuenta en sesión. Nunca desde un id de la URL. */
    private function registration(Request $request): PatientRegistration
    {
        return $request->user('patient')->registrationOrCreate();
    }

    /** Copia un archivo del portal al expediente (mismo archivo en disco; fila en clinical_files). */
    public static function copyToRecord(PatientRegistrationFile $file, int $patientId): void
    {
        $clinical = ClinicalFile::create([
            'patient_id' => $patientId,
            'uploaded_by' => null,
            'kind' => $file->kind,
            'title' => "{$file->title} (subido por el paciente)",
            'file_path' => $file->file_path,
            'mime' => $file->mime,
            'size' => $file->size,
        ]);
        $file->forceFill(['clinical_file_id' => $clinical->id])->save();
    }

    /**
     * `validate()` que, al fallar, vuelve a una ruta FIJA del portal. Sin Referer (no-referrer)
     * la redirección por defecto cae a la última página completa vista, que puede ser otra.
     */
    private function validateOrReturn(Request $request, string $route, array $rules, array $messages = []): array
    {
        try {
            return $request->validate($rules, $messages);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e->redirectTo(route($route));
        }
    }

    /** Todo es opcional al guardar avance; el mínimo se exige al enviar (missingToSubmit). */
    private function validateData(Request $request): array
    {
        $data = $this->validateOrReturn($request, 'portal.home', [
            'first_name' => ['nullable', 'string', 'max:100'],
            'paternal_last_name' => ['nullable', 'string', 'max:100'],
            'maternal_last_name' => ['nullable', 'string', 'max:100'],
            'birth_date' => ['nullable', 'date', 'before_or_equal:today', 'after:1900-01-01'],
            'gender' => ['nullable', Rule::in(['M', 'F', 'O'])],
            'curp' => ['nullable', 'string', 'size:18', 'regex:/^[A-Z]{4}\d{6}[HM][A-Z]{5}[A-Z0-9]\d$/i'],
            'civil_status' => ['nullable', 'string', 'max:50'],
            'occupation' => ['nullable', 'string', 'max:150'],
            'education' => ['nullable', 'string', 'max:100'],
            'religion' => ['nullable', 'string', 'max:100'],
            'blood_type' => ['nullable', Rule::in(Patient::BLOOD_TYPES)],
            'phone_primary' => ['nullable', 'string', 'max:20'],
            'phone_secondary' => ['nullable', 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:255'],
            'street' => ['nullable', 'string', 'max:255'],
            'ext_number' => ['nullable', 'string', 'max:20'],
            'int_number' => ['nullable', 'string', 'max:20'],
            'neighborhood' => ['nullable', 'string', 'max:150'],
            'zip' => ['nullable', 'digits:5'],
            'municipality' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'responsible_relationship' => ['nullable', 'string', 'max:60'],
            'responsible_name' => ['nullable', 'string', 'max:255'],
            'responsible_phone' => ['nullable', 'string', 'max:20'],
            'responsible_address' => ['nullable', 'string', 'max:500'],
            'emergency_contact_name' => ['nullable', 'string', 'max:255'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:20'],
            'wants_invoice' => ['boolean'],
            'tax_id' => ['nullable', 'string', 'min:12', 'max:13'],
            'legal_name' => ['nullable', 'string', 'max:255'],
            'tax_system' => ['nullable', 'string', 'max:8'],
            'tax_zip' => ['nullable', 'digits:5'],
            'cfdi_use' => ['nullable', 'string', 'max:8'],
            'questionnaire' => ['nullable', 'array', 'max:200'],
            'allergies' => ['nullable', 'array', 'max:20'],
            'allergies.*.substance' => ['required', 'string', 'max:255'],
            'allergies.*.reaction' => ['nullable', 'string', 'max:255'],
            'current_medications' => ['nullable', 'string', 'max:2000'],
            'weight_kg' => ['nullable', 'numeric', 'min:1', 'max:400'],
            'height_cm' => ['nullable', 'integer', 'min:30', 'max:250'],
        ], [
            'curp.size' => 'La CURP tiene 18 caracteres.',
            'curp.regex' => 'La CURP no tiene el formato oficial.',
            'zip.digits' => 'El código postal tiene 5 dígitos.',
            'tax_zip.digits' => 'El código postal fiscal tiene 5 dígitos.',
            'allergies.*.substance.required' => 'Escribe a qué eres alérgico(a) o quita el renglón.',
        ]);

        // Cadenas vacías → null: una fecha o un número vacío no es un dato.
        $data = array_map(fn ($v) => $v === '' ? null : $v, $data);
        foreach (['curp', 'tax_id'] as $k) {
            if (! empty($data[$k])) {
                $data[$k] = strtoupper(trim($data[$k]));
            }
        }
        $data['questionnaire'] = PatientRegistration::sanitizeQuestionnaire($data['questionnaire'] ?? []);
        $data['allergies'] = array_values(array_map(fn ($a) => [
            'substance' => trim($a['substance']), 'reaction' => trim((string) ($a['reaction'] ?? '')),
        ], $data['allergies'] ?? []));
        $data['wants_invoice'] = (bool) ($data['wants_invoice'] ?? false);

        // Revisión de seguridad 2026-11-25: los textos del cuestionario no tenían tope y la cuenta
        // del portal la abre cualquiera; con cuerpos de hasta 1.1 GB, cada «Guardar» podía meter
        // cientos de MB a la base. Mismo tope que los borradores del personal.
        $maxKb = max(1, (int) config('subidas.borrador_max_kb', 256));
        if (strlen((string) json_encode($data['questionnaire'])) > $maxKb * 1024) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'questionnaire' => "El cuestionario es demasiado largo (más de {$maxKb} KB). Resume las respuestas o coméntalo en recepción.",
            ])->redirectTo(route('portal.home'));
        }

        return $data;
    }
}
