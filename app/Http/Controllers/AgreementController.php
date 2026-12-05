<?php

namespace App\Http\Controllers;

use App\Models\Payer;
use Inertia\Inertia;
use Inertia\Response;

/**
 * CONVENIOS — consulta de SOLO LECTURA.
 *
 * La SPEC de la clínica (§2) dice que Admisión «visualiza convenios». Los convenios viven
 * dentro de Catálogos, y esa pantalla tiene un solo gate —`gestionar-catalogos`— tanto para
 * ver como para editar: dárselo a Admisión le habría abierto servicios, precios y todo lo
 * demás con permiso de escritura. Se prefirió dejar el hueco a la vista antes que conceder
 * de más para cumplir una casilla; esta pantalla lo cierra bien.
 *
 * No hay alta, ni edición, ni baja: este controlador sólo tiene `index`. Quien administra
 * convenios sigue haciéndolo en Catálogos.
 */
class AgreementController extends Controller
{
    public function index(): Response
    {
        $convenios = Payer::orderBy('name')->get()->map(fn (Payer $p) => [
            'id' => $p->id,
            'name' => $p->name,
            'entity_type_label' => $p->entityTypeLabel(),
            'agreement_type_label' => $p->agreementTypeLabel(),
            'vigente' => $p->estaVigente(),
            'active' => (bool) $p->active,
            'contact_name' => $p->contact_name,
            'phone' => $p->phone,
            'email' => $p->email,
            'notes' => $p->notes,
        ])->values();

        return Inertia::render('Agreements', ['convenios' => $convenios]);
    }
}
