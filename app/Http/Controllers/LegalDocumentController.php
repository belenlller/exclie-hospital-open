<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\LegalDocument;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class LegalDocumentController extends Controller
{
    /**
     * Display the legal documents editor.
     */
    public function index(): Response
    {
        // Default documents to ensure database has the required files.
        // Marca blanca (revisión 2026-11-25): el nombre del responsable sale de los datos de la
        // clínica (`ClinicIdentity`), no del código; así el texto inicial sirve a otro hospital.
        $hospital = \App\Support\ClinicIdentity::current()->name;
        $defaults = [
            [
                'code' => 'privacy_notice',
                'title' => 'Aviso de Privacidad',
                'content' => "TEXTO DE EJEMPLO. Cada instalación lo sustituye por su propio aviso de privacidad, revisado por su asesor legal.\n\n".
                    "AVISO DE PRIVACIDAD INTEGRAL — {$hospital}\n\n".
                    "RESPONSABLE. {$hospital} (el \"Hospital\"), con domicilio en su unidad de atención, es responsable del tratamiento y protección de sus datos personales conforme a la Ley Federal de Protección de Datos Personales en Posesión de los Particulares (LFPDPPP), su Reglamento, y las normas oficiales mexicanas aplicables (NOM-004-SSA3 del expediente clínico y NOM-024-SSA3 de interoperabilidad).\n\n".
                    "DATOS QUE RECABAMOS. Datos de identificación y contacto, y datos personales SENSIBLES de salud (antecedentes, diagnósticos, estudios, imágenes/fotografías clínicas, tratamientos y datos de facturación) necesarios para la atención médico-quirúrgica.\n\n".
                    "FINALIDADES PRIMARIAS. Prestación de servicios médicos y quirúrgicos, integración y conservación del expediente clínico (NOM-004, conservación mínima de 5 años), facturación y cobro, y cumplimiento de obligaciones legales y sanitarias.\n\n".
                    "FINALIDADES SECUNDARIAS (opcionales). Recordatorios de cita y comunicación institucional. Usted puede oponerse a éstas sin afectar la atención.\n\n".
                    "DATOS SENSIBLES. Por tratarse de datos de salud, su tratamiento requiere su CONSENTIMIENTO EXPRESO Y POR ESCRITO, que se recaba mediante el consentimiento informado correspondiente.\n\n".
                    "DERECHOS ARCO. Usted puede ejercer sus derechos de Acceso, Rectificación, Cancelación y Oposición (ARCO), así como revocar su consentimiento o limitar el uso/divulgación de sus datos, presentando su solicitud ante el área de Privacidad del Hospital. La cancelación procede salvo la información que deba conservarse por obligación legal (p. ej. el expediente clínico).\n\n".
                    "TRANSFERENCIAS. No transferimos sus datos a terceros sin su consentimiento, salvo las excepciones del artículo 37 de la LFPDPPP (autoridades sanitarias, fiscales o judiciales).\n\n".
                    "Este aviso puede actualizarse; la versión vigente está disponible en el Hospital.",
            ],
            [
                'code' => 'terms_conditions',
                'title' => 'Términos y Condiciones',
                'content' => "TEXTO DE EJEMPLO. Cada instalación lo sustituye por el suyo, revisado por su asesor legal. Los servicios médicos y quirúrgicos brindados en {$hospital} están sujetos a las políticas vigentes de cobro y de programación. Las cirugías y consultas programadas deben respetarse con puntualidad; las cancelaciones deben realizarse con la anticipación que indique el Hospital. La documentación clínica se entrega exclusivamente al paciente o a su representante legal debidamente acreditado, conforme a la NOM-004-SSA3 y la LFPDPPP.",
            ],
            [
                'code' => 'liability_release',
                'title' => 'Liberación de Responsabilidad',
                'content' => 'El paciente o su representante legal declara estar informado de la naturaleza, beneficios y riesgos del procedimiento quirúrgico y anestésico seleccionado, aceptando los riesgos inherentes e informando de manera veraz al personal médico y de enfermería sobre antecedentes, alergias y padecimientos relevantes, y asume el consentimiento informado debidamente firmado antes de la ejecución del procedimiento.',
            ],
            [
                'code' => 'patient_rights',
                'title' => 'Carta de los Derechos Generales de las y los Pacientes',
                'content' => "CARTA DE LOS DERECHOS GENERALES DE LAS Y LOS PACIENTES (CONAMED)\n\n".
                    "1. Recibir atención médica adecuada, con oportunidad y con personal calificado.\n".
                    "2. Recibir trato digno y respetuoso por parte del personal de salud.\n".
                    "3. Recibir información suficiente, clara, oportuna y veraz sobre su diagnóstico, pronóstico y tratamiento.\n".
                    "4. Decidir libremente sobre su atención.\n".
                    "5. Otorgar o no su consentimiento válidamente informado para procedimientos con riesgo (NOM-004-SSA3 §10).\n".
                    "6. Ser tratado con confidencialidad: la información de su estado de salud es confidencial y está protegida (LFPDPPP).\n".
                    "7. Contar con facilidades para obtener una segunda opinión.\n".
                    "8. Recibir atención médica en caso de urgencia.\n".
                    "9. Contar con un expediente clínico íntegro y veraz (NOM-004-SSA3), y acceder a un resumen clínico cuando lo solicite.\n".
                    "10. Ser atendido cuando se inconforme por la atención médica recibida (CONAMED / autoridades sanitarias).\n\n".
                    'Esta carta se entrega y explica al paciente en el momento de su admisión; su entrega queda registrada en la Hoja de Ingreso.',
            ]
        ];

        foreach ($defaults as $def) {
            LegalDocument::firstOrCreate(
                ['code' => $def['code']],
                [
                    'title' => $def['title'],
                    'content' => $def['content'],
                    'version' => 1,
                    'active' => true,
                ]
            );
        }

        // Plantillas de los consentimientos de la clínica (anestésico, ingreso, procedimiento).
        \App\Support\ConsentTemplates::ensure();

        $documents = LegalDocument::orderBy('title')->get();

        return Inertia::render('LegalDocuments', [
            'documents' => $documents,
            'successMessage' => session('success'),
        ]);
    }

    /**
     * Update an existing legal document.
     */
    public function update(Request $request, $id)
    {
        $validated = $request->validate([
            'content' => 'required|string',
            'title' => 'required|string|max:255',
            'active' => 'boolean',
        ]);

        $doc = LegalDocument::findOrFail($id);

        // M-010 (LFPDPPP): el texto de cada versión NO se pierde. Cambiar el cuerpo publica una
        // versión nueva e inmutable (legal_document_versions); la fila de legal_documents solo
        // apunta a la vigente. Las Hojas de Ingreso siguen ligadas a la versión que se entregó.
        DB::transaction(function () use ($doc, $validated) {
            $doc->currentVersion(); // congela la vigente si es anterior a M-010

            $contentChanged = $doc->content !== $validated['content'];
            $doc->title = $validated['title'];
            $doc->content = $validated['content'];
            $doc->active = $validated['active'] ?? true;
            if ($contentChanged) {
                $doc->version += 1;
            }
            $doc->save();

            if ($contentChanged) {
                $doc->publishVersion(Auth::id());
            }
        });

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'LEGAL_DOCUMENT_UPDATE',
            'description' => "Se actualizó el documento legal: {$doc->title} a la versión v{$doc->version}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Documento legal guardado correctamente.');
    }
}
