<?php

namespace Database\Seeders;

use App\Models\LogArea;
use Illuminate\Database\Seeder;

/**
 * Punto de partida del catálogo de ÁREAS DE BITÁCORA (especificación de la clínica, §3).
 *
 * ⚠️ ESTO ES PROVISIONAL Y ESTÁ MARCADO COMO TAL.
 *
 * La spec de la clínica dice literalmente «(Pedir clasificación de bitácoras a enfermería y
 * biomédica)»: la lista definitiva de áreas TODAVÍA NO EXISTE. Lo que se siembra aquí son
 * cinco áreas evidentes del dominio para que la pantalla no nazca vacía y se pueda capturar
 * desde el día uno — no es la clasificación del cliente y no pretende serlo.
 *
 * Por eso cada una entra con `provisional = true`: la pantalla las pinta con esa etiqueta, y
 * quitarla es el gesto con el que enfermería y biomédica CONFIRMAN cada área. Sin esa marca,
 * en tres semanas una suposición del seeder pasaría por dato del cliente y nadie sabría
 * distinguirlas. Cuando entreguen la clasificación real, se captura desde la pantalla
 * (renombrar, agregar, retirar): NO hay que tocar código ni desplegar.
 *
 * Idempotente POR LÍNEA (`firstOrCreate` por nombre): nunca pisa un renombre, una
 * confirmación (`provisional=false`) ni una baja hecha por la unidad. Correrlo diez veces
 * deja la base igual que correrlo una — que es la única forma de poder llamarlo desde
 * `DatabaseSeeder` sin miedo.
 */
class LogAreaSeeder extends Seeder
{
    /**
     * nombre => POR QUÉ EXISTE ESA BITÁCORA (la descripción se ve en la pantalla, en la
     * pestaña y en el impreso; sirve para que quien la abre sepa qué se anota ahí).
     *
     * Las cinco primeras son del arranque del módulo. Las ocho siguientes las agregó el responsable del producto
     * el 2026-08-29 al completar el catálogo. TODAS entran `provisional = true`, incluidas
     * las nuevas: la clasificación oficial la siguen dando enfermería y biomédica, y quitar
     * la marca es su gesto de confirmación. La lista de aquí no es un contrato con el
     * cliente, es un punto de partida honesto.
     *
     * ⚠️ FARMACIA / MEDICAMENTOS CONTROLADOS entra como ÁREA y nada más. El libro de control
     * de estupefacientes y psicotrópicos (Ley General de Salud art. 241 y ss.) es un módulo
     * propio que se está construyendo en paralelo; aquí solo queda el lugar donde esa área
     * lleva sus anotaciones de turno. Duplicar el libro dentro de bitácoras habría creado dos
     * fuentes de verdad para el mismo control — que en una verificación es peor que no tenerlo.
     */
    private const AREAS = [
        'Quirófano' => 'Bitácora de sala: eventos del acto quirúrgico, tiempos y equipo utilizado.',
        'Recuperación' => 'Bitácora de la unidad de cuidados posanestésicos: vigilancia y egreso.',
        'Hospitalización' => 'Bitácora de piso: novedades del turno de los pacientes ingresados.',
        'Almacén' => 'Bitácora de almacén: entradas, salidas, mermas y control de caducidades.',
        'Biomédica' => 'Bitácora de equipo médico: mantenimientos, calibraciones y fallas.',

        // ── Agregadas el 2026-08-29 al completar el catálogo ──────────────────
        'Esterilización (CEYE)' => 'Ciclos de autoclave: carga, parámetros y resultado de los controles '
            .'biológico y químico de cada ciclo. Es lo que prueba que el material entregado a quirófano salió estéril.',
        'Limpieza y desinfección' => 'Aseo de quirófano entre cirugías y aseo terminal: quién lo hizo, '
            .'con qué solución y a qué hora. Sostiene el tiempo de recambio entre pacientes.',
        'Farmacia / medicamentos controlados' => 'Movimientos y novedades del turno de farmacia. '
            .'El libro de control de estupefacientes y psicotrópicos es un registro aparte: esta bitácora no lo sustituye.',
        'RPBI' => 'Residuos peligrosos biológico-infecciosos (NOM-087): generación por tipo, envasado, '
            .'resguardo temporal y entrega al recolector autorizado con su manifiesto.',
        'Anestesia' => 'Revisión de la máquina de anestesia antes de cada procedimiento y control de gases '
            .'medicinales: existencia, presión de tanques y fugas.',
        'Temperaturas' => 'Registro de temperatura de refrigeradores de medicamentos e insumos, '
            .'con la lectura del turno y la acción tomada cuando sale de rango.',
        'Incidentes y eventos adversos' => 'Cuasi-fallas, eventos adversos y eventos centinela: qué pasó, '
            .'a quién se notificó y qué se hizo. Se registra para analizar, no para sancionar.',
        'Capacitación del personal' => 'Cursos, sesiones y constancias del personal: tema, quién lo impartió, '
            .'quiénes asistieron y qué documento respalda la asistencia.',
    ];

    public function run(): void
    {
        $sort = 0;
        foreach (self::AREAS as $nombre => $descripcion) {
            $sort += 10;
            LogArea::firstOrCreate(
                ['name' => $nombre],
                [
                    'description' => $descripcion,
                    'sort' => $sort,
                    'active' => true,
                    // La marca de honestidad: esto lo supuso el sistema, no lo dijo la clínica.
                    'provisional' => true,
                ],
            );
        }
        // Biomédica lleva el formato de inspección de equipo (19-oct). Idempotente.
        if (\Illuminate\Support\Facades\Schema::hasColumn('log_areas', 'kind')) {
            LogArea::where('name', 'like', 'Biom%')->update(['kind' => 'biomedica']);
        }
    }
}
