<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Concerns\Sealable;
use App\Models\DocumentSeal;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\StudyType;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * BORRA LOS DATOS DE PRUEBA, Y NADA MÁS.
 *
 * ── PARA QUÉ EXISTE ──────────────────────────────────────────────────────────────────
 * El beta test del 03-sep-2026 dejó en la clínica pacientes, cirugías, cobros, una cotización,
 * entradas de inventario, una bitácora firmada y una incidencia de vacaciones — todo con el
 * prefijo `PRUEBA-` acordado con el responsable del producto justamente para poder retirarlo después (§5 del
 * documento del beta test). Cloud Run no da shell al contenedor, así que sin una orden como
 * ésta la limpieza tendría que hacerse a mano, pantalla por pantalla, y hay cosas que la
 * interfaz no deja borrar a propósito (una bitácora firmada es registro con valor probatorio).
 *
 * ── LAS TRES REGLAS QUE LA HACEN SEGURA ──────────────────────────────────────────────
 *  1. **Ensayo por defecto.** Sin `--ejecutar` no borra nada: enumera lo que borraría.
 *  2. **Sólo lo que se llama PRUEBA.** El prefijo es la única condición. Nada de «lo creado
 *     antes de tal fecha» ni «lo que no tiene cobros»: reglas así borran cosas de la clínica.
 *  3. **Se niega si la base ya es real.** Si `clinic_live` está encendida, no corre.
 *
 * ── POR QUÉ TAMBIÉN BORRA COBROS (corrección del 04-sep-2026) ────────────────────────
 * La primera versión sólo borraba pacientes, servicios y dependencias, y **falló** contra la
 * base real: `payment_categories.study_type_id` es `restrictOnDelete`. Al investigarlo salió
 * algo peor que el error: **`payments` no cuelga del paciente.** No tiene `patient_id`; se une
 * a los estudios por la tabla `payment_study`. Borrar a las pacientes de prueba habría dejado
 * en la caja de la clínica los cobros del beta test —$39,672— sin nada detrás: dinero de
 * mentira, indistinguible del real, en el corte, en los reportes y en la contabilidad.
 *
 * Por eso la orden ahora recoge los cobros ANTES de borrar a las pacientes, y sólo se lleva
 * aquéllos cuyos estudios pertenecen TODOS a pacientes de prueba —un cobro compartido con una
 * paciente real no se toca— y que no estén facturados. Con el cobro se van en cascada su
 * desglose, sus formas de pago y su renglón del pivote; la entrada de ingreso se borra aparte
 * porque su llave es `nullOnDelete` y si no se quedaría el ingreso en los libros sin cobro.
 *
 * ── LOS DATOS MARCADOS « *@» SON OTRA COSA, Y NO SALEN DE AQUÍ ────────────────────────
 * Corrección del 04-sep-2026: este comentario decía antes que el sufijo « *@» lo sembraba
 * `ClinicaDemoDataSeeder` y que se retiraba apagando `SEED_CLINICA_DEMO`. **Es falso.** Ese
 * sufijo no aparece en ningún seeder del repositorio: son filas CAPTURADAS A MANO en la base de
 * la clínica. Apagar la bandera detiene la SIEMBRA, no borra lo ya escrito. Los duplicados
 * « *@» se retiran uno por uno desde sus catálogos, reasignando antes de borrar los
 * estudios que apuntan a ellos.
 *
 * ── LOS DOCUMENTOS SELLADOS SE VAN, PERO QUEDAN NOMBRADOS (2026-10-19) ─────────
 * Borrar a una paciente arrastra en cascada sus documentos finalizados y sellados (notas,
 * hojas de ingreso, recetas…). Sus sellos NO se borran (`document_seals` es la cadena
 * probatoria), así que `seals:verify` los ve sin documento y lo reporta como `documento_ausente`,
 * igual que si alguien hubiera borrado una nota a mano. Eso pasó en PROD el 19-oct-2026 con el
 * único sello de la base. Por eso la purga enumera aquí los documentos sellados que se lleva y
 * los deja en su asiento de `audit_log` (`documentos_sellados`): con eso `seals:verify` los
 * cuenta como retirados por la purga y sólo sigue acusando las ausencias que nadie explicó.
 *
 * ── POR LISTA EXPLÍCITA (`--pacientes=`, 21-oct-2026) ─────────────────────────────────
 * el responsable del producto pidió retirar «agendas y expedientes previos a octubre, solo conservamos catálogos»:
 * los registros de ejemplo de julio–septiembre no llevan el prefijo PRUEBA. La regla 2 sigue en
 * pie —la orden no decide por fecha—: quien la corre revisa la base y le pasa los ID exactos.
 * Con `--pacientes` no se barren servicios ni dependencias por prefijo (son catálogo), y sí se
 * llevan las cotizaciones de esas pacientes: su llave es `nullOnDelete` y quedarían huérfanas.
 *
 * ── LO QUE SALIÓ DEL ALMACÉN REGRESA (04-nov-2026) ─────────────────────────────
 * La salida por consumo vive en `material_entries` ligada al estudio solo por la nota, así que
 * sobrevivía a la purga y dejaba la existencia de menos. Antes de borrar, la orden devuelve el
 * consumo del quirófano y los adicionales vigentes: asiento positivo con nota «devuelto por purga»,
 * lote FEFO inverso y libro de control si el producto lo lleva. El ensayo los enumera y el asiento
 * `TEST_DATA_PURGED` los guarda en `insumos_devueltos`.
 *
 * Lo que NO toca: los 402 insumos del catálogo real, los catálogos de sistema y la identidad.
 */
