<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * REPARACIÓN ÚNICA: el médico responsable del estudio, tomado del cirujano de la cirugía.
 *
 * ── DE DÓNDE SALE ────────────────────────────────────────────────────────────────────
 * Beta test del 03-sep-2026, BT-057 y BT-048. AgendaQX creaba el estudio SIN
 * `studies.radiologist_id` aunque la cirugía llevara cirujano asignado. Dos consecuencias que
 * parecían defectos distintos y eran el mismo hueco:
 *
 *  · La bandeja de Procedimientos y `StudyPolicy` filtran por ese campo cuando el usuario es
 *    médico y no tiene «ver todos los procedimientos». Resultado: el médico entraba con su
 *    cuenta y NO VEÍA NINGUNA de sus cirugías, ni podía imprimir nada del expediente (403).
 *    El único que podía trabajar el expediente era el administrador — y por eso la receta
 *    salía firmada por él.
 *  · Todos los reportes «por médico responsable» agrupaban el periodo entero bajo «—».
 *
 * `AgendaQxController` ya escribe el campo desde el 04-sep-2026. Esta migración repara lo que
 * quedó de antes, que es lo que la clínica tiene hoy en pantalla.
 *
 * ── QUÉ HACE, Y QUÉ NO ───────────────────────────────────────────────────────────────
 * Sólo rellena huecos: `WHERE radiologist_id IS NULL`. Jamás cambia un responsable ya asignado.
 * No inventa vínculos: si el cirujano del catálogo no tiene cuenta de usuario (`user_id`), el
 * estudio se queda como está y el reporte lo resuelve por nombre (`SabanaService` hace
 * `COALESCE(usuario, cirujano)`). El vínculo cuenta↔cirujano se administra desde
 * Catálogos → Personal quirúrgico; no se adivina aquí.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['studies', 'surgeries', 'surgeons'] as $tabla) {
            if (! Schema::hasTable($tabla)) {
                return;
            }
        }
        if (! Schema::hasColumn('surgeons', 'user_id') || ! Schema::hasColumn('studies', 'radiologist_id')) {
            return;
        }

        // Un estudio con más de una cirugía no debería existir, pero si existiera se toma la
        // primera por id: un responsable arbitrario es peor que ninguno, así que se resuelve
        // de forma determinista y no por el orden en que la base devuelva las filas.
        $pares = DB::table('surgeries')
            ->join('surgeons', 'surgeons.id', '=', 'surgeries.surgeon_id')
            ->join('studies', 'studies.id', '=', 'surgeries.study_id')
            ->whereNull('studies.radiologist_id')
            ->whereNotNull('surgeons.user_id')
            ->orderBy('surgeries.id')
            ->select('surgeries.study_id', 'surgeons.user_id')
            ->get()
            ->unique('study_id');

        foreach ($pares as $par) {
            DB::table('studies')
                ->where('id', $par->study_id)
                ->whereNull('radiologist_id')
                ->update(['radiologist_id' => $par->user_id]);
        }
    }

    /**
     * No se revierte.
     *
     * Deshacerlo significaría volver a dejar sin médico responsable a estudios que sí lo
     * tienen, y no hay forma de distinguir los que rellenó esta migración de los que la
     * clínica asignó después desde la pantalla. Un `down` que borra datos correctos es peor
     * que no tener `down`.
     */
    public function down(): void {}
};
