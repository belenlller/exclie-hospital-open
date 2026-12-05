<?php

namespace App\Domain\Signing\Services\Snapshotters;

use App\Domain\Signing\Services\SnapshotParts;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Constancia médica (estancia hospitalaria, asistencia, reposo). El periodo de reposo es lo único de su contenido que
 * muestra la verificación pública (no es dato clínico).
 */
final class MedicalCertificateSnapshotter extends NarrativeSnapshotter
{
    public function type(): string
    {
        return 'medical_certificate';
    }

    public function series(): string
    {
        return 'CM';
    }

    public static function rules(): array
    {
        return [
            'destinatario' => ['nullable', 'string', 'max:200'],
            'cuerpo' => ['required', 'string', 'min:10', 'max:10000'],
            'reposo_desde' => ['nullable', 'date', 'required_with:reposo_hasta'],
            'reposo_hasta' => ['nullable', 'date', 'after_or_equal:reposo_desde'],
        ];
    }

    protected function content(User $doctor, Model $source, array $input): array
    {
        return SnapshotParts::compact([
            'titulo' => 'Constancia médica',
            'destinatario' => trim((string) ($input['destinatario'] ?? '')) ?: 'A quien corresponda',
            'secciones' => SnapshotParts::sections([SnapshotParts::section('Constancia', $input['cuerpo'] ?? '')]),
            'reposo_desde' => ! empty($input['reposo_desde']) ? Carbon::parse($input['reposo_desde'])->format('Y-m-d') : null,
            'reposo_hasta' => ! empty($input['reposo_hasta']) ? Carbon::parse($input['reposo_hasta'])->format('Y-m-d') : null,
        ]);
    }
}
