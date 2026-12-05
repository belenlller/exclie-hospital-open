<?php

namespace App\Support;

use App\Enums\UserRole;

/**
 * Catálogo central de widgets del tablero (fuente única). Cada widget declara:
 *  - key: identificador estable.
 *  - label / desc: para la UI y el editor.
 *  - type: 'kpi' (número), 'list' (lista clicable) o 'chart' (gráfica).
 *  - chart: subtipo si type=chart ('line'|'donut'|'bar').
 *  - icon: nombre de icono Lucide.
 *  - group: agrupador para el editor (Clínico, Caja, Dirección, Inventario, Docencia, Quirófano).
 *  - profiles: PUESTOS que lo ven por default (slugs de `access_profiles`). Es la lista que manda.
 *  - roles: camino de compatibilidad para usuarios que todavía no tienen perfil asignado.
 *  - size: ancho en el grid ('sm' 1/4, 'md' 1/2, 'lg' full).
 *  - link: ruta a la que navega (para listas/kpis), opcional.
 *
 * Lo consumen: DashboardWidgetService (datos), DashboardController (resolución), Dashboard.vue (render)
 * y el editor de Configuración (defaults por rol).
 *
 * ── POR QUÉ HAY DOS LISTAS (02-sep-2026) ─────────────────────────────────────────
 * El menú del sistema se resuelve por PERFIL desde el refactor de roles→perfiles, pero este
 * catálogo seguía repartiendo por ROL antiguo. El resultado medido en la clínica: cuatro
 * personas con el MISMO perfil (Admisión) veían cuatro tableros distintos —12, 25, 15 y
 * **cero** widgets—, porque sus roles legados eran Recepción, Administrativo, Técnico y
 * Capturista. La de cero entraba a «No tienes widgets activos», que es una pantalla muerta.
 *
 * `profiles` es ahora la lista que manda; `roles` se conserva para quien todavía no tiene
 * perfil asignado y para el editor de Configuración, que guarda sus overrides por rol.
 */
