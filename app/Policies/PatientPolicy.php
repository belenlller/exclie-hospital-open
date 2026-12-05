<?php

namespace App\Policies;

use App\Models\Patient;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Autorización A NIVEL DE OBJETO para el expediente del paciente (cierre de auditoría IDOR).
 *
 *  - Roles con la pantalla Pacientes (Admisión, administración, quirúrgicos, técnico) acceden al
 *    expediente de los pacientes de SU UNIDAD (revisión de seguridad 2026-11-25): el paciente no
 *    guarda unidad, así que se alcanza por sus EPISODIOS, con el mismo criterio de unidad que
 *    `StudyPolicy` y que las pantallas de Urgencias y Consulta Externa:
 *      · un procedimiento (`studies`) de la unidad;
 *      · una visita de Urgencias de la unidad (o sin unidad, dato viejo);
 *      · una cita de Consulta Externa de la unidad, o sin unidad y en un consultorio de la unidad
 *        (o sin unidad por ningún lado, dato viejo).
 *    Quien ve todas las unidades (`scope.todas_unidades`) alcanza a todos.
 *  - PACIENTE SIN NINGÚN EPISODIO (recién dado de alta, o que aún no viene): lo alcanza cualquier
 *    unidad con la pantalla Pacientes. Así Admisión lo sigue viendo y corrigiendo entre el alta y
 *    su primera cita o ingreso, sin guardar una unidad que el esquema no tiene; en cuanto tiene un
 *    episodio queda en la unidad de ese episodio. Es la misma regla que `UnitScope` para un
 *    registro sin unidad: compartido.
 *  - Médicos sin esa pantalla: solo pacientes con un procedimiento que `StudyPolicy` les deja ver
 *    (unidad, y «solo mis asignados» si no ven todos los procedimientos).
 *  - Cualquier otro rol autenticado (p. ej. DEPENDENCIA, que sí pasa el gate de lectura
 *    ver-interpretaciones) queda FUERA del expediente.
 *
 * `constrain()` es la regla como filtro de consulta y `view()` la usa tal cual: la lista no puede
 * enseñar lo que el acceso por número negaría, ni al revés.
 */
class PatientPolicy
{
    public function view(User $user, Patient $patient): bool
    {
        return self::constrain(Patient::query()->whereKey($patient->getKey()), $user)->exists();
    }

    /**
     * Corregir la FICHA del paciente (datos de identificación, contacto, antecedentes del
     * alta). M7, revisión 2026-11-23: antes no existía y `POST /patients` con un `id` editaba
     * con solo poder dar de alta. Hace falta alcanzar el expediente y el permiso transversal
     * de editar (fuera capturista «solo agregar» y dependencia); la capacidad fina de la
     * pantalla (`menu.pacientes|editar`) la exige además el controlador.
     */
    public function update(User $user, Patient $patient): bool
    {
        return $this->view($user, $patient) && $user->can('editar');
    }

    /** ¿Ve a todos los pacientes sin filtro? (el atajo que usan los listados para no subconsultar). */
    public static function seesAll(User $user): bool
    {
        if (StudyPolicy::excluded($user)) {
            return false;
        }
        if ($user->can('ver-pacientes')) {
            return $user->seesAllBranches();
        }

        return $user->can('ver-interpretaciones') && $user->seesAllStudies() && $user->seesAllBranches();
    }

    /** El criterio de `view()` como filtro sobre `patients`. */
    public static function constrain(Builder $patients, User $user): Builder
    {
        if (StudyPolicy::excluded($user)) {
            return $patients->whereRaw('1 = 0');
        }
        if (self::seesAll($user)) {
            return $patients;
        }
        $id = $patients->qualifyColumn('id');

        if ($user->can('ver-pacientes')) {
            $b = $user->branch_id ?? -1;

            return $patients->where(function (Builder $q) use ($id, $b) {
                $q->whereExists(fn ($s) => $s->select(DB::raw(1))->from('studies')
                    ->whereColumn('studies.patient_id', $id)->where('studies.branch_id', $b))
                    ->orWhereExists(fn ($s) => $s->select(DB::raw(1))->from('emergency_visits')
                        ->whereColumn('emergency_visits.patient_id', $id)
                        ->where(fn ($w) => $w->where('emergency_visits.branch_id', $b)->orWhereNull('emergency_visits.branch_id')))
                    ->orWhereExists(fn ($s) => $s->select(DB::raw(1))->from('appointments')
                        ->whereColumn('appointments.patient_id', $id)
                        ->where(fn ($w) => $w->where('appointments.branch_id', $b)
                            ->orWhere(fn ($n) => $n->whereNull('appointments.branch_id')->where(fn ($r) => $r
                                ->whereNull('appointments.consulting_room_id')
                                ->orWhereExists(fn ($c) => $c->select(DB::raw(1))->from('consulting_rooms')
                                    ->whereColumn('consulting_rooms.id', 'appointments.consulting_room_id')
                                    ->where(fn ($x) => $x->where('consulting_rooms.branch_id', $b)->orWhereNull('consulting_rooms.branch_id')))))))
                    // Sin ningún episodio: compartido (ver el comentario de la clase).
                    ->orWhere(fn ($n) => $n
                        ->whereNotExists(fn ($s) => $s->select(DB::raw(1))->from('studies')->whereColumn('studies.patient_id', $id))
                        ->whereNotExists(fn ($s) => $s->select(DB::raw(1))->from('emergency_visits')->whereColumn('emergency_visits.patient_id', $id))
                        ->whereNotExists(fn ($s) => $s->select(DB::raw(1))->from('appointments')->whereColumn('appointments.patient_id', $id)));
            });
        }

        if ($user->can('ver-interpretaciones')) {
            return $patients->whereHas('studies', function (Builder $estudios) use ($user) {
                StudyPolicy::constrain($estudios, $user);
                // Como antes: sin «ver todos los procedimientos», solo donde es el médico asignado.
                if (! $user->seesAllStudies()) {
                    $estudios->where($estudios->qualifyColumn('radiologist_id'), $user->id);
                }
            });
        }

        return $patients->whereRaw('1 = 0');
    }
}
