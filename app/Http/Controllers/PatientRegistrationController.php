<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Patient;
use App\Models\PatientRegistration;
use App\Models\PatientRegistrationFile;
use App\Support\Clinical\NoteSchema;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * PRE-REGISTROS del portal del paciente: la bandeja de Admisión.
 *
 * El paciente declara; Admisión valida. Aquí recepción revisa lo que llegó, busca si la persona
 * ya tiene expediente y elige: abrir uno nuevo con esos datos, unirlo a uno existente (solo se
 * completan los campos VACÍOS: nunca se pisa lo que el expediente ya tenía) o devolverlo con una
 * nota. Al vincular pasan al expediente las alergias declaradas, los estudios subidos y, si pidió
 * factura, sus datos fiscales. El cuestionario NO se convierte en nota clínica: el médico lo ve
 * precargado en la historia clínica y la asienta él (NOM-004).
 */
class PatientRegistrationController extends Controller
{
    public function index(Request $request): Response
    {
        $status = $request->query('status', 'enviado');
        $status = array_key_exists($status, PatientRegistration::STATUSES) ? $status : 'enviado';

        $rows = PatientRegistration::with('patient:id,first_name,paternal_last_name,maternal_last_name')
            ->where('status', $status)
            ->orderByDesc($status === 'borrador' ? 'updated_at' : 'submitted_at')
            ->limit(200)->get()
            ->map(fn (PatientRegistration $r) => [
                'id' => $r->id,
                'nombre' => $r->fullName() ?: '(sin nombre)',
                'nacimiento' => $r->birth_date?->format('d/m/Y'),
                'telefono' => $r->phone_primary,
                'correo' => $r->email,
                'enviado' => $r->submitted_at?->format('d/m/Y H:i'),
                'actualizado' => $r->updated_at?->format('d/m/Y H:i'),
                'archivos' => $r->files()->count(),
                'expediente' => $r->patient_id,
            ]);

        return Inertia::render('PreRegistros/Index', [
            'registros' => $rows,
            'status' => $status,
            'estados' => collect(PatientRegistration::STATUSES)->map(fn ($label, $value) => [
                'value' => $value, 'label' => $label,
                'count' => PatientRegistration::where('status', $value)->count(),
            ])->values(),
        ]);
    }

    public function show(Request $request, PatientRegistration $registro): Response
    {
        $registro->load('files', 'patient', 'reviewer:id,name', 'account:id,email,last_login_at');

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'PATIENT_PREREGISTRATION_VIEWED',
            'patient_id' => $registro->patient_id,
            'model_type' => PatientRegistration::class,
            'model_id' => $registro->id,
            'description' => "Consulta del pre-registro #{$registro->id} (portal del paciente).",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return Inertia::render('PreRegistros/Show', [
            'registro' => array_merge($registro->formData(), [
                'id' => $registro->id,
                'status' => $registro->status,
                'status_label' => PatientRegistration::STATUSES[$registro->status] ?? $registro->status,
                'nombre' => $registro->fullName(),
                'domicilio' => $registro->composedAddress(),
                'enviado' => $registro->submitted_at?->format('d/m/Y H:i'),
                'aviso' => $registro->privacy_accepted_at
                    ? 'v' . ($registro->privacy_notice_version ?? '—') . ' · ' . $registro->privacy_accepted_at->format('d/m/Y H:i')
                    : null,
                'revisado' => $registro->reviewed_at
                    ? ($registro->reviewer?->name ?? '—') . ' · ' . $registro->reviewed_at->format('d/m/Y H:i')
                    : null,
                'review_notes' => $registro->review_notes,
                'faltan' => $registro->missingToSubmit(),
                'expediente' => $registro->patient ? ['id' => $registro->patient->id, 'nombre' => $registro->patient->full_name] : null,
                'cuenta' => ['email' => $registro->account?->email, 'ultimo_acceso' => $registro->account?->last_login_at?->format('d/m/Y H:i')],
            ]),
            'cuestionario' => collect(PatientRegistration::questionnaireFields())
                ->map(fn ($f) => ['label' => $f['label'], 'texto' => NoteSchema::render($f, ($registro->questionnaire ?? [])[$f['key']] ?? null)])
                ->filter(fn ($f) => trim($f['texto']) !== '')
                ->values(),
            'archivos' => $registro->files->map->forScreen()->values(),
            'candidatos' => $this->candidates($registro),
            'puedeVincular' => \App\Support\ViewAccess::allowsCap($request->user(), 'menu.pacientes', 'crear'),
        ]);
    }

