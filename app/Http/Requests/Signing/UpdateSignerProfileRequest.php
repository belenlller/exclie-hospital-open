<?php

namespace App\Http\Requests\Signing;

use App\Domain\Signing\Services\SigningRollout;
use Illuminate\Foundation\Http\FormRequest;

/** Datos legales del médico que se imprimen en cada documento firmado (RAM arts. 64-65). */
class UpdateSignerProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return SigningRollout::enabledFor($this->user());
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'rfc' => strtoupper(preg_replace('/\s+/', '', (string) $this->input('rfc'))),
            'curp' => strtoupper(preg_replace('/\s+/', '', (string) $this->input('curp'))) ?: null,
        ]);
    }

    public function rules(): array
    {
        // Firma H4 (2026-11-25): la cédula, la especialidad y la cédula de especialidad ya NO se
        // capturan aquí (las declaraba el propio médico y salían en lo firmado). Las registra el
        // hospital en Menú → Médicos; lo que llegue con esos nombres se ignora.
        return [
            'rfc' => ['required', 'string', 'regex:/^[A-ZÑ&]{3,4}\d{6}[A-Z0-9]{3}$/'],
            'curp' => ['nullable', 'string', 'regex:/^[A-Z][AEIOUX][A-Z]{2}\d{6}[HM][A-Z]{5}[0-9A-Z]\d$/'],
            'degree_institution' => ['required', 'string', 'max:255'],
        ];
    }

    public function attributes(): array
    {
        return [
            'rfc' => 'RFC', 'curp' => 'CURP', 'degree_institution' => 'institución que expidió el título',
        ];
    }

    public function messages(): array
    {
        return [
            'rfc.regex' => 'El RFC no tiene un formato válido (3 o 4 letras, 6 dígitos de fecha y 3 de homoclave).',
            'curp.regex' => 'La CURP no tiene un formato válido (18 caracteres).',
        ];
    }
}
