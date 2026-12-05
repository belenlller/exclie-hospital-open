<?php

namespace Tests\Feature\Security;

use App\Models\DocumentSeal;
use App\Models\User;
use App\Services\DocumentSealService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * la cadena tamper-evident de document_seals ahora SE VERIFICA.
 * Cubre: (1) cadena íntegra pasa; (2) borrar un sello la rompe y el comando
 * falla ruidosamente; (3) alterar un campo sellado la rompe; (4) el modelo es
 * append-only (borrado/edición bloqueados a nivel Eloquent).
 */
class DocumentSealChainTest extends TestCase
{
    use RefreshDatabase;

    /** Sella tres documentos encadenados con el servicio real y regresa los sellos. */
    private function sealTres(): array
    {
        $sealer = app(DocumentSealService::class);

        // El sellado solo necesita ::class + getKey() del documento; no hace falta
        // persistirlo. Usamos instancias en memoria con id fijo (evita depender del
        // esquema de la tabla del documento).
        $seals = [];
        for ($i = 1; $i <= 3; $i++) {
            $doc = new User();
            $doc->id = $i;
            $seals[] = $sealer->seal($doc, ['n' => $i, 'ok' => true]);
        }

        return $seals;
    }

    public function test_cadena_integra_pasa(): void
    {
        $this->sealTres();

        $this->artisan('seals:verify')
            ->expectsOutputToContain('Cadena de sellos íntegra')
            ->assertExitCode(0);
    }

    public function test_borrar_un_sello_intermedio_rompe_la_cadena_y_falla(): void
    {
        $seals = $this->sealTres();

        // El modelo bloquea el borrado (append-only); forzamos por query cruda
        // para SIMULAR una manipulación directa en BD (el escenario de la meta).
        DB::table('document_seals')->where('id', $seals[1]->id)->delete();

        $this->artisan('seals:verify')
            ->expectsOutputToContain('CADENA DE SELLOS ROTA')
            ->assertExitCode(1);
    }

    public function test_alterar_un_campo_sellado_rompe_la_cadena(): void
    {
        $seals = $this->sealTres();

        // Manipulación cruda de content_hash del segundo sello.
        DB::table('document_seals')->where('id', $seals[1]->id)
            ->update(['content_hash' => str_repeat('0', 64)]);

        $this->artisan('seals:verify')->assertExitCode(1);
    }

    public function test_document_seal_es_append_only(): void
    {
        $seal = $this->sealTres()[0];

        $this->assertThrows(fn () => $seal->delete(), \RuntimeException::class);

        $seal->content_hash = str_repeat('a', 64);
        $this->assertThrows(fn () => $seal->save(), \RuntimeException::class);

        // El sello sigue intacto en BD tras los intentos bloqueados.
        $this->assertDatabaseHas('document_seals', ['id' => $seal->id, 'seal_hash' => $seal->getOriginal('seal_hash')]);
    }
}
