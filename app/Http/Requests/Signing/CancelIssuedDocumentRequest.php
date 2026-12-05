<?php

namespace App\Http\Requests\Signing;

use Illuminate\Foundation\Http\FormRequest;

/** Solo quien firmó cancela (con su e.firma desbloqueada y un motivo que queda en la verificación pública). */
class CancelIssuedDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $doc = $this->route('issuedDocument');

        // H13 (2026-11-25): cancelar es firmar; con el módulo apagado o sin rol que firme, no.
        return $doc && \App\Domain\Signing\Services\SigningRollout::enabledFor($this->user())
            && (int) $doc->issuer_user_id === (int) $this->user()?->id
            && ! \App\Domain\Signing\Services\SigningDemo::isSeededExample($doc);
    }

    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'min:5', 'max:500']];
    }
}
