<?php

namespace App\Support;

use App\Models\Setting;

/**
 * ¿Esta instalación ya tiene datos REALES de pacientes?
 *
 * ── POR QUÉ EXISTE ──────────────────────────────────────────────────────────────
 * Un sistema de demostración y uno en uso real son el mismo código con distinta postura.
 * Mientras es demostración conviene que entrar sea fácil: accesos rápidos en el login,
 * PINes sembrados para el reloj checador, datos ficticios que se rehacen solos. Todo eso,
 * el día que entra la primera paciente de verdad, se convierte en una puerta abierta.
 *
 * Hasta hoy esas tres cosas dependían de que alguien se acordara de apagarlas por separado
 * —y una de ellas, los accesos rápidos, sólo se OCULTABA: las cuentas seguían entrando con
 * la contraseña sembrada—. Este interruptor las cierra a la vez y de verdad.
 *
 * Vive en Configuración, no en una variable de entorno, porque la decisión es de la clínica
 * y tiene que poder tomarse sin un despliegue.
 */
class ClinicMode
{
    public const AJUSTE = 'clinic_live';

    /** ¿La clínica declaró que su base ya tiene datos reales? */
    public static function esReal(): bool
    {
        return (bool) Setting::get(self::AJUSTE, false);
    }

    /** Lo contrario, para leerlo en positivo donde eso se entienda mejor. */
    public static function esDemostracion(): bool
    {
        return ! self::esReal();
    }

    /**
     * ¿Los archivos subidos (expediente, fotos clínicas, firmas, documentos de médicos)
     * irían a parar al disco del contenedor, que se borra al reciclar la instancia?
     *
     * En Cloud Run el filesystem es efímero: con `UPLOADS_DISK` sin fijar, el disco de
     * adjuntos cae en `local` y la PHI subida se pierde en la siguiente revisión. Con datos
     * de demostración da igual; con pacientes reales es pérdida de expediente (NOM-004).
     * Cloud Run siempre define `K_SERVICE`; `production` cubre cualquier otro servidor.
     */
    public static function adjuntosEnDiscoEfimero(): bool
    {
        $enServidor = app()->environment('production') || (string) getenv('K_SERVICE') !== '';
        $disco = (string) config('filesystems.uploads_disk', 'local');

        return $enServidor && config("filesystems.disks.{$disco}.driver") === 'local';
    }
}
