<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Doctor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * LA FIRMA AUTÓGRAFA VIVE EN EL EXPEDIENTE DEL MÉDICO.
 *
 * Hasta el 02-sep-2026 sólo se podía cargar desde Catálogos → «Médicos tratantes», una pestaña
 * que duplicaba Menú → Médicos con muchos menos campos. Y el manual del médico ya decía que la
 * firma se carga «en Menú → Médicos»: la instrucción era correcta y el sistema no.
 */
class DoctorSignatureTest extends TestCase
{
    use RefreshDatabase;

    private function usuario(UserRole $rol): User
    {
        return User::forceCreate([
            'name' => 'Prueba '.$rol->name,
            'email' => strtolower($rol->name).'@firma.test',
            'password' => bcrypt('x'),
            'role' => $rol,
            'active' => true,
        ]);
    }

    public function test_el_administrador_carga_la_firma_desde_el_expediente(): void
    {
        Storage::fake(config('filesystems.uploads_disk'));
        $doctor = Doctor::factory()->create();

        $this->actingAs($this->usuario(UserRole::ADMIN))
            ->post("/medicos/{$doctor->id}/firma", [
                'signature' => UploadedFile::fake()->image('firma.png'),
            ])
            ->assertRedirect();

        $this->assertNotNull($doctor->fresh()->signature_path, 'La firma no quedó guardada');
    }

    public function test_solo_se_aceptan_imagenes(): void
    {
        Storage::fake(config('filesystems.uploads_disk'));
        $doctor = Doctor::factory()->create();

        $this->actingAs($this->usuario(UserRole::ADMIN))
            ->post("/medicos/{$doctor->id}/firma", [
                'signature' => UploadedFile::fake()->create('firma.pdf', 100, 'application/pdf'),
            ])
            ->assertSessionHasErrors('signature');

        $this->assertNull($doctor->fresh()->signature_path);
    }

    public function test_quien_no_gestiona_medicos_no_carga_firmas(): void
    {
        Storage::fake(config('filesystems.uploads_disk'));
        $doctor = Doctor::factory()->create();

        // La firma es lo que valida un documento clínico: no la carga cualquiera.
        $this->actingAs($this->usuario(UserRole::ENFERMERIA))
            ->post("/medicos/{$doctor->id}/firma", [
                'signature' => UploadedFile::fake()->image('firma.png'),
            ])
            ->assertForbidden();

        $this->assertNull($doctor->fresh()->signature_path);
    }

    public function test_un_medico_sin_firma_no_sirve_una_imagen_vacia(): void
    {
        $doctor = Doctor::factory()->create();

        $this->actingAs($this->usuario(UserRole::ADMIN))
            ->get("/medicos/{$doctor->id}/firma")
            ->assertNotFound();
    }

    public function test_la_ficha_dice_si_hay_firma_pero_no_expone_la_ruta_del_archivo(): void
    {
        Storage::fake(config('filesystems.uploads_disk'));
        $doctor = Doctor::factory()->create(['signature_path' => 'signatures/x.png']);

        $ficha = $this->actingAs($this->usuario(UserRole::ADMIN))
            ->getJson("/medicos/{$doctor->id}")->json('medico');

        // Un booleano, no la ruta: el archivo se sirve por su propia ruta con permiso.
        $this->assertTrue($ficha['signature_path']);
        $this->assertNotSame('signatures/x.png', $ficha['signature_path']);
    }
}
