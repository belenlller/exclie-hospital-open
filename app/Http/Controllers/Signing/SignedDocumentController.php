<?php

namespace App\Http\Controllers\Signing;

use App\Domain\Signing\Actions\CancelIssuedDocumentAction;
use App\Domain\Signing\Actions\IssueDocumentAction;
use App\Domain\Signing\Actions\IssuePrescriptionAction;
use App\Domain\Signing\Services\DocumentTypes;
use App\Domain\Signing\Services\IssuedDocumentRenderer;
use App\Domain\Signing\Services\SignableSources;
use App\Domain\Signing\Services\SigningDemo;
use App\Domain\Signing\Services\SigningRollout;
use App\Domain\Signing\Services\Snapshotters\NarrativeSnapshotter;
use App\Domain\Signing\Services\UnlockVault;
use App\Http\Controllers\Controller;
use App\Http\Requests\Signing\CancelIssuedDocumentRequest;
use App\Models\AuditLog;
use App\Models\IssuedDocument;
use App\Models\Patient;
use App\Models\Prescription;
use App\Models\Study;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * Documentos firmados con e.firma desde el procedimiento: qué se puede firmar, firmar, ver/imprimir (siempre desde
 * el snapshot firmado) y cancelar. Ver = poder ver el procedimiento (StudyPolicy); firmar = SigningRollout + la
 * regla de autoría de cada tipo (NOM-004: la nota la firma su autor o quien la aprobó).
 */
class SignedDocumentController extends Controller
{
    /** Lo firmable del procedimiento y lo ya emitido. */
    public function index(Request $request, Study $study): JsonResponse
    {
        Gate::authorize('view', $study);
        $docs = IssuedDocument::where('study_id', $study->id)->orderByDesc('id')->get();
        $current = $docs->where('status', IssuedDocument::STATUS_ISSUED);
        $signedFor = fn (Model $m) => $current->where('source_type', $m::class)->where('source_id', $m->getKey())->pluck('folio_display')->values()->all();

        $signable = SignableSources::forStudy($study)
            ->map(function (array $row) use ($signedFor) {
                $type = DocumentTypes::typeFor($row['model']);

                return [
                    'kind' => $row['kind'],
                    'id' => $row['model']->getKey(),
                    'label' => $row['label'],
                    'type' => $type,
                    'patient_copy' => DocumentTypes::snapshotter($type)->patientVisible(),
                    'signed' => $signedFor($row['model']),
                ];
            })->values();

        return response()->json([
            'can_sign' => SigningRollout::enabledFor($request->user()),
            'demo' => SigningDemo::active() ? ['requirements' => SigningDemo::REQUIREMENTS] : null,
            'signable' => $signable,
            'narratives' => collect(DocumentTypes::NARRATIVE_SLUGS)->map(fn ($type, $slug) => ['slug' => $slug, 'label' => DocumentTypes::label($type)])->values(),
            'documents' => $docs->map(fn (IssuedDocument $d) => $this->present($d))->values(),
        ]);
    }

    /** Documentos firmados de un paciente (todos sus procedimientos): el botón «Firmados» del expediente. */
    public function byPatient(Request $request, Patient $patient): JsonResponse
    {
        Gate::authorize('view', $patient);
        // Revisión 2026-11-25 (H5): ver al paciente no es ver todos sus procedimientos. El listado
        // daba recetas, solicitudes y consentimientos (con su token público) de procedimientos de
        // otra unidad o no asignados, aunque `index` y `show` los negaran. Mismo filtro que la
        // bandeja: `StudyPolicy::constrain`. Lo que no cuelga de un procedimiento sigue saliendo.
        $alcance = \App\Policies\StudyPolicy::constrain(\App\Models\Study::query(), $request->user())->select('studies.id');
        $docs = IssuedDocument::where('patient_id', $patient->id)
            ->where(fn ($q) => $q->whereNull('study_id')->orWhereIn('study_id', $alcance))
            ->orderByDesc('id')->get();

        return response()->json([
            'can_sign' => false,
            'demo' => SigningDemo::active() ? ['requirements' => SigningDemo::REQUIREMENTS] : null,
            'signable' => [],
            'narratives' => [],
            'documents' => $docs->map(fn (IssuedDocument $d) => $this->present($d))->values(),
        ]);
    }

    /** Firmar un registro que ya existe en el expediente (receta, nota, nota Qx, solicitud, consentimiento). */
    public function sign(Request $request, string $kind, int $id): JsonResponse
    {
        $user = $request->user();
        abort_unless(SigningRollout::enabledFor($user), 403);
        // Revisión 2026-11-25 (H14): antes respondía 404 si el número no existía y 423/403 si
        // existía, así que servía para saber qué registros hay. Ahora lo que no existe y lo que no
        // alcanza responden igual (404), antes de mirar la ventana de firma.
        $source = (DocumentTypes::SOURCES[$kind])::query()->find($id);
        $target = $source ? (($source->study_id ?? null) ? $source->study : $source->patient) : null;
        abort_unless($target && Gate::forUser($user)->allows('view', $target), 404);
        if (! $open = app(UnlockVault::class)->current($user, $request)) {
            return $this->locked();
        }

        if ($source instanceof Prescription) {
            $docs = app(IssuePrescriptionAction::class)->execute($user, $source, $open);
        } else {
            try {
                $type = DocumentTypes::snapshotter(DocumentTypes::typeFor($source));
            } catch (InvalidArgumentException $e) {
                abort(422, $e->getMessage());
            }
            $docs = [app(IssueDocumentAction::class)->execute($user, $type, $source, [], $open)];
        }

        return response()->json(['documents' => collect($docs)->map(fn ($d) => $this->present($d))->all()]);
    }

