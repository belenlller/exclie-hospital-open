<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\AccessProfileCapability;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * PERFILES DE ACCESO de la clínica — la matriz de la spec §2 vuelta datos.
 *
 * Los siete perfiles de abajo NO son roles nuevos en el enum: son filas. Se pueden renombrar,
 * ampliar, recortar o duplicar desde la pantalla de Perfiles sin tocar una línea de código,
 * que es precisamente la condición 3 del veredicto del auditor. Aquí solo se siembra el punto
 * de partida que el documento de la clínica describe.
 *
 * ⚠️ El «consultorio de un médico» NO tiene perfil propio (decisión de producto, 2026-08-28):
 * es el perfil de MÉDICO. Un médico no ve finanzas ni administración porque ningún médico las
 * ve — y eso se comprueba leyendo la lista de `medico`: no aparece ni finanzas, ni corte, ni
 * facturación, ni reportes, ni inventarios, ni proveedores, ni personal, ni catálogos.
 *
 * IDEMPOTENCIA — dos reglas, y las dos importan:
 *  1. El perfil se busca por SLUG: renombrarlo desde la pantalla no lo duplica.
 *  2. Las capacidades se siembran SOLO si el perfil todavía no tiene ninguna. Si la clínica
 *     ya ajustó "Almacén" desde la pantalla, correr los seeders otra vez no le deshace el
 *     ajuste. Un seeder que pisa la configuración del cliente es un seeder que nadie vuelve
 *     a correr.
 *  3. El usuario recibe perfil SOLO si no tiene uno. Nunca se re-estampa a alguien que el
 *     administrador ya movió de puesto.
 */
