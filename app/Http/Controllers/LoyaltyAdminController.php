<?php

namespace App\Http\Controllers;

use App\Domain\Loyalty\Services\LoyaltyAdminService;
use App\Models\LoyaltyCard;
use App\Models\LoyaltyPointMovement;
use App\Models\LoyaltyReason;
use App\Models\LoyaltyRule;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

/**
 * P2 · ADMINISTRACIÓN de la Tarjeta Cliente Frecuente (pantalla `/tarjetas-admin`).
 *
 * Gate en la ruta: `gestionar-catalogos` (admin + administrativo + capturista).
 * RECEPCIÓN NO ENTRA: los ajustes crean o destruyen pasivo de la empresa, y eso no es
 * tarea de caja aunque la caja mueva el mismo saldo al cobrar con puntos.
 */
class LoyaltyAdminController extends Controller
{
    public function __construct(private readonly LoyaltyAdminService $admin) {}

    public function index(Request $request): Response
    {
        $q = trim((string) $request->input('q', ''));

        $cards = LoyaltyCard::query()
            ->with('patient:id,first_name,paternal_last_name,maternal_last_name')
            ->withSum('movements as balance', 'points')
            ->withMax('movements as last_movement', 'occurred_on')
            ->when($q !== '', function ($w) use ($q) {
                $digits = preg_replace('/\D+/', '', $q);
                if ($digits !== '' && $digits === $q) {
                    // Solo dígitos: es un expediente, y se busca EXACTO (buscar «1» por
                    // LIKE devolvería media clínica).
                    $w->where('patient_id', (int) $digits);
                } else {
                    $like = '%'.$q.'%';
                    $w->whereHas('patient', fn ($p) => $p
                        ->where('first_name', 'like', $like)
                        ->orWhere('paternal_last_name', 'like', $like)
                        ->orWhere('maternal_last_name', 'like', $like));
                }
            })
            ->orderByDesc('balance')
            ->paginate(20)
            ->withQueryString();

        return Inertia::render('LoyaltyAdmin', [
            'cards' => $cards,
            'reasons' => LoyaltyReason::where('active', true)->orderBy('sort')->get(),
            'rules' => LoyaltyRule::orderBy('key')->get(),
            'filters' => ['q' => $q],
            // Aviso permanente de la pantalla: quien ajusta debe saber qué está tocando,
            // y el tope que se le muestra es el que el servidor va a aplicar (de BD).
            'notice' => '1 punto = $1. Los ajustes manuales crean o destruyen pasivo de la '
                .'empresa y quedan registrados con tu usuario. Tope por operación: '
                .$this->admin->rule(LoyaltyRule::AJUSTE_TOPE, '500').' pts. Dar de baja una '
                .'tarjeta corta la acumulación y el canje, pero conserva el saldo.',
            'expiryEnabled' => $this->admin->rule(LoyaltyRule::CADUCIDAD_ACTIVA, '0') === '1',
            'pasivoTotal' => $this->admin->pasivoTotal(),
        ]);
    }

    public function adjust(Request $request, LoyaltyCard $card)
    {
        $data = $request->validate([
            'points' => ['required', 'numeric', 'not_in:0'],
            'reason_id' => ['required', 'exists:loyalty_reasons,id'],
            'note' => ['nullable', 'string', 'max:200'],
        ]);

        try {
            $this->admin->adjust($card, (float) $data['points'], (int) $data['reason_id'], $data['note'] ?? null);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['adjust' => $e->getMessage()]);
        }

        return back()->with('success', 'Ajuste aplicado.');
    }

    public function deactivate(Request $request, LoyaltyCard $card)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:120']]);

        try {
            $this->admin->deactivate($card, $data['reason']);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['card' => $e->getMessage()]);
        }

        return back()->with('success', 'Tarjeta dada de baja. El saldo se conserva; el beneficio queda cortado.');
    }

    public function reactivate(LoyaltyCard $card)
    {
        $this->admin->reactivate($card);

        return back()->with('success', 'Tarjeta reactivada.');
    }

    public function replace(Request $request, LoyaltyCard $card)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:160']]);

        $this->admin->registerReplacement($card, $data['reason']);

        return back()->with('success', 'Reposición registrada en la bitácora. El saldo no cambió.');
    }

    public function reverse(Request $request, LoyaltyPointMovement $movement)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:160']]);

        try {
            $this->admin->reverse($movement, $data['reason']);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['reverse' => $e->getMessage()]);
        }

        return back()->with('success', 'Movimiento reversado por contrapartida.');
    }

    /** Estado de cuenta de UNA tarjeta (JSON), para poder reversar un movimiento. */
    public function movements(LoyaltyCard $card)
    {
        $movimientos = $card->movements()
            ->with('user:id,name')
            ->orderByDesc('id')
            ->limit(60)
            ->get()
            ->map(fn (LoyaltyPointMovement $m) => [
                'id' => $m->id,
                // Fecha formateada en SERVIDOR: `occurred_on` es date y dejar que el
                // navegador la interprete corre el día.
                'date' => $m->occurred_on?->toDateString() ?? $m->created_at?->toDateString(),
                'type' => $m->type,
                'points' => round((float) $m->points, 2),
                'concept' => $m->concept ?? '—',
                'user' => $m->user?->name ?? '—',
                'is_reversal' => $m->reverses_movement_id !== null,
                'reverses_movement_id' => $m->reverses_movement_id,
            ]);

        $reversados = LoyaltyPointMovement::whereIn('reverses_movement_id', $movimientos->pluck('id'))
            ->pluck('reverses_movement_id')
            ->all();

        return response()->json([
            'balance' => $card->balance(),
            'movements' => $movimientos->map(fn ($m) => $m + [
                'already_reversed' => in_array($m['id'], $reversados, true),
            ])->values(),
        ]);
    }

    /** SIMULACIÓN de caducidad: no toca un solo saldo. */
    public function simulateExpiry(Request $request)
    {
        $data = $request->validate([
            'months' => ['required', 'integer', 'min:1', 'max:60'],
        ]);

        return response()->json(
            $this->admin->simulateExpiry(Carbon::today(), (int) $data['months'])
        );
    }

    public function applyExpiry(Request $request)
    {
        $data = $request->validate([
            'run_id' => ['required', 'integer'],
            'confirm' => ['required', 'string'],
        ]);

        try {
            $resultado = $this->admin->applyExpiry((int) $data['run_id'], $data['confirm']);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['expiry' => $e->getMessage()]);
        }

        return back()->with('success', 'Caducidad aplicada: lote '.$resultado['batch'].', '.$resultado['patients'].' paciente(s).');
    }
}
