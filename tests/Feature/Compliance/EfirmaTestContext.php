<?php

namespace Tests\Feature\Compliance;

use App\Domain\Signing\Services\OcspChecker;
use App\Domain\Signing\Services\SigningRollout;
use App\Enums\UserRole;
use App\Models\ClinicalNote;
use App\Models\Emisor;
use App\Models\Patient;
use App\Models\Prescription;
use App\Models\Setting;
use App\Models\Study;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Cirujano con e.firma de PRUEBA del SAT (AAA010101AAA, tests/fixtures/efirma) en un hospital con emisor y un
 * procedimiento. Los certificados vencieron en 2021: la fecha se fija en 2019. OCSP sustituido por un doble
 * ($this->ocspResult).
 */
trait EfirmaTestContext
{
    protected string $pass = '12345678a';

    protected string $fx;

    public string $ocspResult = 'good';

    protected User $doctor;

    protected Study $study;

    protected static int $seq = 0;

    protected function setUpEfirma(): void
    {
        Carbon::setTestNow('2019-06-01 10:00:00');
        // Setting memoiza la tabla por PROCESO: con RefreshDatabase la BD se revierte pero el cache no.
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setValue(null, null);
        Setting::set(SigningRollout::SETTING, true);
        // El cliente de pruebas no conserva la sesión entre peticiones: se prueba la cookie de la ventana sola.
        config(['signing.custodian' => 'local', 'signing.verify_chain' => false, 'signing.bind_session' => false]);
        $this->fx = base_path('tests/fixtures/efirma');
        $test = $this;
        $this->app->instance(OcspChecker::class, new class($test) extends OcspChecker
        {
            public function __construct(protected $t) {}

            public function check(string $certPem, ?string $issuerPem): string
            {
                return $this->t->ocspResult;
            }
        });

        Emisor::query()->delete(); // las migraciones siembran el emisor del despliegue
        Emisor::forceCreate(['name' => 'Hospital de Prueba', 'razon_social' => 'Hospital de Prueba SA de CV', 'calle' => 'Av. Prueba',
            'num_ext' => '100', 'municipio' => 'Chihuahua', 'estado' => 'Chihuahua', 'codigo_postal' => '31000', 'clues' => 'CHSMP000001', 'active' => true]);
        $this->study = $this->study();
        $this->doctor = $this->user(UserRole::CIRUJANO, $this->study->branch_id, [
            'name' => 'Dra. Prueba Firmante', 'rfc' => 'AAA010101AAA', 'professional_id' => '1234567', 'degree_institution' => 'UNAM',
        ]);
    }

    // --- Helpers ---------------------------------------------------------------------

    protected function user(UserRole $role, ?int $branchId, array $attrs = []): User
    {
        $u = User::forceCreate($attrs + [
            'name' => 'Test '.$role->name,
            'email' => 'efirma'.(++self::$seq).'@test.local',
            'password' => bcrypt('secret'),
            'role' => $role,
            'branch_id' => $branchId,
            'active' => true,
        ]);
        // Firma H4 (2026-11-25): la cédula de lo firmado sale del registro de Médicos ligado a la
        // cuenta. Quien trae cédula en la prueba la trae ahí (no en su perfil).
        if (! empty($attrs['professional_id'])) {
            $this->credencializar($u, ['professional_id' => $attrs['professional_id'], 'university' => $attrs['degree_institution'] ?? null]);
        }

        return $u;
    }

    /** Registro de Médicos ligado a la cuenta (lo que administra el hospital). */
    protected function credencializar(User $u, array $attrs = []): \App\Models\Doctor
    {
        return \App\Models\Doctor::forceCreate($attrs + ['name' => $u->name, 'user_id' => $u->id, 'active' => true]);
    }

    protected function study(): Study
    {
        $branchId = DB::table('branches')->insertGetId(['name' => 'Unidad Prueba', 'created_at' => now(), 'updated_at' => now()]);
        $payerId = DB::table('payers')->insertGetId(['name' => 'Particular', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $patient = Patient::forceCreate([
            'first_name' => 'Ana', 'paternal_last_name' => 'Pérez', 'maternal_last_name' => 'Ruiz', 'gender' => 'Femenino',
            'birth_date' => '1977-02-26', 'municipality' => 'Chihuahua', 'phone_primary' => '6141234567',
        ]);

        return Study::forceCreate(['patient_id' => $patient->id, 'branch_id' => $branchId, 'payer_id' => $payerId, 'study_date' => now(), 'status' => 1]);
    }

    protected function upload(array $over = [])
    {
        return $this->actingAs($this->doctor)->post(route('efirma.store'), $over + [
            'cer' => UploadedFile::fake()->createWithContent('e.cer', file_get_contents("{$this->fx}/FIEL_AAA010101AAA_certificate.cer")),
            'key' => UploadedFile::fake()->createWithContent('e.key', file_get_contents("{$this->fx}/FIEL_AAA010101AAA_private_key.key")),
            'password' => $this->pass,
            'acepta_custodia' => '1',
        ]);
    }

    /** Sube y desbloquea; devuelve el valor de la cookie de la ventana de firma. */
    protected function unlock(): string
    {
        Notification::fake();
        $this->upload()->assertSessionHasNoErrors();
        $res = $this->actingAs($this->doctor)->post(route('efirma.unlock'), ['password' => $this->pass]);
        $res->assertSessionHasNoErrors();

        return $res->getCookie(config('signing.unlock_cookie'), false)->getValue();
    }

    protected function signing(string $cookie, ?User $user = null)
    {
        return $this->withCredentials()->withUnencryptedCookie(config('signing.unlock_cookie'), $cookie)->actingAs($user ?? $this->doctor);
    }

    protected function prescription(array $items, array $over = []): Prescription
    {
        return Prescription::forceCreate($over + [
            'patient_id' => $this->study->patient_id, 'study_id' => $this->study->id, 'user_id' => $this->doctor->id,
            'items' => $items, 'solutions' => [], 'indications' => 'Reposo relativo.', 'note_group' => (string) Str::uuid(),
            'is_current' => true, 'version' => 1, 'finalized_at' => now(),
        ]);
    }

    protected function note(string $type, array $over = []): ClinicalNote
    {
        return ClinicalNote::forceCreate($over + [
            'patient_id' => $this->study->patient_id, 'study_id' => $this->study->id, 'user_id' => $this->doctor->id, 'type' => $type,
            'content' => 'Texto libre de la nota', 'structured' => null, 'note_group' => (string) Str::uuid(), 'is_current' => true,
            'version' => 1, 'finalized_at' => now(),
        ]);
    }

    protected function rx(string $medication): array
    {
        return ['medication' => $medication, 'dose' => '500 mg', 'route' => 'Oral', 'frequency' => 'cada 8 horas', 'duration' => '5 días', 'quantity' => '15'];
    }
}
