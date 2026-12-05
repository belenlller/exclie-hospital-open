<?php

namespace App\Models\Concerns;

use LogicException;

/**
 * Renglón clínico de solo-anexar (NOM-004): una vez escrito, su contenido no cambia y el
 * renglón no se borra. La corrección es ANULARLO con motivo (`voided_*`), y queda visible
 * —tachado— en pantalla y en el impreso.
 *
 * El modelo declara en `MUTABLE_AFTER_CREATE` las columnas de ciclo de vida que sí pueden
 * escribirse después (anulación, retiro de una sonda, término de una solución…). Cualquier
 * otra columna sucia en un `update` revienta: el candado vive en el modelo y no depende de
 * que el controlador se acuerde.
 */
trait AppendOnlyClinicalRow
{
    public static function bootAppendOnlyClinicalRow(): void
    {
        static::updating(function ($model) {
            $allowed = array_merge(static::MUTABLE_AFTER_CREATE, ['updated_at']);
            $illegal = array_diff(array_keys($model->getDirty()), $allowed);
            if ($illegal) {
                throw new LogicException('Registro clínico inmutable (NOM-004): no se puede modificar '
                    . implode(', ', $illegal) . '. Anúlalo con motivo y captura uno nuevo.');
            }
        });

        static::deleting(function () {
            throw new LogicException('Registro clínico inmutable (NOM-004): no se borra, se anula con motivo.');
        });
    }

    public function isVoided(): bool
    {
        return $this->voided_at !== null;
    }
}
