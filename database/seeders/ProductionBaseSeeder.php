<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Patient;
use App\Models\Payer;
use Illuminate\Database\Seeder;

class ProductionBaseSeeder extends Seeder
{
    /**
     * Semilla BASE de PRODUCCIÓN (base persistente) — datos mínimos, SIN demo.
     *
     * Objetivo (decisión de producto, 2026-07-24): dejar de usar datos demo. La BD persiste, así
     * que esta semilla es IDEMPOTENTE (firstOrCreate / updateOrCreate en todo): segura de
     * re-ejecutar en cada arranque sin borrar ni duplicar lo que capture el hospital.
     *
     * Estado objetivo:
     *  - Sucursal única "Unidad Principal" + identidad de empresa (white label, datos de
     *    demostración que cada instalación sustituye en Configuración).
     *  - SÓLO la dependencia "Público en General" (sin IMSS/ISSSTE/Pensiones).
     *  - Catálogo quirúrgico + usuarios de login (@his.test) + infra base (almacenes, camas,
     *    IA, facturación).
     *  - UN paciente de prueba. NADA de folios/estudios/leads/implantes demo.
     *  - Ningún catálogo de insumos, precios, proveedores ni directorio médico: son datos de
     *    cada clínica y se capturan en sus pantallas.
     *
     * NO llama a: DemoDataSeeder, DemoSurgicalDocsSeeder, DemoShortStaySeeder, DemoFillSeeder.
     * El catálogo CIE-10/11 (pesado) lo siembra el entrypoint en segundo plano.
     */
    public function run(): void
    {
        // 1. Sucursal única.
        Branch::firstOrCreate(
            ['name' => 'Unidad Principal'],
            ['address' => 'Plaza Ejemplo, Av. Ficticia #100, local 1, Col. Centro, C.P. 00000, Ciudad Ejemplo, Estado Ejemplo'],
        );

        // 1.5 Identidad de la empresa: comercial (membretes, `Setting::company_*`) como dato.
        //     Idempotente línea a línea: corre en cada arranque y NUNCA pisa lo que el hospital
        //     corrigió a mano en Configuración (antes aquí había `Setting::set` que sí pisaba).
        $this->call(ClinicIdentitySeeder::class);

        // 2. Dependencias: SOLO Público en General.
        // `category` clasifica al PACIENTE (particular / convenio / aseguradora) y sale
        // impresa en la nota quirúrgica como «Tipo de paciente». La columna nace con default
        // 'convenio' y la migración que la creó sólo corrigió el «Público en General» que ya
        // existía entonces; aquí el pagador se crea DESPUÉS, así que nacía como convenio y la
        // nota quirúrgica de una paciente particular decía «Convenio».
        $publico = Payer::firstOrCreate(['name' => 'Público en General'], ['category' => 'particular']);
        if ($publico->category !== 'particular') {
            $publico->update(['category' => 'particular']);
        }

        // 3. Catálogos idempotentes de infraestructura (mismos seeders que ya usa SEED_CATALOGS,
        //    todos firstOrCreate/updateOrCreate).
        $this->call(AiModelsSeeder::class);
        $this->call(AiRechargePackagesSeeder::class);
        $this->call(DemoUsersSeeder::class);       // usuarios de login por rol (@his.test)
        $this->call(RoleTabTemplatesSeeder::class); // pestañas del folio por rol (solo admin ve todo)
        $this->call(SurgicalCatalogSeeder::class); // modalidad Cirugía + servicios quirúrgicos
        $this->call(WarehouseSeeder::class);       // almacenes por sucursal
        $this->call(WardSeeder::class);            // camas / carro rojo
        $this->call(BillingCatalogSeeder::class);  // catálogo de facturación
        // Personal (art. 132 LFT): SOLO catálogo de incidencias + plantillas de horario.
        // Filas inertes mientras `personal_enabled` esté apagada — y este seeder NO la
        // enciende: corre en cada arranque del contenedor, así que prenderla aquí sería
        // volver a abrir el kiosco público cada vez que se reinicia el servicio.
        $this->call(PersonalCatalogSeeder::class);

        // 3.1 Catálogos que el recorrido del manual (01-sep-2026) encontró VACÍOS en producción:
        //     ambos seeders existían y estaban probados, pero sólo colgaban de `DatabaseSeeder`,
        //     que en producción NUNCA corre (es la rama `SEED_DEMO` → `migrate:fresh`, prohibida
        //     aquí). Como Cloud Run no da shell al contenedor, un seeder que no cuelga del
        //     arranque es un seeder que no existe. Los dos son idempotentes por línea
        //     (`firstOrCreate` por slug / por nombre): re-correrlos en cada arranque no pisa
        //     ningún renombre hecho por la clínica.
        $this->call(ProductCategorySeeder::class); // categorías/subcategorías + fracción COFEPRIS
        $this->call(TherapyTypeSeeder::class);     // tipos de terapia de rehabilitación

        // 3.2 PERFILES DE ACCESO — el mismo defecto, y el más caro de los tres: sin esto,
        //     el refactor «roles → perfiles» completo estaba inerte en la clínica. La
        //     pantalla mostraba «Hay 6 persona(s) sin perfil» y el selector vacío, así que
        //     todo el mundo seguía operando con los permisos del rol viejo.
        //     Va DESPUÉS de `DemoUsersSeeder` a propósito: su `migrateUsers()` asigna el
        //     perfil a cada usuario a partir del rol anterior, y para eso los usuarios
        //     tienen que existir ya. Idempotente por línea, y con su propio candado: no
        //     pisa la matriz de un perfil que la clínica haya ajustado desde la pantalla.
        $this->call(AccessProfileSeeder::class);

        // 3.3 Áreas de bitácora (especificación de la clínica, §3) y motivos de descuento del POS. La pantalla
        //     de Bitácoras prometía en su propio aviso unas «áreas PROVISIONALES» que el sistema
        //     supone «para que la pantalla no naciera vacía», y debajo decía «Todavía no hay
        //     áreas capturadas»: el seeder que las pone tampoco colgaba del arranque.
        $this->call(LogAreaSeeder::class);
        $this->call(DiscountReasonSeeder::class);

        // 3.4–3.6: catálogo de insumos, relación de costos, catálogo de cirugías, proveedores,
        //     inventario inicial y directorio médico son DATOS de cada instalación: no se siembran
        //     aquí ni viajan en el repositorio. Cada hospital los captura en sus pantallas o los
        //     carga con sus propios seeders.

        // 3.7 F2 · MODO DE COBRO: los servicios con plantilla de cargos hospitalarios (la
        //     siembra el catálogo de F1, arriba) pasan a CUENTA DESGLOSADA. Va al FINAL para que
        //     ya existan las plantillas; no toca servicios cuyo modo cambió una persona.
        //     Blindado igual que los anteriores.
        try {
            $this->call(BillingModeSeeder::class);
        } catch (\Throwable $e) {
            report($e);
            $this->command?->error('BillingModeSeeder falló (continúo): '.$e->getMessage());
        }

        // 3.8 Charolas de EJEMPLO (19-oct): una sola vez, provisionales; usa insumos ya sembrados.
        try {
            $this->call(SurgicalTrayExampleSeeder::class);
        } catch (\Throwable $e) {
            report($e);
            $this->command?->error('SurgicalTrayExampleSeeder falló (continúo): '.$e->getMessage());
        }

        // ── Seeders que NO se cablean aquí, y por qué (para que nadie los agregue «por
        //    completitud» en el futuro):
        //  · BillingEmisorSeeder ...... el emisor ya lo siembra `ClinicIdentitySeeder`, que es la
        //                               fuente única de identidad. Cablearlo crearía la SEGUNDA
        //                               fuente que este paquete vino justamente a eliminar.
        //  · AchievementsSeeder ....... catálogo del Hospital Escuela (residentes), fuera del
        //                               alcance de una clínica quirúrgica mientras no se use ese módulo.

        // 4. UN paciente de prueba (idempotente por nombre).
        Patient::firstOrCreate(
            ['first_name' => 'Paciente', 'paternal_last_name' => 'Prueba', 'maternal_last_name' => 'Uno'],
            [
                'gender' => 'F',
                'birth_date' => '1990-01-01',
                'state' => 'Chihuahua',
                'municipality' => 'Chihuahua',
                'phone_primary' => '5550000000',
                'civil_status' => 'Soltera',
            ],
        );
    }
}
