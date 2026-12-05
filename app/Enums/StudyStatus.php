<?php

namespace App\Enums;

enum StudyStatus: int
{
    case EN_PROCESO = 1;
    case GENERADO = 2;
    case PARA_ENTREGA = 3;
    case ENTREGADO = 4;
    case RETRASO = 5;
    case CANCELADO = 6;
    case EN_ESPERA = 7;
    case AGENDADO = 8;
    case EN_REVISION = 9;
    case REVISADO = 10;
    case APROBADO = 11;

    public function label(): string
    {
        return match($this) {
            self::EN_PROCESO => 'En proceso',
            self::GENERADO => 'Generado',
            self::PARA_ENTREGA => 'Para entrega',
            self::ENTREGADO => 'Entregado',
            self::RETRASO => 'Retraso',
            self::CANCELADO => 'Cancelado',
            self::EN_ESPERA => 'En espera',
            self::AGENDADO => 'Agendado',
            self::EN_REVISION => 'En revisión',
            self::REVISADO => 'Revisado',
            self::APROBADO => 'Aprobado',
        };
    }
}