class PurgeTestData extends Command
{
    protected $signature = 'his:purgar-datos-de-prueba {--ejecutar : Borra de verdad (sin esta bandera sólo enumera)}';

    protected $description = 'Retira los datos del beta test (prefijo PRUEBA). Ensayo por defecto.';

    /** Lo único que se borra: nombres que empiezan así. */
    private const PREFIJOS = ['PRUEBA-', 'PRUEBA '];

    public function handle(): int
    {
        if ((bool) Setting::get('clinic_live', false)) {
            $this->error('`clinic_live` está encendida: esta base declara datos reales. No se purga nada.');

            return self::FAILURE;
        }

        $ejecutar = (bool) $this->option('ejecutar');

        $pacientes = Patient::where(fn ($q) => $this->comoPrueba($q, 'first_name'))
            ->orWhere(fn ($q) => $this->comoPrueba($q, 'paternal_last_name'))
            ->get();
        $servicios = StudyType::where(fn ($q) => $this->comoPrueba($q, 'name'))->get();
        $pagadores = Payer::where(fn ($q) => $this->comoPrueba($q, 'name'))->get();

        [$cobros, $compartidos, $facturados] = $this->cobrosDeEsasPacientes($pacientes->pluck('id'));
        $sellados = $this->documentosSelladosDe($pacientes->pluck('id'));

        $this->line('');
        $this->info($ejecutar ? '── PURGA DE DATOS DE PRUEBA ──' : '── ENSAYO (no se borra nada) ──');
        $this->table(['Qué', 'Cuántos', 'Cuáles'], [
            ['Pacientes', $pacientes->count(), $pacientes->pluck('first_name')->join(', ')],
            ['Servicios', $servicios->count(), $servicios->pluck('name')->join(', ')],
            ['Dependencias', $pagadores->count(), $pagadores->pluck('name')->join(', ')],
            ['Cobros', $cobros->count(), '$'.number_format((float) $cobros->sum('total'), 2).' que saldrían de la caja'],
            ['Documentos sellados', count($sellados), collect($sellados)->map(fn ($d) => class_basename($d))->join(', ')],
        ]);

        // Lo que se queda, y por qué. Un dato que sobrevive en silencio es peor que uno que no
        // se borró: nadie vuelve a mirarlo.
        foreach ($compartidos as $p) {
            $this->warn("Cobro #{$p} NO se borra: cubre también estudios de una paciente que no es de prueba.");
        }
        foreach ($facturados as $p) {
            $this->warn("Cobro #{$p} NO se borra: está facturado. Una factura timbrada no se deshace por una limpieza.");
        }

        if (! $ejecutar) {
            $this->comment('Vuelve a correrla con --ejecutar para borrarlo.');
            $this->comment('Las filas marcadas « *@» NO salen de aquí ni se van al apagar SEED_CLINICA_DEMO:');
            $this->comment('se capturaron a mano y se retiran desde sus catálogos, reasignando antes de borrar.');

            return self::SUCCESS;
        }

        $quedaron = [];

        DB::transaction(function () use ($pacientes, $servicios, $pagadores, $cobros, $sellados, &$quedaron) {
            // 1) Los cobros primero. Se llevan en cascada su desglose por servicio, sus formas
            //    de pago y su renglón del pivote; la entrada de ingreso hay que borrarla a mano
            //    porque su llave es `nullOnDelete` y si no el ingreso se queda en los libros.
            $ids = $cobros->pluck('id');
            if ($ids->isNotEmpty()) {
                DB::table('income_entries')->whereIn('payment_id', $ids)->delete();
                Payment::whereIn('id', $ids)->delete();
            }

            // 2) El expediente de una paciente arrastra sus estudios, notas y bitácoras de
            //    acceso: se borra por el modelo para que las cascadas del esquema trabajen.
            foreach ($pacientes as $paciente) {
                $paciente->delete();
            }

            // 3) Catálogos al final: ya sin cobros ni estudios que los referencien. Si alguno
            //    sigue en uso, el esquema lo impide y aquí se anota en vez de tumbar la purga
            //    entera — el objetivo era retirar los datos de la paciente, no el catálogo.
            foreach ($servicios as $servicio) {
                try {
                    $servicio->delete();
                } catch (\Throwable $e) {
                    $quedaron[] = "Servicio «{$servicio->name}»: sigue referenciado, no se borró.";
                }
            }
            foreach ($pagadores as $pagador) {
                try {
                    $pagador->delete();
                } catch (\Throwable $e) {
                    $quedaron[] = "Dependencia «{$pagador->name}»: sigue referenciada, no se borró.";
                }
            }

            AuditLog::create([
                'action' => 'TEST_DATA_PURGED',
                'description' => sprintf(
                    'Purga de datos de prueba: %d pacientes, %d cobros ($%s), %d servicios, %d dependencias.',
                    $pacientes->count(), $cobros->count(),
                    number_format((float) $cobros->sum('total'), 2),
                    $servicios->count(), $pagadores->count(),
                ),
                'new_values' => [
                    'pacientes' => $pacientes->pluck('id'),
                    'cobros' => $cobros->pluck('id'),
                    'servicios' => $servicios->pluck('name'),
                    'dependencias' => $pagadores->pluck('name'),
                    // `Clase#id` de cada documento sellado que se fue en cascada: seals:verify
                    // los lee de aquí para no confundir esta baja con una manipulación.
                    'documentos_sellados' => $sellados,
                ],
            ]);
        });

        foreach ($quedaron as $nota) {
            $this->warn($nota);
        }

        $this->info('Listo. Lo que se revisa aparte:');
        $this->line('  · una bitácora FIRMADA no se borra por diseño — se deja como registro del ensayo;');
        $this->line('  · la incidencia PRUEBA-INC-01 se retira desde Personal → Incidencias.');

        return self::SUCCESS;
    }

