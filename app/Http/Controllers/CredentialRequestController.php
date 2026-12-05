<?php

namespace App\Http\Controllers;

use App\Models\Anesthesiologist;
use App\Models\AuditLog;
use App\Models\CredentialRequest;
use App\Models\CredentialRequestDocument;
use App\Models\Doctor;
use App\Models\Nurse;
use App\Models\Pathologist;
use App\Models\Surgeon;
use App\Support\ViewAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

/**
 * REVISIÓN de las solicitudes de credencialización — la cerradura de la puerta pública.
 *
 * Aquí es donde una solicitud deja de ser un formulario y se vuelve un médico del catálogo. Al
 * aprobar: se crea (o se completa) el expediente credencializado en `doctors`, el anestesiólogo
 * además entra al equipo quirúrgico ligado a ese expediente, y enfermería entra a su catálogo.
 * Los documentos se COPIAN al expediente del médico con el tipo equivalente, sin volver a
 * subirlos. Ninguna cuenta de acceso se crea: eso lo decide el administrador aparte.
 *
 * Los datos bancarios y fiscales de la solicitud van tras la misma vista que en `doctors`
 * (`medicos.bancarios`): un documento no puede ser más público que el campo que contiene.
 */
class CredentialRequestController extends Controller
{
    public function index(Request $request): Response
    {
        $estado = $request->input('estado', 'pendiente');
        $estado = array_key_exists($estado, CredentialRequest::STATUSES) ? $estado : 'pendiente';

        $solicitudes = CredentialRequest::withCount('documents')
            ->where('status', $estado)
            ->orderByDesc('submitted_at')
            ->limit(200)
            ->get()
            ->map(fn (CredentialRequest $s) => [
                'id' => $s->id,
                'kind' => $s->kind,
                'kind_label' => $s->kindLabel(),
                'name' => $s->name,
                'email' => $s->email,
                'specialty' => $s->specialty,
                'cedula_federal' => $s->cedula_federal,
                'documents_count' => $s->documents_count,
                'submitted_at' => $s->submitted_at?->format('d/m/Y H:i'),
                'status' => $s->status,
                'status_label' => $s->statusLabel(),
            ]);

        return Inertia::render('Medicos/Solicitudes', [
            'solicitudes' => $solicitudes,
            'estado' => $estado,
            'estados' => collect(CredentialRequest::STATUSES)->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
            'conteos' => CredentialRequest::query()->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status'),
        ]);
    }

    public function show(Request $request, CredentialRequest $solicitud): Response
    {
        $solicitud->load(['documents', 'reviewer:id,name', 'doctor:id,name', 'nurse:id,name', 'anesthesiologist:id,name']);
        $veBancarios = $this->veBancarios($request);

        // B1 (revisión 2026-11-25): `toArray()` arrastraba la relación `documents` completa (tipo,
        // nombre original y ruta de la carátula bancaria y del RFC) a quien no ve bancarios. Los
        // documentos viajan aparte, ya filtrados (`$documentos`).
        $ficha = collect($solicitud->toArray())->except('documents')->all();
        if ($veBancarios) {
            $ficha = array_merge($ficha, $solicitud->only(CredentialRequest::CAMPOS_SENSIBLES));
        }

        $documentos = $solicitud->documents
            ->filter(fn ($d) => $veBancarios || ! $d->esSensible())
            ->map(fn (CredentialRequestDocument $d) => [
                'id' => $d->id,
                'type' => $d->type,
                'type_label' => $d->typeLabel(),
                'side' => $d->side,
                'original_name' => $d->original_name,
                'size_kb' => (int) round($d->size_bytes / 1024),
            ])->values();

        return Inertia::render('Medicos/Solicitud', [
            'solicitud' => $ficha,
            'kindLabel' => $solicitud->kindLabel(),
            'statusLabel' => $solicitud->statusLabel(),
            'documentos' => $documentos,
            'faltantes' => $solicitud->faltantesParaAprobar(),
            'polizaCubre' => $solicitud->polizaCubre(),
            'coberturaMinima' => CredentialRequest::COBERTURA_MINIMA_RC,
            'puedeVerBancarios' => $veBancarios,
            'puedeResolver' => $solicitud->status === 'pendiente',
        ]);
    }

