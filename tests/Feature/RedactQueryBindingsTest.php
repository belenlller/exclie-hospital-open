<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Los registros de Laravel llegan a Cloud Logging por `stderr`. Un error de SQL no
 * debe llevar ahí los valores que chocaron (PHI); sí la tabla, el SQL con `?` y el SQLSTATE.
 */
class RedactQueryBindingsTest extends TestCase
{
    use RefreshDatabase;

    private function duplicateUserError(string $email): QueryException
    {
        User::factory()->create(['email' => $email]);
        try {
            User::factory()->create(['email' => $email]);
        } catch (QueryException $e) {
            return $e;
        }
        $this->fail('Se esperaba un QueryException por correo duplicado.');
    }

    public function test_el_canal_stderr_tapa_los_valores_de_un_error_de_sql(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'log');
        config(['logging.channels.stderr.handler_with.stream' => $file]);
        $e = $this->duplicateUserError('paciente.secreta@example.com');
        $this->assertStringContainsString('paciente.secreta', $e->getMessage(), 'precondición: el original sí trae el dato');

        Log::channel('stderr')->error($e->getMessage(), ['exception' => $e]);
        $out = file_get_contents($file);
        unlink($file);

        $this->assertStringNotContainsString('paciente.secreta', $out);
        $this->assertStringContainsString('insert into "users"', $out);
        $this->assertStringContainsString('?', $out);
        $this->assertStringContainsString('23000', $out);
    }

    public function test_otros_registros_pasan_intactos(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'log');
        config(['logging.channels.stderr.handler_with.stream' => $file]);

        Log::channel('stderr')->warning('session.lost', ['reason' => 'row_missing']);
        $out = file_get_contents($file);
        unlink($file);

        $this->assertStringContainsString('session.lost', $out);
        $this->assertStringContainsString('row_missing', $out);
    }
}
