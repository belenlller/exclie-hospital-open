<?php

namespace App\Models\Concerns;

/**
 * Documento clínico que se sella al finalizar (DocumentSealService, NOM-004).
 *
 * `sealPayload()` es la fuente ÚNICA de lo que entra al hash: la usa el controlador al sellar
 * y `seals:verify` al comprobar que el documento guardado sigue diciendo lo que se selló. Si
 * las dos partes armaran el payload por separado, un campo nuevo divergiría y la verificación
 * daría falsos «alterado».
 *
 * ⚠️ Cambiar la lista de campos cambia el hash: un documento sellado antes dejaría de cuadrar.
 * Un campo nuevo se agrega omitiéndolo cuando viene vacío (ver AnesthesiaRecord::sealPayload).
 */
interface Sealable
{
    public function sealPayload(): array;
}
