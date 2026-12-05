<?php

namespace App\Domain\Signing\DTOs;

use App\Models\Patient;
use App\Models\Study;
use Illuminate\Database\Eloquent\Model;

/** Lo que se va a firmar de un documento, antes de folio y sello. Todo texto/enteros (CanonicalJson no admite decimales). */
final readonly class DocumentDraft
{
    public function __construct(
        public Model $source,
        public Patient $patient,
        public ?Study $study,
        public array $context,
        public array $content,
    ) {}
}
