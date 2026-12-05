<?php

/**
 * Parámetros de JORNADA LABORAL (LFT reformada, DOF 3-mar-2026 / armonización abr-2026).
 *
 * Vive en configuración y NO en el código del motor porque la jornada máxima BAJA cada
 * año hasta 2030: quemar "48" en una fórmula obliga a tocar el cálculo —y a arriesgar
 * los periodos ya cerrados— cada 1 de enero.
 *
 * El motor pregunta por AÑO, así que recalcular 2026 en 2029 sigue usando 48 h y el
 * reporte a la autoridad no cambia de respuesta con el paso del tiempo.
 */
return [

    /*
     * Jornada máxima SEMANAL en horas, por año. El calendario de la reforma.
     * Para un año fuera de la tabla se toma el más cercano HACIA ATRÁS (ver
     * AttendanceCalcService::topeSemanalDe), no un default inventado.
     */
    'semanal_por_anio' => [
        2026 => 48,
        2027 => 46,
        2028 => 44,
        2029 => 42,
        2030 => 40,
    ],

    /*
     * Horas extra. Topes de los arts. 66-68 LFT:
     *  - máximo 12 h a la semana,
     *  - máximo 4 h al día en 4 días,
     *  - dentro del tope se pagan AL DOBLE; lo que lo exceda, AL TRIPLE.
     *
     * El exceso no es solo más caro: es una VIOLACIÓN a la ley, y por eso el motor
     * lo marca como infracción con alerta en vez de limitarse a sumarlo.
     */
    'extra' => [
        'tope_semanal_horas' => 12,
        'tope_diario_horas' => 4,
        'max_dias_con_extra' => 4,
        'factor_dentro_tope' => 2,   // pago doble
        'factor_excedente' => 3,     // pago triple
    ],

    /*
     * Minutos de tolerancia antes de contar retardo. Esto NO es ley: es POLÍTICA DE
     * LA CLÍNICA y la decide administración, no el implementador.
     *
     * ⚠️ PENDIENTE DE VALIDACIÓN con administración. Estos 10 min son un punto de
     * partida conservador, no un número acordado; se ajusta sin tocar código desde
     * Configuración (`Setting: personal_tolerancia_retardo_min`), que gana sobre este
     * valor.
     */
    'tolerancia_retardo_min' => 10,

    /*
     * Minutos mínimos entre dos checadas del mismo empleado para considerarlas eventos
     * distintos y no un doble toque en el lector. Quien pasa dos veces la huella en
     * 30 segundos no trabajó dos turnos.
     *
     * ⚠️ También política de la casa, PENDIENTE DE VALIDACIÓN.
     */
    'minutos_antirrebote' => 2,

    /*
     * Tope de días por petición del registro del art. 132. Un rango abierto recalcula
     * el histórico completo de todo el personal en una sola petición HTTP.
     */
    'registro_max_dias' => 92,

    /*
     * ── CANDADOS DEL KIOSCO PÚBLICO ────────────────────────────────────────────
     *
     * `/checador` es una ruta SIN sesión que acepta un PIN de 4 dígitos: solo hay
     * 10 000 combinaciones. Con el módulo encendido, el único freno entre un
     * desconocido y el registro de jornada de personal REAL de la clínica son estos
     * números, así que están aquí —y no quemados en el controlador— para poder
     * apretarlos sin desplegar código.
     *
     * Tres capas, porque cada una tapa lo que la anterior deja pasar:
     *   1. POR IP      — frena el tanteo desde una sola máquina.
     *   2. POR PIN     — bloqueo CRECIENTE del PIN atacado, siga la IP que siga.
     *                    Es el candado que el auditor exigió para este repo: cambiar
     *                    de IP ya no reinicia el contador de la víctima.
     *   3. POR UNIDAD  — presupuesto de fallos del kiosco. Es lo único que estorba
     *                    a un atacante que ENUMERA PINes desde muchas IPs, porque
     *                    ahí cada PIN falla una sola vez y la capa 2 no se entera.
     *                    Cualquier checada BUENA lo reinicia: el uso normal del
     *                    mostrador nunca lo alcanza.
     */
    'kiosco' => [
        // Capa 1 — por IP.
        'ip_intentos' => 20,
        'ip_ventana_seg' => 60,

        // Capa 2 — por PIN. Fallos acumulados => minutos de bloqueo de ESE PIN.
        // Se aplica el tramo más alto alcanzado; el acierto borra el contador.
        'pin_bloqueo_por_fallos' => [
            5 => 1,
            8 => 5,
            12 => 30,
            20 => 120,
        ],
        // Cuánto recuerda el sistema los fallos de un PIN sin nuevos intentos.
        'pin_memoria_min' => 360,

        // Capa 3 — por unidad. Fallos tolerados antes de enfriar el kiosco entero.
        // Generoso a propósito: un empleado que se equivoca no debe apagar el reloj
        // de sus compañeros. Un enfriamiento corto basta para volver inviable la
        // enumeración distribuida.
        'unidad_fallos' => 40,
        'unidad_ventana_min' => 15,
        'unidad_enfriamiento_min' => 15,
    ],
];
