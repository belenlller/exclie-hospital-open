<?php

namespace App\Support;

use App\Models\Emisor;
use App\Models\Setting;

/**
 * IDENTIDAD DEL ESTABLECIMIENTO — fuente ÚNICA del membrete de TODOS los impresos.
 *
 * POR QUÉ EXISTE (hallazgo del 28-ago-2026). Este árbol tenía DOS identidades compitiendo:
 *
 *   1. `Setting::company_*`  — lo que edita Configuración → «Datos de la empresa».
 *      Lo leía UN solo consumidor (`PatientsController::…` para el texto de WhatsApp).
 *      **Ningún impreso lo leía.** El administrador cambiaba el domicilio y no pasaba nada.
 *   2. `Emisor` (Config. Facturación) — lo que SÍ leían los impresos, cada uno repitiendo
 *      la misma expresión a mano en `print/layout`, `pdf/clinical-layout` y el controlador
 *      de la tarjeta, con textos de respaldo que ya habían derivado entre sí.
 *
 * Resultado: «no se visualiza bien». Se imprimía el domicilio DEMO sembrado
 * (Av. Allende 123, C.P. 31500) y el interior del domicilio (`num_int`, el «local 1»)
 * se caía porque NINGUNA de las dos plantillas lo concatenaba, aunque la columna existe y
 * la pantalla de facturación la captura.
 *
 * CÓMO QUEDA. Un solo resolvedor. Precedencia POR CAMPO:
 *   Configuración (`company_*`) → Emisor activo (fiscal) → vacío.
 * Por campo y no todo-o-nada: si Configuración trae el nombre pero no el domicilio, más vale
 * el domicilio fiscal del emisor que un membrete mudo.
 *
 * 🔴 NADA DE MARCA EN EL CÓDIGO. Aquí no hay ni un dato de la clínica: los datos entran por
 * seeder (`ClinicIdentitySeeder`) y se editan en Configuración. Es la condición para que
 * este repo siga sirviendo como demo de Exclie — el hallazgo de auditoría que ya se pagó en el
 * un clon hermano. Mismo código, dos identidades.
 *
 * DOS IDENTIDADES DEL MISMO NEGOCIO. La COMERCIAL (esta clase: membretes e impresos) y la
 * FISCAL (`Emisor`: lo que ve el SAT en el CFDI) pueden tener nombre y domicilio DISTINTOS
 * y ser el mismo contribuyente. Por eso no se colapsan en una sola tabla.
 */
final class ClinicIdentity
{
    /**
     * @param  array<int, string>  $addressLines  Líneas de domicilio ya formateadas, sin vacíos.
     */
    private function __construct(
        public readonly string $name,
        public readonly array $addressLines,
        public readonly ?string $phone,
        public readonly ?string $email,
        public readonly ?string $license,
        public readonly ?string $rfc,
        public readonly bool $branded,
    ) {}

    /**
     * Identidad vigente de esta instalación.
     *
     * No memoiza a propósito: `Setting` ya memoiza su tabla por request y el emisor solo se
     * consulta si Configuración dejó algún campo en blanco. Una estática aquí se quedaría
     * pegada entre casos de prueba (`RefreshDatabase` revierte la BD, no la memoria).
     */
    public static function current(): self
    {
        // Modo demo (config/app.php): el repo se abre sin la marca del cliente.
        if (config('app.demo_hide_branding')) {
            return new self(
                name: (string) (config('app.demo_org_name') ?: config('brand.product')),
                addressLines: [],
                phone: null,
                email: null,
                license: null,
                rfc: null,
                branded: false,
            );
        }

        $set = static fn (string $key): string => trim((string) Setting::get($key, ''));

        // El emisor solo se carga si hace falta: la mayoría de las instalaciones ya tienen
        // Configuración capturada y entonces no se toca la BD de facturación.
        $emisor = null;
        $fiscal = static function (string $column) use (&$emisor) {
            $emisor ??= Emisor::query()->roots()->where('active', true)->orderBy('id')->first()
                ?: Emisor::query()->where('active', true)->orderBy('id')->first()
                ?: false;

            return $emisor ? trim((string) ($emisor->{$column} ?? '')) : '';
        };

        $pick = static fn (string $key, string $column): string => $set($key) ?: $fiscal($column);

        return new self(
            name: $pick('company_name', 'name'),
            addressLines: self::addressLines($set, $fiscal),
            phone: $pick('company_phone', 'telefono') ?: null,
            email: $pick('company_email', 'email') ?: null,
            license: $pick('company_license', 'licencia_sanitaria') ?: null,
            rfc: $pick('company_rfc', 'rfc') ?: null,
            branded: true,
        );
    }

    /**
     * Domicilio en las líneas en que se lee en papel:
     *   referencia (plaza/edificio) · calle #exterior, interior · Col. X · C.P. Y · Ciudad, Estado
     *
     * `company_address` (texto libre, el campo viejo de Configuración) se respeta como una
     * sola línea cuando no hay nada estructurado: instalaciones anteriores lo tienen lleno.
     *
     * @param  callable(string):string  $set
     * @param  callable(string):string  $fiscal
     * @return array<int, string>
     */
    private static function addressLines(callable $set, callable $fiscal): array
    {
        $ref = $set('company_address_ref');
        $street = $set('company_street');
        $colonia = $set('company_colonia');
        $zip = $set('company_zip');
        $city = $set('company_city');
        $state = $set('company_state');

        if (! $street && ! $colonia && ! $zip && ! $city && ! $state) {
            // Nada estructurado en Configuración: se cae al texto libre y, si tampoco hay,
            // al domicilio del emisor fiscal.
            if ($legacy = $set('company_address')) {
                return array_values(array_filter([$ref, $legacy]));
            }

            // `num_int` es el interior (p. ej. «local 1»). Ninguna plantilla lo
            // concatenaba: por eso el domicilio salía incompleto en TODOS los impresos.
            $street = trim($fiscal('calle').' '.$fiscal('num_ext'));
            if ($int = $fiscal('num_int')) {
                $street = trim($street.($street ? ', ' : '').$int);
            }
            $colonia = $fiscal('colonia');
            $zip = $fiscal('codigo_postal');
            $city = $fiscal('municipio');
            $state = $fiscal('estado');
        }

        $locality = array_filter([
            $colonia ? 'Col. '.$colonia : null,
            $zip ? 'C.P. '.$zip : null,
            trim($city.($city && $state ? ', ' : '').$state) ?: null,
        ]);

        return array_values(array_filter([
            $ref,
            $street,
            count($locality) ? implode(' · ', $locality) : null,
        ]));
    }

    /** Domicilio + teléfono + correo en UNA línea (pies de página angostos). */
    public function contactLine(): string
    {
        return implode(' · ', array_filter([
            count($this->addressLines) ? implode(', ', $this->addressLines) : null,
            $this->phone ? 'Tel. '.$this->phone : null,
            $this->email,
        ]));
    }
}
