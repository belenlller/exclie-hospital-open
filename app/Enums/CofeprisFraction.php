<?php

namespace App\Enums;

/**
 * Fracciones del artículo 226 de la Ley General de Salud.
 *
 * Es LA clasificación que COFEPRIS exige para saber cómo se receta y cómo se
 * surte un medicamento. No es un dato administrativo: decide si la receta
 * necesita código de barras, si la farmacia la retiene y si el medicamento
 * exige LIBRO DE CONTROL. Por eso vive en el PRODUCTO (materials), no en la
 * receta: la receta se escribe una vez, el producto se surte mil veces.
 *
 * La lista es de ley y no cambia por unidad; en BD se guarda el entero
 * (`materials.cofepris_fraction`) y aquí viven las etiquetas y las reglas.
 * Entero y no ENUM de BD a propósito: un ENUM de MySQL obliga a migración por
 * cualquier ajuste de etiqueta, y la clínica corre MySQL en producción.
 */
enum CofeprisFraction: int
{
    case I = 1;   // Estupefacientes
    case II = 2;  // Psicotrópicos
    case III = 3; // Psicotrópicos de menor riesgo
    case IV = 4;  // Requieren receta médica, resurtibles
    case V = 5;   // Sin receta, venta solo en farmacia
    case VI = 6;  // Libre venta

    public function label(): string
    {
        return match ($this) {
            self::I => 'I — Estupefaciente',
            self::II => 'II — Psicotrópico',
            self::III => 'III — Psicotrópico (menor riesgo)',
            self::IV => 'IV — Requiere receta',
            self::V => 'V — Sin receta, solo farmacia',
            self::VI => 'VI — Libre venta',
        };
    }

    /** Qué obliga en la receta, en lenguaje de mostrador. */
    public function requirement(): string
    {
        return match ($this) {
            self::I => 'Receta especial con código de barras. Libro de control.',
            self::II => 'Receta especial; la farmacia la retiene. Libro de control.',
            self::III => 'Receta normal; se surte hasta 3 veces y se retiene en la tercera. Libro de control.',
            self::IV => 'Receta médica; puede resurtirse (antibióticos: se retiene).',
            self::V => 'No requiere receta; venta exclusiva en farmacia.',
            self::VI => 'Libre venta.',
        };
    }

    /** I, II y III son los medicamentos CONTROLADOS. */
    public function isControlled(): bool
    {
        return $this->value <= 3;
    }

    /**
     * ¿Exige libro de control (balance de estupefacientes/psicotrópicos)?
     *
     * Es la pregunta que hace una revisión COFEPRIS y la razón de ser del campo:
     * hoy son las fracciones I–III. Se expone con nombre propio para que la
     * regla no quede escrita como `<= 3` regada por controladores y vistas.
     */
    public function requiresControlBook(): bool
    {
        return $this->isControlled();
    }

    /** Catálogo para los selects de la interfaz (valor, etiqueta y consecuencia). */
    public static function catalog(): array
    {
        return array_map(fn (self $f) => [
            'value' => $f->value,
            'label' => $f->label(),
            'requirement' => $f->requirement(),
            'controlled' => $f->isControlled(),
            'control_book' => $f->requiresControlBook(),
        ], self::cases());
    }
}
