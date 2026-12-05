<?php

namespace App\Http\Controllers;

use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Services\FacturapiClient;
use App\Models\DiscountReason;
use App\Models\Emisor;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Configuración de emisores de CFDI y **autoservicio de CSD**: cada empresa sube/renueva su propio
 * Certificado de Sello Digital sin depender de nadie (el CSD caduca — autosuficiencia desde el día 1).
 *
 * MULTI-RFC: los emisores se agrupan en EMPRESAS de un nivel (`emisores.parent_id`).
 * La madre (`parent_id = NULL`) es el emisor por default del grupo; los hijos son los RFC
 * de cada médico, cada uno con sus datos fiscales y su CSD propio (los certificados van por RFC).
 */
class EmisorController extends Controller
{
    /** Columnas que la pantalla de configuración necesita de cada RFC. */
    private const COLUMNS = [
        'id', 'parent_id', 'name', 'rfc', 'razon_social', 'regimen_fiscal', 'codigo_postal',
        'calle', 'num_ext', 'num_int', 'colonia', 'municipio', 'estado', 'pais',
        'email', 'telefono', 'licencia_sanitaria', 'logo_path',
        'facturapi_organization_id', 'default_sat_product_key',
        'default_sat_unit_key', 'default_cfdi_use', 'series', 'active',
    ];

    public function index()
    {
        // Plano pero ordenado por grupo: cada madre seguida de sus RFC hijos. COALESCE
        // agrupa (mismo nombre en MySQL y en SQLite) y `parent_id` NULL ordena primero,
        // así la madre encabeza su grupo.
        $emisores = Emisor::orderByRaw('COALESCE(parent_id, id)')
            ->orderBy('parent_id')
            ->orderBy('name')
            ->get(self::COLUMNS);

        return Inertia::render('Emisores', [
            'emisores' => $emisores,
            'discountReasons' => DiscountReason::orderBy('sort_order')->orderBy('name')
                ->get(['id', 'name', 'active', 'sort_order']),
        ]);
    }

    /**
     * Alta de un RFC emisor.
     *  - Sin `parent_id` → nueva EMPRESA (grupo) y emisor por default de ese grupo.
     *  - Con `parent_id` → RFC HIJO de esa empresa (p. ej. el RFC de un médico).
     *
     * Los datos fiscales y el CSD se completan después en la misma pantalla: el alta solo
     * necesita el nombre, porque el RFC autoritativo lo confirma el CSD al subirse.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'parent_id' => 'nullable|integer|exists:emisores,id',
            'rfc' => 'nullable|string|max:13',
            'razon_social' => 'nullable|string|max:255',
            'regimen_fiscal' => 'nullable|string|max:5',
            'codigo_postal' => 'nullable|string|max:5',
            'series' => 'nullable|string|max:25',
        ]);

        // Jerarquía de UN nivel: un RFC hijo cuelga siempre de una empresa madre.
        if (! empty($validated['parent_id'])) {
            $parent = Emisor::findOrFail($validated['parent_id']);
            if (! $parent->isGroupParent()) {
                return back()->withErrors([
                    'emisor' => 'Un RFC hijo solo puede colgar de una empresa madre, no de otro RFC hijo.',
                ]);
            }
        }

        $emisor = Emisor::create(array_merge($validated, [
            'parent_id' => $validated['parent_id'] ?? null,
            'pais' => 'MEX',
            'active' => true,
        ]));

        return back()->with('success', $emisor->isGroupParent()
            ? "Empresa \"{$emisor->name}\" creada. Captura sus datos fiscales y sube su CSD."
            : "RFC \"{$emisor->name}\" agregado al grupo. Captura sus datos fiscales y sube su CSD.");
    }

    public function update(Request $request, Emisor $emisor)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'rfc' => 'nullable|string|max:13',
            'razon_social' => 'nullable|string|max:255',
            'regimen_fiscal' => 'nullable|string|max:5',
            'codigo_postal' => 'nullable|string|max:5',
            'calle' => 'nullable|string|max:255',
            'num_ext' => 'nullable|string|max:30',
            'num_int' => 'nullable|string|max:30',
            'colonia' => 'nullable|string|max:255',
            'municipio' => 'nullable|string|max:255',
            'estado' => 'nullable|string|max:255',
            'pais' => 'nullable|string|max:60',
            'email' => 'nullable|email|max:255',
            'telefono' => 'nullable|string|max:60',
            // Licencia sanitaria COFEPRIS del establecimiento: va al pie de todo impreso clínico.
            'licencia_sanitaria' => 'nullable|string|max:60',
            'default_sat_product_key' => 'required|string|max:16',
            'default_sat_unit_key' => 'required|string|max:16',
            'default_cfdi_use' => 'required|string|max:8',
            'series' => 'nullable|string|max:25',
            'active' => 'boolean',
        ]);
        $emisor->update($validated);

        return back()->with('success', 'Emisor actualizado.');
    }

    /** Sube/renueva el CSD del emisor (cer + key + contraseña) a su organización en Facturapi. */
    public function uploadCsd(Request $request, Emisor $emisor, FacturapiClient $facturapi)
    {
        // Revisión 2026-11-25 (B2): el CSD no se guarda aquí, va directo a la organización de
        // Facturapi; subirlo REEMPLAZA el certificado con el que timbra la casa. Con el acceso
        // rápido «Administrador» lo hacía cualquiera en internet. Mismo patrón que el correo y
        // la IA de la demo (`DemoOutbound`): una cuenta de demostración no toca Facturapi.
        if (\App\Support\DemoOutbound::aplica($request->user())) {
            return back()->withErrors(['csd' => 'En la demostración, las cuentas de prueba no cargan certificados de sello digital.']);
        }

        $request->validate([
            'cer' => 'required|file|max:10',   // .cer (KB)
            'key' => 'required|file|max:10',   // .key (KB)
            'password' => 'required|string',
        ]);

        if (! $emisor->facturapi_organization_id) {
            return back()->withErrors(['csd' => 'El emisor no tiene organización de Facturapi configurada.']);
        }

        try {
            $facturapi->uploadOrganizationCertificate(
                $emisor->facturapi_organization_id,
                file_get_contents($request->file('cer')->getRealPath()),
                file_get_contents($request->file('key')->getRealPath()),
                $request->string('password'),
            );

            // Sincronizar el RFC desde la organización (el CSD define el RFC del emisor).
            $org = $facturapi->getOrganization($emisor->facturapi_organization_id);
            if (! empty($org['legal']['tax_id'])) {
                $emisor->update(['rfc' => $org['legal']['tax_id']]);
            }
        } catch (BillingException $e) {
            return back()->withErrors(['csd' => $e->getMessage()]);
        }

        return back()->with('success', 'CSD cargado correctamente.');
    }
}
