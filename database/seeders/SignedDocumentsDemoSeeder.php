<?php

namespace Database\Seeders;

use App\Domain\Signing\Actions\IssueDocumentAction;
use App\Domain\Signing\Actions\IssuePrescriptionAction;
use App\Domain\Signing\Actions\UploadSigningCertificateAction;
use App\Domain\Signing\DTOs\UploadSigningCertificateDTO;
use App\Domain\Signing\Services\DemoCertificateFactory;
use App\Domain\Signing\Services\DocumentTypes;
use App\Domain\Signing\Services\SignableSources;
use App\Domain\Signing\Services\SigningDemo;
use App\Domain\Signing\Services\SigningRollout;
use App\Domain\Signing\Services\UnlockVault;
use App\Models\IssuedDocument;
use App\Models\Patient;
use App\Models\Prescription;
use App\Models\Setting;
use App\Models\SigningCertificate;
use App\Models\Study;
use App\Models\User;
use App\Support\ClinicMode;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * DEMO de la e.firma: enciende el módulo en MODO DEMOSTRACIÓN, carga al médico demo (medico@his.test) un
 * certificado ficticio «SIN VALIDEZ» y firma documentos de ejemplo de las pacientes insignia (receta de egreso, nota
 * de egreso, solicitud de laboratorio, consentimiento, constancia…). Cada uno con folio, sello, QR a /v/{token} y su
 * impreso; todos con la banda «DOCUMENTO DE DEMOSTRACIÓN — SIN VALIDEZ LEGAL».
 *
 * - Nunca corre con datos reales (ClinicMode / `clinic_live`): ahí ni enciende nada ni toca usuarios.
 * - Idempotente: no carga otro certificado si ya hay uno, y no re-firma lo ya firmado (cada arranque con SEED_FULL).
 * - No fatal: cualquier error se registra y la siembra sigue.
 * - Los documentos de Mariana llevan token FIJO, así el QR de ejemplo es estable: {APP_URL}/v/{TOKENS[...]}.
 */
class SignedDocumentsDemoSeeder extends Seeder
{
    /** Tokens fijos de los ejemplos de la paciente insignia (32 caracteres alfanuméricos). */
    public const TOKENS = [
        'prescription' => 'DemoEjemploRecetaEgreso',   // + grupo COFEPRIS (General, II…), a 32
        'discharge_note' => 'DemoEjemploNotaEgreso00000000000',
        'lab_order' => 'DemoEjemploSolicitudLab000000000',
        'consent' => 'DemoEjemploConsentimiento0000000',
        'medical_certificate' => 'DemoEjemploConstancia00000000000',
    ];

    /** note_group fijo de la receta de egreso demo (idempotencia). */
    private const DISCHARGE_RX_GROUP = '00000000-0000-4000-8000-00000000e5c1';

    public function run(): void
    {
        if (ClinicMode::esReal()) {
            return;
        }

        try {
            $this->seed();
        } catch (Throwable $e) {
            Log::warning('SignedDocumentsDemoSeeder: no se sembraron los documentos firmados de demostración', ['error' => $e->getMessage()]);
            $this->command?->warn('SignedDocumentsDemoSeeder: '.$e->getMessage());
        }
    }

    private function seed(): void
    {
        $doctor = User::where('email', 'medico@his.test')->where('is_demo', true)->first();
        if (! $doctor) {
            return;
        }

        Setting::set(SigningRollout::SETTING, true);
        Setting::set(SigningDemo::SETTING, true);

        // Datos profesionales FICTICIOS (solo si faltan: no pisa lo que alguien capturó en la demo).
        $doctor->forceFill(array_filter([
            'rfc' => $doctor->rfc ? null : SigningDemo::RFC,
            'professional_id' => $doctor->professional_id ? null : 'FICTICIA-3030',
            'degree_institution' => $doctor->degree_institution ? null : 'Universidad de Demostración (ficticia)',
        ]))->save();
        self::credencializar($doctor);

        $cert = SigningCertificate::activeFor($doctor);
        if (! $cert) {
            $demo = app(DemoCertificateFactory::class)->make($doctor->rfc);
            $cert = app(UploadSigningCertificateAction::class)->execute($doctor,
                new UploadSigningCertificateDTO($demo['cer'], $demo['key'], $demo['password'], null));
        }
        if (! $cert->is_demo || ! $cert->isUsable()) {
            return; // e.firma real o pausada: el seeder no firma con ella
        }
        $open = ['credential' => app(UnlockVault::class)->credential($cert, SigningDemo::PASSWORD), 'certificate' => $cert, 'unlock' => null];

        $insignias = Patient::where('paternal_last_name', 'Demo')->whereIn('maternal_last_name', ['Quirúrgico', 'Implantes'])->orderBy('id')->get();
        foreach ($insignias as $patient) {
            $study = Study::where('patient_id', $patient->id)->orderBy('id')->first();
            if (! $study) {
                continue;
            }
            $flagship = $patient->maternal_last_name === 'Quirúrgico';
            // El médico demo es el responsable del caso: sin eso StudyPolicy no le deja verlo ni firmarlo.
            if (! $study->radiologist_id) {
                $study->forceFill(['radiologist_id' => $doctor->id])->save();
            }
            if ($flagship) {
                $this->dischargePrescription($study, $doctor);
            }
            $this->signStudy($study, $doctor, $open, $flagship);
        }
    }

