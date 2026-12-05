<?php

namespace App\Enums;

enum UserRole: int
{
    case ADMIN = 1;
    case ADMINISTRATIVO = 2;
    case MEDICO = 3;
    case DOCTOR = 4;
    case TECNICO = 5;
    case DOCTOR_EXTERNO = 6;
    case CAPTURISTA = 7;
    // Rol operativo principal del centro (v1: rol 5 "Recepción", el más numeroso).
    // OJO ETL: los IDs del v1 están corridos (v1: 4=Técnico, 5=Recepción, 8=Cliente);
    // el import de Usuarios debe TRADUCIR (v1 5 → 8 RECEPCION), nunca copiar crudo.
    case RECEPCION = 8;
    case DEPENDENCIA = 9;
    // Hospital Escuela: roles docentes de radiología (legado; en proceso de retiro).
    case RADIOLOGO_MAESTRO = 10;
    case RADIOLOGO_RESIDENTE = 11;
    // Roles quirúrgicos propios del HIS (cirugía ambulatoria).
    case CIRUJANO = 12;
    case ANESTESIOLOGO = 13;
    case ENFERMERIA = 14;

    public function label(): string
    {
        return match($this) {
            self::ADMIN => 'Administrador',
            self::ADMINISTRATIVO => 'Administrativo',
            self::MEDICO => 'Médico',
            self::DOCTOR => 'Doctor',
            self::TECNICO => 'Técnico',
            self::DOCTOR_EXTERNO => 'Médico Externo',
            self::CAPTURISTA => 'Capturista',
            self::RECEPCION => 'Recepción',
            self::DEPENDENCIA => 'Dependencia',
            self::RADIOLOGO_MAESTRO => 'Médico Maestro',
            self::RADIOLOGO_RESIDENTE => 'Médico Residente',
            self::CIRUJANO => 'Cirujano',
            self::ANESTESIOLOGO => 'Anestesiólogo',
            self::ENFERMERIA => 'Enfermería',
        };
    }

    /** Roles del programa docente (Residentes Aplicados / Hospital Escuela). */
    public static function docentes(): array
    {
        return [self::RADIOLOGO_MAESTRO, self::RADIOLOGO_RESIDENTE];
    }

    /** Roles clínicos del quirófano (cirugía ambulatoria). */
    public static function quirurgicos(): array
    {
        return [self::CIRUJANO, self::ANESTESIOLOGO, self::ENFERMERIA];
    }
}
