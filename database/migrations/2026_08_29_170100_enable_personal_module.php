<?php

use Illuminate\Database\Migrations\Migration;

/**
 * Enciende el módulo de Personal (`personal_enabled`) — decisión de producto, 2026-08-29:
 * «La clínica tampoco tiene la función de personal. Esa sí va».
 *
 * El módulo YA ESTABA COMPLETO (commit 431ffb4) con su entrada `menu.personal` en
 * ViewRegistry. Lo único apagado era la bandera, que el auditor dejó abajo cuando se
 * creía que este árbol ya tenía personal real capturado.
 *
 * ── Por qué MIGRACIÓN y no seeder ────────────────────────────────────────────
 * Los seeders corren en CADA arranque del contenedor (`docker/entrypoint.sh`:
 * `SEED_BASE=true` → ProductionBaseSeeder en cada boot). Un `Setting::set(...)` en un
 * seeder no sería «un default de instalación»: sería la bandera volviendo a encenderse
 * sola cada vez que alguien reinicia el servicio, incluso después de que administración
 * la apagara a mano. Eso ya pasó en un clon hermano y dejó `/checador` público.
 *
 * La migración corre UNA VEZ y queda asentada en `migrations`. El instalador nuevo la
 * recibe encendida; si mañana administración la apaga desde Configuración, se queda
 * apagada — que es exactamente la propiedad que un seeder no puede dar.
 *
 * Es el MISMO patrón ya usado en este repo para los flags del módulo quirúrgico
 * (2026_06_23_170000_enable_surgical_inventory_flags.php), no un mecanismo nuevo.
 * La regla «ningún SEEDER enciende banderas» (PersonalModuleTest) sigue vigente y
 * verificada: esto no es un seeder.
 *
 * ── Por qué es seguro encenderla hoy ─────────────────────────────────────────
 * Encenderla publica el kiosco `/checador`, la única ruta sin sesión del módulo, que
 * acepta un PIN de 4 dígitos. La condición que el auditor puso para encenderla era que
 * el kiosco tuviera algo más que un límite por IP, y se cumple: `KioskThrottle` aplica
 * BLOQUEO CRECIENTE POR PIN (`segundosBloqueoPin` / `registrarFallo`) además del límite
 * por IP y del presupuesto por unidad. Se suma que este árbol es un borrador sin datos
 * reales: no hay empleados ni PINes sembrados (PersonalCatalogSeeder no los siembra),
 * así que hasta que administración capture la plantilla no hay PIN que adivinar.
 */
/*
 * NEUTRALIZADA en este despliegue (sync con el HIS base 2026-10-20): la decisión de encender el
 * módulo fue para OTRA clínica. Aquí la bandera se queda como esté (la enciende
 * administración desde Configuración cuando haya plantilla capturada), porque encenderla
 * publica el kiosco `/checador` sin sesión.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Sin efecto aquí: ver la nota de neutralización arriba.
    }

    public function down(): void
    {
        // Reversible a mano: la bandera vuelve a su estado de origen (apagada), que es
        // como nació este repo. No se «restaura el valor anterior» porque el valor
        // anterior era justamente la ausencia de la llave, leída como false.
    }
};
