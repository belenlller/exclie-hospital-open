<?php

namespace App\Support;

use App\Models\User;

/**
 * Traduce los GATES del sistema a CAPACIDADES del perfil de acceso.
 *
 * Antes, cada gate era una lista de roles escrita a mano («esto lo ven admin, recepción y
 * técnico»). Esa lista es exactamente lo que la clínica no puede cambiar sin un programador.
 * A partir de aquí: si el usuario tiene PERFIL, el gate se responde con la capacidad que su
 * perfil concede; si no lo tiene, se responde con la lista de roles de siempre (legado).
 *
 * Que el mapa esté COMPLETO no es cosmético: un gate sin traducir se responde NEGANDO para
 * los usuarios con perfil (mundo cerrado), así que un olvido aquí se ve como un 403, no como
 * una puerta abierta. Es el sentido correcto del error.
 */
class ProfileGates
{
    /** gate => [llave del registro de vistas, capacidad]. */
    public const MAP = [
        // Módulos del menú
        'ver-reportes' => ['menu.reportes', 'ver'],
        'gestionar-marketing' => ['menu.marketing', 'ver'],
        'gestionar-legales' => ['menu.legales', 'ver'],
        'gestionar-facturacion' => ['menu.config_facturacion', 'ver'],
        'ver-creditos' => ['menu.creditos', 'ver'],
        'ver-reporte-terapias' => ['menu.reporte_terapias', 'ver'],
        'ver-bitacoras' => ['menu.bitacoras', 'ver'],
        'gestionar-catalogos' => ['menu.catalogos', 'ver'],
        'ver-finanzas' => ['menu.finanzas', 'ver'],
        'gestionar-inventario' => ['menu.inventarios', 'ver'],
        'ver-corte' => ['menu.corte', 'ver'],
        'facturar' => ['menu.facturacion', 'ver'],
        'ver-agenda-qx' => ['menu.agenda_qx', 'ver'],
        'ver-worklist' => ['menu.worklist', 'ver'],
        'ver-pacientes' => ['menu.pacientes', 'ver'],
        'ver-interpretaciones' => ['menu.interpretaciones', 'ver'],
        'gestionar-personal' => ['menu.personal', 'ver'],
        'ver-medicos' => ['menu.medicos', 'ver'],
        // Módulos hospitalarios propios de esta instalación (Urgencias, Banco de Sangre,
        // Dietas, Consulta Externa, Interconsultas).
        'ver-urgencias' => ['menu.urgencias', 'ver'],
        'gestionar-banco-sangre' => ['menu.banco_sangre', 'ver'],
        'gestionar-dietas' => ['menu.dietas', 'ver'],
        'gestionar-consulta-externa' => ['menu.consulta_externa', 'ver'],
        'gestionar-interconsultas' => ['menu.interconsultas', 'ver'],

        // Un mismo módulo con dos niveles: mirar no es lo mismo que tocar. Aquí es donde
        // la matriz de la clínica se vuelve ejecutable — enfermería VE proveedores y
        // médicos, y no EDITA ni al proveedor ni la CLABE del médico.
        'ver-proveedores' => ['menu.proveedores', 'ver'],
        // Convenios en solo lectura: sólo 'ver'. No hay capacidad de escritura porque no
        // hay pantalla de escritura — se administran en Catálogos.
        'ver-convenios' => ['menu.convenios', 'ver'],
        'gestionar-proveedores' => ['menu.proveedores', 'editar'],
        'gestionar-medicos' => ['menu.medicos', 'editar'],
        'ver-datos-bancarios-medicos' => ['medicos.bancarios', 'ver'],

        // Alcance
        'ver-todas-sucursales' => ['scope.todas_unidades', 'ver'],
        'ver-todos-estudios' => ['scope.todos_estudios', 'ver'],
        'bitacoras-todas-areas' => ['scope.bitacoras_todas', 'ver'],
        // La mitad médica de la firma de bitácoras. La mitad de enfermería es la jefatura,
        // que ya se responde con el gate de arriba.
        'firmar-bitacora-medico' => ['firma.bitacoras_medico', 'ver'],

        // Acciones transversales
        'editar' => ['accion.editar', 'ver'],
        'eliminar' => ['accion.eliminar', 'ver'],
        'cobrar' => ['accion.cobrar', 'ver'],
        'ver-corte-todos' => ['accion.corte_todos', 'ver'],
        'cancelar-estudio' => ['accion.cancelar_estudio', 'ver'],
        'entregar-resultados' => ['accion.entregar_resultados', 'ver'],
        'escribir-nota-clinica' => ['accion.escribir_nota', 'ver'],
        'escribir-interpretacion' => ['accion.escribir_interpretacion', 'ver'],
        'aprobar-interpretacion' => ['accion.aprobar_interpretacion', 'ver'],
        'ver-agenda' => ['accion.agenda', 'ver'],
        'apoyo-radiologia' => ['accion.apoyo_radiologia', 'ver'],
        'gestionar-dicom' => ['accion.dicom', 'ver'],
        'gestionar-docencia' => ['accion.docencia', 'ver'],
        'capturar-resultado' => ['accion.capturar_resultados', 'ver'],
    ];

    /** ¿Este usuario se resuelve por perfil? */
    public static function applies(?User $user): bool
    {
        return $user !== null && $user->access_profile_id !== null;
    }

    /**
     * Respuesta del gate para un usuario CON perfil.
     *
     * `es-admin` es el único que no se compone de capacidades: es la bandera del perfil.
     * el responsable del producto fue explícito — el administrador es el rol completo y se queda duro.
     */
    public static function allows(User $user, string $gate): bool
    {
        if ($gate === 'es-admin') {
            // Un perfil DESACTIVADO no administra nada: el mismo fallo seguro que aplica
            // `ViewAccess::fromProfile()` a todas sus vistas (B3, revisión 2026-11-23; con
            // Configuración ya colgando de `es-admin`, sin esto un perfil administrador apagado
            // seguiría administrando).
            $profile = $user->accessProfile;

            return (bool) ($profile?->is_admin && $profile->active);
        }

        [$key, $cap] = self::MAP[$gate] ?? [null, null];

        return $key !== null && ViewAccess::profileAllowsCap($user, $key, $cap);
    }

    /** Gates que este mapa sabe traducir (los usa la prueba de completitud). */
    public static function gates(): array
    {
        return array_merge(['es-admin'], array_keys(self::MAP));
    }
}
