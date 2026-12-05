<?php

namespace App\Enums;

/**
 * Formas de pago (paridad v1: catálogo Tipospago, 7 métodos). Fuente ÚNICA de
 * verdad: POS (dropdown + validación), reportes (etiquetas) y recibos.
 * Las claves 'debito'/'credito' se conservan por compatibilidad con los pagos
 * ya registrados (son Tarjeta Débito / Tarjeta Crédito).
 */
enum PaymentMethod: string
{
    case EFECTIVO = 'efectivo';
    case TARJETA_DEBITO = 'debito';
    case TARJETA_CREDITO = 'credito';
    case CHEQUE = 'cheque';
    case TRANSFERENCIA = 'transferencia';
    case CREDITO = 'credito_convenio'; // "Crédito" del v1 (pago posterior, convenios)
    case CORTESIA = 'cortesia';
    // M6 · Canje de la Tarjeta Cliente Frecuente. La clave 'puntos' es la que
    // `CorteService::NOT_COLLECTED_METHODS` ya esperaba: baja lo que el cliente paga
    // en efectivo, pero NO es dinero en caja.
    case PUNTOS = 'puntos';

    public function label(): string
    {
        return match ($this) {
            self::EFECTIVO => 'Efectivo',
            self::TARJETA_DEBITO => 'Tarjeta Débito',
            self::TARJETA_CREDITO => 'Tarjeta Crédito',
            self::CHEQUE => 'Cheque',
            self::TRANSFERENCIA => 'Transferencia',
            self::CREDITO => 'Crédito',
            self::CORTESIA => 'Cortesía',
            self::PUNTOS => 'Puntos (canje)',
        };
    }

    /**
     * ¿La caja puede elegir esta forma de pago A MANO en el dropdown del POS?
     *
     * El canje de puntos NO: lo agrega el recuadro «Tarjeta Cliente Frecuente», que es
     * quien conoce el saldo del paciente y lo topa. Teclearlo a mano llevaría a
     * intentos que el servidor rechazaría de todos modos.
     */
    public function selectableInPos(): bool
    {
        return $this !== self::PUNTOS;
    }

    /**
     * ¿Este método MUESTRA los campos de tarjeta (últimos 4 dígitos + banco)?
     *
     * Se llamaba `requiresCard()` y nunca fue un requisito: es *qué campos ofrece la UI*.
     * Son OPCIONALES desde el 22-ago-2026 (decisión de producto): muchas tarjetas ya no
     * traen los dígitos impresos y la caja se quedaba trabada por un dato ilegible. Si se
     * capturan, se guardan y siguen saliendo en recibo y en corte.
     */
    public function capturesCard(): bool
    {
        return in_array($this, [self::TARJETA_DEBITO, self::TARJETA_CREDITO], true);
    }

    /** Clave SAT c_FormaPago para el CFDI (catálogo del SAT). */
    public function satFormaPago(): string
    {
        return match ($this) {
            self::EFECTIVO => '01',
            self::CHEQUE => '02',
            self::TRANSFERENCIA => '03',
            self::TARJETA_CREDITO => '04',
            self::TARJETA_DEBITO => '28',
            self::CREDITO => '99',   // Por definir (crédito/convenio, pago posterior)
            self::CORTESIA => '01',
            self::PUNTOS => '99',    // Por definir: el canje no es un flujo de efectivo
        };
    }

    /** @return string[] claves válidas (para Rule::in) */
    public static function values(): array
    {
        return array_map(fn (self $m) => $m->value, self::cases());
    }

    /** @return array<int, array{value: string, label: string, capturesCard: bool, selectable: bool}> para la UI */
    public static function options(): array
    {
        return array_map(fn (self $m) => [
            'value' => $m->value,
            'label' => $m->label(),
            'capturesCard' => $m->capturesCard(),
            'selectable' => $m->selectableInPos(),
        ], self::cases());
    }

    public static function labelFor(?string $value): string
    {
        return $value ? (self::tryFrom($value)?->label() ?? $value) : '';
    }
}
