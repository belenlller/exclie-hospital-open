<?php

namespace App\Http\Controllers;

use App\Domain\Personal\RawPunch;
use App\Domain\Personal\Services\AttendanceIngestService;
use App\Domain\Personal\Services\KioskThrottle;
use App\Models\AttendanceDevice;
use App\Models\Branch;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

/**
 * KIOSCO WEB DE CHECADO — la tablet del mostrador.
 *
 * Cumple HOY el registro electrónico de jornada del art. 132 LFT sin comprar nada. El
 * día que entre un checador biométrico, escribirá en la misma tabla de eventos por
 * otro adaptador y esta pantalla puede quedarse como respaldo.
 *
 * ── Por qué NO exige sesión de usuario ─────────────────────────────────────────
 * La tablet vive encendida en el mostrador y la usan varias personas seguidas. Pedir
 * login por checada llevaría a dejar una sesión abierta todo el día —y entonces las
 * checadas serían "de" quien la dejó abierta—. Autentica POR EVENTO con el PIN del
 * empleado, igual que el PIN de cobro identifica a quien cobra.
 *
 * ── Los candados, y por qué aquí son más duros que en el clon demo ────────────
 * Esta es una ruta PÚBLICA contra un PIN de 4 dígitos, y detrás hay personal REAL de
 * la clínica. El auditor midió en un clon hermano (misma pieza, sin datos reales) que un
 * solo límite por IP se agota con paciencia y varias IPs. Aquí:
 *
 *   0. `personal_enabled` manda: con la bandera abajo la ruta no existe (404 por
 *      middleware, repetido en el controlador porque una ruta pública no puede
 *      depender de un solo candado). La enciende una MIGRACIÓN, una sola vez
 *      (29-ago-2026); ningún seeder puede hacerlo, porque los seeders corren en cada
 *      arranque y la re-encenderían después de que administración la apagara.
 *      Apagarla desde Configuración vuelve a cerrar la ruta.
 *   1. El PIN se resuelve SOLO contra empleados vigentes de ESA unidad, y la
 *      respuesta jamás revela si el PIN existe en otra.
 *   2. Tres límites (IP, PIN con bloqueo creciente, y presupuesto de la unidad) en
 *      `KioskThrottle`, con los números en `config/jornada.php`.
 */
class ChecadorController extends Controller
{
    public function __construct(
        private readonly AttendanceIngestService $ingest,
        private readonly KioskThrottle $throttle,
    ) {}

    public function show(Request $request): Response
    {
        abort_unless((bool) Setting::get('personal_enabled', false), 404);

        $branch = $this->unidad($request);

        return Inertia::render('Checador', [
            'branch' => $branch->only(['id', 'name']),
            // El selector solo aparece si hay más de una unidad: con una sola sede es
            // ruido, y elegir mal significa checar en el lugar equivocado.
            // SOLO UNIDADES DONDE ALGUIEN PUEDE CHECAR.
            //
            // Esta URL es PÚBLICA, sin sesión. Listaba todas las unidades activas, y entre ellas
            // la de demostración («Anexo Quirurgico Norte *@»): un empleado podía checar contra
            // una sucursal que no existe —y su jornada quedaba registrada en el lugar
            // equivocado— y cualquier visitante veía datos de demo en una pantalla abierta.
            //
            // El filtro no es «que no lleve *@» —eso sería perseguir una marca de datos desde el
            // código— sino el hecho operativo: una unidad donde no hay ni un empleado vigente no
            // es un sitio donde alguien pueda checar.
            'branches' => Branch::where('active', true)
                ->whereHas('employees', fn ($q) => $q->where('activo', true))
                ->orderBy('name')->get(['id', 'name']),
            // Token para el POST: la tablet no navega por Inertia al checar, manda un
            // fetch JSON y necesita el CSRF a mano.
            'csrf' => csrf_token(),
        ]);
    }