    public function download(Request $request, CredentialRequest $solicitud, CredentialRequestDocument $document)
    {
        abort_unless($document->credential_request_id === $solicitud->id, 404);
        abort_if($document->esSensible() && ! $this->veBancarios($request), 403);

        $this->bitacora($request, 'CREDENTIAL_REQUEST_DOC_VIEW', "Documento «{$document->typeLabel()}» de la solicitud #{$solicitud->id}");

        return Storage::disk($this->uploadsDisk())->download($document->file_path, $document->original_name);
    }

    /**
     * APROBAR: la solicitud se vuelve catálogo.
     *
     * Se aprueba CON LO QUE LA PERSONA MANDÓ (05-nov, el responsable del producto: «se tienen que guardar con lo que
     * pongan»; si no, el médico no se guarda y no usa la plataforma). Si falta algo de lo mínimo
     * (título, cédula, identificación, fotografía), la pantalla lo dice y pide confirmar
     * (`con_faltantes`); lo que faltó queda escrito en las notas de la revisión y en la
     * bitácora, y se sube después en la ficha del médico. Sin la confirmación se sigue negando,
     * para que nadie apruebe sin haber visto qué falta. Y la coincidencia por cédula
     * es a propósito: si ya existe un médico con esa cédula federal, se COMPLETA ese expediente en
     * vez de crear un duplicado (BT-005 enseñó lo que cuesta un catálogo con la misma persona dos
     * veces).
     */
    public function approve(Request $request, CredentialRequest $solicitud)
    {
        abort_unless($solicitud->status === 'pendiente', 422, 'Esta solicitud ya fue resuelta.');

        $solicitud->load('documents');

        if ($faltan = $solicitud->faltantesParaAprobar()) {
            return back()->withErrors(['aprobar' => 'No se puede aprobar todavía. Falta: '.implode('; ', $faltan).'.']);
        }

        $data = $request->validate([
            'branch_id' => ['nullable', 'exists:branches,id'],
            'review_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($solicitud, $data, $request) {
            if ($solicitud->esMedico()) {
                $doctor = $this->expedienteDesde($solicitud);
                $solicitud->doctor_id = $doctor->id;

                if ($solicitud->kind === 'anestesiologo') {
                    $miembro = $this->miembroQuirurgico(Anesthesiologist::class, $solicitud, $doctor);
                    $miembro->forceFill([
                        'name' => $miembro->name ?: $solicitud->name,
                        'specialty' => $miembro->specialty ?: ($solicitud->specialty ?: 'Anestesiología'),
                        'professional_id' => $miembro->professional_id ?: $solicitud->cedula_federal,
                        'branch_id' => $miembro->exists ? $miembro->branch_id : ($data['branch_id'] ?? $request->user()->branch_id),
                        'doctor_id' => $doctor->id,
                        'active' => true,
                    ])->save();
                    $solicitud->anesthesiologist_id = $miembro->id;
                } elseif (self::esPatologo($solicitud)) {
                    // Un patólogo no opera: va al catálogo de patólogos (Histopatología lo
                    // sugiere), no al de cirujanos. Si ya estaba por el directorio, se completa.
                    $patologo = \App\Support\NombrePersona::buscar(Pathologist::all(), $solicitud->name) ?? new Pathologist(['active' => true]);
                    $patologo->forceFill([
                        'name' => $patologo->name ?: $solicitud->name,
                        'phone' => $patologo->phone ?: $solicitud->phone,
                        'active' => true,
                        'retired_at' => null,
                    ])->save();
                } else {
                    // Médico que opera: entra también al catálogo de CIRUJANOS (AgendaQX, notas
                    // Qx, catálogos). Antes solo quedaba el expediente y no aparecía en ninguna
                    // lista del quirófano.
                    $cirujano = $this->miembroQuirurgico(Surgeon::class, $solicitud, $doctor);
                    $cirujano->forceFill([
                        'name' => $cirujano->name ?: $solicitud->name,
                        'specialty' => $cirujano->specialty ?: $solicitud->specialty,
                        'professional_id' => $cirujano->professional_id ?: $solicitud->cedula_federal,
                        'branch_id' => $cirujano->exists ? $cirujano->branch_id : ($data['branch_id'] ?? null),
                        'doctor_id' => $doctor->id,
                        'active' => true,
                    ])->save();
                }

                $this->copiarDocumentos($solicitud, $doctor);
            } else {
                $enfermera = Nurse::firstOrNew(['professional_id' => $solicitud->cedula_federal ?: null, 'name' => $solicitud->name]);
                $enfermera->forceFill([
                    'name' => $solicitud->name,
                    'professional_id' => $solicitud->cedula_federal,
                    'specialty' => $solicitud->specialty ?: 'Enfermería',
                    'branch_id' => $data['branch_id'] ?? $request->user()->branch_id,
                    'active' => true,
                ])->save();
                $solicitud->nurse_id = $enfermera->id;
            }

            $solicitud->forceFill([
                'status' => 'aprobada',
                'reviewed_by' => Auth::id(),
                'reviewed_at' => now(),
                'review_notes' => $data['review_notes'] ?? null,
            ])->save();
        });

        $this->bitacora($request, 'CREDENTIAL_REQUEST_APPROVED',
            "Solicitud #{$solicitud->id} ({$solicitud->kindLabel()}) aprobada: {$solicitud->name}. "
            .($solicitud->doctor_id ? "Expediente médico #{$solicitud->doctor_id}." : '')
            .($solicitud->nurse_id ? "Enfermería #{$solicitud->nurse_id}." : ''));

        return redirect()->route('medicos.solicitudes.show', $solicitud)
            ->with('success', "Solicitud aprobada. {$solicitud->name} ya está en el catálogo, SIN cuenta de acceso: esa la da el administrador aparte.");
    }

