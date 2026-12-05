<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Cierre de auditoría: los impresos/PDF/recibo de PHI vivían solo bajo `auth`
 * (sin gate `can:`), de modo que cualquier usuario autenticado los alcanzaba por ID.
 * Estas rutas ahora exigen middleware `can:` acorde al módulo:
 *   - payments/{id}/receipt        → can:cobrar
 *   - interpretations/{id}/pdf      → can:ver-interpretaciones
 *   - interpretations/{id}/email    → can:ver-interpretaciones
 *   - clinical-notes/{id}/print     → can:ver-interpretaciones
 *
 * El middleware corre ANTES del controlador: un rol sin el gate recibe 403 sin
 * importar si el {id} existe. Un rol con el gate NUNCA recibe 403 (puede 404/500
 * después por datos del demo, pero jamás por autorización de rol).
 */
class PhiPrintRouteGatesTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    private function user(UserRole $role): User
    {
        // Se crea directo (no via factory): la tabla `users` de HIS no tiene
        // `email_verified_at`, columna que el UserFactory por defecto sí escribe.
        return User::forceCreate([
            'name' => 'Test '.$role->name,
            'email' => 'u'.(++self::$seq).'@test.local',
            'password' => bcrypt('secret'),
            'role' => $role,
            'active' => true,
        ]);
    }

    // --- payments/{id}/receipt → can:cobrar -------------------------------------

    public function test_dependencia_no_puede_imprimir_recibo_de_pago(): void
    {
        // DEPENDENCIA (aseguradora externa) no está en el gate `cobrar`.
        $this->actingAs($this->user(UserRole::DEPENDENCIA))
            ->get('/payments/1/receipt')
            ->assertForbidden();
    }

    public function test_recepcion_pasa_el_gate_de_recibo_de_pago(): void
    {
        $this->assertNotForbidden(
            $this->actingAs($this->user(UserRole::RECEPCION))->get('/payments/1/receipt')->status()
        );
    }

    // --- interpretations/{id}/pdf y /email → can:ver-interpretaciones -----------

    public function test_recepcion_no_alcanza_el_pdf_de_interpretacion(): void
    {
        // RECEPCION no está en el gate `ver-interpretaciones`.
        $this->actingAs($this->user(UserRole::RECEPCION))
            ->get('/interpretations/1/pdf')
            ->assertForbidden();
    }

    public function test_recepcion_no_puede_enviar_por_correo_el_pdf(): void
    {
        $this->actingAs($this->user(UserRole::RECEPCION))
            ->post('/interpretations/1/email')
            ->assertForbidden();
    }

    public function test_medico_pasa_el_gate_del_pdf_de_interpretacion(): void
    {
        $this->assertNotForbidden(
            $this->actingAs($this->user(UserRole::MEDICO))->get('/interpretations/1/pdf')->status()
        );
    }

    // --- clinical-notes/{id}/print → can:ver-interpretaciones -------------------

    public function test_recepcion_no_imprime_notas_clinicas_pero_medico_pasa(): void
    {
        // RECEPCION no está en `ver-interpretaciones` (sí lo está TECNICO, no RECEPCION).
        $this->actingAs($this->user(UserRole::RECEPCION))
            ->get('/clinical-notes/1/print')
            ->assertForbidden();

        $this->assertNotForbidden(
            $this->actingAs($this->user(UserRole::MEDICO))->get('/clinical-notes/1/print')->status()
        );
    }

    private function assertNotForbidden(int $status): void
    {
        $this->assertNotSame(403, $status, "El rol autorizado no debe recibir 403 (recibió {$status}).");
    }

    // --- Cobertura estructural del criterio de M-004 -----------------------------
    //
    // Los 4 tests de arriba prueban el 403 EN CALIENTE, pero solo sobre rutas de
    // parámetro plano ({id}); las rutas con route-model-binding ({invoice}, {report},
    // {patient}, {quote}, {labOrder}) devolverían 404 antes del gate con BD vacía
    // (SubstituteBindings corre antes que Authorize), lo que haría frágil un test de
    // respuesta. El criterio de aceptación de M-004 es exactamente "cada ruta de
    // impresión/PDF/receipt lleva middleware can: acorde al módulo": se verifica de
    // forma determinista inspeccionando el middleware REUNIDO (incluye el de grupo)
    // de cada ruta por nombre. Este test es el candado anti-regresión de la meta:
    // si alguien registra un impreso/PDF/export de PHI sin su gate, o lo saca del
    // grupo gateado, aquí truena.
    //
    // Mapa ruta→gate (verificado en routes/web.php):
    private const PHI_PRINT_ROUTES = [
        'payments.receipt'                => 'can:cobrar',
        'invoices.pdf'                    => 'can:facturar',
        'invoices.xml'                    => 'can:facturar',
        'quotes.print'                    => 'can:facturar',
        'insurance-reports.template-pdf'  => 'can:ver-interpretaciones',
        'insurance-reports.download'      => 'can:ver-interpretaciones',
        'interpretations.pdf'             => 'can:ver-interpretaciones',
        'interpretations.email'           => 'can:ver-interpretaciones',
        'expediente.notes.print'          => 'can:ver-interpretaciones',
        'labs.print'                      => 'can:ver-interpretaciones',
        // Impresos del procedimiento sobre membrete (grupo proc.print.*, todos PHI).
        'proc.print.anestesia'            => 'can:ver-interpretaciones',
        'proc.print.valoracion-preanestesica' => 'can:ver-interpretaciones',
        'proc.print.ucpa'                 => 'can:ver-interpretaciones',
        'proc.print.nota-quirurgica'      => 'can:ver-interpretaciones',
        'proc.print.notas-clinicas'       => 'can:ver-interpretaciones',
        'proc.print.receta'               => 'can:ver-interpretaciones',
        'proc.print.enfermeria'           => 'can:ver-interpretaciones',
        'proc.print.material-esteril'     => 'can:ver-interpretaciones',
        'proc.print.indicadores-esterilizacion' => 'can:ver-interpretaciones',
        // F3c — formatos de enfermería, historia clínica e indicaciones (p. 8-26).
        'proc.print.historia-clinica'         => 'can:ver-interpretaciones',
        'proc.print.registro-enfermeria'      => 'can:ver-interpretaciones',
        'proc.print.registro-transoperatorio' => 'can:ver-interpretaciones',
        'proc.print.corta-estancia'           => 'can:ver-interpretaciones',
        'proc.print.indicaciones'             => 'can:ver-interpretaciones',
        'reports.export'                  => 'can:ver-reportes',
        'patients.statement'              => 'can:ver-pacientes',
        'patients.export'                 => 'can:ver-pacientes',     // ARCO / portabilidad LFPDPPP
        'expediente.files.download'       => 'can:ver-pacientes',
        'agendaqx.bitacora'               => 'can:ver-agenda-qx',
    ];

    public function test_toda_ruta_de_impresion_pdf_o_export_de_phi_lleva_su_gate_de_modulo(): void
    {
        foreach (self::PHI_PRINT_ROUTES as $routeName => $expectedGate) {
            $route = Route::getRoutes()->getByName($routeName);
            $this->assertNotNull($route, "La ruta '{$routeName}' no está registrada.");

            $this->assertContains(
                $expectedGate,
                $route->gatherMiddleware(),
                "La ruta de PHI '{$routeName}' debe llevar el middleware '{$expectedGate}' (impreso/PDF/export sin gate = IDOR por ID)."
            );
        }
    }
}
