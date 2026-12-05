<?php

namespace App\Support;

use App\Models\LegalDocument;
use App\Models\LegalDocumentVersion;

/**
 * Plantillas de texto de los consentimientos informados, por tipo de ConsentForm.
 *
 * El texto es DATO, no vista: vive como documento versionado en Doc. Legales
 * (`legal_documents`, código `consent_<tipo>`) y se edita en esa pantalla. Lo de abajo es
 * solo la semilla de la versión 1: TEXTOS DE EJEMPLO escritos para este repositorio, con los
 * apartados que pide la NOM-004-SSA3-2012 (§10.1). Cada instalación los sustituye por los
 * suyos, revisados por su asesor legal y su cuerpo médico, antes de usarlos con pacientes.
 *
 * NOM-004: al crear un consentimiento el texto se COPIA a `consent_forms.content` y se
 * guarda la versión usada (`template_version_id`). Editar la plantilla publica una versión
 * nueva y nunca toca los consentimientos ya emitidos.
 */
class ConsentTemplates
{
    /** Tipo de ConsentForm → [código en legal_documents, título]. */
    public const DOCUMENTS = [
        'anestesia' => ['consent_anestesia', 'Consentimiento informado anestésico (plantilla)'],
        'ingreso_hospitalario' => ['consent_ingreso_hospitalario', 'Consentimiento informado de ingreso hospitalario (plantilla)'],
        'procedimiento' => ['consent_procedimiento', 'Consentimiento informado para procedimientos invasivos y/o intervenciones quirúrgicas (plantilla)'],
    ];

    public const ANESTESIA = <<<'TXT'
CONSENTIMIENTO INFORMADO ANESTÉSICO (TEXTO DE EJEMPLO: cada instalación lo sustituye por el suyo, revisado por su asesor legal)

FUNDAMENTO
La NOM-004-SSA3-2012, del expediente clínico, la NOM-006-SSA3-2011, para la práctica de la anestesiología, y la Ley General de Salud establecen que el paciente o su representante legal otorga por escrito su consentimiento informado antes de un procedimiento anestésico.

DESCRIPCIÓN
Anestesia general: técnicas que producen inconsciencia, analgesia y relajación muscular para tolerar un procedimiento.
Anestesia regional: técnicas que producen insensibilidad temporal al dolor en una región del cuerpo.
Sedación: disminución de la conciencia con fármacos, conservando la respuesta a órdenes verbales.

BENEFICIOS ESPERADOS
Permitir el procedimiento médico o quirúrgico sin dolor y con vigilancia continua de las funciones vitales.

ALTERNATIVAS
El médico anestesiólogo explicó las técnicas posibles para el procedimiento programado y cuál recomienda en este caso.

RIESGOS
Como todo acto médico, la anestesia tiene riesgos, desde molestias leves (náusea, dolor de garganta, malestar en el sitio de punción) hasta complicaciones poco frecuentes pero graves, que pueden requerir tratamientos adicionales o prolongar la estancia.

DECLARACIONES
1. Recibí información suficiente y clara sobre la técnica anestésica propuesta, sus beneficios, riesgos y alternativas.
2. Informé con veracidad mis antecedentes, alergias, medicamentos y padecimientos.
3. Pude hacer todas las preguntas que consideré necesarias y me fueron aclaradas.
4. Sé que el procedimiento puede retrasarse o suspenderse por causas médicas o de fuerza mayor.
5. Sé que este documento forma parte de mi expediente clínico y que puedo revocarlo antes del procedimiento.

Por lo anterior, otorgo mi consentimiento para el procedimiento anestésico y autorizo la atención de las contingencias y urgencias derivadas del acto autorizado.
TXT;

    public const INGRESO_HOSPITALARIO = <<<'TXT'
CONSENTIMIENTO INFORMADO DE INGRESO HOSPITALARIO (TEXTO DE EJEMPLO: cada instalación lo sustituye por el suyo, revisado por su asesor legal)

En ______________________, a los _____ días del mes de ______________ del año ________, a las ______ horas.

La NOM-004-SSA3-2012, del expediente clínico, y la Ley General de Salud reconocen su derecho a recibir información sobre su estado de salud y sobre los procedimientos diagnósticos y terapéuticos que se le propongan.

Habiendo recibido información clara y resuelto mis dudas, acepto ser ingresado en este establecimiento para el estudio y tratamiento de mi padecimiento, así como los procedimientos médicos o quirúrgicos con fines diagnósticos, terapéuticos, de rehabilitación o paliativos que en su momento consentiré por separado. Autorizo la atención de las contingencias y urgencias derivadas del acto autorizado.
TXT;

    public const PROCEDIMIENTO = <<<'TXT'
CONSENTIMIENTO INFORMADO PARA PROCEDIMIENTOS INVASIVOS O QUIRÚRGICOS (TEXTO DE EJEMPLO: cada instalación lo sustituye por el suyo, revisado por su asesor legal)

Conforme a la NOM-004-SSA3-2012, del expediente clínico, y a la Ley General de Salud, otorgo mi consentimiento informado para el procedimiento señalado en este documento.

Declaro que el médico me explicó mi diagnóstico, el procedimiento propuesto, sus beneficios, riesgos y alternativas, y que puedo cambiar mi decisión en cualquier momento antes del procedimiento. Me comprometo a dar información veraz sobre mi salud y a seguir las indicaciones que se me den.

Autorizo al personal de salud a atender las contingencias y urgencias derivadas del acto médico señalado, atendiendo al principio de libertad prescriptiva.
TXT;

    /** Texto semilla (v1) de cada tipo. */
    public static function defaults(): array
    {
        return [
            'anestesia' => self::ANESTESIA,
            'ingreso_hospitalario' => self::INGRESO_HOSPITALARIO,
            'procedimiento' => self::PROCEDIMIENTO,
        ];
    }

    /** Crea la v1 de las plantillas que todavía no existan (idempotente; no pisa ediciones). */
    public static function ensure(): void
    {
        $defaults = self::defaults();
        foreach (self::DOCUMENTS as $type => [$code, $title]) {
            LegalDocument::firstOrCreate(
                ['code' => $code],
                ['title' => $title, 'content' => $defaults[$type], 'version' => 1, 'active' => true],
            );
        }
    }

    /** Texto vigente por tipo (solo plantillas activas), para precargar el formulario. */
    public static function all(): array
    {
        self::ensure();

        $byCode = LegalDocument::whereIn('code', array_column(self::DOCUMENTS, 0))
            ->where('active', true)->pluck('content', 'code');

        $out = [];
        foreach (self::DOCUMENTS as $type => [$code]) {
            if (isset($byCode[$code])) {
                $out[$type] = $byCode[$code];
            }
        }

        return $out;
    }

    /** Versión vigente de la plantilla del tipo (null si el tipo no tiene plantilla o está inactiva). */
    public static function currentVersion(string $type): ?LegalDocumentVersion
    {
        if (! isset(self::DOCUMENTS[$type])) {
            return null;
        }
        self::ensure();

        return LegalDocument::where('code', self::DOCUMENTS[$type][0])->where('active', true)
            ->first()?->currentVersion();
    }
}
