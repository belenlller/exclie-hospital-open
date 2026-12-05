<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MÉDICOS CREDENCIALIZADOS (§3 de la spec de la clínica).
 *
 * `doctors` nació como un catálogo de "médico que envía" (nombre, cédula, firma): servía para
 * imprimir un estudio, no para credencializar. Lo que la clínica pide es el expediente del
 * médico — con qué título ejerce, en qué consejo está certificado y hasta cuándo, a qué cuenta
 * se le pagan sus honorarios y con qué RFC factura. Eso hoy vive en una carpeta física y en el
 * WhatsApp de administración.
 *
 * Se AMPLÍA la tabla existente en vez de crear una nueva: `studies.doctor_id` ya apunta aquí y
 * partir el médico en dos tablas dejaría el catálogo y el expediente contradiciéndose.
 *
 * `doctor_type` (especialista | general | anestesiologo) es la clasificación que pide el
 * documento. Texto y no enum: la siguiente clínica traerá "residente" o "médico interno" y un
 * enum obliga a migrar. Default `especialista` porque los médicos ya cargados en la clínica lo
 * son; el anestesiólogo se reclasifica a mano (son pocos y se sabe quiénes).
 *
 * 🔴 Los campos bancarios y fiscales son datos personales sensibles de terceros: van al mismo
 * régimen que la PHI. El modelo los declara `$hidden` para que ninguna de las pantallas que ya
 * serializan `Doctor` completo (WorklistController los manda a la lista de trabajo) los filtre,
 * y su lectura exige la vista `medicos.bancarios`. No se siembran inventados en demo.
 */
return new class extends Migration
{
    /** Columnas nuevas: nombre => callback que la agrega. Guardadas por `hasColumn`. */
    private function columnas(): array
    {
        return [
            // ── Clasificación (las 3 opciones del documento) ──────────────────
            'doctor_type' => fn (Blueprint $t) => $t->string('doctor_type', 20)->default('especialista'),

            // ── Información general ───────────────────────────────────────────
            'email' => fn (Blueprint $t) => $t->string('email')->nullable(),
            'phone' => fn (Blueprint $t) => $t->string('phone', 40)->nullable(),
            'birth_date' => fn (Blueprint $t) => $t->date('birth_date')->nullable(),
            'address' => fn (Blueprint $t) => $t->text('address')->nullable(),
            'notes' => fn (Blueprint $t) => $t->text('notes')->nullable(),

            // ── Datos profesionales ───────────────────────────────────────────
            // `professional_id` (cédula) y `specialty` ya existen desde 2026_06_03.
            'specialty_license' => fn (Blueprint $t) => $t->string('specialty_license', 50)->nullable(),
            'university' => fn (Blueprint $t) => $t->string('university')->nullable(),
            'council' => fn (Blueprint $t) => $t->string('council')->nullable(),
            // Una certificación de consejo VENCIDA es exactamente el hallazgo que una revisión
            // levanta primero; sin fecha, el sistema no puede avisar.
            'council_expires_on' => fn (Blueprint $t) => $t->date('council_expires_on')->nullable(),

            // ── Datos bancarios (SENSIBLES) ───────────────────────────────────
            'bank_name' => fn (Blueprint $t) => $t->string('bank_name', 120)->nullable(),
            'bank_clabe' => fn (Blueprint $t) => $t->string('bank_clabe', 30)->nullable(),
            'bank_account' => fn (Blueprint $t) => $t->string('bank_account', 30)->nullable(),
            'bank_holder' => fn (Blueprint $t) => $t->string('bank_holder')->nullable(),

            // ── Datos fiscales (SENSIBLES) ────────────────────────────────────
            'rfc' => fn (Blueprint $t) => $t->string('rfc', 20)->nullable(),
            'razon_social' => fn (Blueprint $t) => $t->string('razon_social')->nullable(),
            'regimen_fiscal' => fn (Blueprint $t) => $t->string('regimen_fiscal', 10)->nullable(),
            'cp_fiscal' => fn (Blueprint $t) => $t->string('cp_fiscal', 10)->nullable(),
        ];
    }

    public function up(): void
    {
        if (! Schema::hasTable('doctors')) {
            return;
        }

        // 1) Primero las COLUMNAS. El índice se crea después, en su propio ALTER: un índice
        //    sobre una columna que aún no existe falla en cualquier motor.
        $faltantes = array_filter(
            $this->columnas(),
            fn ($_, $nombre) => ! Schema::hasColumn('doctors', $nombre),
            ARRAY_FILTER_USE_BOTH
        );

        if ($faltantes !== []) {
            Schema::table('doctors', function (Blueprint $table) use ($faltantes) {
                foreach ($faltantes as $agregar) {
                    $agregar($table);
                }
            });
        }

        // 2) Ahora el índice: la lista filtra por tipo y por activo, y ese es el único
        //    acceso masivo a esta tabla.
        if (Schema::hasColumn('doctors', 'doctor_type') && ! $this->indiceExiste('doctors_doctor_type_active_index')) {
            Schema::table('doctors', function (Blueprint $table) {
                $table->index(['doctor_type', 'active'], 'doctors_doctor_type_active_index');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('doctors')) {
            return;
        }

        // Orden inverso: el ÍNDICE primero. Dejar el índice colgando de una columna
        // borrada revienta el rollback en MySQL.
        if ($this->indiceExiste('doctors_doctor_type_active_index')) {
            Schema::table('doctors', function (Blueprint $table) {
                $table->dropIndex('doctors_doctor_type_active_index');
            });
        }

        $existentes = array_values(array_filter(
            array_keys($this->columnas()),
            fn ($nombre) => Schema::hasColumn('doctors', $nombre)
        ));

        if ($existentes !== []) {
            Schema::table('doctors', function (Blueprint $table) use ($existentes) {
                $table->dropColumn($existentes);
            });
        }
    }

    /** ¿Existe el índice? Se pregunta al esquema, no se asume por el driver. */
    private function indiceExiste(string $nombre): bool
    {
        try {
            foreach (Schema::getIndexes('doctors') as $indice) {
                if (($indice['name'] ?? null) === $nombre) {
                    return true;
                }
            }
        } catch (\Throwable) {
            return false;
        }

        return false;
    }
};
