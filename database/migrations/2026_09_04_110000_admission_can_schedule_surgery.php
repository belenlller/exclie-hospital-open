<?php

use App\Models\AccessProfile;
use App\Models\AccessProfileCapability;
use App\Support\ViewRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * REPARACIÓN ÚNICA: Admisión recupera «recibir y agendar», que es lo que su manual le enseña.
 *
 * ── POR QUÉ NO BASTA EL SEEDER ───────────────────────────────────────────────────────
 * `AccessProfileSeeder` sólo siembra la matriz de un perfil que está EN BLANCO: si la clínica
 * ya lo ajustó desde la pantalla, no se le pisa. Es la regla correcta —y por eso no se toca—,
 * pero significa que corregir la matriz en el código NO llega a una instalación viva. En una
 * instalación en uso los siete puestos ya tienen matriz, así que el arreglo tenía que venir por aquí.
 *
 * ── QUÉ REPARA ───────────────────────────────────────────────────────────────────────
 * Beta test del 03-sep-2026. `menu.agenda_qx` estaba en 'ver' para Admisión (y para
 * Médico), y en 'editar' para nadie: **la única cuenta capaz de programar una cirugía era el
 * administrador del sistema**. El botón salía oculto, pero el clic en un horario del
 * calendario abría el mismo formulario, y al guardar el servidor respondía 403 en blanco con
 * los trece campos perdidos.
 *
 * Mientras tanto, el manual entregado a la clínica define Admisión como «Recibir a la
 * paciente, AGENDAR y cobrar» y advierte que «si Admisión no agendó, el médico entra a
 * Procedimientos y no encuentra nada que hacer». El material de entrenamiento enseñaba un
 * flujo que el sistema prohibía. El día que la clínica opere con perfiles reales, la primera
 * cirugía no se podría agendar.
 *
 * ── LO QUE NO HACE ───────────────────────────────────────────────────────────────────
 * No toca el perfil `medico`: que el cirujano programe sus propias cirugías es una decisión
 * de la clínica, no la corrección de una contradicción, y se activa con un clic en Perfiles.
 * Tampoco desactiva nada: sólo agrega las capacidades que faltan.
 */
return new class extends Migration
{
    private const PERFIL = 'admision';

    /**
     * Las dos pantallas de su trabajo diario que estaban en sólo lectura.
     *
     * `menu.worklist` no salió del beta test sino de la prueba que se escribió para la CLASE
     * del defecto (`EveryScreenHasSomeoneWhoCanUseItTest`): el «Nuevo registro» de la Lista de
     * Trabajo pide `cap:menu.worklist,crear` y ningún puesto la tenía tampoco. El mismo hueco,
     * en la pantalla de al lado, y nadie lo había mirado.
     */
    private const VISTAS = ['menu.agenda_qx', 'menu.worklist'];

    public function up(): void
    {
        if (! Schema::hasTable('access_profiles') || ! Schema::hasTable('access_profile_capabilities')) {
            return;
        }

        $perfil = AccessProfile::where('slug', self::PERFIL)->first();
        if (! $perfil) {
            return;
        }

        // Las mismas capacidades que la matriz declara para una vista en 'editar', recortadas
        // a las que la vista soporta. Se reutiliza `ViewRegistry` para no tener aquí una
        // segunda definición que pueda desviarse de la del seeder.
        foreach (self::VISTAS as $vista) {
            $soportadas = ViewRegistry::capsFor($vista);

            foreach (array_intersect(['ver', 'crear', 'editar'], $soportadas) as $capacidad) {
                AccessProfileCapability::firstOrCreate(
                    ['access_profile_id' => $perfil->id, 'view_key' => $vista, 'capability' => $capacidad],
                    ['enabled' => true],
                );
            }
        }
    }

    /**
     * No se revierte: dejaría a la clínica sin poder agendar, que es el defecto que esto vino
     * a reparar. Quitar el permiso es una decisión, y se toma desde la pantalla de Perfiles.
     */
    public function down(): void {}
};