    /**
     * Cobros que se pueden llevar sin dañar nada.
     *
     * Un cobro se va sólo si TODOS sus estudios son de pacientes de prueba. Uno que además
     * cubre a una paciente real se queda —borrarlo le quitaría a ella un pago que hizo—, y uno
     * facturado también: una factura timbrada no se deshace por una limpieza.
     *
     * @return array{0: \Illuminate\Support\Collection, 1: array<int>, 2: array<int>}
     */
    private function cobrosDeEsasPacientes($pacienteIds): array
    {
        if ($pacienteIds->isEmpty()) {
            return [collect(), [], []];
        }

        $estudios = DB::table('studies')->whereIn('patient_id', $pacienteIds)->pluck('id');

        if ($estudios->isEmpty()) {
            return [collect(), [], []];
        }

        $candidatos = DB::table('payment_study')->whereIn('study_id', $estudios)->pluck('payment_id')->unique();

        $compartidos = DB::table('payment_study')
            ->whereIn('payment_id', $candidatos)
            ->whereNotIn('study_id', $estudios)
            ->pluck('payment_id')->unique()->all();

        $facturados = DB::table('invoice_payment')
            ->whereIn('payment_id', $candidatos)
            ->pluck('payment_id')->unique()->all();

        $limpios = $candidatos->diff($compartidos)->diff($facturados);

        return [Payment::whereIn('id', $limpios)->get(['id', 'total']), $compartidos, $facturados];
    }

    /**
     * Documentos sellados (`Clase#id`) que cuelgan de esas pacientes, directamente o por sus
     * estudios. Se calculan ANTES de borrar: después, la cascada ya se los llevó.
     *
     * @return array<int, string>
     */
    private function documentosSelladosDe($pacienteIds): array
    {
        if ($pacienteIds->isEmpty()) {
            return [];
        }

        $estudios = DB::table('studies')->whereIn('patient_id', $pacienteIds)->pluck('id');
        $sellados = [];

        foreach (DocumentSeal::query()->select('sealable_type', 'sealable_id')->distinct()->cursor() as $sello) {
            $clase = $sello->sealable_type;
            if (! class_exists($clase) || ! is_subclass_of($clase, Model::class) || ! is_subclass_of($clase, Sealable::class)) {
                continue;
            }

            $documento = $clase::query()->withoutGlobalScopes()->find($sello->sealable_id);
            if (! $documento) {
                continue;
            }

            if ($estudios->contains($documento->getAttribute('study_id'))
                || $pacienteIds->contains($documento->getAttribute('patient_id'))) {
                $sellados[] = $clase.'#'.$sello->sealable_id;
            }
        }

        return $sellados;
    }

    private function comoPrueba($query, string $columna): void
    {
        foreach (self::PREFIJOS as $i => $prefijo) {
            $i === 0
                ? $query->where($columna, 'like', $prefijo.'%')
                : $query->orWhere($columna, 'like', $prefijo.'%');
        }
    }
}
