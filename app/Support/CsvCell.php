<?php

namespace App\Support;

/**
 * Celda de CSV segura para abrirse en Excel, Numbers o LibreOffice (inyección de fórmulas,
 * revisión de seguridad 2026-11-25 y comprobada aquí con
 * `CsvFormulaInjectionTest`).
 *
 * Los CSV de Reportes y del histórico de pacientes llevan texto que tecleó alguien: nombres
 * de paciente (también los del pre-registro PÚBLICO del portal), motivos, notas, nombres de
 * médico. Una celda que empieza con `=`, `+`, `-`, `@`, tabulador o retorno de carro la
 * interpreta la hoja de cálculo como FÓRMULA al abrir el archivo: `=HYPERLINK(...)` manda
 * datos a un tercero con un clic, y en equipos viejos `=cmd|...` ejecuta. Se le antepone un
 * apóstrofo, que la hoja muestra como texto y no imprime.
 *
 * Los números se respetan: un importe negativo (`-150.00`) o un entero siguen siendo números.
 */
final class CsvCell
{
    private const PELIGROSOS = ['=', '+', '-', '@', "\t", "\r", "\n"];

    public static function safe(mixed $valor): mixed
    {
        if (! is_string($valor) || $valor === '' || is_numeric($valor)) {
            return $valor;
        }

        // También si el disparador viene detrás de espacios: Excel los ignora al evaluar.
        $inicio = (string) preg_replace('/^[ \x{00A0}]+/u', '', $valor);
        if ($inicio !== '' && in_array($inicio[0], self::PELIGROSOS, true)) {
            return "'".$valor;
        }

        return $valor;
    }

    /** @param  array<int,mixed>  $fila */
    public static function row(array $fila): array
    {
        return array_map(self::safe(...), $fila);
    }
}
