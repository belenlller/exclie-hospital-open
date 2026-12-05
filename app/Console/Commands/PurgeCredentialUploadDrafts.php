<?php

namespace App\Console\Commands;

use App\Models\CredentialRequestUpload;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Borra los borradores del registro público que nadie consumió en 48 h, con su archivo.
 * También corre «de paso» al subir un archivo (acotado), para no depender de un programador
 * externo en Cloud Run.
 */
class PurgeCredentialUploadDrafts extends Command
{
    protected $signature = 'registro:limpiar-borradores {--limite=200 : Máximo de borradores a retirar en una corrida}';

    protected $description = 'Retira los archivos del registro público que no llegaron a una solicitud en 48 h.';

    public function handle(): int
    {
        $n = self::limpiar((int) $this->option('limite'));
        $this->info("Borradores retirados: {$n}.");

        return self::SUCCESS;
    }

    /** Reutilizable desde el controlador. Devuelve cuántos retiró. */
    public static function limpiar(int $limite): int
    {
        $disco = Storage::disk((string) config('filesystems.uploads_disk', 'local'));
        $n = 0;

        foreach (CredentialRequestUpload::vencidos()->limit($limite)->get() as $borrador) {
            try {
                $disco->delete($borrador->file_path);
            } catch (\Throwable) {
                // el archivo puede ya no existir; la fila se retira igual
            }
            $borrador->delete();
            $n++;
        }

        return $n;
    }
}