    public function downloadFile(Request $request, PatientRegistration $registro, int $fileId)
    {
        $file = $registro->files()->whereKey($fileId)->firstOrFail();
        $disk = Storage::disk((string) config('filesystems.uploads_disk', 'local'));
        abort_unless($disk->exists($file->file_path), 404);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'PATIENT_PREREGISTRATION_FILE_VIEWED',
            'patient_id' => $registro->patient_id,
            'model_type' => PatientRegistrationFile::class,
            'model_id' => $file->id,
            'description' => "Consulta del estudio «{$file->title}» del pre-registro #{$registro->id}.",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        // A1 (revisión 2026-11-25): lo subió un desconocido desde el portal. El tipo sale del
        // contenido en disco; solo PDF e imágenes se abren en el navegador del personal.
        return \App\Support\ArchivoServido::responder($disk, $file->file_path, $file->original_name ?: basename($file->file_path));
    }

    /** Abre un expediente NUEVO con los datos del pre-registro. */
    public function createPatient(Request $request, PatientRegistration $registro)
    {
        if ($error = $this->cannotLink($registro)) {
            return back()->with('error', $error);
        }
        if ($faltan = $registro->missingToSubmit()) {
            return back()->with('error', 'Al pre-registro le falta: ' . implode(', ', $faltan) . '. Complétalo en el expediente o devuélvelo al paciente.');
        }
        if ($registro->curp && Patient::where('curp', strtoupper($registro->curp))->exists()) {
            return back()->with('error', 'Ya existe un expediente con esa CURP. Vincúlalo a ese expediente en lugar de abrir otro.');
        }

        $patient = DB::transaction(function () use ($registro, $request) {
            $patient = Patient::create(array_filter($registro->toPatientAttributes(), fn ($v) => $v !== null && $v !== ''));
            $this->attach($registro, $patient, $request, 'nuevo');

            return $patient;
        });

        return redirect()->route('expediente.show', $patient->id)
            ->with('success', "Expediente #{$patient->id} abierto con el pre-registro del paciente.");
    }

    /** Une el pre-registro a un expediente EXISTENTE: solo completa lo que esté vacío. */
    public function linkPatient(Request $request, PatientRegistration $registro)
    {
        $data = $request->validate(['patient_id' => ['required', 'integer', 'exists:patients,id']]);
        if ($error = $this->cannotLink($registro)) {
            return back()->with('error', $error);
        }

        $patient = Patient::findOrFail($data['patient_id']);
        // Revisión de seguridad 2026-11-25: unir el pre-registro COMPLETA la ficha del expediente,
        // copia archivos a él y le enseña el nombre del expediente a la cuenta del portal. Con
        // solo «crear» se podía hacer sobre cualquier paciente (de otra unidad incluso); ahora pide
        // poder corregir ESE expediente (PatientPolicy::update: su unidad y el permiso de editar).
        \Illuminate\Support\Facades\Gate::authorize('update', $patient);
        DB::transaction(function () use ($registro, $patient, $request) {
            $vacios = collect($registro->toPatientAttributes())
                ->filter(fn ($v, $k) => $v !== null && $v !== '' && blank($patient->getAttribute($k)))
                // La CURP no se pone si ya la tiene otro expediente (única).
                ->reject(fn ($v, $k) => $k === 'curp' && Patient::where('curp', $v)->whereKeyNot($patient->id)->exists());
            if ($vacios->isNotEmpty()) {
                $patient->update($vacios->all());
            }
            $this->attach($registro, $patient, $request, 'existente', $vacios->keys()->all());
        });

        return redirect()->route('expediente.show', $patient->id)
            ->with('success', "Pre-registro unido al expediente #{$patient->id}.");
    }

    /** Lo devuelve al paciente con una nota (lo ve en su portal y puede corregir y reenviar). */
    public function reject(Request $request, PatientRegistration $registro)
    {
        $data = $request->validate(['review_notes' => ['required', 'string', 'max:1000']], [
            'review_notes.required' => 'Escribe qué tiene que corregir el paciente: lo verá en su portal.',
        ]);
        if ($registro->status === 'vinculado') {
            return back()->with('error', 'Ya está en un expediente; no se puede devolver.');
        }

        $registro->forceFill([
            'status' => 'rechazado', 'review_notes' => $data['review_notes'],
            'reviewed_by' => Auth::id(), 'reviewed_at' => now(),
        ])->save();

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'PATIENT_PREREGISTRATION_RETURNED',
            'model_type' => PatientRegistration::class,
            'model_id' => $registro->id,
            'description' => "Pre-registro #{$registro->id} devuelto al paciente: {$data['review_notes']}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->route('pre-registros.index')->with('success', 'Devuelto al paciente con tu nota.');
    }