class AccessProfileSeeder extends Seeder
{
    /**
     * Matriz de la clínica. Por perfil:
     *   'ver'      → puede mirar el apartado.
     *   'editar'   → mirar + agregar + editar (crear se concede junto: dar de alta y corregir
     *                son el mismo acto en la práctica de la clínica).
     *   'eliminar' → además puede borrar. Se otorga con cuentagotas y a propósito.
     */
    public const MATRIX = [
        'admin' => [
            'name' => 'Administrador',
            'description' => 'Acceso completo. El único perfil con poder cableado (spec §2).',
            'is_admin' => true,
            'ver' => [], 'editar' => [], 'eliminar' => [],
        ],

        // «Visualiza: proveedores, convenios, corte diario, hospitalización.
        //  Edita: ingreso de pacientes, generar facturas, datos de médicos.»
        'admision' => [
            'name' => 'Admisión',
            'description' => 'Ingresa pacientes, factura y consulta el corte del día.',
            'is_admin' => false,
            'ver' => [
                'menu.inicio', 'menu.entrenamiento', 'menu.interpretaciones',
                // SPEC §2: «Admisión visualiza proveedores, convenios, corte diario».
                // Convenios en SOLO LECTURA, con su propia llave: el catálogo completo
                // comparte gate entre ver y editar y sería conceder de más.
                'menu.proveedores', 'menu.convenios', 'menu.corte',
            ],
            'editar' => [
                // AGENDAR ES SU TRABAJO. Estaba en 'ver', y con eso NINGÚN puesto de la
                // clínica podía programar una cirugía salvo el administrador del sistema
                //: el botón salía oculto, el clic en el calendario abría el
                // formulario igual, y al guardar el servidor respondía 403 en blanco con los
                // trece campos perdidos. Mientras tanto el manual entregado a la clínica
                // define este puesto como «Recibir a la paciente, AGENDAR y cobrar» y avisa
                // que «si Admisión no agendó, el médico entra a Procedimientos y no encuentra
                // nada que hacer». El material de entrenamiento enseñaba un flujo que el
                // sistema prohibía; manda el manual.
                'menu.agenda_qx',
                // RECIBIR A LA PACIENTE también era suyo y también estaba en 'ver': el
                // «Nuevo registro» de la Lista de Trabajo (`POST /studies`) pide
                // `cap:menu.worklist,crear` y ningún puesto la tenía. Lo destapó la prueba
                // `EveryScreenHasSomeoneWhoCanUseItTest` al buscar la CLASE del defecto de
                // BT-020, no el caso: era el mismo hueco, en la pantalla de al lado.
                'menu.worklist',
                'menu.pacientes', 'menu.medicos', 'menu.facturacion', 'menu.cotizaciones',
                'proc.admision', 'proc.solicitud', 'proc.archivos',
                'accion.editar', 'accion.cobrar', 'accion.entregar_resultados',
                // Módulos del hospital: admisión registra llegadas a Urgencias y
                // agenda/recibe en Consulta Externa (mismo alcance que sus gates por rol).
                'menu.urgencias', 'menu.consulta_externa',
            ],
            'eliminar' => [],
        ],

        // «Visualiza: programación de cirugías, hospitalización. Edita: ingreso de paciente +
        //  cargos de insumos y medicamentos, proveedores, inventarios, generar y enviar orden
        //  de compra, recibir factura de proveedor y cargarla para programación de pagos.»
        'almacen' => [
            'name' => 'Almacén',
            'description' => 'Inventarios, órdenes de compra y facturas de proveedor.',
            'is_admin' => false,
            'ver' => [
                'menu.inicio', 'menu.entrenamiento', 'menu.agenda_qx', 'menu.worklist', 'menu.interpretaciones',
                // LIBRO DE CONTROL (COFEPRIS): quien lleva la farmacia es quien lo presenta
                // en una revisión. Va en 'ver' y no en 'editar' porque el libro no se edita:
                // se consulta y se imprime (`menu.libro_controlados` es VIEW_ONLY).
                'menu.libro_controlados',
            ],
            'editar' => [
                'menu.inventarios', 'menu.proveedores', 'menu.pacientes',
                'proc.materiales',
                'accion.editar',
                // Farmacia hospitalaria: el mismo inventario filtrado al almacén Farmacia.
                'menu.farmacia',
            ],
            'eliminar' => [],
        ],

        // «Visualiza: programación de cirugías, hospitalización, datos de médicos, información
        //  general del paciente. Edita: cargos de insumos y medicamentos, nota del expediente
        //  que corresponda al puesto.»
        'enfermeria' => [
            'name' => 'Enfermería (recuperación y hospitalaria)',
            'description' => 'Cargos de insumos y las notas de enfermería de su puesto.',
            'is_admin' => false,
            'ver' => [
                'menu.inicio', 'menu.entrenamiento', 'menu.agenda_qx', 'menu.worklist', 'menu.interpretaciones',
                'menu.pacientes', 'menu.medicos', 'menu.bitacoras', 'menu.reporte_terapias',
                'proc.solicitud', 'proc.consentimientos', 'proc.laboratorios', 'proc.archivos',
            ],
            'editar' => [
                'proc.materiales', 'proc.enfermeria', 'proc.kardex',
                'accion.editar', 'accion.escribir_nota',
                // Dietas: el médico indica, enfermería OPERA el censo por cama.
                'menu.dietas', 'proc.dieta',
            ],
            'eliminar' => [],
        ],

        // «Visualiza: info del paciente, datos de médicos, hospitalización, proveedores,
        //  convenios. Edita: programación de cirugías, cargos de insumos/medicamentos, nota
        //  del expediente.»
        'enfermera-quirurgica' => [
            'name' => 'Enfermera quirúrgica',
            'description' => 'Programa cirugías y documenta el quirófano.',
            'is_admin' => false,
            'ver' => [
                'menu.inicio', 'menu.entrenamiento', 'menu.worklist', 'menu.interpretaciones', 'menu.pacientes',
                'menu.medicos', 'menu.proveedores', 'menu.bitacoras', 'menu.reporte_terapias',
                'proc.solicitud', 'proc.consentimientos', 'proc.laboratorios', 'proc.archivos',
                'proc.anestesia', 'proc.implantes',
            ],
            'editar' => [
                'menu.agenda_qx', 'proc.materiales', 'proc.enfermeria', 'proc.kardex',
                'proc.checklist',
                'accion.editar', 'accion.escribir_nota',
                'menu.dietas', 'proc.dieta',
            ],
            'eliminar' => [],
        ],

        // «Lo anterior + inventarios. Lo anterior + subir documentos del expediente clínico,
        //  bitácoras de todas las áreas.»
        'jefa-enfermeria' => [
            'name' => 'Jefa de enfermería',
            'description' => 'Lo de la enfermera quirúrgica + inventarios, documentos del expediente y bitácoras de todas las áreas.',
            'is_admin' => false,
            'ver' => [
                'menu.inicio', 'menu.entrenamiento', 'menu.worklist', 'menu.interpretaciones', 'menu.pacientes',
                'menu.medicos', 'menu.proveedores', 'menu.inventarios', 'menu.reporte_terapias',
                // «Lo anterior + inventarios»: el libro de controlados va con el almacén.
                'menu.libro_controlados',
                'proc.solicitud', 'proc.consentimientos', 'proc.laboratorios',
                'proc.anestesia', 'proc.implantes',
                // La capacidad que la spec §2 le da con nombre y apellido.
                'scope.bitacoras_todas',
            ],
            'editar' => [
                'menu.agenda_qx', 'menu.bitacoras', 'proc.materiales', 'proc.enfermeria',
                'proc.kardex', 'proc.checklist', 'proc.archivos',
                'accion.editar', 'accion.escribir_nota',
                'menu.dietas', 'proc.dieta',
            ],
            'eliminar' => [],
        ],

        // MÉDICO ESPECIALISTA — y también el consultorio de un médico (mismo perfil).
        // Lo que NO está aquí es tan importante como lo que está: nada de finanzas
        // (finanzas, corte, facturación, cotizaciones, config. de facturación, reportes,
        // créditos, tarjetas) y nada de administración (catálogos, personal, proveedores,
        // inventarios, marketing, legales, ARCO, perfiles).
        'medico' => [
            'name' => 'Médico especialista',
            'description' => 'El expediente y sus procedimientos. Sin finanzas ni administración.',
            'is_admin' => false,
            'ver' => [
                'menu.inicio', 'menu.entrenamiento', 'menu.agenda_qx', 'menu.worklist', 'menu.pacientes',
                'menu.interpretaciones', 'menu.medicos', 'menu.reporte_terapias',
                // Bitácoras: el médico las CONSULTA y las FIRMA (decisión de producto
                // 2026-08-29), pero no las captura — quien lleva la bitácora del turno es
                // enfermería. Por eso `menu.bitacoras` va en 'ver' y no en 'editar'.
                'menu.bitacoras', 'firma.bitacoras_medico',
            ],
            'editar' => [
                'proc.interpretacion', 'proc.residente', 'proc.materiales', 'proc.solicitud',
                'proc.anestesia', 'proc.checklist', 'proc.consentimientos', 'proc.notasqx',
                'proc.enfermeria', 'proc.laboratorios', 'proc.archivos', 'proc.ingreso',
                'proc.preoperatoria', 'proc.evoluciones', 'proc.egreso', 'proc.kardex',
                'proc.recetas', 'proc.fotografias', 'proc.implantes', 'proc.histopatologia',
                // Set comparativo preop/postop: es del cirujano, no del mostrador. Va SOLO
                // aquí (y al administrador por `is_admin`) porque es la vista más sensible
                // del expediente fotográfico y no se imprime ni se entrega.
                'proc.antes_despues',
                // Terapias de rehabilitación: es lo único que el consultorio de un médico
                // necesita capturar, y es una pestaña del expediente, no un módulo aparte.
                'proc.terapias',
                'accion.editar', 'accion.escribir_nota',
                'accion.escribir_interpretacion', 'accion.aprobar_interpretacion',
                // Módulos del hospital, con el alcance de sus gates por rol: el
                // médico atiende Urgencias y Consulta Externa, pide sangre, indica la dieta y
                // solicita/responde interconsultas (la respuesta sella nota NOM-004).
                'menu.urgencias', 'menu.banco_sangre', 'menu.dietas', 'menu.consulta_externa',
                'menu.interconsultas', 'proc.dieta',
            ],
            'eliminar' => [],
        ],

    ];

