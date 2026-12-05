<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PERFILES DE ACCESO — borrón y cuenta nueva de los roles (decisión de producto, 2026-08-28:
 * «prefiero borrar todos los roles menos el admin, ya que es el completo»).
 *
 * Hasta hoy el permiso nacía de un ENUM de 14 roles cableado en el código. Eso tiene dos
 * consecuencias caras: (1) la clínica no puede armar el puesto que necesita sin un
 * programador, y (2) la siguiente clínica —con otros puestos— obliga a tocar el enum otra
 * vez. La spec §2 lo dice con todas sus letras: modelar CAPACIDADES, no roles nuevos.
 *
 * Un PERFIL es, entonces, un nombre + un conjunto de capacidades (ver/crear/editar/eliminar)
 * por apartado. Se crea y se edita desde pantalla. El único rol que sobrevive cableado es
 * ADMIN, y sobrevive como BANDERA del perfil (`is_admin`), no como número mágico: mientras
 * exista un perfil con esa bandera hay quien entre al sistema a arreglar lo demás.
 *
 * `is_system` protege los perfiles sembrados de la matriz de la clínica: se pueden EDITAR
 * (para eso son configurables) pero no BORRAR desde la pantalla — que alguien elimine
 * "Administrador" un martes por la tarde deja a la clínica sin quién administre.
 *
 * La tabla de capacidades es deliberadamente ANCHA y no un JSON: así el registro de vistas
 * puede crecer (cada módulo nuevo agrega llaves) sin reescribir filas, y una consulta puede
 * responder «quién puede editar proveedores» sin desarmar un blob.
 */
return new class extends Migration
{
    public function up(): void
    {
        // 1) La tabla de perfiles va PRIMERO: las dos que siguen la referencian por FK.
        if (! Schema::hasTable('access_profiles')) {
            Schema::create('access_profiles', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                // Llave estable para sembrar y para migrar usuarios sin depender del nombre
                // (que la clínica va a querer cambiar: "Almacén" → "Compras y almacén").
                $table->string('slug', 60)->unique();
                $table->string('description', 255)->nullable();
                // El único poder que NO se compone de capacidades: el administrador total.
                $table->boolean('is_admin')->default(false);
                // Sembrado por el sistema → no se borra desde la pantalla.
                $table->boolean('is_system')->default(false);
                $table->boolean('active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('access_profile_capabilities')) {
            Schema::create('access_profile_capabilities', function (Blueprint $table) {
                $table->id();
                $table->foreignId('access_profile_id')->constrained('access_profiles')->cascadeOnDelete();
                // Llave del registro de vistas (ViewRegistry): menu.* / proc.* / scope.* / accion.*
                $table->string('view_key', 60);
                // ver | crear | editar | eliminar
                $table->string('capability', 12)->default('ver');
                $table->boolean('enabled')->default(false);
                $table->timestamps();

                // Una sola fila por (perfil, vista, capacidad): el índice es el que impide
                // que dos guardados concurrentes dejen la misma capacidad en dos estados.
                $table->unique(['access_profile_id', 'view_key', 'capability'], 'apc_unique');
            });
        }

        // 2) La columna del usuario va DESPUÉS de existir la tabla apuntada, para que la FK
        //    no se declare contra algo que todavía no está.
        if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'access_profile_id')) {
            Schema::table('users', function (Blueprint $table) {
                // nullOnDelete y no cascade: borrar un perfil NUNCA borra personas. El usuario
                // queda sin perfil (y por lo tanto sin permisos) hasta que se le asigne otro,
                // que es el fallo seguro correcto.
                $table->foreignId('access_profile_id')->nullable()->after('role')
                    ->constrained('access_profiles')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        // Orden inverso: primero se suelta la FK del usuario, luego las tablas.
        // El SQL se decide POR DRIVER antes de ejecutar, no se descubre a golpes: SQLite no
        // soporta `ALTER TABLE ... DROP FOREIGN KEY` (la restricción vive dentro del CREATE
        // TABLE y desaparece sola al recrear la tabla que hace dropColumn); MySQL/Postgres sí
        // la necesitan sueltas antes de poder tirar la columna.
        if (Schema::hasTable('users') && Schema::hasColumn('users', 'access_profile_id')) {
            Schema::table('users', function (Blueprint $table) {
                // `dropConstrainedForeignId` y no `dropColumn` a secas: en SQLite la FK que
                // `constrained()` agrega a una tabla ya existente queda como restricción de
                // TABLA, y entonces `ALTER TABLE ... DROP COLUMN` falla con «unknown column in
                // foreign key definition» (comprobado en este repo). Este método suelta la
                // restricción y la columna en el orden correcto para cada driver.
                $table->dropConstrainedForeignId('access_profile_id');
            });
        }

        Schema::dropIfExists('access_profile_capabilities');
        Schema::dropIfExists('access_profiles');
    }
};
