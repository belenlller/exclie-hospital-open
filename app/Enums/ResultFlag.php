<?php

namespace App\Enums;

/**
 * Bandera de un resultado numérico frente a su rango de referencia. Se DERIVA
 * comparando el valor contra [low, high] del rango aplicable (edad/sexo); nunca
 * se cachea en el resultado ni se hardcodea el límite (paralelo a la verdad de
 * dominio del cobro y de la interpretación vigente).
 *
 * Fuente de verdad única: la etiqueta se expone desde el backend (§6), no se
 * duplica el mapa en Vue.
 */
enum ResultFlag: string
{
    case LOW = 'low';
    case NORMAL = 'normal';
    case HIGH = 'high';

    public function label(): string
    {
        return match ($this) {
            self::LOW => 'Bajo',
            self::NORMAL => 'Normal',
            self::HIGH => 'Alto',
        };
    }

    /** Símbolo corto para informes/UI (paralelo a "L"/"H" de los analizadores). */
    public function symbol(): string
    {
        return match ($this) {
            self::LOW => 'L',
            self::NORMAL => '',
            self::HIGH => 'H',
        };
    }

    /**
     * Token de color del badge, resuelto en el backend (§6, no se duplica el mapa en
     * Vue). Usa la misma paleta que el resto del clon (ver `UserPinnedPatient::colorFor`):
     * `teal` = dentro de rango; `amber` = fuera de rango (atención, no crítico —
     * distinguir Bajo/Alto es tarea de `label()`/`symbol()`, no del color). Una bandera
     * desconocida (sin rango/valor) NO llega aquí: la capa de lectura la pinta `slate`.
     */
    public function color(): string
    {
        return match ($this) {
            self::NORMAL => 'teal',
            self::LOW, self::HIGH => 'amber',
        };
    }

    public function isOutOfRange(): bool
    {
        return $this !== self::NORMAL;
    }
}
