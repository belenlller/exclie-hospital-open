<?php

namespace App\Support;

use App\Models\Emisor;

/**
 * Identidad de la institución que opera esta instalación (white label).
 *
 * El nombre con marca sale de DATOS (`Emisor` activo, Config. Facturación), nunca de
 * un literal en código. Con `demo_hide_branding` (despliegue público con marca Exclie)
 * no se consulta el emisor y se usa el fallback neutro.
 */
final class Institution
{
    /** Nombre neutro: el del producto (config/brand.php), único lugar donde se escribe. */
    public static function neutralName(): string
    {
        return (string) config('brand.product');
    }

    /** Nombre del emisor activo, o null si no hay o si el demo oculta la marca. */
    public static function brandedName(): ?string
    {
        if (config('app.demo_hide_branding')) {
            return null;
        }

        try {
            // La raíz del grupo, no un emisor hijo (médico que factura dentro del grupo).
            $name = Emisor::roots()->active()->orderBy('id')->value('name');
        } catch (\Throwable) {
            return null; // sin BD/tabla (p. ej. arranque o prompt fuera de request)
        }

        return $name ? trim($name) : null;
    }

    /** Nombre para mostrar: el del emisor o el neutro. */
    public static function displayName(): string
    {
        return self::brandedName() ?? self::neutralName();
    }

    /**
     * Descripción de la institución para los prompts de IA. Sin marca ni especialidad
     * de linaje: "un hospital general en México" o "un hospital general (<emisor>, México)".
     */
    public static function aiContext(): string
    {
        $name = self::brandedName();

        return $name ? "un hospital general ({$name}, México)" : 'un hospital general en México';
    }
}
