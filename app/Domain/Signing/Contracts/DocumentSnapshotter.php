<?php

namespace App\Domain\Signing\Contracts;

use App\Domain\Signing\DTOs\DocumentDraft;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Un tipo de documento firmable: qué se firma (context/content del snapshot), con qué serie de folio y si el
 * paciente se queda copia. El encabezado (folio, emisor, establecimiento, paciente, certificado) lo arma
 * IssueDocumentAction igual para todos.
 */
interface DocumentSnapshotter
{
    /** Valor de issued_documents.type y vista resources/views/print/signed/{type}.blade.php (o la genérica). */
    public function type(): string;

    /** Serie de folio propia del tipo (consecutivo por médico). */
    public function series(): string;

    /** false = nota médica: el paciente NO recibe copia y la verificación pública no muestra su contenido. */
    public function patientVisible(): bool;

    /**
     * Fuentes cuya versión firmada vigente queda sustituida al firmar esta (vacío = conviven varias).
     * Las notas NOM-004 se versionan en filas nuevas: firmar la versión 2 cancela con firma la de la 1.
     *
     * @return array<int, Model>
     */
    public function supersededSources(Model $source): array;

    /** ¿Puede ESTE médico firmar esta fuente? (autor, responsable…). Lanza AuthorizationException si no. */
    public function authorize(User $doctor, Model $source): void;

    /** Valida y arma lo que se va a firmar. Lanza ValidationException con el motivo si falta algo. */
    public function draft(User $doctor, Model $source, array $input): DocumentDraft;
}
