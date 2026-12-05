<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Firma autógrafa (imagen PNG) por médico del catálogo quirúrgico — para empalmarla en los
 * impresos (nota quirúrgica, hoja de anestesia). Se guarda en uploads_disk (GCS privado).
 * La firma de certificado digital se añadirá después.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['surgeons', 'anesthesiologists', 'nurses'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->string('signature_path')->nullable()->after('professional_id');
            });
        }
    }

    public function down(): void
    {
        foreach (['surgeons', 'anesthesiologists', 'nurses'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropColumn('signature_path');
            });
        }
    }
};
