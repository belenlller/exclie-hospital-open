<?php

namespace App\Support;

/**
 * Espacio apartado por `Subidas::reservar()` para UN archivo de una puerta pública. Se cierra
 * una sola vez: `confirmar()` cuando el archivo ya quedó guardado y registrado (la cuota de la IP
 * y del día se queda gastada), `cancelar()` cuando no (se devuelve). Cerrar dos veces no hace nada.
 */
final class SubidaReservada
{
    private bool $cerrada = false;

    public function __construct(
        public readonly int $bytes,
        public readonly ?string $ip,
        public readonly ?string $solicitud,
        public readonly string $claveDia,
    ) {}

    public function confirmar(): void
    {
        $this->cerrar(true);
    }

    public function cancelar(): void
    {
        $this->cerrar(false);
    }

    private function cerrar(bool $guardado): void
    {
        if ($this->cerrada) {
            return;
        }
        $this->cerrada = true;
        Subidas::soltar($this, $guardado);
    }
}
