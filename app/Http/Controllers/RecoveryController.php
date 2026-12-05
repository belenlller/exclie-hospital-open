<?php

namespace App\Http\Controllers;

use App\Domain\Clinical\AnesthesiaCapture;
use App\Models\AuditLog;
use App\Models\RecoveryRecord;
use App\Models\Setting;
use App\Models\Study;
use App\Services\DocumentSealService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Recuperación post-anestésica (UCPA): formatos de la clínica p.15-16 (NOM-006).
 *
 * Reglas de inmutabilidad (NOM-004):
 *  - Cada nota (enfermería / anestésica) se FIRMA por separado; firmada, ya no cambia.
 *  - Autorizar el egreso finaliza y sella el registro completo; después nada se edita.
 *
 * Criterio de egreso: «mínimo 8, salvo indicación del médico» (formato p.16). Es un ajuste
 * (`aldrete_alta_minimo`). Egresar por debajo NO se bloquea —la decisión es del médico—, pero
 * queda el aviso, el motivo y su renglón propio en la bitácora.
 */
class RecoveryController extends Controller
{
    public function upsert(Request $request, int $studyId)
    {
        $study = Study::findOrFail($studyId);
        Gate::authorize('view', $study);

        $validated = $request->validate([
            'aldrete_version' => 'nullable|in:' . implode(',', array_keys(RecoveryRecord::VERSIONS)),
            'room' => 'nullable|string|max:30',
            'arrival_time' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'venous_access' => 'nullable|array',
            'venous_access.site' => 'nullable|string|max:80',
            'venous_access.gauge' => 'nullable|string|max:20',
            'venous_access.installed_on' => 'nullable|date',
            'foley' => 'nullable|string|max:120',
            'drain_type' => 'nullable|string|max:120',
            'intervals' => 'nullable|array',
            'nursing_note' => 'nullable|string|max:5000',
            'anesthesia_note' => 'nullable|string|max:5000',
            'sign' => 'nullable|in:nursing,anesthesia',
            'authorize_discharge' => 'nullable|boolean',
            'discharge_authorized_name' => 'nullable|string|max:150',
            'discharge_override_reason' => 'nullable|string|max:1000',
        ]);

        $record = RecoveryRecord::firstOrNew(['study_id' => $study->id]);
        if ($record->finalized_at) {
            return back()->withErrors(['error' => 'La recuperación ya tiene egreso autorizado: el registro es inmutable.']);
        }

        // Una nota firmada no se reescribe. Se rechaza en vez de ignorarse: si alguien la
        // cambió en pantalla, debe saber que no se guardó.
        foreach (['nursing' => 'nursing_note', 'anesthesia' => 'anesthesia_note'] as $who => $field) {
            if ($record->{"{$who}_signed_at"} && $request->has($field)
                && (string) $request->input($field) !== (string) $record->{$field}) {
                throw ValidationException::withMessages([$field => 'La nota ya está firmada y no puede modificarse.']);
            }
        }

        $version = $validated['aldrete_version'] ?? $record->aldrete_version ?? 'clasico';

        $capture = new AnesthesiaCapture();
        $intervals = $request->has('intervals')
            ? $capture->clean($request->input('intervals'), ['list', AnesthesiaCapture::intervalRowSchema(), 40], 'intervals')
            : ($record->intervals ?? []);
        $capture->throwIfInvalid();
        // Un intervalo agregado sin ningún dato (solo momento y hora) no se guarda.
        $intervals = array_values(array_filter($intervals,
            fn ($row) => array_filter(\Illuminate\Support\Arr::except($row, ['moment', 't', 'total']), fn ($v) => $v !== null && $v !== '')));
        // Total por intervalo: SIEMPRE server-side, con los rubros de la versión elegida.
        $intervals = array_map(fn ($row) => [...$row, 'total' => RecoveryRecord::intervalTotal($row, $version)], $intervals);

        $record->fill([
            ...collect($validated)->except(['intervals', 'sign', 'authorize_discharge', 'aldrete_version'])
                ->reject(fn ($v, $k) => in_array($k, ['nursing_note', 'anesthesia_note'], true) && $record->{str_replace('_note', '', $k) . '_signed_at'})
                ->all(),
            'aldrete_version' => $version,
            'intervals' => $intervals,
        ]);

        $sign = $validated['sign'] ?? null;
        if ($sign) {
            if (blank($record->{"{$sign}_note"})) {
                throw ValidationException::withMessages(["{$sign}_note" => 'No se puede firmar una nota vacía.']);
            }
            if (! $record->{"{$sign}_signed_at"}) {
                $record->{"{$sign}_signed_by"} = Auth::id();
                $record->{"{$sign}_signed_at"} = Carbon::now();
            }
        }

        $min = RecoveryRecord::minScore();
        $score = $record->exitScore();
        $belowMin = false;
        $authorize = ! empty($validated['authorize_discharge']);
        if ($authorize) {
            if ($score === null) {
                throw ValidationException::withMessages(['intervals' => 'Califique el Aldrete (al menos el renglón de salida) antes de autorizar el egreso.']);
            }
            $belowMin = $score < $min;
            $record->discharge_authorized_name = ($validated['discharge_authorized_name'] ?? null) ?: Auth::user()?->name;
            $record->discharge_authorized_by = Auth::id();
            $record->discharge_authorized_at = Carbon::now();
            $record->discharge_score = $score;
            $record->discharge_min_score = $min;
            $record->finalized_at = Carbon::now();
        }

        DB::transaction(function () use ($record, $study, $request, $authorize, $belowMin, $score, $min, $sign) {
            $record->save();

            if ($authorize) {
                app(DocumentSealService::class)->sealDocument($record);
            }

            $base = [
                'user_id' => Auth::id(), 'patient_id' => $study->patient_id, 'study_id' => $study->id,
                'model_type' => RecoveryRecord::class, 'model_id' => $record->id,
                'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
            ];
            AuditLog::create($base + [
                'action' => $authorize ? 'RECOVERY_DISCHARGE' : ($sign ? 'RECOVERY_SIGN_' . strtoupper($sign) : 'RECOVERY_SAVE'),
                'description' => "Recuperación del estudio #{$study->id}" . ($score !== null ? " (Aldrete {$score})" : ''),
            ]);
            if ($belowMin) {
                AuditLog::create($base + [
                    'action' => 'RECOVERY_DISCHARGE_BELOW_MIN',
                    'description' => "Egreso de recuperación con Aldrete {$score} < mínimo {$min}. Motivo: "
                        . ($record->discharge_override_reason ?: 'sin motivo registrado'),
                ]);
            }
        });

        if ($authorize) {
            // No hay flash de «aviso» en la app: el aviso ámbar ya se mostró en pantalla antes de
            // autorizar; aquí solo se confirma, diciendo que quedó en bitácora.
            return back()->with('success', $belowMin
                ? "AVISO: egreso autorizado con Aldrete {$score}, por debajo del mínimo ({$min}). Quedó registrado en bitácora."
                : 'Egreso de recuperación autorizado. Registro finalizado.');
        }

        return back()->with('success', $sign ? 'Nota firmada.' : 'Recuperación guardada.');
    }

    /** Mínimo de Aldrete para egreso de recuperación (ajuste del sistema; solo admin). */
    public function updateMinScore(Request $request)
    {
        $data = $request->validate(['aldrete_alta_minimo' => 'required|integer|min:0|max:10']);
        $before = RecoveryRecord::minScore();
        Setting::set(RecoveryRecord::MIN_SETTING, $data['aldrete_alta_minimo']);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'SETTING_ALDRETE_MIN',
            'description' => "Mínimo de Aldrete para egreso de recuperación: {$before} → {$data['aldrete_alta_minimo']}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return back()->with('success', 'Mínimo de Aldrete para egreso actualizado.');
    }
}
