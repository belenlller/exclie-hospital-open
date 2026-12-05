<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\CredentialRequest;
use App\Models\CredentialRequestDocument;
use App\Models\CredentialRequestUpload;
use App\Console\Commands\PurgeCredentialUploadDrafts;
use App\Support\ClinicIdentity;
use App\Support\Subidas;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * REGISTRO PÚBLICO de médicos, anestesiólogos y enfermería — el botón «Registro» del login.
 *
 * ── LO QUE ESTA PUERTA HACE, Y LO QUE NO ──────────────────────────────────────────────
 * Recibe una SOLICITUD de credencialización con sus documentos y la deja PENDIENTE. No crea
 * médicos en el catálogo, no crea cuentas, no da acceso a nada. Un formulario abierto a internet
 * que hiciera cualquiera de esas tres cosas sería una puerta sin cerradura: cualquiera podría
 * darse de alta como cirujano y aparecer en la agenda esa misma tarde. La aprobación la hace
 * administración desde /medicos/solicitudes.
 *
 * ── DEFENSAS ─────────────────────────────────────────────────────────────────────────
 *  · Ritmo por IP (`throttle`, en la ruta): una persona llena esto una vez, no cien.
 *  · Campo trampa `sitio_web`: los formularios automáticos lo llenan; una persona no lo ve.
 *  · Archivos: sólo PDF, Word e imágenes, hasta el tope de `config/subidas.php` (1 GB desde el
 *    05-nov-2026), en el disco PRIVADO de subidas. Una cédula profesional servible por URL es el
 *    dato de una persona real quedando abierto en internet.
 *  · Cuotas (App\Support\Subidas): lo que junta una solicitud, lo que sube una IP por hora y un
 *    piso de disco libre. Con 1 GB por archivo, el ritmo por número de subidas ya no basta.
 *  · Se registra IP y agente de usuario en la solicitud, y la bitácora deja constancia.
 */
class RegistroController extends Controller
{
    /** Elegir el puesto: médico, médico de anestesia, enfermería. */
    public function elegir(): Response
    {
        return Inertia::render('Registro/Elegir', [
            'clinica' => ClinicIdentity::current()->name,
            'puestos' => collect(CredentialRequest::KINDS)->map(fn ($label, $kind) => [
                'kind' => $kind, 'label' => $label,
            ])->values(),
        ]);
    }

    public function formulario(string $tipo): Response
    {
        abort_unless(array_key_exists($tipo, CredentialRequest::KINDS), 404);

        $tipos = CredentialRequestDocument::tiposPara($tipo);

        return Inertia::render('Registro/Formulario', [
            'clinica' => ClinicIdentity::current()->name,
            'kind' => $tipo,
            'kindLabel' => CredentialRequest::KINDS[$tipo],
            'esMedico' => in_array($tipo, ['medico', 'anestesiologo'], true),
            'documentos' => collect($tipos)->map(fn ($label, $type) => [
                'type' => $type,
                'label' => $label,
                'ambosLados' => in_array($type, CredentialRequestDocument::AMBOS_LADOS, true),
            ])->values(),
            'coberturaMinima' => CredentialRequest::COBERTURA_MINIMA_RC,
            'maxMb' => Subidas::maxMb(),
            'maxTexto' => Subidas::maxTexto(),
        ]);
    }