    public function reject(Request $request, CredentialRequest $solicitud)
    {
        abort_unless($solicitud->status === 'pendiente', 422, 'Esta solicitud ya fue resuelta.');

        $data = $request->validate([
            'review_notes' => ['required', 'string', 'min:5', 'max:1000'],
        ], ['review_notes.required' => 'Rechazar exige decir por qué: la persona tiene derecho a saberlo.']);

        $solicitud->forceFill([
            'status' => 'rechazada',
            'reviewed_by' => Auth::id(),
            'reviewed_at' => now(),
            'review_notes' => $data['review_notes'],
        ])->save();

        $this->bitacora($request, 'CREDENTIAL_REQUEST_REJECTED',
            "Solicitud #{$solicitud->id} ({$solicitud->kindLabel()}) rechazada: {$solicitud->name}. Motivo: {$data['review_notes']}");

        return redirect()->route('medicos.solicitudes.show', $solicitud)->with('success', 'Solicitud rechazada.');
    }

    // ── Ayudantes ────────────────────────────────────────────────────────────

    /** El expediente credencializado que corresponde a la solicitud: existente por cédula, o nuevo. */
    private function expedienteDesde(CredentialRequest $s): Doctor
    {
        // Por cédula; si no, por NOMBRE (el directorio médico dio de alta expedientes sin
        // cédula el 25-sep): sin esto, aprobar a alguien del directorio lo duplicaría.
        $doctor = ($s->cedula_federal ? Doctor::where('professional_id', $s->cedula_federal)->first() : null)
            ?? \App\Support\NombrePersona::buscar(Doctor::whereNull('professional_id')->orWhere('professional_id', '')->get(), $s->name)
            ?? new Doctor();

        // Se completa lo vacío; lo que la clínica ya escribió a mano no se pisa.
        $valores = [
            'name' => $s->name,
            'doctor_type' => $s->kind === 'anestesiologo' ? 'anestesiologo' : 'especialista',
            'professional_id' => $s->cedula_federal,
            'curp' => $s->curp,
            'specialty' => $s->specialty,
            'email' => $s->email,
            'phone' => $s->phone,
            'birth_date' => $s->birth_date,
            'address' => $s->address,
            'specialty_license' => $s->cedula_especialidad_federal,
            'university' => $s->university,
            'council' => $s->council,
            'council_expires_on' => $s->recert_expires_on ?? $s->council_expires_on,
            'bank_name' => $s->bank_name,
            'bank_clabe' => $s->bank_clabe,
            'bank_account' => $s->bank_account,
            'bank_holder' => $s->bank_holder,
            'rfc' => $s->rfc,
            'credential_request_id' => $s->id,
        ];

        foreach ($valores as $campo => $valor) {
            if ($valor !== null && blank($doctor->{$campo})) {
                $doctor->{$campo} = $valor;
            }
        }
        // El tipo sí manda desde la solicitud cuando es anestesiólogo: es lo que el contador
        // de /medicos necesita.
        if ($s->kind === 'anestesiologo') {
            $doctor->doctor_type = 'anestesiologo';
        }
        $doctor->active = true;
        $doctor->save();

        return $doctor;
    }

