<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MULTI-RFC: una EMPRESA (grupo) puede facturar con VARIOS RFC.
 *
 * Modelo: la misma tabla `emisores` se vuelve jerárquica de UN nivel.
 *  - `parent_id = NULL`  → EMPRESA MADRE. Es el emisor por DEFAULT de su grupo
 *    (típicamente el RFC del hospital). Se pueden dar de alta cuantas empresas
 *    (grupos) se quieran: cada una es otra fila con `parent_id = NULL`.
 *  - `parent_id = <id>`  → RFC HIJO del grupo (p. ej. el RFC de cada médico).
 *    Tiene sus PROPIOS datos fiscales y su PROPIO CSD, porque los certificados
 *    van por RFC: cada hijo es su propia organización de Facturapi
 *    (`facturapi_organization_id` + `secret_key_ref`), igual que la madre.
 *
 * Aditiva y reversible: solo agrega una columna nullable. Todo emisor existente
 * queda como madre de su propio grupo, así que el comportamiento previo (un solo
 * emisor plano) no cambia.
 *
 * FK con `restrictOnDelete()` (convención de la casa para catálogos): una madre con
 * hijos no se borra sin resolver antes sus RFC.
 *
 * ⚠️ En el `down()` la FK se suelta ANTES de la columna, en el MISMO blueprint. No es
 * cosmético: SQLite no puede hacer `ALTER TABLE ... DROP COLUMN` de una columna citada
 * en una definición de FK ("unknown column parent_id in foreign key definition"), y
 * soltar la FK primero es lo que dispara la reconstrucción de tabla que sí lo permite.
 * Verificado up → down → up en SQLite aislado.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('emisores', 'parent_id')) {
            return;
        }

        Schema::table('emisores', function (Blueprint $table) {
            $table->foreignId('parent_id')
                ->nullable()
                ->after('id')
                ->constrained('emisores')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('emisores', 'parent_id')) {
            return;
        }

        Schema::table('emisores', function (Blueprint $table) {
            $table->dropForeign(['parent_id']);
            $table->dropColumn('parent_id');
        });
    }
};
