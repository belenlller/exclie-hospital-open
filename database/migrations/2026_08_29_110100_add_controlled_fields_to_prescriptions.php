<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La receta que ya existe aprende a ser RECETA CONTROLADA (COFEPRIS).
 *
 * NO se crea un módulo de recetas paralelo — la instrucción del 29-ago-2026 es explícita y
 * además sería el peor de los errores posibles aquí: dos tablas de recetas significan dos
 * verdades sobre lo que se le prescribió al paciente, y la que no alimente el libro de
 * control es la que la autoridad va a encontrar. Se AMPLÍA `prescriptions`, que ya está
 * versionada NOM-004, sellada e impresa.
 *
 * Tres columnas, y ninguna es cosmética:
 *
 *  · `folio` — el número de receta. El libro de control lo pide («número de receta o folio»)
 *    y hasta hoy la receta no tenía ninguno: se identificaba por su id de base de datos, que
 *    no sale impreso en ninguna parte. Se asigna al FINALIZAR (una receta en borrador todavía
 *    no es un documento) y es único.
 *
 *  · `doctor_id` — el médico credencializado que prescribe. La cédula profesional NO se copia
 *    aquí: vive en `doctors.professional_id` (módulo de médicos credencializados, commit
 *    e798ce6) y de ahí la lee el impreso y el libro. Lo que se guarda es a QUIÉN apuntar.
 *    `prescriptions.user_id` no sirve para esto: es la cuenta que capturó, que muy
 *    frecuentemente es la de enfermería o la del residente, no la del médico que firma.
 *
 *  · `special_recipe_folio` — el folio del RECETARIO ESPECIAL con código de barras que la
 *    COFEPRIS entrega al médico para fracción I. ⚠️ Se deja como CAMPO A CAPTURAR y no se
 *    genera: el sistema no puede inventar un folio de un talonario oficial que no emite.
 *    Mientras esté vacío, el impreso lo rotula como pendiente de confirmar con la clínica en
 *    vez de rellenarlo con algo plausible.
 */
return new class extends Migration
{
    /** Columnas nuevas: nombre => callback que la agrega. Guardadas por `hasColumn`. */
    private function columnas(): array
    {
        return [
            'folio' => fn (Blueprint $t) => $t->string('folio', 40)->nullable(),
            'doctor_id' => fn (Blueprint $t) => $t->unsignedBigInteger('doctor_id')->nullable(),
            'special_recipe_folio' => fn (Blueprint $t) => $t->string('special_recipe_folio', 60)->nullable(),
        ];
    }

    public function up(): void
    {
        if (! Schema::hasTable('prescriptions')) {
            return;
        }

        // 1) Primero las COLUMNAS, en su propio ALTER. Un índice sobre una columna que
        //    todavía no existe falla en cualquier motor.
        $faltantes = array_filter(
            $this->columnas(),
            fn ($_, $nombre) => ! Schema::hasColumn('prescriptions', $nombre),
            ARRAY_FILTER_USE_BOTH
        );

        if ($faltantes !== []) {
            Schema::table('prescriptions', function (Blueprint $table) use ($faltantes) {
                foreach ($faltantes as $agregar) {
                    $agregar($table);
                }
            });
        }

        // 2) Ahora los índices. `folio` único: dos recetas con el mismo folio harían
        //    ambiguo el renglón del libro de control, que es justo lo que el folio evita.
        //    Único y NULLABLE: SQLite y MySQL permiten varios NULL en un índice único, así
        //    que los borradores (sin folio todavía) conviven sin chocar.
        if (Schema::hasColumn('prescriptions', 'folio') && ! $this->indiceExiste('prescriptions_folio_unique')) {
            Schema::table('prescriptions', function (Blueprint $table) {
                $table->unique('folio', 'prescriptions_folio_unique');
            });
        }

        if (Schema::hasColumn('prescriptions', 'doctor_id') && ! $this->indiceExiste('prescriptions_doctor_id_index')) {
            Schema::table('prescriptions', function (Blueprint $table) {
                $table->index('doctor_id', 'prescriptions_doctor_id_index');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('prescriptions')) {
            return;
        }

        // Orden inverso: los ÍNDICES primero. Un índice colgando de una columna borrada
        // revienta el rollback en MySQL.
        foreach (['prescriptions_folio_unique' => 'unique', 'prescriptions_doctor_id_index' => 'index'] as $nombre => $tipo) {
            if ($this->indiceExiste($nombre)) {
                Schema::table('prescriptions', function (Blueprint $table) use ($nombre, $tipo) {
                    $tipo === 'unique' ? $table->dropUnique($nombre) : $table->dropIndex($nombre);
                });
            }
        }

        $existentes = array_values(array_filter(
            array_keys($this->columnas()),
            fn ($nombre) => Schema::hasColumn('prescriptions', $nombre)
        ));

        if ($existentes !== []) {
            Schema::table('prescriptions', function (Blueprint $table) use ($existentes) {
                $table->dropColumn($existentes);
            });
        }
    }

    /** ¿Existe el índice? Se pregunta al esquema, no se asume por el driver. */
    private function indiceExiste(string $nombre): bool
    {
        try {
            foreach (Schema::getIndexes('prescriptions') as $indice) {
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
