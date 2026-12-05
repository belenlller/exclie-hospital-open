<?php

namespace App\Providers;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Custodia de la e.firma: Cloud KMS en PROD, KEK local en dev/tests (config/signing.php).
        $this->app->bind(
            \App\Domain\Signing\Contracts\KeyCustodian::class,
            // En modo demostración no se exige KMS: custodia local (la llave demo no tiene valor legal).
            fn () => config('signing.custodian') === 'kms' && ! \App\Domain\Signing\Services\SigningDemo::active()
                ? new \App\Domain\Signing\Services\KmsKeyCustodian
                : new \App\Domain\Signing\Services\LocalKeyCustodian,
        );
    }

    public function boot(): void
    {
        if (config('app.env') === 'production' || str_starts_with(config('app.url'), 'https://')) {
            \Illuminate\Support\Facades\URL::forceScheme('https');
        }

        $this->defineGates();

        // Cerrar sesión cierra la ventana de firma de la e.firma.
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Logout::class, function ($event) {
            if ($event->user instanceof User) {
                // rescue: el cierre de sesión nunca debe fallar por la bitácora de firma.
                rescue(fn () => app(\App\Domain\Signing\Services\UnlockVault::class)->lock($event->user, 'logout'));
            }
        });

        // Correo que dispara una cuenta de DEMOSTRACIÓN: solo sale a destinos permitidos
        // (revisión de seguridad 2026-11-23, A3; ver App\Support\DemoOutbound).
        \Illuminate\Support\Facades\Event::listen(
            \Illuminate\Mail\Events\MessageSending::class,
            [\App\Support\DemoOutbound::class, 'contenerCorreo'],
        );

        // Policies por modelo (autorización a nivel de OBJETO — cierre IDOR).
        // Explícitas aunque la convención de Laravel las auto-descubriría.
        Gate::policy(\App\Models\Patient::class, \App\Policies\PatientPolicy::class);
        Gate::policy(\App\Models\Study::class, \App\Policies\StudyPolicy::class);
    }

    /**
     * Autorización (C-2). El PIN NO autoriza nada — solo identifica al cobrador.
     * Estos Gates se usan en rutas (middleware `can:`), en controladores (`Gate::authorize`)
     * y se exponen a la UI vía HandleInertiaRequests.
     *
     * 🔴 CAMBIO DE FUENTE DE VERDAD (2026-08-28, decisión de producto «borrón y cuenta nueva»):
     * quien tiene PERFIL DE ACCESO se resuelve por su perfil (ProfileGates); quien todavía no
     * lo tiene, por su rol del enum, tal como estaba. Las listas de roles de abajo dejan de
     * ser la ley y pasan a ser la LÍNEA BASE del camino de compatibilidad — se leen como
     * documentación de por qué cada perfil sembrado quedó como quedó.
     */
    private function defineGates(): void
    {
        // Helper: ¿el rol del usuario está en la lista permitida?
        $isAny = fn (User $u, array $roles) => in_array($u->role, $roles, true);

        // Registrador de gates con las DOS fuentes. Deliberadamente uno solo: si cada gate
        // decidiera por su cuenta cuándo mirar el perfil, el día que se agregue el gate 39
        // alguien se va a olvidar, y un permiso olvidado es un permiso abierto.
        $define = function (string $name, callable $legacy): void {
            Gate::define($name, function (User $u) use ($name, $legacy) {
                if (\App\Support\ProfileGates::applies($u)) {
                    return \App\Support\ProfileGates::allows($u, $name);
                }

                return $legacy($u);
            });
        };

        // Admin total. Con perfil: la bandera `is_admin`. Sin perfil: el rol 1 de siempre.
        $define('es-admin', fn (User $u) => $u->role === UserRole::ADMIN);

        // --- Grupos de roles (matriz de permisos, decisión de producto, 2026-06-18) ---
        $admins = [UserRole::ADMIN, UserRole::ADMINISTRATIVO];
        $medicos = [UserRole::MEDICO, UserRole::DOCTOR_EXTERNO];
        // Capturista = perfil de apoyo de captura inicial: ve TODAS las pantallas del admin
        // pero en modo "solo agregar" (no edita ni elimina — se refuerza con los gates `editar`/`eliminar`).
        $cap = UserRole::CAPTURISTA;
        // Personal operativo de recepción: Recepción + Técnico (el técnico hace además "lo de recepción").
        $recepcion = [UserRole::RECEPCION, UserRole::TECNICO];
        // Hospital Escuela: roles docentes de radiología (maestro firma/califica, residente practica).
        $maestro = UserRole::RADIOLOGO_MAESTRO;
        $residente = UserRole::RADIOLOGO_RESIDENTE;
        $docentes = [$maestro, $residente];
        // Roles clínicos del quirófano (cirugía ambulatoria): cirujano, anestesiólogo, enfermería.
        $quirurgicos = UserRole::quirurgicos();

        // Gestión administrativa "completa" → solo Admin (Administrativo se limitó a sus 9 pantallas).
        $define('ver-reportes', fn (User $u) => $isAny($u, [UserRole::ADMIN, $cap]));
        $define('gestionar-marketing', fn (User $u) => $isAny($u, [UserRole::ADMIN, $cap]));
        $define('gestionar-legales', fn (User $u) => $isAny($u, [UserRole::ADMIN, $cap]));
        // Config de facturación (emisores/CSD, motivos de descuento) → Admin (+ capturista solo-agregar).
        $define('gestionar-facturacion', fn (User $u) => $isAny($u, [UserRole::ADMIN, $cap]));
        // DICOM / Worklist (infraestructura) → Admin (+ capturista). NO Administrativo.
        $define('gestionar-dicom', fn (User $u) => $isAny($u, [UserRole::ADMIN, $cap]));
        // Panel de Créditos IA → Admin (+ capturista, solo lectura; las recargas siguen admin-only).
        $define('ver-creditos', fn (User $u) => $isAny($u, [UserRole::ADMIN, $cap]));

        // REPORTE SEMANAL DE TERAPIAS (SPEC §3) — «lo ven admin, médico y enfermeras»
        // (decisión de producto, 2026-08-28). Es un gate APARTE de `ver-reportes` a propósito:
        // `ver-reportes` abre la sábana, el corte, rentabilidad y facturación, o sea el DINERO
        // de la casa. Un médico y una enfermera no entran ahí — y el documento de la clínica es
        // explícito en que lo administrativo no es suyo. Este gate abre UN reporte, no el módulo:
        // quien entra por aquí y no tiene `ver-reportes` solo alcanza el tipo `terapias`
        // (`ReportController::therapies()`), nunca los otros diez.
        // Literal a la decisión: admin + médicos + enfermería. NO se agregan cirujano ni
        // anestesiólogo «porque también son clínicos» — eso ya sería reinterpretar, y en un
        // gate de acceso lo caro es abrir de más, no de menos.
        $define('ver-reporte-terapias', fn (User $u) => $isAny($u, [
            UserRole::ADMIN, ...$medicos, UserRole::ENFERMERIA,
        ]));

        // BITÁCORAS POR ÁREA (SPEC §3). Quién ABRE la pantalla: administración + el personal
        // que efectivamente lleva bitácoras — enfermería y quirófano — más el TÉCNICO, que es
        // el rol existente más cercano a biomédica (la spec pide justamente bitácoras de
        // biomédica). El capturista entra por su perfil "solo-agregar" habitual.
        //
        // OJO: este gate solo abre la PANTALLA. Quién puede ESCRIBIR en cada área es otra
        // cosa y no se decide aquí: se decide por ámbito (`log_area_user`) y por la capacidad
        // `scope.bitacoras_todas` de la jefa. Un rol que ve la pantalla y no tiene ámbito
        // asignado lee el histórico y no escribe en ninguna parte, que es lo correcto.
        //
        // Los MÉDICOS entran desde el 2026-08-29: la decisión de producto es que la firma final
        // de la bitácora es de médico y jefa de enfermería, y no se puede firmar lo que no se
        // puede abrir. Entran a LEER y a FIRMAR, no a capturar: quien lleva la bitácora del
        // turno sigue siendo enfermería, y capturar exige además ámbito en el área.
        $define('ver-bitacoras', fn (User $u) => $isAny($u, [
            ...$admins, ...$quirurgicos, ...$medicos, UserRole::DOCTOR, UserRole::TECNICO, $cap,
        ]));

        // Línea base de «subir bitácoras de TODAS las áreas» (la Jefa de enfermería, §2).
        // Nace SOLO en administración a propósito: la jefa es UNA persona concreta, no un
        // rol, así que su permiso se otorga desde el editor de permisos por usuario
        // (UserViewOverride sobre `scope.bitacoras_todas`) — que es exactamente el mecanismo
        // que la spec pide en §2 para no estrenar seis roles nuevos en el enum.
        $define('bitacoras-todas-areas', fn (User $u) => $isAny($u, $admins));

        // FIRMA DIGITAL DE BITÁCORAS, parte MÉDICA (decisión de producto 2026-08-29). La línea
        // base por rol es el personal que firma expediente en esta casa: médico, médico
        // externo, cirujano y anestesiólogo — los mismos que `ROLE_TO_PROFILE` manda al perfil
        // «medico». No se incluye a enfermería: su mitad de la firma es la de la JEFATURA y se
        // responde con `bitacoras-todas-areas`, que es un permiso distinto y de otra persona.
        // Quien tiene perfil no pasa por aquí: lo decide su matriz (`firma.bitacoras_medico`).
        $define('firmar-bitacora-medico', fn (User $u) => $isAny($u, [
            ...$admins, ...$medicos, UserRole::DOCTOR, UserRole::CIRUJANO, UserRole::ANESTESIOLOGO,
        ]));

        // Pantallas que comparten Admin + Administrativo (+ capturista solo-agregar).
        $define('gestionar-catalogos', fn (User $u) => $isAny($u, [...$admins, $cap]));

        // CONVENIOS — gate propio y de SOLO LECTURA. La SPEC §2 dice que Admisión
        // «visualiza convenios», pero los convenios viven dentro de Catálogos y su gate,
        // `gestionar-catalogos`, es el MISMO para ver y para editar: dárselo le abriría
        // precios, servicios y todo lo demás con permiso de escritura. Se prefirió dejar el
        // hueco a la vista antes que conceder de más, y ahora se cierra bien: una pantalla
        // que sólo lista, con su propia llave.
        $define('ver-convenios', fn (User $u) => $isAny($u, [...$admins, $cap, UserRole::RECEPCION]));
        $define('ver-finanzas', fn (User $u) => $isAny($u, [...$admins, $cap]));
        $define('gestionar-inventario', fn (User $u) => $isAny($u, [...$admins, $cap]));

        // PROVEEDORES (SPEC §3). Dos gates, porque el documento pide dos cosas distintas:
        //  · VER: la matriz da proveedores a Admisión y a la Enfermera quirúrgica, y ninguna
        //    de las dos entra al almacén. Por eso no basta `gestionar-inventario`: con ese
        //    gate, «ver proveedores» les abriría existencias, costos y órdenes de compra.
        $define('ver-proveedores', fn (User $u) => $isAny($u, [
            ...$admins, ...$quirurgicos, $cap,
        ]));
        //  · GESTIONAR: quien da de alta, corrige y —sobre todo— captura o consulta los
        //    DATOS BANCARIOS. Se queda en la misma población que el almacén/administración.
        //    El corte fino por puesto no se hace aquí sino con las plantillas de capacidades
        //    (`menu.proveedores|editar`), que es lo que la spec §5.3 pide para no estrenar
        //    roles nuevos en el enum. Enfermería mira; no toca una CLABE.
        $define('gestionar-proveedores', fn (User $u) => $isAny($u, [...$admins, $cap]));

        // Cobro / POS: admin/administrativo + recepción/técnico + capturista.
        $define('cobrar', fn (User $u) => $isAny($u, [...$admins, ...$recepcion, $cap]));
        // Corte de caja: quien cobra ve SU corte. (Decisión del cliente: recepción también
        // puede ver el de otros + el corte maestro — más apertura de la recomendada, pero pedida.)
        $define('ver-corte', fn (User $u) => $isAny($u, [...$admins, ...$recepcion, $cap]));
        $define('ver-corte-todos', fn (User $u) => $isAny($u, [...$admins, ...$recepcion, $cap]));
        // Facturación CFDI: admin/administrativo + recepción/técnico + capturista.
        $define('facturar', fn (User $u) => $isAny($u, [...$admins, ...$recepcion, $cap]));

        // Interpretaciones: escribir y aprobar → médicos (radiólogo / externo) + admin (superusuario).
        // Nota NOM-004: en producción el aprobador/firmante real debe ser el médico; el admin se incluye
        // como superusuario operativo (consistente con escribir-nota-clinica). El sello de autoría queda
        // registrado con el usuario que aprueba.
        // Escribir → médicos + admin + docentes (maestro y residente; el residente solo genera
        // borradores/práctica, no firma — la firma se controla con aprobar-interpretacion).
        $define('escribir-interpretacion', fn (User $u) => $isAny($u, [UserRole::ADMIN, ...$medicos, ...$docentes]));
        // Aprobar/firmar → médicos + admin + maestro (NO el residente: practica pero no firma oficial).
        $define('aprobar-interpretacion', fn (User $u) => $isAny($u, [UserRole::ADMIN, ...$medicos, $maestro]));
        // Notas clínicas del expediente (NOM-004): médicos + admin + personal quirúrgico (cirujano/anestesiólogo).
        $define('escribir-nota-clinica', fn (User $u) => $isAny($u, [UserRole::ADMIN, ...$medicos, UserRole::CIRUJANO, UserRole::ANESTESIOLOGO]));
        // Apoyo radiológico: adjuntar DICOM, dictado y apoyo IA (MedGemma). Personal de radiología + docentes.
        $define('apoyo-radiologia', fn (User $u) => $isAny($u, [...$admins, ...$medicos, UserRole::TECNICO, ...$docentes]));

        // --- Hospital Escuela / docencia ---
        // Gestión docente: programa Residentes Aplicados, calificar, tablero del maestro. Maestro + admin.
        $define('gestionar-docencia', fn (User $u) => $isAny($u, [UserRole::ADMIN, $maestro]));
        // Ver TODOS los estudios sin el filtro "solo los míos asignados". Por defecto un médico/residente
        // solo ve los procedimientos donde es el radiólogo asignado; admin + docentes ven todo (práctica).
        $define('ver-todos-estudios', fn (User $u) => $isAny($u, [...$admins, ...$docentes]));

        // Acceso por PANTALLA (matriz 2026-06-18). Médico (radiólogo) → SOLO Procedimientos.
        $define('ver-agenda', fn (User $u) => $isAny($u, [...$admins, ...$recepcion, $cap]));
        // AgendaQX (agenda de quirófanos): además de recepción/admin, los MÉDICOS (cirujanos)
        // que programan/consultan sus cirugías. Gateada también por el feature flag quirofano.
        $define('ver-agenda-qx', fn (User $u) => $isAny($u, [...$admins, ...$recepcion, ...$medicos, ...$quirurgicos, $cap]));
        $define('ver-worklist', fn (User $u) => $isAny($u, [...$admins, ...$recepcion, ...$quirurgicos, $cap]));
        $define('ver-pacientes', fn (User $u) => $isAny($u, [...$admins, ...$recepcion, ...$quirurgicos, $cap]));
        $define('ver-interpretaciones', fn (User $u) => $isAny($u, [...$admins, ...$medicos, UserRole::TECNICO, $cap, UserRole::DEPENDENCIA, ...$docentes, ...$quirurgicos]));

        // --- Acciones transversales (solo-agregar del capturista + candado de borrado) ---
        // Editar (PUT/PATCH de datos): todos MENOS capturista y dependencia (que solo ven/agregan).
        $define('editar', fn (User $u) => ! $isAny($u, [$cap, UserRole::DEPENDENCIA]));
        // Eliminar registros: SOLO Admin + Administrativo. (Los datos clínicos núcleo —paciente,
        // estudio/procedimiento, interpretación— no tienen ruta de borrado: nadie los elimina.)
        $define('eliminar', fn (User $u) => $isAny($u, $admins));

        // Ver datos de otra sucursal (consolidado): solo Admin. Los demás quedan a su branch_id.
        $define('ver-todas-sucursales', fn (User $u) => $u->role === UserRole::ADMIN);

        // Cancelar un estudio (con motivo): personal administrativo/operativo — NO los médicos
        // (decisión de producto: se enteran los administradores). Admin + Administrativo + Recepción + Técnico.
        $define('cancelar-estudio', fn (User $u) => $isAny($u, [...$admins, ...$recepcion]));

        // Entregar resultados (pestaña de entrega en /main): mismo personal de recepción + admin.
        $define('entregar-resultados', fn (User $u) => $isAny($u, [...$admins, ...$recepcion, $cap]));

        // PERSONAL (art. 132 LFT): expediente laboral, asistencia y horas.
        // SOLO administración. Detrás hay NSS, CURP e incapacidades — datos personales
        // de compañeros de trabajo que no tienen por qué abrirse a recepción ni al
        // cuerpo médico. El capturista tampoco entra: su perfil "solo-agregar" existe
        // para captura clínica, no para lo laboral.
        $define('gestionar-personal', fn (User $u) => $isAny($u, $admins));

        // --- MÉDICOS CREDENCIALIZADOS (§3 de la spec de la clínica) ---
        // La matriz del documento reparte este apartado en TRES niveles distintos, y por eso
        // son tres gates y no uno: quien consulta a qué médico llamar no es quien lo da de
        // alta, y ninguno de los dos tiene por qué ver a qué cuenta se le paga.
        //
        // 1) VER la lista y la ficha profesional. El documento se la da a admisión, a
        //    enfermería (recuperación/hospitalaria) y a la enfermera quirúrgica —
        //    «visualiza: datos de médicos»— porque es a quien llaman cuando algo pasa.
        $define('ver-medicos', fn (User $u) => $isAny($u, [...$admins, ...$recepcion, ...$medicos, ...$quirurgicos, $cap]));
        // 2) DAR DE ALTA / EDITAR. El documento lo deja en administrador («edita: médicos
        //    credencializados») y en admisión («edita: datos de médicos»). Enfermería NO:
        //    ahí solo dice «visualiza». Sin este gate, el baseline de `editar` —que es
        //    "todos menos capturista y dependencia"— le habría abierto la edición.
        //    El capturista entra por su perfil "solo-agregar" de siempre: puede capturar la
        //    ficha de un médico nuevo, pero `editar`/`eliminar` no lo alcanzan y lo bancario
        //    tampoco (gate de abajo). Es la misma regla que ya rige catálogos y pacientes.
        $define('gestionar-medicos', fn (User $u) => $isAny($u, [...$admins, ...$recepcion, $cap]));
        // 3) 🔴 DATOS BANCARIOS Y FISCALES del médico. Solo administración. Son datos
        //    personales de un tercero (CLABE, RFC, domicilio fiscal) y su único uso legítimo
        //    es pagarle: nadie más los necesita para trabajar. Se refuerza además con la
        //    vista `medicos.bancarios`, marcada como sensible para que una plantilla de rol
        //    pueda quitarlos pero nunca concederlos a quien el gate no alcanza.
        $define('ver-datos-bancarios-medicos', fn (User $u) => $isAny($u, $admins));

        // ── Módulos hospitalarios propios de esta instalación ──────────────
        // LIS (B2): captura de resultados de analito — químico/técnico de laboratorio;
        // lo cubren admin + técnico (mismo criterio que el LIS de la familia).
        $define('capturar-resultado', fn (User $u) => $isAny($u, [...$admins, UserRole::TECNICO, $cap]));

        // URGENCIAS (B8): tablero de triage — recepción registra llegadas, médicos
        // atienden; BANCO DE SANGRE (B9): inventario y solicitudes de transfusión.
        $define('ver-urgencias', fn (User $u) => $isAny($u, [...$admins, ...$recepcion, ...$medicos, $cap]));
        $define('gestionar-banco-sangre', fn (User $u) => $isAny($u, [...$admins, ...$medicos, UserRole::TECNICO, $cap]));

        // DIETAS (porte del EMR): órdenes de dieta por episodio + censo de dietas.
        // Médicos/cirujanos INDICAN (la orden exige además escribir-nota-clinica en la ruta);
        // enfermería y técnico OPERAN (censo, suspender/reanudar, imprimir cocina).
        $define('gestionar-dietas', fn (User $u) => $isAny($u, [...$admins, ...$medicos, UserRole::CIRUJANO, UserRole::ENFERMERIA, UserRole::TECNICO, $cap]));

        // CONSULTA EXTERNA: recepción agenda/registra llegadas, médicos atienden.
        $define('gestionar-consulta-externa', fn (User $u) => $isAny($u, [...$admins, ...$recepcion, ...$medicos, $cap]));

        // INTERCONSULTAS: médicos (tratantes y quirúrgicos) solicitan y responden;
        // la respuesta sella nota NOM-004, por eso NO entra recepción/técnico.
        $define('gestionar-interconsultas', fn (User $u) => $isAny($u, [...$admins, ...$medicos, UserRole::CIRUJANO, UserRole::ANESTESIOLOGO, $cap]));
    }
}
