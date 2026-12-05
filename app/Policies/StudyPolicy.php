<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Study;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Autorización A NIVEL DE OBJETO para el procedimiento troncal (cierre de auditoría IDOR:
 * impresos/PDF/informes eran accesibles por ID con solo un gate de rol). Espeja el scoping
 * que ya aplican las bandejas (worklist/procedimientos):
 *
 *  - Sucursal: sin el permiso "ver todas las unidades", el usuario solo alcanza estudios
 *    de SU unidad (User::scopedBranch endurece igual: sin unidad asignada → sin alcance).
 *  - Médico asignado: un médico sin "ver-todos-estudios" solo alcanza los procedimientos
 *    donde es el médico asignado (radiologist_id), igual que su bandeja.
 *  - DEPENDENCIA (convenio/aseguradora): fuera del procedimiento, igual que `PatientPolicy`
 *    la deja fuera del expediente (revisión 2026-11-23, hallazgo A2). El rol no tiene vínculo
 *    con su pagador en el esquema (`users` no guarda convenio), así que no hay forma honesta
 *    de acotarla a «sus» estudios: veía fotos clínicas, impresos y la bandeja completa de su
 *    unidad. Si un día se liga la cuenta a su convenio, este es el punto único donde abrirle
 *    solo lo suyo, en `view()` y en `constrain()` a la vez.
 */
class StudyPolicy
{
    /** Roles de médico de planta: sin «ver todos los procedimientos» quedan a sus asignados. */
    private const ASSIGNED_ONLY_ROLES = [
        UserRole::MEDICO, UserRole::DOCTOR_EXTERNO,
        UserRole::RADIOLOGO_MAESTRO, UserRole::RADIOLOGO_RESIDENTE,
    ];

    public function view(User $user, Study $study): bool
    {
        if (self::excluded($user)) {
            return false;
        }

        // Candado por unidad (mismo criterio que User::scopedBranch()).
        if (! $user->seesAllBranches() && $study->branch_id !== ($user->branch_id ?? -1)) {
            return false;
        }

        // Candado "solo mis asignados" de los médicos (paridad con la bandeja de Procedimientos).
        if (self::onlyAssigned($user)) {
            return $study->radiologist_id === $user->id;
        }

        return true;
    }

    /**
     * PDF de resultados por la puerta del PORTAL (`/resultados/pdf/{id}`) para personal de la
     * casa (revisión 2026-11-25). `ResultPortalController::downloadPdf` preguntaba por esta
     * habilidad y el método no existía: Laravel la negaba siempre y el personal recibía 403 aun
     * alcanzando el procedimiento (falla cerrada, no fuga). Pide lo mismo que el PDF interno
     * (`interpretations.pdf`): alcanzar el procedimiento, el gate de Procedimientos y ver el
     * diagnóstico o la Lista de Trabajo.
     */
    public function viewResults(User $user, Study $study): bool
    {
        return $this->view($user, $study)
            && $user->can('ver-interpretaciones')
            && (\App\Support\ViewAccess::allows($user, 'proc.interpretacion') || \App\Support\ViewAccess::allows($user, 'menu.worklist'));
    }

    /**
     * Mandarle sus resultados al paciente (correo con el PDF, o el enlace del portal para
     * WhatsApp). Revisión 2026-11-25: lo hacía cualquiera que viera el procedimiento —
     * enfermería y almacén incluidos— aunque existe la acción «Entregar resultados» y nadie la
     * pedía. Ahora: alcanzar el procedimiento y, además, entregar resultados (Admisión) o
     * firmar el diagnóstico (el médico que lo aprueba).
     */
    public function shareResults(User $user, Study $study): bool
    {
        return $this->view($user, $study)
            && ($user->can('entregar-resultados') || $user->can('aprobar-interpretacion'));
    }

    /** ¿El rol queda fuera de todo procedimiento? (hoy: DEPENDENCIA, ver arriba). */
    public static function excluded(User $user): bool
    {
        return $user->role === UserRole::DEPENDENCIA;
    }

    /** ¿Solo alcanza los procedimientos donde es el médico asignado? */
    public static function onlyAssigned(User $user): bool
    {
        return in_array($user->role, self::ASSIGNED_ONLY_ROLES, true) && ! $user->seesAllStudies();
    }

    /**
     * El mismo criterio que `view()`, como filtro de consulta sobre `studies`. Lo usan los
     * listados que cuelgan de un procedimiento (dietas, interconsultas, la bandeja) para que
     * la lista no enseñe lo que el acceso por número negaría.
     */
    public static function constrain(Builder $studies, User $user): Builder
    {
        if (self::excluded($user)) {
            return $studies->whereRaw('1 = 0');
        }
        if (! $user->seesAllBranches()) {
            $studies->where($studies->qualifyColumn('branch_id'), $user->branch_id ?? -1);
        }
        if (self::onlyAssigned($user)) {
            $studies->where($studies->qualifyColumn('radiologist_id'), $user->id);
        }

        return $studies;
    }
}
