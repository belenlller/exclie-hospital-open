<?php

namespace App\Support;

use App\Enums\UserRole;

/**
 * Registro central de VISTAS activables (fuente única). Cada vista declara:
 *  - key: identificador estable (menu.* / proc.*).
 *  - label, group: para la UI del editor de permisos.
 *  - feature: flag GLOBAL del que depende (Setting); null = no depende de flag.
 *  - gate: permiso por rol existente (HandleInertiaRequests::can) que sirve de línea base.
 *  - roles: roles que la ven por DEFAULT (plantilla inicial); null = todos.
 *
 * Lo consumen: el menú (AppLayout), las pestañas de Procedimientos, el editor de
 * permisos por usuario/rol y el resolver de visibilidad (ViewAccess) + middleware view:.
 */
class ViewRegistry
{
    /** Capacidades posibles por vista. */
    public const CAPS = ['ver', 'crear', 'editar', 'eliminar'];

    /** Vistas SOLO de lectura (dashboards/reportes) o permisos especiales: solo capacidad 'ver'. */
    public const VIEW_ONLY = ['menu.inicio', 'menu.finanzas', 'menu.corte', 'menu.reportes', 'menu.reporte_terapias', 'menu.creditos', 'menu.perfiles', 'menu.visitas_demo', 'scope.todas_unidades', 'scope.todos_estudios', 'scope.bitacoras_todas', 'firma.bitacoras_medico', 'medicos.bancarios',
        // ENTRENAMIENTO: el manual se lee y se descarga, no se captura. Su contenido vive
        // versionado en el repo (`resources/manuales/`) precisamente para que cambiarlo deje
        // rastro en un commit; ofrecer «crear/editar» aquí prometería una edición que no existe.
        'menu.entrenamiento',
        // El libro de control NO se captura ni se corrige: se consulta y se imprime. Ofrecer
        // «crear/editar/eliminar» sugeriría que existe una forma de tocarlo a mano, y no la hay.
        'menu.libro_controlados',
        // Acciones transversales: se tienen o no se tienen; no hay "crear un cobro" ni
        // "eliminar un cobro" como capacidad aparte de la acción misma.
        'accion.editar', 'accion.eliminar', 'accion.cobrar', 'accion.corte_todos', 'accion.cancelar_estudio',
        'accion.entregar_resultados', 'accion.escribir_nota', 'accion.escribir_interpretacion',
        'accion.aprobar_interpretacion', 'accion.agenda', 'accion.apoyo_radiologia', 'accion.dicom', 'accion.docencia',
        // LIS (módulo hospitalario propio): capturar resultados de analito es una acción.
        'accion.capturar_resultados'];

    /** Capacidades soportadas por una vista. */
    public static function capsFor(string $key): array
    {
        return in_array($key, self::VIEW_ONLY, true) ? ['ver'] : self::CAPS;
    }