class DashboardWidgets
{
    public static function all(): array
    {
        // Atajos de roles para los defaults.
        $ADMINS = [UserRole::ADMIN->value, UserRole::ADMINISTRATIVO->value];
        $RECEPCION = [UserRole::RECEPCION->value, UserRole::TECNICO->value];
        $MEDICOS = [UserRole::MEDICO->value, UserRole::DOCTOR_EXTERNO->value];
        $DOCENTES = [UserRole::RADIOLOGO_MAESTRO->value, UserRole::RADIOLOGO_RESIDENTE->value];
        $CLINICOS = array_merge($MEDICOS, $DOCENTES);

        // Atajos por PUESTO. Se escriben explícitos y no se derivan del rol: derivarlos sería
        // conservar exactamente el defecto que este bloque vino a corregir.
        $ENFERMERIA_P = ['enfermeria', 'enfermera-quirurgica', 'jefa-enfermeria'];
        $MEDICOS_P = ['admin', 'medico'];
        $CLINICOS_P = array_merge($MEDICOS_P, $ENFERMERIA_P);
        $CAJA_P = ['admin', 'admision'];
        $ALMACEN_P = ['admin', 'almacen', 'jefa-enfermeria'];
        $DIRECCION_P = ['admin', 'medico'];
        // Todo el mundo ve algo: un tablero vacío es una pantalla muerta.
        $TODOS_P = array_merge(['admin', 'admision', 'almacen'], $ENFERMERIA_P, ['medico']);

        return [
            // ───────────── KPIs CLÍNICOS ─────────────
            ['key' => 'pendientes_interpretar', 'label' => 'Notas pendientes', 'desc' => 'Procedimientos en proceso o revisión sin aprobar', 'type' => 'kpi', 'icon' => 'FileClock', 'group' => 'Clínico', 'profiles' => $CLINICOS_P, 'roles' => array_merge($ADMINS, $CLINICOS), 'size' => 'sm', 'link' => '/interpretations'],
            ['key' => 'interpretados_hoy', 'label' => 'Notas firmadas hoy', 'desc' => 'Procedimientos con nota aprobada/firmada hoy', 'type' => 'kpi', 'icon' => 'FileCheck2', 'group' => 'Clínico', 'profiles' => $CLINICOS_P, 'roles' => array_merge($ADMINS, $CLINICOS), 'size' => 'sm'],
            ['key' => 'en_revision', 'label' => 'En revisión', 'desc' => 'Con borrador, pendientes de firma', 'type' => 'kpi', 'icon' => 'FileEdit', 'group' => 'Clínico', 'profiles' => $MEDICOS_P, 'roles' => array_merge($ADMINS, $MEDICOS), 'size' => 'sm', 'link' => '/interpretations'],
            ['key' => 'para_entrega', 'label' => 'Para entrega', 'desc' => 'Aprobados sin entregar al paciente', 'type' => 'kpi', 'icon' => 'PackageCheck', 'group' => 'Clínico', 'profiles' => $TODOS_P, 'roles' => array_merge($ADMINS, $RECEPCION, $MEDICOS), 'size' => 'sm', 'link' => '/main'],
            ['key' => 'mis_asignados', 'label' => 'Mis procedimientos asignados', 'desc' => 'Donde soy el médico asignado', 'type' => 'kpi', 'icon' => 'UserCheck', 'group' => 'Clínico', 'profiles' => $MEDICOS_P, 'roles' => array_merge($MEDICOS, [UserRole::TECNICO->value]), 'size' => 'sm', 'link' => '/interpretations'],

            // ───────────── KPIs CAJA / RECEPCIÓN ─────────────
            ['key' => 'estudios_hoy', 'label' => 'Procedimientos hoy', 'desc' => 'Registrados en la fecha actual', 'type' => 'kpi', 'icon' => 'ClipboardList', 'group' => 'Caja', 'profiles' => $TODOS_P, 'roles' => array_merge($ADMINS, $RECEPCION), 'size' => 'sm', 'link' => '/main'],
            ['key' => 'recaudacion_hoy', 'label' => 'Recaudación hoy', 'desc' => 'Dinero ingresado hoy (c/IVA)', 'type' => 'kpi', 'icon' => 'Banknote', 'group' => 'Caja', 'profiles' => $CAJA_P, 'roles' => array_merge($ADMINS, $RECEPCION), 'size' => 'sm'],
            ['key' => 'por_cobrar', 'label' => 'Por cobrar', 'desc' => 'Monto pendiente de cobro', 'type' => 'kpi', 'icon' => 'CircleDollarSign', 'group' => 'Caja', 'profiles' => $CAJA_P, 'roles' => array_merge($ADMINS, $RECEPCION), 'size' => 'sm', 'link' => '/main'],
            ['key' => 'citas_hoy', 'label' => 'Citas de hoy', 'desc' => 'Procedimientos agendados para hoy', 'type' => 'kpi', 'icon' => 'CalendarClock', 'group' => 'Caja', 'profiles' => $TODOS_P, 'roles' => array_merge($ADMINS, $RECEPCION), 'size' => 'sm', 'link' => '/agenda-qx'],
            ['key' => 'pacientes_total', 'label' => 'Pacientes registrados', 'desc' => 'Total histórico de pacientes', 'type' => 'kpi', 'icon' => 'Users', 'group' => 'Caja', 'profiles' => $TODOS_P, 'roles' => array_merge($ADMINS, $RECEPCION), 'size' => 'sm', 'link' => '/patients'],

            // ───────────── KPIs DIRECCIÓN / ADMIN ─────────────
            ['key' => 'descuentos_periodo', 'label' => 'Descuentos del periodo', 'desc' => 'Descuentos aplicados', 'type' => 'kpi', 'icon' => 'TicketPercent', 'group' => 'Dirección', 'profiles' => $CAJA_P, 'roles' => $ADMINS, 'size' => 'sm'],
            ['key' => 'cancelados_periodo', 'label' => 'Procedimientos cancelados', 'desc' => 'Cancelados en el periodo', 'type' => 'kpi', 'icon' => 'Ban', 'group' => 'Dirección', 'profiles' => $CAJA_P, 'roles' => $ADMINS, 'size' => 'sm'],
            ['key' => 'retrasos', 'label' => 'En retraso', 'desc' => 'Aprobados sin entregar > 3 días hábiles', 'type' => 'kpi', 'icon' => 'AlarmClock', 'group' => 'Dirección', 'profiles' => $CAJA_P, 'roles' => array_merge($ADMINS, $RECEPCION), 'size' => 'sm', 'link' => '/main'],

            // ───────────── KPIs INVENTARIO ─────────────
            ['key' => 'medicamentos_por_caducar', 'label' => 'Por caducar (30 días)', 'desc' => 'Productos caducados o por caducar con existencia', 'type' => 'kpi', 'icon' => 'CalendarClock', 'group' => 'Inventario', 'profiles' => $ALMACEN_P, 'roles' => array_merge($ADMINS, [UserRole::TECNICO->value, UserRole::ENFERMERIA->value]), 'size' => 'sm', 'link' => '/inventory'],
            ['key' => 'materiales_bajo_stock', 'label' => 'Materiales bajo stock', 'desc' => 'Por debajo del mínimo', 'type' => 'kpi', 'icon' => 'PackageMinus', 'group' => 'Inventario', 'profiles' => $ALMACEN_P, 'roles' => array_merge($ADMINS, [UserRole::TECNICO->value]), 'size' => 'sm', 'link' => '/inventory'],

            // ───────────── KPIs DOCENCIA ─────────────

            // ───────────── LISTAS ─────────────
            ['key' => 'lista_pendientes_interpretar', 'label' => 'Lista · notas pendientes', 'desc' => 'Procedimientos esperando nota/reporte', 'type' => 'list', 'icon' => 'FileClock', 'group' => 'Clínico', 'profiles' => $CLINICOS_P, 'roles' => array_merge($ADMINS, $CLINICOS), 'size' => 'md', 'link' => '/interpretations'],
            ['key' => 'lista_por_cobrar', 'label' => 'Lista · por cobrar', 'desc' => 'Procedimientos con pago pendiente', 'type' => 'list', 'icon' => 'CircleDollarSign', 'group' => 'Caja', 'profiles' => $CAJA_P, 'roles' => array_merge($ADMINS, $RECEPCION), 'size' => 'md', 'link' => '/main'],
            ['key' => 'lista_para_entrega', 'label' => 'Lista · para entrega', 'desc' => 'Aprobados listos para enviar', 'type' => 'list', 'icon' => 'PackageCheck', 'group' => 'Caja', 'profiles' => $CAJA_P, 'roles' => array_merge($ADMINS, $RECEPCION), 'size' => 'md', 'link' => '/main'],
            ['key' => 'pacientes_recientes', 'label' => 'Pacientes recientes', 'desc' => 'Últimos pacientes registrados', 'type' => 'list', 'icon' => 'UserPlus', 'group' => 'Caja', 'profiles' => $TODOS_P, 'roles' => array_merge($ADMINS, $RECEPCION), 'size' => 'md', 'link' => '/patients'],
            ['key' => 'estudios_recientes', 'label' => 'Procedimientos recientes', 'desc' => 'Últimos procedimientos registrados', 'type' => 'list', 'icon' => 'ClipboardList', 'group' => 'Caja', 'profiles' => $TODOS_P, 'roles' => array_merge($ADMINS, $RECEPCION, $MEDICOS), 'size' => 'md'],

            // ───────────── GRÁFICAS ─────────────
            ['key' => 'estudios_dia', 'label' => 'Procedimientos por día', 'desc' => 'Volumen registrado en el periodo (barras)', 'type' => 'chart', 'chart' => 'bardays', 'icon' => 'BarChart3', 'group' => 'Dirección', 'profiles' => $CAJA_P, 'roles' => array_merge($ADMINS, $RECEPCION), 'size' => 'md'],
            ['key' => 'ingresos_dia', 'label' => 'Ingresos cobrados por día', 'desc' => 'Tendencia de cobro (línea)', 'type' => 'chart', 'chart' => 'line', 'icon' => 'TrendingUp', 'group' => 'Dirección', 'profiles' => ['admin'], 'roles' => $ADMINS, 'size' => 'md'],
            ['key' => 'demanda_modalidad', 'label' => 'Procedimientos por departamento', 'desc' => 'Procedimientos por departamento (dona)', 'type' => 'chart', 'chart' => 'donut', 'icon' => 'PieChart', 'group' => 'Dirección', 'profiles' => $DIRECCION_P, 'roles' => array_merge($ADMINS, $MEDICOS), 'size' => 'md'],
            ['key' => 'recaudacion_unidad', 'label' => 'Recaudación y procedimientos por unidad', 'desc' => 'Comparativo por unidad (barras)', 'type' => 'chart', 'chart' => 'bar', 'icon' => 'Building2', 'group' => 'Dirección', 'profiles' => ['admin'], 'roles' => $ADMINS, 'size' => 'md'],
            ['key' => 'productividad_radiologo', 'label' => 'Productividad por médico', 'desc' => 'Procedimientos con nota aprobada por médico (barras)', 'type' => 'chart', 'chart' => 'bar', 'icon' => 'Activity', 'group' => 'Dirección', 'profiles' => $DIRECCION_P, 'roles' => array_merge($ADMINS, [UserRole::RADIOLOGO_MAESTRO->value]), 'size' => 'lg'],
        ];
    }

    /** Mapa key => definición. */
    public static function byKey(): array
    {
        $out = [];
        foreach (self::all() as $w) {
            $out[$w['key']] = $w;
        }
        return $out;
    }

    public static function keys(): array
    {
        return array_map(fn ($w) => $w['key'], self::all());
    }

    /** Keys que ve un rol POR DEFAULT (según el catálogo). */
    public static function defaultForRole(int $roleValue): array
    {
        $out = [];
        foreach (self::all() as $w) {
            if (in_array($roleValue, $w['roles'], true)) {
                $out[] = $w['key'];
            }
        }
        return $out;
    }

    /**
     * Widgets por default de un PUESTO. Es la vía que manda desde H-020.
     *
     * @return array<int, string>
     */
    public static function defaultForProfile(string $slug): array
    {
        $out = [];
        foreach (self::all() as $w) {
            if (in_array($slug, $w['profiles'] ?? [], true)) {
                $out[] = $w['key'];
            }
        }

        return $out;
    }
}