    /** Miembro del catálogo quirúrgico: por expediente, luego cédula, luego nombre; o uno nuevo. */
    private function miembroQuirurgico(string $modelo, CredentialRequest $s, Doctor $doctor)
    {
        return $modelo::where('doctor_id', $doctor->id)->first()
            ?? ($s->cedula_federal ? $modelo::where('professional_id', $s->cedula_federal)->first() : null)
            ?? \App\Support\NombrePersona::buscar($modelo::all(), $s->name)
            ?? new $modelo();
    }

    /** ¿La especialidad declarada es patología? (se registran por el botón «Médico»). */
    public static function esPatologo(CredentialRequest $s): bool
    {
        return (bool) preg_match('/patol[oó]g/iu', (string) $s->specialty);
    }

    /** Copia los adjuntos de la solicitud al expediente del médico, con el tipo equivalente. */
    private function copiarDocumentos(CredentialRequest $s, Doctor $doctor): void
    {
        $disco = Storage::disk($this->uploadsDisk());

        foreach ($s->documents as $doc) {
            $tipo = CredentialRequestDocument::A_DOCTOR_DOCUMENT[$doc->type] ?? 'otro';
            $nombre = $doc->typeLabel().($doc->side ? " ({$doc->side})" : '');

            // No se vuelve a subir: se copia dentro del mismo disco. Si la copia falla, el
            // expediente apunta al archivo original de la solicitud — nunca a nada.
            $destino = 'doctor-documents/'.basename($doc->file_path);
            $ruta = $doc->file_path;
            try {
                if ($disco->exists($doc->file_path) && $disco->copy($doc->file_path, $destino)) {
                    $ruta = $destino;
                }
            } catch (\Throwable) {
                // se conserva la ruta original
            }

            $doctor->documents()->create([
                'type' => $tipo,
                'name' => $nombre,
                'file_path' => $ruta,
                'original_name' => $doc->original_name,
                'mime' => $doc->mime,
                'size_bytes' => $doc->size_bytes,
                'expires_on' => match ($doc->type) {
                    'certificado_consejo' => $s->council_expires_on,
                    'recertificacion_consejo' => $s->recert_expires_on,
                    'poliza_rc' => $s->insurance_expires_on,
                    default => null,
                },
                'notes' => "Desde la solicitud de credencialización #{$s->id}.",
                'uploaded_by' => Auth::id(),
            ]);
        }
    }

    private function veBancarios(Request $request): bool
    {
        return ViewAccess::allows($request->user(), 'medicos.bancarios');
    }

    private function uploadsDisk(): string
    {
        return (string) config('filesystems.uploads_disk', 'local');
    }

    private function bitacora(Request $request, string $accion, string $descripcion): void
    {
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => $accion,
            'description' => $descripcion,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
