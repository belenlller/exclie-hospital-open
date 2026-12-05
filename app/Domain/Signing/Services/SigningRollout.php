<?php

namespace App\Domain\Signing\Services;

use App\Enums\UserRole;
use App\Models\Setting;
use App\Models\User;

/**
 * ¿Quién firma con e.firma? El módulo se enciende POR DATOS (Setting `firma_electronica_enabled`, Configuración →
 * Módulos del sistema: white label, cada hospital decide) y firman solo los roles médicos con cédula propia.
 * El residente no firma solo (lo hace su médico adscrito) y el administrador no emite documentos clínicos.
 */
final class SigningRollout
{
    public const SETTING = 'firma_electronica_enabled';

    /** @return array<int, UserRole> */
    public static function signerRoles(): array
    {
        return [UserRole::MEDICO, UserRole::DOCTOR, UserRole::DOCTOR_EXTERNO, UserRole::CIRUJANO,
            UserRole::ANESTESIOLOGO, UserRole::RADIOLOGO_MAESTRO];
    }

    public static function moduleEnabled(): bool
    {
        return (bool) Setting::get(self::SETTING, false);
    }

    public static function enabledFor(?User $user): bool
    {
        return $user !== null && $user->active !== false && self::moduleEnabled()
            && in_array($user->role, self::signerRoles(), true);
    }
}