    /**
     * Traducción del enum viejo al puesto de la clínica. No hay línea para DEPENDENCIA:
     * ese rol (el convenio que consulta sus propios estudios) no aparece en el documento de
     * la clínica y no tiene equivalente honesto, así que se queda en el camino de
     * compatibilidad por rol hasta que alguien decida qué es. Inventarle un perfil sería
     * peor: le daría permisos que nadie pidió.
     */
    public const ROLE_TO_PROFILE = [
        UserRole::ADMIN->value => 'admin',
        // Administrativo/recepción/técnico/capturista son el mostrador: en la clínica eso
        // se llama Admisión.
        UserRole::ADMINISTRATIVO->value => 'admision',
        UserRole::RECEPCION->value => 'admision',
        // TÉCNICO: sin línea A PROPÓSITO en este hospital (sync 2026-10-20). En el HIS base el técnico
        // cae en Admisión; aquí es el químico/técnico de laboratorio y banco de sangre que además
        // opera dietas y apoya recepción (gates `capturar-resultado`, `gestionar-banco-sangre`,
        // `gestionar-dietas`). Ningún puesto sembrado es su equivalente honesto: en Admisión
        // perdería el LIS y el banco de sangre. Se queda en el camino de compatibilidad por rol,
        // igual que DEPENDENCIA, hasta que el hospital defina su puesto en la pantalla de Perfiles.
        UserRole::CAPTURISTA->value => 'admision',
        // Todo lo que firma expediente es MÉDICO (incluidos los roles docentes de
        // radiología, que aquí ya no operan, y el cirujano/anestesiólogo del quirófano).
        UserRole::MEDICO->value => 'medico',
        UserRole::DOCTOR->value => 'medico',
        UserRole::DOCTOR_EXTERNO->value => 'medico',
        UserRole::CIRUJANO->value => 'medico',
        UserRole::ANESTESIOLOGO->value => 'medico',
        UserRole::RADIOLOGO_MAESTRO->value => 'medico',
        UserRole::RADIOLOGO_RESIDENTE->value => 'medico',
        UserRole::ENFERMERIA->value => 'enfermeria',
    ];

