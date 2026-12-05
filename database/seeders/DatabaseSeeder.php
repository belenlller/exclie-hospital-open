<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Payer;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Siembra el demo como CENTRO DE CIRUGÍA de corta estancia, no como RIS.
     *
     * Purga RIS→HIS (decisiones de producto 2026-07-23):
     *  - Sucursal ÚNICA "Unidad Principal".
     *  - SIN modalidades de radiología (TAC/RX/RM/USG); la única modalidad es Cirugía (QX),
     *    que crea SurgicalCatalogSeeder. Sin servicios de imagen ni sus precios.
     *  - SIN equipos de imagen.
     *  - Los usuarios demo son @his.test (DemoUsersSeeder).
     *  - Los folios demo (DemoDataSeeder) se generan sobre los servicios QUIRÚRGICOS, así que
     *    el dashboard/reportes se ven vivos como un centro de cirugía. Por eso el orden importa:
     *    primero usuarios + catálogo quirúrgico, DESPUÉS los datos demo.
     */
    public function run(): void
    {
        // 1. Sucursal única (idempotente: el arranque puede repetirse con la siembra puesta o
        //    quedar a medias).
        Branch::firstOrCreate(
            ['name' => 'Unidad Principal'],
            ['address' => 'Plaza Ejemplo, Av. Ficticia #100, local 1, Col. Centro, C.P. 00000, Ciudad Ejemplo, Estado Ejemplo'],
        );

        // 1.5 Identidad de la empresa (white label: dato, no código). Antes se escribía
        //     aquí, a mano y con el domicilio DEMO — que es exactamente lo que salía
        //     impreso en los membretes. Ahora la siembra `ClinicIdentitySeeder` (identidad
        //     comercial del hospital; la fiscal no se inventa), idempotente línea a línea.
        $this->call(ClinicIdentitySeeder::class);

        // 1.6 Los módulos quirófano / expediente Qx / inventario avanzado ya los enciende UNA vez
        //     la migración `2026_06_23_170000_enable_surgical_inventory_flags`. Aquí no se
        //     vuelven a prender: este seeder corre en cada arranque (SEED_FULL) y una bandera
        //     apagada a mano en Configuración volvería a encenderse sola (regla de PersonalModuleTest).

        // 2. Convenios / dependencias (genéricos).
        Payer::firstOrCreate(['name' => 'Público en General']);
        Payer::firstOrCreate(['name' => 'IMSS']);
        Payer::firstOrCreate(['name' => 'ISSSTE']);
        Payer::firstOrCreate(['name' => 'Pensiones']);

        // 3. Catálogo de modelos de IA con tarifas + paquetes de recarga (idempotentes)
        //    + monedero DEMO con saldo holgado (si no, el dictado/Residente responden 402).
        $this->call(AiModelsSeeder::class);
        $this->call(AiRechargePackagesSeeder::class);
        $this->call(AiWalletDemoSeeder::class);

        // 4. Usuarios de prueba por rol (@his.test): admin, médico, recepción, caja, técnico,
        //    capturista. DemoDataSeeder los usa como cobradores/médico → van ANTES.
        $this->call(DemoUsersSeeder::class);

        // 4.5 Plantillas por rol de las pestañas del folio (anti-saturación 2026-08-07):
        //     cada rol ve solo sus pestañas; solo el admin ve todo. Versionado: no pisa
        //     ajustes posteriores hechos en Configuración → Usuarios y permisos.
        $this->call(RoleTabTemplatesSeeder::class);

        // 5. Catálogo quirúrgico: modalidad Cirugía (QX) + servicios demo con tarifario y BOM.
        //    Es la ÚNICA modalidad del demo.
        $this->call(SurgicalCatalogSeeder::class);

        // 5.5 Árbol canónico de categorías/subcategorías de producto (ESTRUCTURA, no
        //     datos: aquí no se siembra ni un producto). Va ANTES de cualquier
        //     seeder de insumos para que haya dónde clasificarlos. Idempotente
        //     por slug: nunca pisa un renombre hecho por la unidad.
        $this->call(ProductCategorySeeder::class);

        // 6. Almacenes por sucursal (General + CEYE) y camas/carro rojo/CIE inicial.
        $this->call(WarehouseSeeder::class);
        $this->call(WardSeeder::class);

        // 7. Datos demo ricos (pacientes/estudios/cobros) sobre los servicios quirúrgicos.
        //    SOLO con BD virgen: DemoDataSeeder no es idempotente y un reinicio del
        //    contenedor con la siembra puesta duplicaría los folios (ya pasó en otra instalación).
        if (\App\Models\Study::count() === 0) {
            $this->call(DemoDataSeeder::class);
        }

        // 8. Catálogo CIE-10 + CIE-11 completo (medical_catalogs, bulk insert).
        //    En Cloud Run se DIFIERE (SEED_DEFER_HEAVY): el entrypoint lo corre en
        //    segundo plano para no agotar la ventana del startup probe.
        if (! env('SEED_DEFER_HEAVY')) {
            $this->call(MedicalCatalogsSeeder::class);
        }

        // 9. Procedimiento quirúrgico DEMO con todos los documentos clínicos llenos
        //    (para ver los impresos con membrete). Sin PHI, idempotente.
        $this->call(DemoSurgicalDocsSeeder::class);

        // Demo de las mejoras de corta estancia (implantes trazados, PADSS/Caprini, seguimiento, CRM, COFEPRIS).
        $this->call(DemoShortStaySeeder::class);

        // 10. Personal (art. 132 LFT): catálogo de incidencias y plantillas de horario.
        //     NO enciende `personal_enabled` ni siembra empleados/PINes — ver el
        //     docblock del seeder: el kiosco `/checador` es público, así que la bandera
        //     se prende A MANO desde Configuración.
        $this->call(PersonalCatalogSeeder::class);
        // Plantilla DEMO del hospital (empleados ficticios con PIN, horarios con guardia
        // nocturna y checadas de la última semana). Tampoco enciende la bandera.
        $this->call(HospitalPersonalDemoSeeder::class);

        // 11. Tipos de terapia de rehabilitación (SPEC §3). ESTRUCTURA, no datos.
        $this->call(TherapyTypeSeeder::class);

        // 12. Áreas de BITÁCORA (SPEC §3), PROVISIONALES: se corrigen desde la pantalla.
        $this->call(LogAreaSeeder::class);

        // 13. Médicos credencializados DEMO: cédulas marcadas `FICTICIA-` y SIN datos
        //     bancarios ni fiscales.
        $this->call(DoctorCredentialingDemoSeeder::class);

        // Departamentos del hospital real (B1–B7: UCI/sillones, Med. Nuclear, Lab,
        // Hemodiálisis, Quimio, Farmacia, Urgencias, y patología demo con fotos).
        $this->call(HospitalDepartmentsSeeder::class);
        // LIS (B2): analitos + rangos de referencia + orden demo con banderas.
        $this->call(HospitalLabCatalogSeeder::class);
        // Urgencias (B8) y Banco de Sangre (B9): tableros con casos demo del día.
        $this->call(HospitalEmergencyDemoSeeder::class);
        $this->call(HospitalBloodBankSeeder::class);
        // Dietas (porte del EMR): catálogo hospitalario + órdenes demo por cama.
        $this->call(HospitalDietSeeder::class);
        // Consulta Externa: modalidad CON + consultorios/tipos + citas demo del día.
        $this->call(HospitalOutpatientSeeder::class);
        // Interconsultas: bandeja demo (urgente pendiente, en atención, respondida con nota).
        $this->call(HospitalInterconsultSeeder::class);

        // 14. PERFILES DE ACCESO («roles → perfiles», HIS base 2026-08-28). Va AL FINAL a
        //     propósito: siembra los puestos y después migra a TODOS los usuarios que ya
        //     existan a su perfil equivalente. Si corriera antes, los usuarios sembrados
        //     después se quedarían sin perfil.
        $this->call(AccessProfileSeeder::class);

        // 15. e.firma en MODO DEMOSTRACIÓN: certificado ficticio del médico demo y documentos firmados de ejemplo
        //     (folio + QR a /v/{token}) de las pacientes insignia. Nunca con datos reales; idempotente y no fatal.
        $this->call(SignedDocumentsDemoSeeder::class);

        // Demo: las pacientes insignia siempre con cita de HOY (también lo dispara la tarea
        // programada /tasks/refresh-demo; esto cubre cada arranque).
        DemoSurgicalDocsSeeder::refreshDemoDates();
    }
}
