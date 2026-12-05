<?php

namespace App\Http\Controllers;

use App\Models\Client;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Directorio de clientes fiscales (receptores CFDI). Cliente ≠ Paciente; reutilizables.
 */
class ClientController extends Controller
{
    /** Búsqueda en el directorio (por RFC o razón social). Para el selector al facturar. */
    public function index(Request $request)
    {
        // Revisión de seguridad 2026-11-25: sin texto devolvía los primeros 50 receptores (RFC,
        // razón social, correo y régimen) a cualquiera que facture. El selector ya pide 2 letras;
        // el servidor también, sin comodines de LIKE, y con menos filas.
        $q = trim(str_replace(['%', '_'], '', (string) $request->query('q', '')));
        if (mb_strlen($q) < 2) {
            return response()->json([]);
        }

        $clients = Client::query()
            ->where('active', true)
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($w) use ($q) {
                    $w->where('legal_name', 'like', "%{$q}%")
                        ->orWhere('tax_id', 'like', "%{$q}%");
                });
            })
            ->orderBy('legal_name')
            ->limit(20)
            ->get(['id', 'legal_name', 'tax_id', 'tax_system', 'zip', 'email', 'default_cfdi_use', 'patient_id', 'payer_id']);

        return response()->json($clients);
    }

    public function store(Request $request)
    {
        $validated = $this->validatePayload($request);
        $validated['created_by'] = Auth::id();

        $client = Client::create($validated);

        return response()->json($client, 201);
    }

    public function update(Request $request, Client $client)
    {
        $validated = $this->validatePayload($request, $client->id);
        // Si cambian datos fiscales, invalidar el cache de Facturapi (se recreará al facturar).
        if ($client->tax_id !== ($validated['tax_id'] ?? $client->tax_id)) {
            $validated['facturapi_customer_id'] = null;
        }
        $client->update($validated);

        return response()->json($client);
    }

    private function validatePayload(Request $request, ?int $ignoreId = null): array
    {
        return $request->validate([
            'legal_name' => 'required|string|max:255',
            'tax_id' => 'required|string|max:13',
            'tax_system' => 'required|string|max:8',     // c_RegimenFiscal
            'zip' => 'required|string|size:5',            // CP fiscal
            'email' => 'nullable|email|max:255',
            'default_cfdi_use' => 'required|string|max:8', // c_UsoCFDI
            'patient_id' => 'nullable|exists:patients,id',
            'payer_id' => 'nullable|exists:payers,id',
        ]);
    }
}