    public function run(): void
    {
        $profiles = [];
        foreach (self::MATRIX as $slug => $def) {
            $profile = AccessProfile::firstOrCreate(
                ['slug' => $slug],
                [
                    'name' => $def['name'],
                    'description' => $def['description'],
                    'is_admin' => $def['is_admin'],
                    'is_system' => true,
                    'active' => true,
                ],
            );
            $profiles[$slug] = $profile;

            // 🔴 Se mide ANTES de tocar nada: el respaldo de Entrenamiento de abajo crea una
            // fila, y si se preguntara después, un perfil recién nacido parecería «ya
            // ajustado por la clínica» y jamás recibiría su matriz.
            $yaTeniaMatriz = $profile->capabilities()->exists();

            // ── ENTRENAMIENTO: la única capacidad que se re-siembra siempre ──────────────
            // Va FUERA del candado de abajo, y es una excepción consciente a la regla «no
            // pisar lo que la clínica ajustó». Motivo: los perfiles de este árbol se
            // sembraron ANTES de que existiera la zona «Entrenamiento», así que si dependiera
            // del bloque siguiente —que se salta cualquier perfil con capacidades— los siete
            // puestos ya sembrados se quedarían sin acceso a su propio manual para siempre, y
            // la única salida sería que un administrador se los diera a mano uno por uno.
            //
            // El precio de la excepción: si alguien quita «Entrenamiento» a un perfil desde
            // la pantalla y después corre los seeders, vuelve. Se acepta a sabiendas — que
            // un puesto se quede sin manual es peor que reactivarle una pantalla de solo
            // lectura sin PHI. `firstOrCreate` mantiene la idempotencia por línea: no
            // duplica filas ni reactiva una que exista puesta en `false`.
            AccessProfileCapability::firstOrCreate(
                ['access_profile_id' => $profile->id, 'view_key' => 'menu.entrenamiento', 'capability' => 'ver'],
                ['enabled' => true],
            );

            // Solo se siembra la matriz si el perfil está en blanco: si la clínica ya lo
            // ajustó desde la pantalla, no se le pisa.
            if ($def['is_admin'] || $yaTeniaMatriz) {
                continue;
            }

            foreach (self::capabilityRows($def) as $key => $caps) {
                foreach ($caps as $cap) {
                    AccessProfileCapability::firstOrCreate(
                        ['access_profile_id' => $profile->id, 'view_key' => $key, 'capability' => $cap],
                        ['enabled' => true],
                    );
                }
            }
        }

        $this->migrateUsers($profiles);
    }

