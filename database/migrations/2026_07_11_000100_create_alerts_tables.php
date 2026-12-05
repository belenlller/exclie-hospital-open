<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Motor de alertas: alertas manuales entre usuarios (y base para alertas del
 * sistema). Una alerta apunta a un usuario, a un rol o a todos; cada usuario
 * lleva su propio registro de leído (alert_reads).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('target_user_id')->nullable()->constrained('users')->cascadeOnDelete(); // null = rol o todos
            $table->unsignedSmallInteger('target_role')->nullable();  // UserRole value; null = n/a
            $table->foreignId('patient_id')->nullable()->constrained('patients')->nullOnDelete();
            $table->foreignId('study_id')->nullable()->constrained('studies')->nullOnDelete();
            $table->string('severity', 15)->default('info');          // info / warning / critical
            $table->string('kind', 20)->default('manual');            // manual / sistema
            $table->string('title');
            $table->text('message')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->timestamps();

            $table->index(['target_user_id', 'created_at']);
        });

        Schema::create('alert_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('alert_id')->constrained('alerts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->dateTime('read_at');
            $table->timestamps();

            $table->unique(['alert_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alert_reads');
        Schema::dropIfExists('alerts');
    }
};