    /**
     * Contraseña temporal para quien olvidó la suya (aún no hay correo saliente para enviarle
     * un enlace). Se muestra UNA vez a recepción, que se la dicta al paciente en persona.
     */
    public function resetPassword(Request $request, PatientRegistration $registro)
    {
        // A2 (revisión 2026-11-25): la contraseña temporal entrega la cuenta del PORTAL de una
        // persona que pudo registrarse de verdad. Con el acceso rápido «Admisión» cualquiera en
        // internet la generaba y entraba al portal como esa persona.
        abort_if(\App\Support\DemoOutbound::aplica($request->user()), 403, 'En la demostración no se generan contraseñas del portal.');
        $account = $registro->account;
        abort_unless($account, 404);

        $temporal = Str::lower(Str::random(4)) . '-' . random_int(1000, 9999) . '-' . Str::lower(Str::random(4));
        $account->forceFill(['password' => $temporal, 'remember_token' => Str::random(60)])->save();

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'PATIENT_PORTAL_PASSWORD_RESET',
            'patient_id' => $registro->patient_id,
            'model_type' => PatientRegistration::class,
            'model_id' => $registro->id,
            'description' => "Contraseña temporal del portal generada por recepción (pre-registro #{$registro->id}).",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return back()->with('success', "Contraseña temporal: {$temporal} — dísela al paciente en persona; no se vuelve a mostrar.");
    }

    // ── Apoyo ────────────────────────────────────────────────────────────────────────

    private function cannotLink(PatientRegistration $registro): ?string
    {
        return match ($registro->status) {
            'vinculado' => 'Este pre-registro ya está en un expediente.',
            'borrador' => 'El paciente todavía no lo envía a recepción.',
            default => null,
        };
    }

    /** Lo que pasa al expediente al vincular: alergias, estudios, datos fiscales y el estado. */
    private function attach(PatientRegistration $registro, Patient $patient, Request $request, string $modo, array $completados = []): void
    {
        $existentes = $patient->allergies()->pluck('substance')->map(fn ($s) => mb_strtolower(trim($s)))->all();
        foreach ($registro->allergies ?? [] as $a) {
            if (! in_array(mb_strtolower(trim($a['substance'])), $existentes, true)) {
                $patient->allergies()->create([
                    'substance' => $a['substance'],
                    'reaction' => ($a['reaction'] ?? '') !== '' ? $a['reaction'] : null,
                ]);
            }
        }

        foreach ($registro->files()->whereNull('clinical_file_id')->get() as $file) {
            PatientPortalController::copyToRecord($file, $patient->id);
        }

        if ($registro->wants_invoice && $registro->tax_id && $registro->legal_name && $registro->tax_system && $registro->tax_zip
            && ! Client::where('patient_id', $patient->id)->where('tax_id', $registro->tax_id)->exists()) {
            Client::create([
                'legal_name' => $registro->legal_name,
                'tax_id' => $registro->tax_id,
                'tax_system' => $registro->tax_system,
                'zip' => $registro->tax_zip,
                'email' => $registro->email,
                'default_cfdi_use' => $registro->cfdi_use ?: 'G03',
                'patient_id' => $patient->id,
                'created_by' => Auth::id(),
            ]);
        }

        $registro->forceFill([
            'status' => 'vinculado', 'patient_id' => $patient->id,
            'reviewed_by' => Auth::id(), 'reviewed_at' => now(),
        ])->save();

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'PATIENT_PREREGISTRATION_LINKED',
            'patient_id' => $patient->id,
            'model_type' => PatientRegistration::class,
            'model_id' => $registro->id,
            'description' => $modo === 'nuevo'
                ? "Expediente #{$patient->id} abierto desde el pre-registro #{$registro->id} del portal."
                : "Pre-registro #{$registro->id} unido al expediente #{$patient->id}. Campos completados: " . (implode(', ', $completados) ?: 'ninguno') . '.',
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }

    /** Posibles expedientes de la misma persona: CURP, o mismo nacimiento y apellido, o teléfono. */
    private function candidates(PatientRegistration $r): array
    {
        if ($r->status === 'vinculado') {
            return [];
        }
        $tel = preg_replace('/\D/', '', (string) $r->phone_primary);

        return Patient::query()
            ->where(function ($q) use ($r, $tel) {
                if ($r->curp) {
                    $q->orWhere('curp', strtoupper($r->curp));
                }
                if ($r->birth_date && $r->paternal_last_name) {
                    $q->orWhere(fn ($w) => $w->whereDate('birth_date', $r->birth_date->toDateString())
                        ->where('paternal_last_name', $r->paternal_last_name));
                }
                if (strlen($tel) >= 10) {
                    $q->orWhere('phone_primary', 'like', '%' . substr($tel, -10));
                }
                if (! $r->curp && ! $r->birth_date && strlen($tel) < 10) {
                    $q->whereRaw('1 = 0');
                }
            })
            ->limit(10)->get()
            ->map(fn (Patient $p) => [
                'id' => $p->id,
                'nombre' => $p->full_name,
                'nacimiento' => $p->birth_date?->format('d/m/Y'),
                'curp' => $p->curp,
                'telefono' => $p->phone_primary,
                'motivo' => $r->curp && strtoupper($r->curp) === $p->curp ? 'Misma CURP'
                    : (($r->birth_date && $p->birth_date?->isSameDay($r->birth_date)) ? 'Mismo nacimiento y apellido' : 'Mismo teléfono'),
            ])->all();
    }
}