    /**
     * SUBE UN SOLO ARCHIVO como borrador, en cuanto se elige.
     *
     * Cloud Run cortaba en el balanceador toda petición de más de 32 MB. Con veintitantos
     * documentos (hoy de hasta 1 GB cada uno), mandarlos juntos nunca iba a caber; y además el médico se
     * enteraba de un archivo malo hasta el final, después de llenar cuatro pantallas. Ahora cada
     * archivo viaja solo, se valida solo, y su aviso aparece junto al archivo.
     *
     * El `token` lo genera el navegador al abrir el formulario y es lo único que ata los
     * borradores entre sí y con el envío final. Si ya hay un borrador del mismo tipo y lado en
     * ese token, se reemplaza: elegir otra vez es corregir, no duplicar.
     */
    public function adjuntar(Request $request, string $tipo)
    {
        abort_unless(array_key_exists($tipo, CredentialRequest::KINDS), 404);

        // Validador a mano y respuesta JSON SIEMPRE. `bootstrap/app.php` sólo devuelve JSON en
        // rutas `api/*`; en cualquier otra, un rechazo de validación es un 302 «de vuelta» — y
        // este endpoint lo llama un `fetch` desde el formulario, que seguiría ese 302 en silencio
        // y creería que la página del formulario era la respuesta. El aviso del archivo malo
        // nunca llegaría a la fila. Mismo defecto de fondo que H-038: un rechazo que no se ve.
        $validador = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'token' => ['required', 'uuid'],
            'type' => ['required', Rule::in(array_keys(CredentialRequestDocument::tiposPara($tipo)))],
            'side' => ['nullable', Rule::in(['frente', 'reverso'])],
            'file' => ['required', 'file', 'mimes:pdf,doc,docx,png,jpg,jpeg,webp', 'max:'.Subidas::maxKb()],
        ], Subidas::mensajes() + [
            'file.mimes' => 'Formato no admitido. Sube PDF, Word (DOC/DOCX) o una imagen (JPG, PNG, WEBP).',
        ]);

        if ($validador->fails()) {
            return response()->json(['message' => $validador->errors()->first(), 'errors' => $validador->errors()->toArray()], 422);
        }
        $data = $validador->validated();

        $archivo = $request->file('file');
        $disco = $this->uploadsDisk();

        // Un token no puede acumular sin límite: es lo que impediría que alguien llene el disco.
        if (CredentialRequestUpload::delToken($data['token'])->count() >= 40) {
            return response()->json(['message' => 'Demasiados archivos en esta solicitud.', 'errors' => ['file' => ['Demasiados archivos en esta solicitud.']]], 422);
        }

        // Cuotas: lo que ya junta este token (sin el archivo que se va a reemplazar), la IP por
        // hora y el piso de disco libre.
        $previos = (int) CredentialRequestUpload::delToken($data['token'])->get(['type', 'side', 'size_bytes'])
            ->reject(fn ($b) => $b->type === $data['type'] && $b->side === ($data['side'] ?? null))
            ->sum('size_bytes');
        // Revisión 2026-11-25: revisar y APARTAR en un paso (Subidas::reservar). Antes la cuota
        // se miraba aquí y se anotaba después de guardar: subidas en paralelo con el mismo token
        // o la misma IP veían la cuota vacía y pasaban todas.
        $reserva = Subidas::reservar($archivo, $request->ip(), $previos, "registro:{$data['token']}");
        if (is_string($reserva)) {
            return response()->json(['message' => $reserva, 'errors' => ['file' => [$reserva]]], 422);
        }

        try {
            $ruta = $archivo->store("credential-requests/borradores/{$data['token']}", $disco);
        } catch (\Throwable $e) {
            $reserva->cancelar();
            throw $e;
        }
        if (! $ruta) {
            $reserva->cancelar();
            // El disco local no lanza excepción (throw=false): sin esto la fila quedaría con la
            // ruta vacía y la solicitud diría que trae un documento que no existe.
            \Illuminate\Support\Facades\Log::error('Registro público: no se pudo guardar un archivo', ['disco' => $disco, 'tipo' => $tipo]);

            return response()->json(['message' => 'No se pudo guardar el archivo en el servidor. Intenta de nuevo; si sigue, avisa a la clínica.', 'errors' => ['file' => ['No se pudo guardar el archivo.']]], 500);
        }

        $borrador = null;
        try {
            $this->registrarBorrador($borrador, $data, $tipo, $archivo, $ruta, $request, $disco);
        } catch (\Throwable $e) {
            $reserva->cancelar();
            try { Storage::disk($disco)->delete($ruta); } catch (\Throwable) {}
            throw $e;
        }
        $reserva->confirmar();

        // Limpieza de paso, acotada: Cloud Run no tiene un programador de tareas propio.
        PurgeCredentialUploadDrafts::limpiar(20);

        return response()->json($borrador->paraLaPantalla(), 201);
    }

    private function registrarBorrador(?CredentialRequestUpload &$borrador, array $data, string $tipo, \Illuminate\Http\UploadedFile $archivo, string $ruta, Request $request, string $disco): void
    {
        DB::transaction(function () use (&$borrador, $data, $tipo, $archivo, $ruta, $request, $disco) {
            // Reemplazo: el anterior del mismo tipo y lado se va, con su archivo.
            foreach (CredentialRequestUpload::delToken($data['token'])
                ->where('type', $data['type'])->where('side', $data['side'] ?? null)->get() as $previo) {
                try { Storage::disk($disco)->delete($previo->file_path); } catch (\Throwable) {}
                $previo->delete();
            }

            $borrador = CredentialRequestUpload::create([
                'token' => $data['token'],
                'kind' => $tipo,
                'type' => $data['type'],
                'side' => $data['side'] ?? null,
                'file_path' => $ruta,
                'original_name' => $archivo->getClientOriginalName(),
                'mime' => $archivo->getMimeType(),
                'size_bytes' => $archivo->getSize(),
                'ip_address' => $request->ip(),
            ]);
        });
    }

    /** Quita un borrador (el médico cambió de opinión). Sólo con su token. */
    public function quitarAdjunto(Request $request, string $tipo, CredentialRequestUpload $adjunto)
    {
        $token = (string) $request->input('token');
        abort_unless(\Illuminate\Support\Str::isUuid($token) && $adjunto->token === $token, 404);

        try { Storage::disk($this->uploadsDisk())->delete($adjunto->file_path); } catch (\Throwable) {}
        $adjunto->delete();

        return response()->json(['ok' => true]);
    }

    public function store(Request $request, string $tipo)
    {
        abort_unless(array_key_exists($tipo, CredentialRequest::KINDS), 404);

        // Campo trampa: los formularios automáticos lo llenan; una persona no lo ve. Se responde
        // igual que un éxito para no enseñarle al robot que lo detectamos.
        if (filled($request->input('sitio_web'))) {
            return redirect()->route('registro.recibido', ['folio' => 0]);
        }

        $esMedico = in_array($tipo, ['medico', 'anestesiologo'], true);
        $tiposPermitidos = array_keys(CredentialRequestDocument::tiposPara($tipo));

        try {
            $data = $this->validar($request, $tipo, $esMedico, $tiposPermitidos);
        } catch (\Illuminate\Validation\ValidationException $e) {
            // Qué reglas fallaron, SIN los valores: el primer médico real que llenó esto lo
            // envió cuatro veces y nadie pudo saber por qué, porque un 422 no deja rastro. Los
            // nombres de archivo tampoco van: son datos de una persona.
            \Illuminate\Support\Facades\Log::warning('Registro público rechazado', [
                'tipo' => $tipo,
                'campos' => array_keys($e->errors()),
                'documentos_enviados' => count($request->file('documentos', [])),
                'ip' => $request->ip(),
            ]);
            throw $e;
        }

        // Camino viejo (documentos[] en el envío final): las mismas cuotas y el mismo piso de disco
        // que la subida de uno en uno (MAESTRA-MBA, 05-nov: sin esto una petición de 1.1 GB pasaba
        // sin mirar el disco). Cuenta lo de esta petición conforme avanza; lo que pasa se anota a la
        // IP antes de guardar, por si una petición posterior viene en paralelo.
        // Revisión 2026-11-25: cada archivo se reserva (Subidas::reservar) y la reserva se cierra
        // al final: confirmada si la solicitud se guardó, devuelta si no.
        $acumulado = 0;
        $reservas = [];
        $soltar = function (bool $guardado) use (&$reservas) {
            foreach ($reservas as $r) {
                $guardado ? $r->confirmar() : $r->cancelar();
            }
        };
        foreach ($request->file('documentos', []) as $entrada) {
            $archivo = $entrada['file'] ?? null;
            if (! $archivo) {
                continue;
            }
            $reserva = Subidas::reservar($archivo, $request->ip(), $acumulado);
            if (is_string($reserva)) {
                $soltar(false);
                throw \Illuminate\Validation\ValidationException::withMessages(['documentos' => $reserva]);
            }
            $reservas[] = $reserva;
            $acumulado += (int) $archivo->getSize();
        }

        try {
            $solicitud = $this->guardarSolicitud($request, $tipo, $data);
        } catch (\Throwable $e) {
            $soltar(false);
            throw $e;
        }
        $soltar(true);

        return redirect()->route('registro.recibido', ['folio' => $solicitud->id]);
    }

    private function guardarSolicitud(Request $request, string $tipo, array $data): CredentialRequest
    {
        return DB::transaction(function () use ($request, $tipo, $data) {
            $solicitud = CredentialRequest::create(array_merge(
                collect($data)->except(['acepta_aviso', 'documentos', 'token'])->all(),
                [
                    'kind' => $tipo,
                    'status' => 'pendiente',
                    'curp' => isset($data['curp']) ? strtoupper($data['curp']) : null,
                    'rfc' => isset($data['rfc']) ? strtoupper($data['rfc']) : null,
                    'ip_address' => $request->ip(),
                    'user_agent' => substr((string) $request->userAgent(), 0, 255),
                    'submitted_at' => now(),
                ],
            ));

            // Borradores del token → documentos de la solicitud. El archivo no se mueve (en GCS
            // sería copiar y borrar, y una falla a medias dejaría un documento sin archivo);
            // la fila cambia de tabla y la carpeta «borradores» queda como nombre, nada más.
            if (! empty($data['token'])) {
                foreach (CredentialRequestUpload::delToken($data['token'])->where('kind', $tipo)->get() as $b) {
                    $solicitud->documents()->create([
                        'type' => $b->type,
                        'side' => $b->side,
                        'file_path' => $b->file_path,
                        'original_name' => $b->original_name,
                        'mime' => $b->mime,
                        'size_bytes' => $b->size_bytes,
                    ]);
                    $b->delete();
                }
            }

            foreach ($request->file('documentos', []) as $i => $entrada) {
                $archivo = $entrada['file'] ?? null;
                if (! $archivo) {
                    continue;
                }
                $meta = $data['documentos'][$i];
                // Disco PRIVADO, carpeta por solicitud: la aprobación después los copia al
                // expediente del médico sin volver a subirlos.
                $ruta = $archivo->store("credential-requests/{$solicitud->id}", $this->uploadsDisk());
                if (! $ruta) {
                    // Revierte toda la solicitud: mejor un error a la vista que un documento sin archivo.
                    throw new \RuntimeException('No se pudo guardar un documento de la solicitud.');
                }

                $solicitud->documents()->create([
                    'type' => $meta['type'],
                    'side' => $meta['side'] ?? null,
                    'file_path' => $ruta,
                    'original_name' => $archivo->getClientOriginalName(),
                    'mime' => $archivo->getMimeType(),
                    'size_bytes' => $archivo->getSize(),
                ]);
            }

            AuditLog::create([
                'action' => 'CREDENTIAL_REQUEST_SUBMITTED',
                'description' => sprintf(
                    'Solicitud de credencialización #%d (%s): %s, %d documento(s).',
                    $solicitud->id, CredentialRequest::KINDS[$tipo], $solicitud->name, $solicitud->documents()->count(),
                ),
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return $solicitud;
        });
    }

    /** Las reglas del formulario, aparte para poder registrar cuál falló. */
    private function validar(Request $request, string $tipo, bool $esMedico, array $tiposPermitidos): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'curp' => ['nullable', 'string', 'size:18', 'regex:/^[A-Z]{4}\d{6}[HM][A-Z]{5}[A-Z0-9]\d$/i'],
            'rfc' => ['nullable', 'string', 'min:12', 'max:13'],
            'birth_date' => ['nullable', 'date', 'before_or_equal:today'],
            'address' => ['nullable', 'string', 'max:500'],
            'specialty' => [$esMedico ? 'required' : 'nullable', 'string', 'max:150'],
            'university' => ['nullable', 'string', 'max:255'],
            'cedula_federal' => [$esMedico ? 'required' : 'nullable', 'string', 'max:30'],
            'cedula_estatal' => ['nullable', 'string', 'max:30'],
            'cedula_especialidad_federal' => ['nullable', 'string', 'max:30'],
            'cedula_especialidad_estatal' => ['nullable', 'string', 'max:30'],
            'council' => ['nullable', 'string', 'max:255'],
            'council_certified_on' => ['nullable', 'date'],
            'council_expires_on' => ['nullable', 'date', 'after_or_equal:council_certified_on'],
            'recertified_on' => ['nullable', 'date'],
            'recert_expires_on' => ['nullable', 'date', 'after_or_equal:recertified_on'],
            'insurance_company' => ['nullable', 'string', 'max:255'],
            'insurance_policy' => ['nullable', 'string', 'max:60'],
            'insurance_coverage' => ['nullable', 'numeric', 'min:0'],
            'insurance_expires_on' => ['nullable', 'date'],
            'bank_name' => ['nullable', 'string', 'max:120'],
            'bank_clabe' => ['nullable', 'string', 'digits:18'],
            'bank_account' => ['nullable', 'string', 'max:30'],
            'bank_holder' => ['nullable', 'string', 'max:255'],
            'acepta_aviso' => ['accepted'],
            // Camino nuevo: los archivos ya subieron uno por uno como borradores; aquí
            // sólo viaja el token que los ata. Nada de archivos en este envío.
            'token' => ['nullable', 'uuid'],
            // Camino viejo, conservado para un formulario que quedó abierto antes del cambio:
            // {type, side, file}. Tope de 30.
            'documentos' => ['nullable', 'array', 'max:30'],
            'documentos.*.type' => ['required', Rule::in($tiposPermitidos)],
            'documentos.*.side' => ['nullable', Rule::in(['frente', 'reverso'])],
            'documentos.*.file' => ['required', 'file', 'mimes:pdf,doc,docx,png,jpg,jpeg,webp', 'max:'.Subidas::maxKb()],
        ], [
            'acepta_aviso.accepted' => 'Para enviar la solicitud hay que aceptar el aviso de privacidad.',
            'cedula_federal.required' => 'La cédula federal profesional es obligatoria para médicos.',
            'curp.regex' => 'La CURP no tiene el formato del RENAPO (18 caracteres).',
            'bank_clabe.digits' => 'La CLABE tiene 18 dígitos.',
        ]);
    }

    /** Acuse. No enseña nada de la solicitud: sólo el folio, para que la persona lo anote. */
    public function recibido(int $folio): Response
    {
        return Inertia::render('Registro/Recibido', [
            'clinica' => ClinicIdentity::current()->name,
            'folio' => $folio,
        ]);
    }

    private function uploadsDisk(): string
    {
        return (string) config('filesystems.uploads_disk', 'local');
    }
}
