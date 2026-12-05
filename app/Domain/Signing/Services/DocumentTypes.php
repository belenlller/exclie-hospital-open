<?php

namespace App\Domain\Signing\Services;

use App\Domain\Signing\Contracts\DocumentSnapshotter;
use App\Domain\Signing\Services\Snapshotters\ClinicalNoteSnapshotter;
use App\Domain\Signing\Services\Snapshotters\ConsentSnapshotter;
use App\Domain\Signing\Services\Snapshotters\DischargeNoteSnapshotter;
use App\Domain\Signing\Services\Snapshotters\LabOrderSnapshotter;
use App\Domain\Signing\Services\Snapshotters\MedicalCertificateSnapshotter;
use App\Domain\Signing\Services\Snapshotters\MedicalReportSnapshotter;
use App\Domain\Signing\Services\Snapshotters\PrescriptionSnapshotter;
use App\Domain\Signing\Services\Snapshotters\ReferralNoteSnapshotter;
use App\Domain\Signing\Services\Snapshotters\SurgicalNoteSnapshotter;
use App\Models\ClinicalNote;
use App\Models\ConsentForm;
use App\Models\LabOrder;
use App\Models\Prescription;
use App\Models\SurgicalNote;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/** Catálogo de tipos de documento firmado del hospital: etiqueta pública, fuente y quién arma su snapshot. */
final class DocumentTypes
{
    public const LABELS = [
        'prescription' => 'Receta médica',
        'discharge_note' => 'Nota de egreso / resumen clínico',
        'referral' => 'Referencia / traslado',
        'clinical_note' => 'Nota médica',
        'surgical_note' => 'Nota quirúrgica',
        'lab_order' => 'Solicitud de laboratorio y gabinete',
        'consent' => 'Consentimiento informado',
        'medical_report' => 'Informe médico',
        'medical_certificate' => 'Constancia médica',
    ];

    private const SNAPSHOTTERS = [
        'prescription' => PrescriptionSnapshotter::class,
        'discharge_note' => DischargeNoteSnapshotter::class,
        'referral' => ReferralNoteSnapshotter::class,
        'clinical_note' => ClinicalNoteSnapshotter::class,
        'surgical_note' => SurgicalNoteSnapshotter::class,
        'lab_order' => LabOrderSnapshotter::class,
        'consent' => ConsentSnapshotter::class,
        'medical_report' => MedicalReportSnapshotter::class,
        'medical_certificate' => MedicalCertificateSnapshotter::class,
    ];

    /** Segmento de URL → modelo fuente (firmar algo que ya existe en el expediente). */
    public const SOURCES = [
        'receta' => Prescription::class,
        'nota' => ClinicalNote::class,
        'nota-quirurgica' => SurgicalNote::class,
        'laboratorio' => LabOrder::class,
        'consentimiento' => ConsentForm::class,
    ];

    /** Documentos de texto libre que redacta el médico desde el procedimiento: segmento de URL → tipo. */
    public const NARRATIVE_SLUGS = [
        'informe' => 'medical_report',
        'constancia' => 'medical_certificate',
    ];

    public static function label(string $type): string
    {
        return self::LABELS[$type] ?? 'Documento';
    }

    public static function snapshotter(string $type): DocumentSnapshotter
    {
        $class = self::SNAPSHOTTERS[$type] ?? throw new InvalidArgumentException("Tipo de documento desconocido: {$type}");

        return app($class);
    }

    /** Tipo que corresponde a una fuente existente (una nota de egreso y una de evolución firman distinto). */
    public static function typeFor(Model $source): string
    {
        return match (true) {
            $source instanceof Prescription => 'prescription',
            $source instanceof SurgicalNote => 'surgical_note',
            $source instanceof LabOrder => 'lab_order',
            $source instanceof ConsentForm => 'consent',
            $source instanceof ClinicalNote && DischargeNoteSnapshotter::handles($source) => 'discharge_note',
            $source instanceof ClinicalNote && ReferralNoteSnapshotter::handles($source) => 'referral',
            $source instanceof ClinicalNote && ClinicalNoteSnapshotter::handles($source) => 'clinical_note',
            default => throw new InvalidArgumentException('Este registro no se firma como documento.'),
        };
    }
}