    /** Informe médico o constancia que redacta el médico desde el procedimiento. */
    public function narrative(Request $request, Study $study, string $slug): JsonResponse
    {
        $user = $request->user();
        abort_unless(SigningRollout::enabledFor($user), 403);
        /** @var NarrativeSnapshotter $type */
        $type = DocumentTypes::snapshotter(DocumentTypes::NARRATIVE_SLUGS[$slug]);
        $input = $request->validate($type::rules(), [], ['cuerpo' => 'texto', 'reposo_desde' => 'inicio del reposo', 'reposo_hasta' => 'fin del reposo']);
        if (! $open = app(UnlockVault::class)->current($user, $request)) {
            return $this->locked();
        }
        $doc = app(IssueDocumentAction::class)->execute($user, $type, $study, $input, $open);

        return response()->json(['documents' => [$this->present($doc)]]);
    }

    /** Impreso del documento firmado (copia del paciente o del expediente), pintado SOLO desde el snapshot. */
    public function show(Request $request, IssuedDocument $issuedDocument, IssuedDocumentRenderer $renderer)
    {
        $this->authorizeView($issuedDocument);
        AuditLog::create([
            'user_id' => $request->user()->id, 'action' => 'SIGNED_DOCUMENT_VIEW', 'patient_id' => $issuedDocument->patient_id,
            'study_id' => $issuedDocument->study_id, 'model_type' => IssuedDocument::class, 'model_id' => $issuedDocument->id,
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return $renderer->view($issuedDocument);
    }

    /**
     * Cadena original completa del documento firmado, para el personal con permiso sobre el
     * expediente (mismo candado que `show`). Es la que se entrega al titular que la pida o a un
     * perito que quiera recalcular la huella; la verificación pública ya no la publica (M5,
     * revisión de seguridad 2026-11-23). Queda en bitácora porque lleva datos clínicos.
     */
    public function canonical(Request $request, IssuedDocument $issuedDocument): \Illuminate\Http\Response
    {
        $this->authorizeView($issuedDocument);
        AuditLog::create([
            'user_id' => $request->user()->id, 'action' => 'SIGNED_DOCUMENT_CANONICAL_VIEW', 'patient_id' => $issuedDocument->patient_id,
            'study_id' => $issuedDocument->study_id, 'model_type' => IssuedDocument::class, 'model_id' => $issuedDocument->id,
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);
        $d = $issuedDocument;

        return response("documento: {$d->folio_display}\ncadena_original:\n{$d->canonical_string}\n\nsha256: {$d->content_sha256}\nalgoritmo: {$d->signature_alg}\ncertificado: {$d->certificate_serial}\nsello:\n{$d->signature}\n", 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="'.$d->folio_display.'-cadena-original.txt"',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    public function cancel(CancelIssuedDocumentRequest $request, IssuedDocument $issuedDocument, CancelIssuedDocumentAction $action): JsonResponse
    {
        if (! $open = app(UnlockVault::class)->current($request->user(), $request)) {
            return $this->locked('cancelar');
        }
        $doc = $action->execute($request->user(), $issuedDocument, (string) $request->input('reason'), $open['credential'], null, $open['certificate']);

        return response()->json(['document' => $this->present($doc)]);
    }

    private function authorizeView(IssuedDocument $doc): void
    {
        $target = $doc->study ?? $doc->patient;
        abort_unless($target && Gate::allows('view', $target), 404);
    }

    private function locked(string $verb = 'firmar'): JsonResponse
    {
        return response()->json(['message' => "Desbloquea tu e.firma para {$verb}.", 'locked' => true], 423);
    }

    private function present(IssuedDocument $d): array
    {
        $s = $d->snapshotData();

        return [
            'uuid' => $d->uuid,
            'type' => $d->type,
            'label' => DocumentTypes::label($d->type),
            'title' => $s['content']['titulo'] ?? DocumentTypes::label($d->type),
            'group' => $s['content']['grupo_cofepris'] ?? null,
            'folio' => $d->folio_display,
            'status' => $d->status,
            'issued_at' => $d->issued_at?->toIso8601String(),
            'issuer' => $s['issuer']['nombre'] ?? null,
            'cancellation_reason' => $d->cancellation_reason,
            'patient_visible' => $d->patient_visible,
            'is_demo' => $d->is_demo,
            // Solo quien firmó cancela (CancelIssuedDocumentRequest); aquí solo decide si se pinta el botón.
            'can_cancel' => ! $d->isCancelled() && (int) $d->issuer_user_id === (int) auth()->id() && ! SigningDemo::isSeededExample($d),
            'view_url' => route('signed-documents.show', $d),
            'verify_url' => $d->verificationUrl(),
            // M5: la cadena original completa solo por aquí (sesión con permiso y bitácora).
            'canonical_url' => route('signed-documents.canonical', $d),
        ];
    }
}
