<?php

/*
|--------------------------------------------------------------------------
| Contención de la demostración pública (revisión de seguridad 2026-11-23, A3)
|--------------------------------------------------------------------------
|
| Con los accesos rápidos encendidos, cualquiera en internet entra con una cuenta de
| demostración (`users.is_demo`). Lo que esas cuentas hacen dentro se queda en datos
| ficticios; lo que SALE (correo a terceros, llamadas pagadas a la IA) cuesta dinero o
| reputación de verdad. Esto lo acota, solo para cuentas `is_demo` y solo mientras la base
| es de demostración (`clinic_live` apagado). Las cuentas reales no se tocan.
| Ver App\Support\DemoOutbound.
|
*/

return [

    // Destinos a los que una cuenta de demostración SÍ puede mandar correo: dominios
    // (`ejemplo.com`) o correos completos, separados por comas. Vacío = ninguno.
    'mail_allowed' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('DEMO_MAIL_ALLOWED', '')),
    ))),

    // Llamadas a la IA (dictado, residente, escaneo de identificación, informes de
    // aseguradora) que las cuentas de demostración pueden hacer. 0 = ninguna.
    'ai_per_ip_hour' => (int) env('DEMO_AI_PER_IP_HOUR', 20),
    'ai_per_day' => (int) env('DEMO_AI_PER_DAY', 150),

];