    /** Todas las vistas, en orden, agrupadas para la UI. */
    public static function all(): array
    {
        $ALL = null; // roles=null → visible para todos por default

        return [
            // ── Módulos del menú lateral ─────────────────────────────────────────
            ['key' => 'menu.inicio', 'label' => 'Inicio', 'group' => 'Menú', 'feature' => null, 'gate' => null, 'roles' => $ALL],
            // ENTRENAMIENTO — la casa del manual (plan del 29-ago §0.2). Va arriba a la
            // izquierda de la interfaz y ofrece las dos formas del mismo manual: PDF
            // descargable y versión web con buscador.
            //
            // `gate => null`: no estrena permiso de rol. Leer el manual del propio puesto no
            // es una atribución que se conceda, es la condición para poder trabajar — quien
            // entra al sistema tiene por qué saber usarlo. La llave existe para que un perfil
            // pueda quitarla si algún día estorba, no para racionarla.
            //
            // NO es `sensitive`: no hay PHI en un manual, y un perfil nuevo tiene que poder
            // recibirla (lo sensible solo restringe, nunca concede).
            //
            // Ojo: lo que esta llave gobierna es la ZONA. Qué manual ve cada quien lo decide
            // `ManualLibrary` por el perfil de la persona, y la hojita transversal del
            // checador queda fuera de esta llave a propósito (ver TrainingController).
            ['key' => 'menu.entrenamiento', 'label' => 'Entrenamiento (manuales)', 'group' => 'Menú', 'feature' => null, 'gate' => null, 'roles' => $ALL],
            ['key' => 'menu.agenda_qx', 'label' => 'AgendaQX', 'group' => 'Menú', 'feature' => 'quirofano_enabled', 'gate' => 'ver-agenda-qx', 'roles' => $ALL],
            ['key' => 'menu.worklist', 'label' => 'Lista de Trabajo', 'group' => 'Menú', 'feature' => null, 'gate' => 'ver-worklist', 'roles' => $ALL],
            ['key' => 'menu.interpretaciones', 'label' => 'Procedimientos', 'group' => 'Menú', 'feature' => null, 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'menu.pacientes', 'label' => 'Pacientes', 'group' => 'Menú', 'feature' => null, 'gate' => 'ver-pacientes', 'roles' => $ALL],
            ['key' => 'menu.catalogos', 'label' => 'Catálogos', 'group' => 'Menú', 'feature' => null, 'gate' => 'gestionar-catalogos', 'roles' => $ALL],
            // P2 · Administración del programa de puntos: crea/destruye pasivo → mismo
            // gate que catálogos (admin/administrativo/capturista), nunca recepción.
            ['key' => 'menu.tarjetas', 'label' => 'Tarjetas · Admin', 'group' => 'Menú', 'feature' => null, 'gate' => 'gestionar-catalogos', 'roles' => $ALL, 'sensitive' => true],
            ['key' => 'menu.finanzas', 'label' => 'Finanzas', 'group' => 'Menú', 'feature' => null, 'gate' => 'ver-finanzas', 'roles' => $ALL, 'sensitive' => true],
            ['key' => 'menu.corte', 'label' => 'Corte de Caja', 'group' => 'Menú', 'feature' => null, 'gate' => 'ver-corte', 'roles' => $ALL, 'sensitive' => true],
            ['key' => 'menu.facturacion', 'label' => 'Facturación', 'group' => 'Menú', 'feature' => null, 'gate' => 'facturar', 'roles' => $ALL, 'sensitive' => true],
            ['key' => 'menu.cotizaciones', 'label' => 'Cotizaciones', 'group' => 'Menú', 'feature' => null, 'gate' => 'facturar', 'roles' => $ALL, 'sensitive' => true],
            ['key' => 'menu.config_facturacion', 'label' => 'Config. Facturación', 'group' => 'Menú', 'feature' => null, 'gate' => 'gestionar-facturacion', 'roles' => $ALL, 'sensitive' => true],
            ['key' => 'menu.reportes', 'label' => 'Reportes', 'group' => 'Menú', 'feature' => null, 'gate' => 'ver-reportes', 'roles' => $ALL],
            ['key' => 'menu.inventarios', 'label' => 'Inventarios', 'group' => 'Menú', 'feature' => null, 'gate' => 'gestionar-inventario', 'roles' => $ALL],
            // LIBRO DE CONTROL de medicamentos controlados (COFEPRIS, art. 226 LGS fracc. I–III).
            // Llave PROPIA aunque comparta el gate del almacén: quien administra el inventario no
            // necesariamente debe leer qué paciente recibió qué psicotrópico y de qué médico.
            // SENSIBLE por eso mismo — lleva nombre de paciente junto al medicamento controlado,
            // así que una plantilla puede restringirla y ningún override puede abrirla de más.
            // VIEW_ONLY: el libro no se captura ni se corrige desde ninguna pantalla.
            ['key' => 'menu.libro_controlados', 'label' => 'Libro de controlados (COFEPRIS)', 'group' => 'Menú', 'feature' => null, 'gate' => 'gestionar-inventario', 'roles' => $ALL, 'sensitive' => true],
            // Proveedores (SPEC §3): datos generales, facturación, BANCARIOS, qué venden y
            // qué se les ha comprado. SENSIBLE: lleva cuentas de banco, así que una plantilla
            // de rol puede restringirla pero nunca abrirla a quien el gate no alcanza.
            // Convenios en SOLO LECTURA. No sensible: es la lista de con quién tiene
            // convenio la clínica, que admisión necesita para cotizar y cobrar bien.
            ['key' => 'menu.convenios', 'label' => 'Convenios (consulta)', 'group' => 'Menú', 'feature' => null, 'gate' => 'ver-convenios', 'roles' => $ALL],
            ['key' => 'menu.proveedores', 'label' => 'Proveedores', 'group' => 'Menú', 'feature' => null, 'gate' => 'ver-proveedores', 'roles' => $ALL, 'sensitive' => true],
            // Médicos credencializados (spec §3). NO es sensible como pantalla: el documento
            // de la clínica se la abre a admisión y a enfermería, que necesitan saber a qué
            // médico llamar. Lo sensible de este módulo son los datos bancarios/fiscales, y
            // esos viven en su propia llave `medicos.bancarios` — no en esta.
            ['key' => 'menu.medicos', 'label' => 'Médicos', 'group' => 'Menú', 'feature' => null, 'gate' => 'ver-medicos', 'roles' => $ALL],
            // Personal (art. 132 LFT). SENSIBLE: expediente laboral con NSS/CURP e
            // incapacidades — una plantilla de rol puede restringirlo, nunca abrirlo.
            ['key' => 'menu.personal', 'label' => 'Personal', 'group' => 'Menú', 'feature' => 'personal_enabled', 'gate' => 'gestionar-personal', 'roles' => $ALL, 'sensitive' => true],
            // BITÁCORAS POR ÁREA (SPEC §3). La pantalla se abre con `ver-bitacoras`; QUÉ áreas
            // puede escribir cada quien NO se decide aquí (es ámbito + `scope.bitacoras_todas`).
            // No es `sensitive`: no hay PHI estructurada detrás y el personal de enfermería
            // debe poder alcanzarla por plantilla de rol.
            ['key' => 'menu.bitacoras', 'label' => 'Bitácoras', 'group' => 'Menú', 'feature' => null, 'gate' => 'ver-bitacoras', 'roles' => $ALL],
            ['key' => 'menu.farmacia', 'label' => 'Farmacia', 'group' => 'Menú', 'feature' => null, 'gate' => 'gestionar-inventario', 'roles' => $ALL],
            ['key' => 'menu.urgencias', 'label' => 'Urgencias', 'group' => 'Menú', 'feature' => null, 'gate' => 'ver-urgencias', 'roles' => $ALL],
            ['key' => 'menu.banco_sangre', 'label' => 'Banco de Sangre', 'group' => 'Menú', 'feature' => null, 'gate' => 'gestionar-banco-sangre', 'roles' => $ALL],
            ['key' => 'menu.dietas', 'label' => 'Dietas', 'group' => 'Menú', 'feature' => null, 'gate' => 'gestionar-dietas', 'roles' => $ALL],
            ['key' => 'menu.consulta_externa', 'label' => 'Consulta Externa', 'group' => 'Menú', 'feature' => null, 'gate' => 'gestionar-consulta-externa', 'roles' => $ALL],
            ['key' => 'menu.interconsultas', 'label' => 'Interconsultas', 'group' => 'Menú', 'feature' => null, 'gate' => 'gestionar-interconsultas', 'roles' => $ALL],
            ['key' => 'menu.marketing', 'label' => 'Marketing', 'group' => 'Menú', 'feature' => null, 'gate' => 'gestionar-marketing', 'roles' => $ALL],
            ['key' => 'menu.legales', 'label' => 'Doc. Legales', 'group' => 'Menú', 'feature' => null, 'gate' => 'gestionar-legales', 'roles' => $ALL],
            ['key' => 'menu.arco', 'label' => 'Derechos ARCO', 'group' => 'Menú', 'feature' => null, 'gate' => 'gestionar-legales', 'roles' => $ALL, 'sensitive' => true],
            ['key' => 'menu.creditos', 'label' => 'Créditos IA', 'group' => 'Menú', 'feature' => null, 'gate' => 'ver-creditos', 'roles' => $ALL, 'sensitive' => true],
            // Reporte semanal de terapias. Entrada de menú PROPIA porque su público no es el
            // de Reportes: lo ven admin, MÉDICO y ENFERMERÍA (decisión de producto 2026-08-28),
            // y `ver-reportes` es admin+capturista. No abre nada más del módulo de Reportes:
            // el controlador fuerza el tipo `terapias` para quien entra por aquí.
            ['key' => 'menu.reporte_terapias', 'label' => 'Reporte de Terapias', 'group' => 'Menú', 'feature' => null, 'gate' => 'ver-reporte-terapias', 'roles' => $ALL],

            // ── Pestañas de la App Procedimientos ────────────────────────────────
            ['key' => 'proc.interpretacion', 'label' => 'Diagnóstico', 'group' => 'Procedimientos', 'feature' => null, 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.residente', 'label' => 'Residente (práctica)', 'group' => 'Procedimientos', 'feature' => null, 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            // 'proc.imagenes' (DICOM/PACS) NO se registra a propósito: es radiología, ya des-expuesta
            // en la Fase 2. El tab existe en el frontend (ALL_PROC_TABS) por herencia
            // del RIS de origen pero debe seguir oculto aquí.
            ['key' => 'proc.materiales', 'label' => 'Insumos consumidos', 'group' => 'Procedimientos', 'feature' => null, 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.solicitud', 'label' => 'Datos de solicitud', 'group' => 'Procedimientos', 'feature' => null, 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.anestesia', 'label' => 'Anestesia', 'group' => 'Procedimientos', 'feature' => null, 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.checklist', 'label' => 'Cirugía segura', 'group' => 'Procedimientos', 'feature' => null, 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.consentimientos', 'label' => 'Consentimientos', 'group' => 'Procedimientos', 'feature' => null, 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.notasqx', 'label' => 'Notas Qx', 'group' => 'Procedimientos', 'feature' => null, 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.enfermeria', 'label' => 'Enfermería', 'group' => 'Procedimientos', 'feature' => null, 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.admision', 'label' => 'Hoja de ingreso (admisión)', 'group' => 'Procedimientos', 'feature' => null, 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.laboratorios', 'label' => 'Laboratorios / preoperatorios', 'group' => 'Procedimientos', 'feature' => null, 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.archivos', 'label' => 'Archivos del paciente (adjuntos)', 'group' => 'Procedimientos', 'feature' => null, 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.ingreso', 'label' => 'Nota de ingreso', 'group' => 'Procedimientos', 'feature' => 'expediente_qx_enabled', 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.preoperatoria', 'label' => 'Nota preoperatoria', 'group' => 'Procedimientos', 'feature' => 'expediente_qx_enabled', 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.evoluciones', 'label' => 'Evoluciones', 'group' => 'Procedimientos', 'feature' => 'expediente_qx_enabled', 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.egreso', 'label' => 'Nota de egreso', 'group' => 'Procedimientos', 'feature' => 'expediente_qx_enabled', 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.kardex', 'label' => 'Kárdex de enfermería', 'group' => 'Procedimientos', 'feature' => 'expediente_qx_enabled', 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.recetas', 'label' => 'Indicaciones', 'group' => 'Procedimientos', 'feature' => 'expediente_qx_enabled', 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.fotografias', 'label' => 'Fotografías', 'group' => 'Procedimientos', 'feature' => 'expediente_qx_enabled', 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            // Set fotográfico protocolizado preop/postop. Comparte tabla con «Fotografías»
            // pero es otra pestaña porque su contenido NO se imprime ni se entrega: se
            // separa por `purpose` en ClinicalPhoto, y el perfil puede darla o negarla aparte.
            ['key' => 'proc.antes_despues', 'label' => 'Antes / Después', 'group' => 'Procedimientos', 'feature' => 'expediente_qx_enabled', 'gate' => 'ver-interpretaciones', 'roles' => $ALL, 'sensitive' => true],
            ['key' => 'proc.implantes', 'label' => 'Implantes', 'group' => 'Procedimientos', 'feature' => 'expediente_qx_enabled', 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.histopatologia', 'label' => 'Histopatología', 'group' => 'Procedimientos', 'feature' => 'expediente_qx_enabled', 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            // Terapias de rehabilitación (SPEC §3). NO es un módulo aparte: por decisión de
            // el responsable del producto (2026-08-28) es una pestaña más de Procedimientos, y el MÉDICO la ve —
            // por eso comparte el gate `ver-interpretaciones` en vez de estrenar uno propio.
            // Sin `feature`: la rehabilitación post-quirúrgica no depende del Expediente Qx.
            ['key' => 'proc.terapias', 'label' => 'Terapias de rehabilitación', 'group' => 'Procedimientos', 'feature' => null, 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.dieta', 'label' => 'Dieta (orden del episodio)', 'group' => 'Procedimientos', 'feature' => null, 'gate' => 'ver-interpretaciones', 'roles' => $ALL],

            // ── Alcance (permisos especiales, no son pantallas) ──────────────────
            ['key' => 'scope.todas_unidades', 'label' => 'Ver todas las unidades', 'group' => 'Alcance', 'feature' => null, 'gate' => 'ver-todas-sucursales', 'roles' => $ALL],
            // Ver TODOS los procedimientos (no solo los asignados al médico). Maestro/residente/admin por default.
            ['key' => 'scope.todos_estudios', 'label' => 'Ver todos los procedimientos', 'group' => 'Alcance', 'feature' => null, 'gate' => 'ver-todos-estudios', 'roles' => $ALL],
            // 🔴 Datos bancarios y fiscales del médico (CLABE, RFC, domicilio fiscal) y los
            // documentos que los contienen (carátula bancaria, CSF). No es una pantalla: es
            // el permiso que decide si esa pestaña llega o no al navegador. SENSIBLE: una
            // plantilla de rol puede quitarlo, nunca dárselo a quien el gate no alcanza.
            ['key' => 'medicos.bancarios', 'label' => 'Datos bancarios/fiscales de médicos', 'group' => 'Alcance', 'feature' => null, 'gate' => 'ver-datos-bancarios-medicos', 'roles' => $ALL, 'sensitive' => true],
            // JEFA DE ENFERMERÍA (SPEC §2): «bitácoras de TODAS las áreas». Se otorga a la
            // PERSONA desde el editor de permisos, no se inventa un rol para ella. Quien no
            // lo tenga escribe solo en las áreas de su ámbito (`log_area_user`).
            // NO es `sensitive`: si lo fuera, el override no podría OTORGARLO (los sensibles
            // solo restringen) y la jefa, que es ENFERMERIA, nunca podría recibirlo.
            ['key' => 'scope.bitacoras_todas', 'label' => 'Bitácoras de todas las áreas (jefatura)', 'group' => 'Alcance', 'feature' => null, 'gate' => 'bitacoras-todas-areas', 'roles' => $ALL],
            // FIRMA DIGITAL DE BITÁCORAS — parte MÉDICA (decisión de producto 2026-08-29: «la
            // firma final es de médico y jefa de enfermería»). La parte de enfermería NO
            // estrena llave: es la jefatura, o sea `scope.bitacoras_todas` de arriba, cuya
            // etiqueta ya dice «(jefatura)». Aquí solo falta la otra mitad.
            // No es `sensitive`: la clínica debe poder OTORGARLA desde el perfil o por
            // usuario, y lo sensible solo restringe.
            ['key' => 'firma.bitacoras_medico', 'label' => 'Firmar bitácoras (médico)', 'group' => 'Alcance', 'feature' => null, 'gate' => 'firmar-bitacora-medico', 'roles' => $ALL],

            // ── Perfiles de acceso (quién arma los puestos) ──────────────────────
            // `admin_only`: no se concede por perfil ni por override. Quien administra
            // los permisos es el administrador y nadie más — si un perfil pudiera
            // otorgarse esta pantalla, cualquier perfil podría ascenderse a sí mismo,
            // y entonces los candados de abajo no valdrían nada.
            ['key' => 'menu.perfiles', 'label' => 'Perfiles de acceso', 'group' => 'Menú', 'feature' => null, 'gate' => 'es-admin', 'roles' => $ALL, 'sensitive' => true, 'admin_only' => true],
            // Visitas a la DEMOSTRACIÓN (seguimiento comercial: IP, puesto, dispositivo, recorrido).
            // admin_only como Perfiles: son datos de quienes visitan, no de la operación clínica.
            ['key' => 'menu.visitas_demo', 'label' => 'Visitas a la demostración', 'group' => 'Menú', 'feature' => null, 'gate' => 'es-admin', 'roles' => $ALL, 'sensitive' => true, 'admin_only' => true],

            // ── Acciones transversales (no son pantallas: son verbos) ────────────
            // Existen como llaves porque un PERFIL tiene que poder concederlas o negarlas
            // sin tocar código. Antes cada una de estas colgaba de una lista de roles
            // escrita a mano en AppServiceProvider; ahora esa lista es la línea base para
            // quien todavía no tiene perfil, y el perfil manda para quien sí.
            ['key' => 'accion.editar', 'label' => 'Editar registros (transversal)', 'group' => 'Acciones', 'feature' => null, 'gate' => 'editar', 'roles' => $ALL],
            ['key' => 'accion.eliminar', 'label' => 'Eliminar registros (transversal)', 'group' => 'Acciones', 'feature' => null, 'gate' => 'eliminar', 'roles' => $ALL],
            ['key' => 'accion.cobrar', 'label' => 'Cobrar (POS)', 'group' => 'Acciones', 'feature' => null, 'gate' => 'cobrar', 'roles' => $ALL],
            ['key' => 'accion.corte_todos', 'label' => 'Ver el corte de todos los cobradores', 'group' => 'Acciones', 'feature' => null, 'gate' => 'ver-corte-todos', 'roles' => $ALL],
            ['key' => 'accion.cancelar_estudio', 'label' => 'Cancelar un procedimiento', 'group' => 'Acciones', 'feature' => null, 'gate' => 'cancelar-estudio', 'roles' => $ALL],
            ['key' => 'accion.entregar_resultados', 'label' => 'Entregar resultados', 'group' => 'Acciones', 'feature' => null, 'gate' => 'entregar-resultados', 'roles' => $ALL],
            ['key' => 'accion.escribir_nota', 'label' => 'Escribir notas del expediente', 'group' => 'Acciones', 'feature' => null, 'gate' => 'escribir-nota-clinica', 'roles' => $ALL],
            ['key' => 'accion.escribir_interpretacion', 'label' => 'Escribir diagnóstico', 'group' => 'Acciones', 'feature' => null, 'gate' => 'escribir-interpretacion', 'roles' => $ALL],
            ['key' => 'accion.aprobar_interpretacion', 'label' => 'Aprobar/firmar diagnóstico', 'group' => 'Acciones', 'feature' => null, 'gate' => 'aprobar-interpretacion', 'roles' => $ALL],
            ['key' => 'accion.agenda', 'label' => 'Agenda (legado RIS)', 'group' => 'Acciones', 'feature' => null, 'gate' => 'ver-agenda', 'roles' => $ALL],
            ['key' => 'accion.apoyo_radiologia', 'label' => 'Apoyo radiológico (DICOM/dictado/IA)', 'group' => 'Acciones', 'feature' => null, 'gate' => 'apoyo-radiologia', 'roles' => $ALL],
            ['key' => 'accion.dicom', 'label' => 'Configurar DICOM/Worklist', 'group' => 'Acciones', 'feature' => null, 'gate' => 'gestionar-dicom', 'roles' => $ALL],
            ['key' => 'accion.docencia', 'label' => 'Gestión docente (Hospital Escuela)', 'group' => 'Acciones', 'feature' => null, 'gate' => 'gestionar-docencia', 'roles' => $ALL],
            ['key' => 'accion.capturar_resultados', 'label' => 'Capturar resultados de laboratorio (LIS)', 'group' => 'Acciones', 'feature' => null, 'gate' => 'capturar-resultado', 'roles' => $ALL],
        ];
    }

    /** Mapa key => definición. */
    public static function byKey(): array
    {
        $out = [];
        foreach (self::all() as $v) {
            $out[$v['key']] = $v;
        }

        return $out;
    }

    /** Llaves válidas (para validación). */
    public static function keys(): array
    {
        return array_map(fn ($v) => $v['key'], self::all());
    }

    /** ¿La vista existe? */
    public static function exists(string $key): bool
    {
        return isset(self::byKey()[$key]);
    }
}
