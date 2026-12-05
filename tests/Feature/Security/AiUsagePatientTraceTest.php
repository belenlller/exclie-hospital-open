<?php

namespace Tests\Feature\Security;

use App\Domain\Ai\Services\AiCreditService;
use App\Models\AiModel;
use App\Models\AiProvider;
use App\Models\AiUsageLog;
use App\Models\Patient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * M-005 (LFPDPPP / NOM-024): toda transferencia de PHI a un proveedor de IA debe quedar anclada
 * al paciente y ese rastro debe SOBREVIVIR al borrado del paciente (ARCO). Estos tests fijan el
 * contrato de `ai_usage_logs.patient_id` a nivel de bitácora, sin llamar a Gemini.
 */
class AiUsagePatientTraceTest extends TestCase
{
    use RefreshDatabase;

    private function makeModel(): AiModel
    {
        $provider = AiProvider::firstOrCreate(['slug' => 'google'], ['name' => 'Google (Gemini)']);

        return AiModel::firstOrCreate(
            ['slug' => 'test-gemini'],
            [
                'ai_provider_id' => $provider->id,
                'model_string' => 'gemini-2.5-flash',
                'display_name' => 'Gemini 2.5 Flash',
                'credits_per_1k_input' => 1,
                'credits_per_1k_output' => 1,
            ],
        );
    }

    private function makePatient(): Patient
    {
        return Patient::create([
            'first_name' => 'Juana',
            'paternal_last_name' => 'Pérez',
            'birth_date' => '1980-01-01',
            'municipality' => 'CHIHUAHUA',
            'phone_primary' => '6140000000',
        ]);
    }

    public function test_charge_usage_anchors_patient_id(): void
    {
        $model = $this->makeModel();
        $patient = $this->makePatient();

        $log = app(AiCreditService::class)->chargeUsage(
            aiModel: $model,
            inputTokens: 100,
            outputTokens: 50,
            feature: 'residente_chat',
            context: 'residente_chat',
            patientId: $patient->id,
        );

        $this->assertSame($patient->id, $log->patient_id);
        $this->assertSame($patient->id, $log->patient->id);
    }

    public function test_usage_log_survives_patient_deletion_with_null_patient_id(): void
    {
        $model = $this->makeModel();
        $patient = $this->makePatient();

        $log = app(AiCreditService::class)->chargeUsage(
            aiModel: $model,
            inputTokens: 10,
            outputTokens: 5,
            feature: 'informe_aseguradora:gnp',
            patientId: $patient->id,
        );

        // ARCO: al ejercer cancelación se borra el paciente (borrado físico, sin SoftDeletes).
        $patient->delete();

        $survivor = AiUsageLog::find($log->id);
        $this->assertNotNull($survivor, 'La bitácora de la transferencia de PHI debe sobrevivir al borrado del paciente.');
        $this->assertNull($survivor->patient_id, 'nullOnDelete: el ancla queda en NULL, no rompe ni desaparece la fila.');
    }

    public function test_patient_id_is_nullable_for_calls_without_patient_context(): void
    {
        $model = $this->makeModel();

        // Captura de un paciente NUEVO desde una foto de identificación: aún no hay patient_id.
        $log = app(AiCreditService::class)->chargeUsage(
            aiModel: $model,
            inputTokens: 20,
            outputTokens: 0,
            feature: 'captura_id_paciente',
        );

        $this->assertNull($log->patient_id);
    }
}