    /** Expande la matriz declarativa a filas (vista, capacidad) reales del registro. */
    public static function capabilityRows(array $def): array
    {
        $rows = [];
        $add = function (string $key, array $caps) use (&$rows) {
            $supported = \App\Support\ViewRegistry::capsFor($key);
            $rows[$key] = array_values(array_unique(array_merge(
                $rows[$key] ?? [],
                array_values(array_intersect($caps, $supported)),
            )));
        };

        foreach ($def['ver'] ?? [] as $key) {
            $add($key, ['ver']);
        }
        foreach ($def['editar'] ?? [] as $key) {
            $add($key, ['ver', 'crear', 'editar']);
        }
        foreach ($def['eliminar'] ?? [] as $key) {
            $add($key, ['ver', 'crear', 'editar', 'eliminar']);
        }

        return $rows;
    }

    /**
     * Migración de los usuarios existentes. Se hace ahora, con datos dummy, porque después
     * de que entren los reales ya no hay ventana: mover permisos con pacientes dentro es
     * otro riesgo.
     */
    private function migrateUsers(array $profiles): void
    {
        User::query()->whereNull('access_profile_id')->orderBy('id')->each(function (User $u) use ($profiles) {
            $slug = DemoUsersSeeder::PERFIL_POR_CORREO[$u->email] ?? self::ROLE_TO_PROFILE[$u->role?->value ?? (int) $u->role] ?? null;
            if ($slug === null || ! isset($profiles[$slug])) {
                return; // sin equivalente: sigue por el camino de rol (legado)
            }
            $u->forceFill(['access_profile_id' => $profiles[$slug]->id])->save();
        });

        // 🔴 Nadie se queda sin llaves de la casa. Si tras la migración no hubiera ni un
        // administrador ACTIVO con perfil, el sistema quedaría sin quién entre a arreglarlo
        // — y la única forma de recuperarlo sería por base de datos.
        $admin = $profiles['admin'] ?? null;
        if (! $admin) {
            return;
        }

        $hayAdmin = User::where('access_profile_id', $admin->id)->where('active', true)->exists();
        if ($hayAdmin) {
            return;
        }

        $candidato = User::where('active', true)->where('role', UserRole::ADMIN->value)->orderBy('id')->first()
            ?? User::where('active', true)->orderBy('id')->first();

        $candidato?->forceFill(['access_profile_id' => $admin->id])->save();
    }
}
