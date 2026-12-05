<?php

namespace App\Support;

use App\Models\Modality;
use App\Models\StudyType;

/**
 * CONSUMO DE CAFETERÍA como cargo del procedimiento (decisión de producto, 25-sep-2026).
 *
 * La relación de cirugías de la clínica trae en cada caso «CONSUMO DE CAFETERÍA: $x» ($115 a
 * $925). Se cobra por la MISMA vía que todo lo demás: un renglón de `study_costs` con el
 * servicio «Consumo de cafetería» y el monto capturado en caja. Así pasa por el recálculo de
 * IVA de `PaymentController`, queda en `payment_categories` (verdad del cobro) y aparece en el
 * estado de cuenta — sin un segundo camino de dinero.
 *
 * El renglón NO se agrega a `study_study_type` (no es un servicio solicitado: no va a agenda,
 * notas ni reportes clínicos). Por eso las reconstrucciones de costos (recepción y la defensa
 * del cobro en $0) lo PRESERVAN explícitamente: ver `sinCafeteria()`.
 */
class Cafeteria
{
    public const NOMBRE = 'Consumo de cafetería';

    public const MODALIDAD = ['code' => 'SERV', 'name' => 'Servicios generales'];

    /** El servicio (lo crea si falta: la caja no debe trabarse porque un seeder no corrió). */
    public static function studyType(): StudyType
    {
        $existente = StudyType::where('name', self::NOMBRE)->first();
        if ($existente) {
            return $existente;
        }

        $modalidad = Modality::firstOrCreate(['code' => self::MODALIDAD['code']], ['name' => self::MODALIDAD['name'], 'active' => true]);

        return StudyType::create([
            'name' => self::NOMBRE,
            'modality_id' => $modalidad->id,
            'is_interpretable' => false,
            'is_qx' => false,
            'points_percent' => 0,
            // INACTIVO a propósito: no es un procedimiento que se agende o cotice; así no aparece
            // en los selectores. La caja lo encuentra por nombre.
            'active' => false,
        ]);
    }

    /** Id del servicio, o null si todavía no existe (para filtrar sin crearlo). */
    public static function id(): ?int
    {
        return StudyType::where('name', self::NOMBRE)->value('id');
    }

    /** Los costos de un estudio SIN el renglón de cafetería (lo que se puede reconstruir). */
    public static function sinCafeteria($costsQuery)
    {
        $id = self::id();

        return $id ? $costsQuery->where('study_type_id', '!=', $id) : $costsQuery;
    }
}
