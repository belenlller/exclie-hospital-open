<?php

namespace App\Domain\Signing\Services;

use App\Models\Doctor;
use App\Models\Emisor;
use App\Models\Patient;
use App\Models\SigningCertificate;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Partes comunes del snapshot de cualquier documento firmado: encabezado, médico que firma (RAM arts. 64-65),
 * establecimiento (domicilio, CLUES y licencia del hospital: en un hospital el domicilio es el del
 * establecimiento, no el de un consultorio) y paciente.
 */
final class SnapshotParts
{
    /** @param array{uuid:string,series:string,folio:int,issued_at:Carbon,certificate_serial:string} $ids */
    public static function header(string $type, array $ids): array
    {
        return [
            'v' => 1,
            'type' => $type,
            'uuid' => $ids['uuid'],
            'series' => $ids['series'],
            'folio' => $ids['folio'],
            'issued_at_utc' => $ids['issued_at']->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    /**
     * Quién firma (RAM arts. 64-65). Revisión de seguridad 2026-11-25 (firma H4): antes todo salía
     * del perfil que el médico llena él mismo, así que un médico general firmaba como especialista
     * con la cédula de otro y la verificación pública lo daba por auténtico. Ahora:
     *  · nombre y RFC: los que trae el CERTIFICADO de la e.firma (no los escribe nadie aquí);
     *  · cédula, especialidad, cédula de especialidad e institución: el expediente del médico
     *    CREDENCIALIZADO ligado a su cuenta (Menú → Médicos, lo administra el hospital). Si ahí
     *    falta la institución, se usa la del perfil (no habilita nada por sí sola).
     */
    public static function issuer(User $doctor, SigningCertificate $certificate): array
    {
        $cred = self::credentialed($doctor);

        return array_filter([
            'nombre' => (string) ($certificate->subject_name ?: $doctor->name),
            'rfc' => strtoupper((string) ($certificate->subject_rfc ?: $doctor->rfc)),
            'cedula' => (string) $cred?->professional_id,
            'especialidad' => (string) $cred?->specialty,
            'cedula_especialidad' => (string) $cred?->specialty_license,
            'institucion' => (string) ($cred?->university ?: $doctor->degree_institution),
            'certificado' => (string) $certificate->serial_number,
        ], fn ($v) => $v !== '');
    }

    /** Expediente credencializado ACTIVO ligado a la cuenta, o null. */
    public static function credentialed(User $doctor): ?Doctor
    {
        return Doctor::where('user_id', $doctor->id)->where('active', true)->first();
    }

    /** Establecimiento emisor (raíz activa de `emisores`, la misma que pinta el membrete). */
    public static function establishment(): array
    {
        $e = self::emisor();
        if (! $e) {
            return [];
        }
        $addr = array_filter([
            trim(($e->calle ?? '').' '.($e->num_ext ?? '')), $e->colonia, $e->municipio, $e->estado,
            $e->codigo_postal ? 'C.P. '.$e->codigo_postal : null,
        ]);

        return array_filter([
            'nombre' => (string) ($e->razon_social ?: $e->name),
            'domicilio' => implode(', ', $addr),
            'telefono' => (string) $e->telefono,
            'clues' => (string) $e->clues,
            'licencia_sanitaria' => (string) $e->licencia_sanitaria,
        ], fn ($v) => $v !== '');
    }

    public static function emisor(): ?Emisor
    {
        return Emisor::roots()->active()->orderBy('id')->first();
    }

    public static function patient(Patient $patient): array
    {
        return array_filter([
            'nombre' => trim("{$patient->first_name} {$patient->paternal_last_name} {$patient->maternal_last_name}"),
            'fecha_nacimiento' => $patient->birth_date?->format('Y-m-d'),
            'edad' => $patient->birth_date?->age,
            'sexo' => (string) $patient->gender,
            'curp' => (string) $patient->curp,
            'expediente' => (int) $patient->id,
        ], fn ($v) => $v !== null && $v !== '');
    }

    /** Texto plano firmable a partir de HTML del editor. */
    public static function plain(?string $html): string
    {
        $text = preg_replace('/<(br|\/p|\/li|\/div|\/h[1-6])\s*\/?>/i', "\n", (string) $html);
        $text = html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace("/[ \t]+/u", ' ', preg_replace("/\n{3,}/", "\n\n", str_replace("\r", '', $text))));
    }

    /** Quita llaves vacías (null / ''), pero conserva listas y ceros. */
    public static function compact(array $data): array
    {
        return array_filter($data, fn ($v) => $v !== null && $v !== '' && $v !== []);
    }

    /** Sección {titulo, texto} si el texto no está vacío. */
    public static function section(string $title, mixed $text): ?array
    {
        $text = is_scalar($text) ? trim((string) $text) : '';

        return $text === '' ? null : ['titulo' => $title, 'texto' => $text];
    }

    /** @param array<int, ?array> $sections */
    public static function sections(array $sections): array
    {
        return array_values(array_filter($sections));
    }

    public static function utc(?Carbon $at): ?string
    {
        return $at?->copy()->utc()->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * Lo que exige la ley al médico antes de firmar: si falta, no se emite (y se dice qué completar).
     * Sin cédula en su registro credencializado no firma como médico (H4).
     */
    public static function missingIssuerData(User $doctor): array
    {
        $cred = self::credentialed($doctor);

        return array_keys(array_filter([
            'registro en Médicos ligado a tu cuenta (lo hace administración)' => ! $cred,
            'cédula profesional en tu registro de Médicos (la captura administración)' => $cred && ! $cred->professional_id,
            'RFC' => ! $doctor->rfc,
            'institución que expidió el título' => ! ($cred?->university ?: $doctor->degree_institution),
            'cédula de especialidad en tu registro de Médicos' => $cred && $cred->specialty && ! $cred->specialty_license,
        ]));
    }
}
