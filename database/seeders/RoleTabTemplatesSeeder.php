<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\RoleViewSetting;
use App\Models\Setting;
use Illuminate\Database\Seeder;

/**
 * Plantillas por ROL de las pestañas del folio de Procedimientos (anti-saturación,
 * decisión del responsable del producto 2026-08-07 tras una demostración: "activarlas o
 * desactivarlas dependiendo del usuario; solo admin verá todo").
 *
 * Escribe `role_view_settings` (capacidad 'ver') para las vistas `proc.*` del
 * ViewRegistry: cada rol arranca viendo SOLO las pestañas de su trabajo; el resto
 * queda apagado pero recuperable desde Configuración → Usuarios y permisos
 * (plantilla del rol u override por usuario). El ADMIN no se siembra: ViewAccess
 * ya le da todo.
 *
 * Idempotente con VERSIÓN: corre una vez por versión de la matriz y NO pisa los
 * ajustes que el hospital haga después en la UI. Para cambiar la matriz aquí,
 * subir VERSION.
 */
class RoleTabTemplatesSeeder extends Seeder
{
    private const VERSION = 2;

    private const VERSION_KEY = 'role_tab_templates_version';

    /** Las 22 pestañas registradas del folio (ViewRegistry proc.*, sin el prefijo). */
    private const TABS = [
        'interpretacion', 'residente', 'materiales', 'solicitud', 'anestesia',
        'checklist', 'consentimientos', 'notasqx', 'enfermeria', 'admision',
        'laboratorios', 'archivos', 'ingreso', 'preoperatoria', 'evoluciones',
        'egreso', 'kardex', 'recetas', 'fotografias', 'implantes',
        'histopatologia', 'dieta',
    ];

    /** Núcleo clínico quirúrgico: todo menos operación de enfermería/insumos/admisión. */
    private const CLINICO = [
        'interpretacion', 'residente', 'solicitud', 'anestesia', 'checklist',
        'consentimientos', 'notasqx', 'laboratorios', 'archivos', 'ingreso',
        'preoperatoria', 'evoluciones', 'egreso', 'recetas', 'fotografias',
        'implantes', 'histopatologia', 'dieta',
    ];

    /**
     * Médico tratante (decisión del responsable del producto 2026-08-13, v2 de la matriz): el núcleo clínico
     * MENOS lo que no llena él. Fuera 'interpretacion' y 'residente' (herencia de la
     * radiología/docencia del RIS de origen, ajena al tratante) y fuera 'anestesia', 'checklist' y
     * 'consentimientos', que capturan anestesiología, quirófano y admisión. Las pestañas
     * siguen existiendo y el rol que sí las opera las conserva.
     */
    private const TRATANTE = [
        'solicitud', 'notasqx', 'laboratorios', 'archivos', 'ingreso',
        'preoperatoria', 'evoluciones', 'egreso', 'recetas', 'fotografias',
        'implantes', 'histopatologia', 'dieta',
    ];

    /**
     * Matriz rol → pestañas visibles. Criterio: la pestaña aparece si es parte del
     * trabajo diario del rol; lo demás se apaga (sigue existiendo y el admin puede
     * reactivarlo por plantilla u override).
     */
    private function matrix(): array
    {
        return [
            // Administrativo: soporte de cuenta/expediente, no clínico.
            UserRole::ADMINISTRATIVO->value => ['solicitud', 'admision', 'consentimientos', 'materiales', 'archivos'],
            // Médicos tratantes (interno y externo): documentan su acto médico, no el de otros.
            UserRole::MEDICO->value => self::TRATANTE,
            UserRole::DOCTOR_EXTERNO->value => self::TRATANTE,
            // Cirujano: núcleo clínico completo — sí entra a cirugía segura y consulta anestesia.
            UserRole::CIRUJANO->value => self::CLINICO,
            // Técnico (apoyo/laboratorio): captura y adjuntos.
            UserRole::TECNICO->value => ['solicitud', 'laboratorios', 'archivos', 'materiales'],
            // Capturista: captura inicial en modo solo-agregar.
            UserRole::CAPTURISTA->value => ['solicitud', 'admision', 'consentimientos', 'archivos', 'laboratorios'],
            // Dependencia (convenio/aseguradora): resultado y soporte documental.
            UserRole::DEPENDENCIA->value => ['interpretacion', 'solicitud', 'archivos'],
            // Docencia (legado radiología, en retiro): práctica de interpretación.
            UserRole::RADIOLOGO_MAESTRO->value => ['interpretacion', 'residente', 'solicitud', 'laboratorios', 'archivos'],
            UserRole::RADIOLOGO_RESIDENTE->value => ['interpretacion', 'residente', 'solicitud', 'laboratorios', 'archivos'],
            // Anestesiólogo: valoración pre + transanestésico + cirugía segura.
            UserRole::ANESTESIOLOGO->value => ['solicitud', 'anestesia', 'checklist', 'consentimientos', 'preoperatoria', 'laboratorios'],
            // Enfermería: hoja de enfermería, kárdex/MAR, insumos y logística del piso.
            UserRole::ENFERMERIA->value => ['solicitud', 'enfermeria', 'kardex', 'recetas', 'materiales', 'checklist', 'admision', 'dieta', 'archivos'],
        ];
    }

    public function run(): void
    {
        if ((int) Setting::get(self::VERSION_KEY, 0) >= self::VERSION) {
            return; // ya sembrada esta versión; no pisar ajustes hechos en la UI
        }

        foreach ($this->matrix() as $role => $visibles) {
            foreach (self::TABS as $tab) {
                RoleViewSetting::updateOrCreate(
                    ['role' => $role, 'view_key' => 'proc.'.$tab, 'capability' => 'ver'],
                    ['enabled' => in_array($tab, $visibles, true)],
                );
            }
        }

        Setting::set(self::VERSION_KEY, self::VERSION);
    }
}
