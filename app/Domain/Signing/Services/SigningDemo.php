<?php

namespace App\Domain\Signing\Services;

use App\Models\Setting;
use App\Support\ClinicMode;
use PhpCfdi\Credentials\Certificate;

/**
 * Modo DEMOSTRACIÓN de la e.firma: para que un hospital vea cómo sería el resultado (folio, sello, QR verificable)
 * sin entregar datos reales. Se enciende con el Setting `firma_electronica_demo` (lo prende el seeder demo) y SOLO
 * vale mientras la instalación es de demostración (ClinicMode): con `clinic_live` encendido nunca aplica.
 *
 * En demostración no se exigen la llave de Cloud KMS (custodia local), ni CLUES ni domicilio del Emisor, ni una
 * e.firma real del SAT: se acepta el certificado de demostración (DemoCertificateFactory). Todo documento emitido así
 * queda marcado `is_demo`, lleva la banda «DOCUMENTO DE DEMOSTRACIÓN — SIN VALIDEZ LEGAL» y la verificación pública
 * lo rotula como demostración, nunca como auténtico.
 */
final class SigningDemo
{
    public const SETTING = 'firma_electronica_demo';

    /** Contraseña del certificado de demostración: se muestra en pantalla (solo en modo demo). */
    public const PASSWORD = 'demo1234';

    /** RFC ficticio del médico de demostración (formato válido, no corresponde a nadie). */
    public const RFC = 'DEMO800101AB1';

    public const CA_NAME = 'AC DE DEMOSTRACION - SIN VALIDEZ LEGAL';

    public const SUBJECT_NAME = 'MEDICO DE DEMOSTRACION - SIN VALIDEZ';

    public const BAND = 'DOCUMENTO DE DEMOSTRACIÓN — SIN VALIDEZ LEGAL';

    public const PLACEHOLDER = '[se requiere en la instalación real]';

    public const REQUIREMENTS = 'En la instalación real se requiere: e.firma vigente del médico (SAT), CLUES y domicilio del establecimiento, llave de custodia en un servicio de llaves administrado (KMS).';

    public static function active(): bool
    {
        return (bool) Setting::get(self::SETTING, false) && ClinicMode::esDemostracion();
    }

    /** Prefijo de los tokens fijos de los ejemplos sembrados (SignedDocumentsDemoSeeder). */
    public const EXAMPLE_TOKEN_PREFIX = 'DemoEjemplo';

    /** Ejemplo sembrado: no se cancela (su QR debe seguir mostrando el resultado a cualquier visitante). */
    public static function isSeededExample(\App\Models\IssuedDocument $doc): bool
    {
        return $doc->is_demo && str_starts_with((string) $doc->verification_token, self::EXAMPLE_TOKEN_PREFIX);
    }

    /** ¿Lo emitió la AC de demostración? (nunca una AC del SAT). */
    public static function isDemoCertificate(Certificate $certificate): bool
    {
        return str_contains(strtoupper($certificate->issuerAsRfc4514()), 'SIN VALIDEZ')
            && str_contains(strtoupper($certificate->issuerAsRfc4514()), 'DEMOSTRACION');
    }
}
