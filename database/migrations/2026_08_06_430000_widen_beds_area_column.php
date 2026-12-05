<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `beds.area` era varchar(30) y "Terapia Intensiva Neonatal (UCIN)"
 * mide 33 — en MySQL el 1406 tumbaba HospitalDepartmentsSeeder a media siembra
 * (SQLite local no valida longitudes: misma lección que professional_id en otra instalación).
 * Se ensancha a 60 para las áreas del hospital real.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('beds', function (Blueprint $table) {
            $table->string('area', 60)->default('recuperacion')->change();
        });
    }

    public function down(): void
    {
        Schema::table('beds', function (Blueprint $table) {
            $table->string('area', 30)->default('recuperacion')->change();
        });
    }
};
