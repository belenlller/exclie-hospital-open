<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Corta estancia de cirugía plástica (mejoras de corta estancia, autorizadas 2026-07-23):
 * PADSS + Caprini en anestesia, trazabilidad completa de implantes (UDI/superficie/plano),
 * plantillas por servicio (consentimiento, fotos, seguimiento), cotizaciones ligadas al
 * catálogo, plan de seguimiento con NPS, CRM de leads y cumplimiento COFEPRIS.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('anesthesia_records', function (Blueprint $t) {
            // Caprini (tromboprofilaxis ASPS) y PADSS (alta a domicilio en ambulatoria).
            $t->unsignedTinyInteger('caprini_score')->nullable()->after('mallampati');
            $t->json('padss')->nullable()->after('aldrete_total');
            $t->unsignedTinyInteger('padss_total')->nullable()->after('padss');
        });

        Schema::table('implants', function (Blueprint $t) {
            // Trazabilidad regulatoria del dispositivo (FDA UDI / tecnovigilancia).
            $t->string('udi')->nullable()->after('lot_number');
            $t->string('surface', 40)->nullable()->after('udi');          // lisa / microtexturizada / texturizada
            $t->string('plane', 40)->nullable()->after('surface');        // subglandular / subfascial / dual / submuscular
            $t->unsignedSmallInteger('volume_cc')->nullable()->after('plane');
            $t->string('access_route', 40)->nullable()->after('volume_cc'); // surco / periareolar / axilar
            $t->string('warranty_ref')->nullable()->after('access_route');  // póliza/garantía del fabricante
            $t->timestamp('card_delivered_at')->nullable()->after('warranty_ref'); // tarjeta entregada a la paciente
        });

        Schema::table('study_types', function (Blueprint $t) {
            // White label por servicio: plantillas de consentimiento, protocolo fotográfico
            // y plan de seguimiento son DATOS del catálogo, no código.
            $t->text('consent_template')->nullable();
            $t->json('photo_views')->nullable();
            $t->json('followup_plan')->nullable();
        });

        Schema::table('quote_items', function (Blueprint $t) {
            // Cotización ligada al catálogo/tarifario (opcional por renglón).
            $t->foreignId('study_type_id')->nullable()->after('quote_id')
                ->constrained('study_types')->nullOnDelete();
        });

        // Plan de seguimiento postoperatorio + satisfacción (NPS/PROM propio).
        Schema::create('followups', function (Blueprint $t) {
            $t->id();
            $t->foreignId('study_id')->constrained('studies')->cascadeOnDelete();
            $t->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $t->string('label');                 // "Llamada 24 h", "Retiro de puntos", "Control 1 mes + fotos"
            $t->date('due_date');
            $t->timestamp('done_at')->nullable();
            $t->unsignedTinyInteger('score')->nullable(); // NPS 0-10 capturado en el control
            $t->text('feedback')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['due_date', 'done_at']);
        });

        // CRM ligero: leads del embudo comercial (WhatsApp/Instagram/referidas).
        Schema::create('leads', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('phone', 30)->nullable();
            $t->string('source', 40)->default('whatsapp'); // whatsapp/instagram/facebook/referida/web/otro
            $t->foreignId('study_type_id')->nullable()->constrained('study_types')->nullOnDelete(); // procedimiento de interés
            $t->string('status', 30)->default('nuevo');    // nuevo/valoracion/cotizada/agendada/operada/no_convertida
            $t->text('notes')->nullable();
            $t->date('next_action_at')->nullable();
            $t->foreignId('converted_patient_id')->nullable()->constrained('patients')->nullOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['status', 'next_action_at']);
        });

        // Cumplimiento regulatorio (Alta Directiva COFEPRIS): checklist vivo con vigencias.
        Schema::create('compliance_items', function (Blueprint $t) {
            $t->id();
            $t->string('category', 60);          // Licencias / Personal / Convenios / Comités / NOM
            $t->string('name');
            $t->string('doc_ref')->nullable();   // folio/expediente/archivo del documento probatorio
            $t->date('expires_at')->nullable();
            $t->string('status', 20)->default('pendiente'); // vigente/pendiente/vencido (semáforo lo calcula la UI)
            $t->text('notes')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('compliance_items');
        Schema::dropIfExists('leads');
        Schema::dropIfExists('followups');
        Schema::table('quote_items', fn (Blueprint $t) => $t->dropConstrainedForeignId('study_type_id'));
        Schema::table('study_types', fn (Blueprint $t) => $t->dropColumn(['consent_template', 'photo_views', 'followup_plan']));
        Schema::table('implants', fn (Blueprint $t) => $t->dropColumn(['udi', 'surface', 'plane', 'volume_cc', 'access_route', 'warranty_ref', 'card_delivered_at']));
        Schema::table('anesthesia_records', fn (Blueprint $t) => $t->dropColumn(['caprini_score', 'padss', 'padss_total']));
    }
};