    /**
     * Registra la checada. Responde SIEMPRE en JSON con `ok` y un mensaje para la
     * pantalla; nunca revela si el PIN existe pero es de otra unidad — eso convertiría
     * el kiosco en una forma de averiguar PINes ajenos.
     */
    public function punch(Request $request)
    {
        abort_unless((bool) Setting::get('personal_enabled', false), 404);

        $data = $request->validate([
            'pin' => ['required', 'digits:4'],
            'branch_id' => ['required', 'exists:branches,id'],
        ]);

        $pin = (string) $data['pin'];
        $branchId = (int) $data['branch_id'];

        // Capa 1 — tanteo desde una misma máquina.
        if ($this->throttle->ipExcedida($request->ip())) {
            return $this->espere(60);
        }
        $this->throttle->registrarIntentoIp($request->ip());

        // Capa 2 — este PIN concreto viene fallando: se apaga aunque cambien la IP.
        // Se responde ANTES de mirar la base: un PIN castigado no se evalúa, así que
        // el atacante tampoco puede medir el tiempo de respuesta.
        if ($espera = $this->throttle->segundosBloqueoPin($pin, $branchId)) {
            return $this->espere($espera);
        }

        // Capa 3 — el kiosco de esta unidad acumuló demasiados fallos: enfriamiento.
        if ($espera = $this->throttle->segundosEnfriamientoUnidad($branchId)) {
            return $this->espere($espera);
        }

        $empleado = $this->ingest->empleadoPorPin($pin, $branchId);

        if (! $empleado) {
            $this->throttle->registrarFallo($pin, $branchId);

            return response()->json(['ok' => false, 'mensaje' => 'PIN no reconocido en esta unidad.'], 422);
        }

        // Acierto: el PIN queda limpio y la unidad recupera su presupuesto.
        $this->throttle->registrarAcierto($pin, $branchId);

        $ahora = Carbon::now();

        // Doble toque en el lector: se le contesta con su checada en vez de registrar
        // una jornada de 30 segundos. NO se crea evento.
        if ($this->ingest->esRebote($empleado, $ahora)) {
            return response()->json([
                'ok' => true,
                'repetida' => true,
                'nombre' => $empleado->nombre,
                'mensaje' => 'Ya habíamos registrado su checada.',
                // La hora se formatea EN SERVIDOR, en la zona de la aplicación.
                'hora' => $ahora->format('H:i'),
            ]);
        }

        $device = $this->kioscoDe($branchId);
        // La dirección se le pregunta AL DATO (última checada del día), no a un botón:
        // ahí es donde se equivoca quien va de salida y le pica a "entrada".
        $direccion = $this->ingest->siguienteDireccion($empleado, $ahora);

        $this->ingest->ingest(new RawPunch(
            occurredAt: $ahora,
            branchId: $branchId,
            source: 'kiosk',
            employeeId: $empleado->id,
            deviceId: $device->id,
            direction: $direccion,
        ));

        return response()->json([
            'ok' => true,
            'nombre' => $empleado->nombre,
            'direccion' => $direccion,
            'mensaje' => $direccion === 'in' ? 'Entrada registrada' : 'Salida registrada',
            'hora' => $ahora->format('H:i'),
        ]);
    }

    /**
     * Respuesta única de los tres límites. Es la MISMA para los tres a propósito: si
     * el mensaje distinguiera "tu IP", "tu PIN" o "este kiosco", el atacante sabría
     * cuál candado tocó y cuál esquivar.
     */
    private function espere(int $segundos)
    {
        return response()->json([
            'ok' => false,
            'mensaje' => 'Demasiados intentos. Espere un momento e inténtelo de nuevo.',
            'reintentar_en' => max(1, (int) $segundos),
        ], 429);
    }

    private function unidad(Request $request): Branch
    {
        $id = $request->integer('branch_id');

        return ($id ? Branch::find($id) : null)
            ?? Branch::orderBy('id')->firstOrFail();
    }

    /** Un kiosco por unidad, creado al primer uso. */
    private function kioscoDe(int $branchId): AttendanceDevice
    {
        // En demostración el kiosco se crea solo, para que la pantalla sirva desde el primer
        // día. En uso REAL no: el aparato tiene que estar dado de alta antes. Un
        // kiosco que se autocrea es un punto de captura de jornada que nadie dio de alta, y
        // la jornada es prueba legal.
        if (\App\Support\ClinicMode::esReal()) {
            $registrado = AttendanceDevice::where('branch_id', $branchId)
                ->where('tipo', 'kiosk')
                ->where('activo', true)
                ->first();

            abort_if($registrado === null, 409, 'No hay un kiosco registrado en esta unidad. Dé de alta el aparato antes de usarlo.');

            return $registrado;
        }

        return AttendanceDevice::firstOrCreate(
            ['branch_id' => $branchId, 'tipo' => 'kiosk'],
            ['nombre' => 'Kiosco web', 'activo' => true],
        );
    }
}