    /**
     * Lo mismo, desde la tarea diaria `/tasks/refresh-demo`: así el médico demo de una base ya
     * sembrada (antes de H4) recibe su registro ficticio sin volver a sembrar. Solo en
     * demostración con la e.firma de demostración encendida; con datos reales no hace nada.
     */
    public static function credencializarMedicoDemo(): bool
    {
        if (ClinicMode::esReal() || ! SigningDemo::active()) {
            return false;
        }
        $medico = User::where('email', 'medico@his.test')->where('is_demo', true)->first();
        if (! $medico) {
            return false;
        }
        self::credencializar($medico);

        return true;
    }

    /**
     * Firma H4 (2026-11-25): la cédula de lo firmado sale del registro de Médicos ligado a la
     * cuenta, no del perfil. El médico demo lleva el suyo, FICTICIO, para que la demostración
     * siga firmando. Idempotente y sin pisar lo que alguien haya capturado.
     */
    public static function credencializar(User $doctor): void
    {
        $registro = \App\Models\Doctor::firstOrNew(['user_id' => $doctor->id]);
        if (! $registro->exists) {
            $registro->forceFill(['name' => $doctor->name, 'doctor_type' => 'general', 'active' => true]);
        }
        $registro->forceFill(array_filter([
            'professional_id' => $registro->professional_id ? null : 'FICTICIA-3030',
            'university' => $registro->university ? null : 'Universidad de Demostración (ficticia)',
        ]))->save();
    }

    /** Receta de egreso (indicaciones al alta) del caso insignia, si aún no existe. */
    private function dischargePrescription(Study $study, User $doctor): void
    {
        if (Prescription::where('note_group', self::DISCHARGE_RX_GROUP)->exists()) {
            return;
        }
        Prescription::forceCreate([
            'patient_id' => $study->patient_id, 'study_id' => $study->id, 'user_id' => $doctor->id,
            'note_group' => self::DISCHARGE_RX_GROUP, 'is_current' => true, 'version' => 1,
            'is_discharge' => true,
            'items' => [
                ['medication' => 'Amoxicilina/Clavulánico 875/125 mg', 'presentation' => 'Tabletas', 'dose' => '1 tableta', 'route' => 'VO', 'frequency' => 'cada 12 h', 'duration' => '7 días', 'quantity' => '14'],
                ['medication' => 'Paracetamol 500 mg', 'presentation' => 'Tabletas', 'dose' => '1 tableta', 'route' => 'VO', 'frequency' => 'cada 8 h', 'duration' => '5 días', 'quantity' => '15'],
            ],
            'solutions' => [],
            'indications' => 'Reposo relativo 7 días. No sonarse la nariz. Cabecera elevada al dormir.',
            'discharge_instructions' => [
                'diet' => 'Blanda las primeras 48 horas; después normal.',
                'activity' => 'Sin esfuerzos ni deporte por 2 semanas.',
                'wound_care' => 'No retirar la férula; limpieza suave de fosas nasales con solución salina.',
                'warning_signs' => 'Sangrado abundante, fiebre mayor de 38.5 °C o dificultad para respirar.',
                'follow_up' => 'Consulta en 7 días para retiro de férula.',
            ],
            'finalized_at' => now(),
        ]);
    }

    private function signStudy(Study $study, User $doctor, array $open, bool $flagship): void
    {
        $issuer = app(IssueDocumentAction::class);
        foreach (SignableSources::forStudy($study) as $row) {
            $source = $row['model'];
            if (IssuedDocument::where('source_type', $source::class)->where('source_id', $source->getKey())->exists()) {
                continue; // ya firmado: no se re-firma en cada arranque
            }
            $type = DocumentTypes::typeFor($source);
            $token = $flagship ? (self::TOKENS[$type] ?? null) : null;
            // Un token fijo solo se usa una vez (p. ej. la hoja de indicaciones del internamiento firma sin token fijo).
            if ($token && $type !== 'prescription' && IssuedDocument::where('verification_token', $token)->exists()) {
                $token = null;
            }
            $this->attempt(fn () => $source instanceof Prescription
                ? app(IssuePrescriptionAction::class)->execute($doctor, $source, $open,
                    $flagship && $source->is_discharge ? self::TOKENS['prescription'] : null)
                : $issuer->execute($doctor, DocumentTypes::snapshotter($type), $source, [], $open, $token), $row['label']);
        }

        if (! IssuedDocument::where('study_id', $study->id)->where('type', 'medical_certificate')->exists()) {
            $this->attempt(fn () => $issuer->execute($doctor, DocumentTypes::snapshotter('medical_certificate'), $study, [
                'destinatario' => 'A quien corresponda',
                'cuerpo' => 'Hago constar que la paciente fue atendida en este hospital, donde se le realizó un procedimiento quirúrgico programado con evolución favorable, y que requiere reposo relativo durante su recuperación. (Constancia de DEMOSTRACIÓN: paciente ficticia.)',
                'reposo_desde' => now()->toDateString(),
                'reposo_hasta' => now()->addDays(6)->toDateString(),
            ], $open, $flagship ? self::TOKENS['medical_certificate'] : null), 'Constancia médica');
        }
    }

    private function attempt(callable $fn, string $label): void
    {
        try {
            $fn();
        } catch (Throwable $e) {
            $this->command?->warn("Firma demo omitida ({$label}): ".$e->getMessage());
        }
    }
}
