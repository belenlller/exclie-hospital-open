<?php

namespace App\Logging;

use Illuminate\Database\QueryException;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Los registros de Laravel van a Cloud Logging (canal `stderr`). El mensaje de una
 * `QueryException` trae el SQL con los valores ya sustituidos y el error del driver cita el
 * dato que chocó («Duplicate entry 'CURP…'»): eso es PHI. Aquí se reemplaza por el SQL con
 * `?` y el error del driver con sus literales tapados. Queda el diagnóstico (tabla, columna,
 * SQLSTATE), no el dato del paciente.
 */
class RedactQueryBindings implements ProcessorInterface
{
    public function __invoke(LogRecord $record): LogRecord
    {
        $e = $record->context['exception'] ?? null;
        if (! $e instanceof QueryException) {
            return $record;
        }

        $driver = self::redactLiterals($e->getPrevious()?->getMessage() ?? '');
        $safe = sprintf('%s [%s] (Connection: %s, SQL: %s)', $driver, $e->getCode(), $e->getConnectionName(), $e->getSql());

        $context = $record->context;
        $context['exception'] = [
            'class' => QueryException::class,
            'message' => $safe,
            'file' => $e->getFile().':'.$e->getLine(),
        ];

        return $record->with(message: $safe, context: $context);
    }

    /** Tapa todo literal entre comillas simples: el driver cita ahí los valores. */
    public static function redactLiterals(string $message): string
    {
        return preg_replace("/'[^']*'/", "'[redactado]'", $message) ?? '';
    }
}
