<?php

namespace App\Domain\Personal;

use Illuminate\Support\Carbon;

/**
 * Una checada tal como llega, antes de saber de quién es.
 *
 * Es el idioma común de todas las fuentes: el kiosco web, el aparato que empuja por
 * HTTP, el CSV de un checador viejo y la corrección manual construyen ESTO, y de ahí
 * en adelante el sistema no sabe —ni necesita saber— de dónde vino. Cambiar de
 * hardware no toca nada más que el adaptador que arma este objeto.
 */
final class RawPunch
{
    public function __construct(
        public readonly Carbon $occurredAt,
        public readonly int $branchId,
        public readonly string $source,            // kiosk | adms | csv | manual
        public readonly ?int $employeeId = null,   // resuelto (kiosco por PIN, manual)
        public readonly ?int $deviceId = null,
        public readonly ?string $externalId = null, // id dentro del aparato (ADMS/CSV)
        public readonly string $direction = 'unknown',
        public readonly ?string $motivo = null,     // obligatorio en `manual`
        public readonly ?array $raw = null,
        public readonly ?int $createdBy = null,
        public readonly ?string $eventUid = null,   // si la fuente trae uno propio
    ) {}

    /**
     * Huella estable del evento, para que reenviar no duplique.
     *
     * Los equipos ADMS reenvían lo ya enviado cuando pierden la respuesta HTTP, y un
     * CSV se reimporta completo. Sin esta llave, cada reintento inflaría las horas.
     * Se arma con lo que identifica al evento EN SU ORIGEN —aparato, persona y
     * momento—, no con datos que el sistema invente después.
     */
    public function uid(): string
    {
        if ($this->eventUid) {
            return $this->eventUid;
        }

        $partes = [
            $this->source,
            $this->deviceId ?? 'sin-aparato',
            $this->externalId ?? ('emp:'.($this->employeeId ?? '?')),
            $this->occurredAt->format('Y-m-d H:i:s'),
        ];

        return sha1(implode('|', $partes));
    }
}
