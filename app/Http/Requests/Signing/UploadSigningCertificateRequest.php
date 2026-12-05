<?php

namespace App\Http\Requests\Signing;

use App\Domain\Signing\Services\SigningRollout;
use Illuminate\Foundation\Http\FormRequest;

class UploadSigningCertificateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return SigningRollout::enabledFor($this->user());
    }

    public function rules(): array
    {
        return [
            'cer' => ['required', 'file', 'max:16'],
            'key' => ['required', 'file', 'max:16'],
            'password' => ['required', 'string', 'max:255'],
            'acepta_custodia' => ['accepted'],
        ];
    }

    public function messages(): array
    {
        return ['acepta_custodia.accepted' => 'Debes aceptar las condiciones de custodia de tu e.firma.'];
    }
}
