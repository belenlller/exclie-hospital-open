<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\PatientsController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\WorklistController;
use Illuminate\Support\Facades\Route;

// KIOSCO DE CHECADO — tablet del mostrador, SIN sesión de usuario.
// Autentica POR EVENTO con el PIN del empleado (igual que el PIN de cobro identifica a
// quien cobra): la tablet la usan varias personas seguidas y una sesión abierta todo el
// día haría que todas las checadas fueran "de" quien la dejó abierta.
//
// ⚠️ Es la ÚNICA ruta pública de este módulo, y acepta un PIN de 4 dígitos. Vive detrás
// de `personal_enabled`: con la bandera abajo estas dos rutas no existen (404). Desde el
// 29-ago-2026 la bandera se enciende por MIGRACIÓN (una sola vez, reversible desde
// Configuración) y NUNCA por seeder — un seeder la volvería a prender en cada arranque
// del contenedor. El POST va limitado por IP, por PIN (bloqueo creciente) y por unidad
// — ver App\Domain\Personal\Services\KioskThrottle.
Route::middleware('feature.personal')->group(function () {
    Route::get('/checador', [\App\Http\Controllers\ChecadorController::class, 'show'])->name('checador');
    Route::post('/checador/punch', [\App\Http\Controllers\ChecadorController::class, 'punch'])->name('checador.punch');
});

// DEMO: rueda a HOY los estudios de las pacientes demo insignia (siempre activas
// en lista/bandeja/agenda). La dispara Cloud Scheduler cada madrugada. Token-protegido.
Route::post('/tasks/refresh-demo', function (\Illuminate\Http\Request $request) {
    $token = config('services.scheduler.token');
    abort_unless($token && hash_equals($token, (string) $request->header('X-Scheduler-Token')), 403);
    $moved = \Database\Seeders\DemoSurgicalDocsSeeder::refreshDemoDates();

    // B2/B8: la orden demo del LIS y las visitas ABIERTAS de Urgencias también
    // amanecen en HOY (la demo se ve viva sin depender de un arranque en frío).
    $lab = \App\Models\Study::where('notes', 'like', '%DEMO laboratorio LIS%')
        ->update(['study_date' => now()]);
    $urg = \App\Models\EmergencyVisit::whereIn('status', ['espera', 'atencion', 'observacion'])
        ->whereDate('arrived_at', '<', today())
        ->update(['arrived_at' => now()->subMinutes(30)]);

    // Retención de las visitas a la demo (config demo_visits.retention_days). Cloud Run no corre
    // el scheduler de Laravel: este disparador diario es el que de verdad limpia.
    $visitas = \App\Models\DemoVisit::prune();

    // Firma H4 (2026-11-25): el médico demo firma con su registro FICTICIO de Médicos (idempotente).
    $firmaDemo = \Database\Seeders\SignedDocumentsDemoSeeder::credencializarMedicoDemo();

    return response()->json(['ok' => true, 'estudios_movidos_a_hoy' => $moved, 'lab' => $lab, 'urgencias' => $urg, 'visitas_retiradas' => $visitas, 'medico_demo_credencializado' => $firmaDemo]);
})->name('tasks.refresh-demo');

// Authentication Routes
Route::get('/', [AuthController::class, 'showLoginForm'])->name('login');
Route::get('/login', [AuthController::class, 'showLoginForm']);
Route::post('/login', [AuthController::class, 'login']);
// Accesos rápidos de demostración: 403 con la bandera apagada o con datos reales.
Route::post('/login/rapido', [AuthController::class, 'quickLogin'])->middleware('throttle:30,1,login-rapido')->name('login.quick');
Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

// Recuperación de contraseña (password broker nativo). POSTs con throttle:6,1
// contra enumeración/abuso; la respuesta de solicitud es siempre neutra.
// REGISTRO PÚBLICO de médicos, anestesiólogos y enfermería (botón «Registro» del login).
// Deja una SOLICITUD pendiente; no crea médicos ni cuentas. `throttle` por IP: una persona
// llena esto una vez, no cien. Ver RegistroController.
Route::prefix('registro')->name('registro.')->group(function () {
    Route::get('/', [\App\Http\Controllers\RegistroController::class, 'elegir'])->name('elegir');
    Route::get('/recibido/{folio}', [\App\Http\Controllers\RegistroController::class, 'recibido'])->name('recibido')->whereNumber('folio');
    Route::get('/{tipo}', [\App\Http\Controllers\RegistroController::class, 'formulario'])->name('formulario')->whereIn('tipo', ['medico', 'anestesiologo', 'enfermeria']);
    Route::post('/{tipo}', [\App\Http\Controllers\RegistroController::class, 'store'])->name('store')->whereIn('tipo', ['medico', 'anestesiologo', 'enfermeria'])->middleware('throttle:6,10,registro-envio');
    // Un archivo por petición (el balanceador corta a 32 MB). Ritmo más amplio que el
    // envío final: una solicitud completa son ~26 archivos, y quien se equivoca reintenta.
    Route::post('/{tipo}/adjunto', [\App\Http\Controllers\RegistroController::class, 'adjuntar'])->name('adjuntar')->whereIn('tipo', ['medico', 'anestesiologo', 'enfermeria'])->middleware('throttle:90,10,registro-adjunto');
    Route::delete('/{tipo}/adjunto/{adjunto}', [\App\Http\Controllers\RegistroController::class, 'quitarAdjunto'])->name('adjunto.quitar')->whereIn('tipo', ['medico', 'anestesiologo', 'enfermeria'])->middleware('throttle:90,10,registro-adjunto-quitar');
});

Route::middleware('guest')->group(function () {
    Route::get('/forgot-password', [PasswordResetController::class, 'request'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'email'])
        ->middleware('throttle:6,1,password-correo')->name('password.email');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'reset'])->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'update'])
        ->middleware('throttle:6,1,password-cambio')->name('password.update');
});

// Protected Routes (Required Auth middleware)
Route::middleware(['auth'])->group(function () {
    // Autocompletes (compartidos: agenda, agenda-qx, captura de procedimientos)
    Route::get('/patients/autocomplete', [PatientsController::class, 'autocomplete'])->name('patients.autocomplete');
    Route::get('/doctors/autocomplete', [PatientsController::class, 'autocompleteDoctors'])->name('doctors.autocomplete');

    // ── Lista de Trabajo (Worklist) — pantalla operativa principal ──────────────
    // Recuperada del RIS de origen (se había quitado en la Fase 2 al separar el RIS).
    // Gate ver-worklist (sigue definido en AppServiceProvider). Vista menu.worklist.
    Route::middleware('can:ver-worklist')->group(function () {
        Route::get('/main', [WorklistController::class, 'index'])->name('worklist')->middleware('view:menu.worklist');
        Route::post('/studies', [WorklistController::class, 'store'])->name('studies.store')->middleware('cap:menu.worklist,crear');
        Route::put('/studies/{id}', [WorklistController::class, 'update'])->middleware(['can:editar', 'cap:menu.worklist,editar'])->name('studies.update');
        // Revisión 2026-11-25: marcar ENTREGADO y mandar el correo con el PDF es la acción
        // «Entregar resultados»; antes bastaba ver la Lista de Trabajo (enfermería, almacén).
        Route::post('/studies/{id}/deliver', [WorklistController::class, 'deliver'])->middleware('can:entregar-resultados')->name('studies.deliver');
        Route::get('/studies/{id}/result-link', [WorklistController::class, 'resultLink'])->name('studies.result-link');

        // Adjuntos de la ORDEN DE SOLICITUD (tab Solicitud): la hoja con la que el paciente
        // llega (IMSS, aseguradora, envío de otro médico) queda archivada en el expediente.
        // Alta con la capacidad de editar de la vista; baja solo con `can:eliminar`.
        // El alcance por objeto (unidad / médico asignado) lo pone StudyPolicy en el controlador.
        $srf = \App\Http\Controllers\StudyRequestFileController::class;
        Route::post('/studies/{study}/request-files', [$srf, 'store'])
            ->middleware(['can:editar', 'cap:menu.worklist,editar'])->name('studies.request-files.store');
        Route::get('/request-files/{clinicalFile}', [$srf, 'download'])->name('studies.request-files.download');
        Route::delete('/request-files/{clinicalFile}', [$srf, 'destroy'])
            ->middleware('can:eliminar')->name('studies.request-files.destroy');
    });

    // POS Checkout — C-2: solo quien cobra (admin/administrativo/capturista)
    Route::post('/payments', [PaymentController::class, 'store'])->middleware('can:cobrar')->name('payments.store');
    // Consumo de cafetería capturado en caja: un renglón más del estudio, cobrado por la misma vía.
    Route::post('/studies/{study}/cafeteria', [\App\Http\Controllers\CafeteriaChargeController::class, 'update'])
        ->whereNumber('study')->middleware('can:cobrar')->name('studies.cafeteria');

    // Nota de venta / recibo imprimible de un pago — M-004: PHI/financiero, solo quien cobra.
    // F2 · Cuenta desglosada del procedimiento (POS). Precio y tasa los pone el servidor.
    Route::get('/studies/{study}/cuenta', [\App\Http\Controllers\StudyAccountController::class, 'show'])
        ->whereNumber('study')->middleware('can:cobrar')->name('studies.account');
    Route::post('/studies/{study}/cuenta/plantilla', [\App\Http\Controllers\StudyAccountController::class, 'loadTemplate'])
        ->whereNumber('study')->middleware('can:cobrar')->name('studies.account.template');
    Route::post('/studies/{study}/cuenta/cargos', [\App\Http\Controllers\StudyAccountController::class, 'addCharge'])
        ->whereNumber('study')->middleware('can:cobrar')->name('studies.account.charges');
    // Revisión 2026-11-25 (B3): anular un cargo es corregir la cuenta, no agregar: el Capturista
    // («solo agregar») ya no anula, igual que ya no cancela CFDI (M4).
    Route::post('/cuenta/cargos/{charge}/anular', [\App\Http\Controllers\StudyAccountController::class, 'void'])
        ->whereNumber('charge')->middleware(['can:cobrar', 'can:editar'])->name('studies.account.void');
    Route::put('/servicios/{studyType}/modo-cobro', [\App\Http\Controllers\StudyAccountController::class, 'updateBillingMode'])
        ->whereNumber('studyType')->middleware('can:es-admin')->name('study-types.billing-mode');
    Route::get('/payments/{id}/receipt', [PaymentController::class, 'receipt'])->middleware('can:cobrar')->name('payments.receipt');

    // Facturación CFDI — Recepción/Administración facturan (C-2).
    Route::middleware('can:facturar')->group(function () {
        Route::get('/facturas', [\App\Http\Controllers\InvoiceController::class, 'index'])->name('invoices.index')->middleware('view:menu.facturacion');
        Route::get('/clients', [\App\Http\Controllers\ClientController::class, 'index'])->name('clients.index');
        Route::post('/clients', [\App\Http\Controllers\ClientController::class, 'store'])->name('clients.store');
        Route::put('/clients/{client}', [\App\Http\Controllers\ClientController::class, 'update'])->middleware('can:editar')->name('clients.update');
        Route::post('/facturas/normal', [\App\Http\Controllers\InvoiceController::class, 'storeNormal'])->name('invoices.normal')->middleware('cap:menu.facturacion,crear');
        Route::get('/facturas/concentradora/pendientes', [\App\Http\Controllers\InvoiceController::class, 'pendingByPayer'])->name('invoices.pending');
        Route::post('/facturas/concentradora', [\App\Http\Controllers\InvoiceController::class, 'storeConcentradora'])->name('invoices.concentradora')->middleware('cap:menu.facturacion,crear');
        // Factura global de Público en General (cobros pagados sin factura, del día).
        Route::get('/facturas/global/pendientes', [\App\Http\Controllers\InvoiceController::class, 'globalPending'])->name('invoices.global.pending');
        // Revisión 2026-11-25 (B1): timbrar la global es dar de alta un CFDI, igual que la normal y la
        // concentradora; antes bastaba VER Facturación.
        Route::post('/facturas/global', [\App\Http\Controllers\InvoiceController::class, 'storeGlobal'])->name('invoices.global')->middleware('cap:menu.facturacion,crear');
        // Cancelar ante el SAT no es «agregar»: el Capturista (solo agregar) no cancela (M4, revisión 2026-11-23).
        Route::post('/facturas/{invoice}/cancelar', [\App\Http\Controllers\InvoiceController::class, 'cancel'])->name('invoices.cancel')->middleware(['can:editar', 'cap:menu.facturacion,editar']);
        Route::get('/facturas/{invoice}/pdf', [\App\Http\Controllers\InvoiceController::class, 'downloadPdf'])->name('invoices.pdf');
        Route::get('/facturas/{invoice}/xml', [\App\Http\Controllers\InvoiceController::class, 'downloadXml'])->name('invoices.xml');
        Route::post('/facturas/{invoice}/email', [\App\Http\Controllers\InvoiceController::class, 'email'])->name('invoices.email');
    });

    // Configuración de facturación (emisores/CSD autoservicio, motivos de descuento) — Admin/Administrativo.
    Route::middleware('can:gestionar-facturacion')->group(function () {
        Route::get('/emisores', [\App\Http\Controllers\EmisorController::class, 'index'])->name('emisores.index')->middleware('view:menu.config_facturacion');
        // MULTI-RFC: alta de una EMPRESA (sin parent_id) o de un RFC hijo del grupo (con parent_id).
        Route::post('/emisores', [\App\Http\Controllers\EmisorController::class, 'store'])->name('emisores.store')->middleware(['can:editar', 'cap:menu.config_facturacion,crear']);
        Route::put('/emisores/{emisor}', [\App\Http\Controllers\EmisorController::class, 'update'])->middleware(['can:editar','cap:menu.config_facturacion,editar'])->name('emisores.update');
        Route::post('/emisores/{emisor}/csd', [\App\Http\Controllers\EmisorController::class, 'uploadCsd'])->name('emisores.csd')->middleware('cap:menu.config_facturacion,editar');
        Route::get('/discount-reasons', [\App\Http\Controllers\DiscountReasonController::class, 'index'])->name('discount-reasons.index');
        Route::post('/discount-reasons', [\App\Http\Controllers\DiscountReasonController::class, 'store'])->name('discount-reasons.store');
        Route::put('/discount-reasons/{discountReason}', [\App\Http\Controllers\DiscountReasonController::class, 'update'])->middleware('can:editar')->name('discount-reasons.update');
        Route::delete('/discount-reasons/{discountReason}', [\App\Http\Controllers\DiscountReasonController::class, 'destroy'])->middleware('can:eliminar')->name('discount-reasons.destroy');
    });

    // Dashboard & KPIs
    Route::get('/dashboard', [\App\Http\Controllers\DashboardController::class, 'index'])->name('dashboard');
    // Tablero modular: preferencia del usuario + defaults por rol (admin).
    Route::post('/dashboard/widgets', [\App\Http\Controllers\DashboardController::class, 'saveWidgets'])->name('dashboard.widgets');
    Route::post('/dashboard/widgets/reset', [\App\Http\Controllers\DashboardController::class, 'resetWidgets'])->name('dashboard.widgets.reset');
    Route::post('/configuracion/dashboard-defaults', [\App\Http\Controllers\DashboardController::class, 'saveRoleDefaults'])->name('dashboard.role-defaults');

    // ── ZONA «ENTRENAMIENTO» (manuales) ────────────────────────────────────────
    // Plan del 29-ago §0.2 y §5. Dos formas del MISMO manual: versión web con buscador y
    // PDF descargable. Los manuales son POR PERFIL y viven versionados en el repo
    // (`resources/manuales/`), no en la base de datos — ver ManualLibrary para el porqué.
    //
    // ⚠️ Solo el ÍNDICE y el BUSCADOR llevan `view:menu.entrenamiento`. Abrir un manual
    // concreto se autoriza manual por manual dentro del controlador, y es deliberado: la
    // hojita del checador tiene `audiencia: todos` y la ve CUALQUIER usuario autenticado
    // (decisión de producto, plan §5.3). Si colgara de la capacidad de la zona, quitarle
    // «Entrenamiento» a un perfil le quitaría también el «cómo checo mi entrada y salida».
    Route::prefix('entrenamiento')->name('training.')->group(function () {
        $tc = \App\Http\Controllers\TrainingController::class;
        // `/buscar` va ANTES que `/{manual}`: con el comodín primero, la palabra «buscar»
        // se leería como un slug de manual y el buscador nunca respondería.
        Route::get('/', [$tc, 'index'])->middleware('view:menu.entrenamiento')->name('index');
        Route::get('/buscar', [$tc, 'search'])->middleware('view:menu.entrenamiento')->name('search');
        Route::get('/{manual}', [$tc, 'show'])->where('manual', '[a-z0-9-]+')->name('show');
        Route::get('/{manual}/pdf', [$tc, 'pdf'])->where('manual', '[a-z0-9-]+')->name('pdf');
        Route::get('/{manual}/captura/{archivo}', [$tc, 'capture'])
            ->where(['manual' => '[a-z0-9-]+', 'archivo' => '[A-Za-z0-9._-]+'])->name('capture');
    });

    // Configuración: zona de usuario (correo/contraseña/rol), región y ajustes del sistema.
    // La página es visible para todo autenticado; región y sistema solo los edita el admin.
    Route::get('/configuracion', [\App\Http\Controllers\SettingsController::class, 'index'])->name('settings.index');
    Route::put('/configuracion/perfil', [\App\Http\Controllers\SettingsController::class, 'updateProfile'])->name('settings.profile');
    Route::put('/configuracion/contrasena', [\App\Http\Controllers\SettingsController::class, 'updatePassword'])->name('settings.password');
    Route::put('/configuracion/region', [\App\Http\Controllers\SettingsController::class, 'updateRegion'])->name('settings.region');
    Route::put('/configuracion/sistema', [\App\Http\Controllers\SettingsController::class, 'updateSystem'])->name('settings.system');
    Route::put('/configuracion/procedimientos', [\App\Http\Controllers\SettingsController::class, 'updateProcedures'])->name('settings.procedures');
    // Empresa + Usuarios y permisos (solo admin; el controlador valida).
    Route::post('/configuracion/empresa', [\App\Http\Controllers\SettingsController::class, 'updateCompany'])->name('settings.company');
    Route::put('/configuracion/iva', [\App\Http\Controllers\SettingsController::class, 'updateIva'])->name('settings.iva');
    // Documentos de la empresa: constancia de situación fiscal, cuenta bancaria, licencias,
    // permisos (§3 de la spec). Solo admin; el controlador re-verifica el rol y sirve el
    // archivo desde el disco PRIVADO — la CSF no se publica por URL.
    Route::post('/configuracion/documentos', [\App\Http\Controllers\SettingsController::class, 'storeDocument'])->name('settings.documents.store');
    Route::get('/configuracion/documentos/{document}', [\App\Http\Controllers\SettingsController::class, 'downloadDocument'])->name('settings.documents.download');
    Route::delete('/configuracion/documentos/{document}', [\App\Http\Controllers\SettingsController::class, 'destroyDocument'])->name('settings.documents.destroy');
    // Cumplimiento COFEPRIS (solo admin; el controlador re-verifica el rol).
    $cc = \App\Http\Controllers\ComplianceController::class;
    Route::post('/configuracion/cumplimiento', [$cc, 'store'])->name('compliance.store');
    Route::post('/configuracion/cumplimiento/{complianceItem}', [$cc, 'update'])->name('compliance.update');
    Route::delete('/configuracion/cumplimiento/{complianceItem}', [$cc, 'destroy'])->name('compliance.destroy');
    Route::post('/configuracion/usuarios', [\App\Http\Controllers\SettingsController::class, 'storeUser'])->name('settings.users.store');
    Route::put('/configuracion/usuarios/{id}/permisos', [\App\Http\Controllers\SettingsController::class, 'saveUserPermissions'])->name('settings.users.permissions');
    Route::put('/configuracion/roles/permisos', [\App\Http\Controllers\SettingsController::class, 'saveRolePermissions'])->name('settings.roles.permissions');

    // PERFILES DE ACCESO (spec §2 · «borrón y cuenta nueva», decisión de producto, 2026-08-28).
    // Pantalla propia y no una pestaña de Configuración: aquí se decide quién ve qué en TODO
    // el sistema, y eso merece una puerta con nombre. Doble candado a propósito —
    // `can:es-admin` (autorización) + `view:menu.perfiles` (visibilidad, marcada admin_only
    // en el registro): quien no es administrador ni siquiera sabe que la pantalla existe.
    Route::middleware(['can:es-admin', 'view:menu.perfiles'])->group(function () {
        $apc = \App\Http\Controllers\AccessProfileController::class;
        Route::get('/perfiles', [$apc, 'index'])->name('access-profiles.index');
        Route::post('/perfiles', [$apc, 'store'])->name('access-profiles.store');
        Route::put('/perfiles/{accessProfile}', [$apc, 'update'])->whereNumber('accessProfile')->name('access-profiles.update');
        Route::put('/perfiles/{accessProfile}/capacidades', [$apc, 'saveCapabilities'])->whereNumber('accessProfile')->name('access-profiles.capabilities');
        Route::delete('/perfiles/{accessProfile}', [$apc, 'destroy'])->whereNumber('accessProfile')->name('access-profiles.destroy');
        Route::put('/perfiles/usuarios/{user}', [$apc, 'assignUser'])->whereNumber('user')->name('access-profiles.assign');
    });

    // VISITAS A LA DEMOSTRACIÓN — quién entró a ver el sistema (IP, puesto, dispositivo, recorrido).
    // Mismo doble candado que Perfiles: `menu.visitas_demo` es admin_only en el registro de vistas.
    Route::middleware(['can:es-admin', 'view:menu.visitas_demo'])->group(function () {
        $dv = \App\Http\Controllers\DemoVisitController::class;
        Route::get('/visitas-demo', [$dv, 'index'])->name('demo-visits.index');
        Route::post('/visitas-demo/este-navegador', [$dv, 'thisBrowser'])->name('demo-visits.this-browser');
    });

    // Procedimientos (ex-Interpretaciones — CR multimodal: la interpretación radiológica
    // es un tipo de procedimiento; cirugía es otro) — C-2: matriz de pantalla
    Route::get('/procedimientos', [\App\Http\Controllers\InterpretationController::class, 'index'])->middleware('can:ver-interpretaciones')->name('procedures.index');
    Route::get('/interpretations', [\App\Http\Controllers\InterpretationController::class, 'index'])->middleware('can:ver-interpretaciones')->name('interpretations.index')->middleware('view:menu.interpretaciones');
    Route::get('/main/estudios', [\App\Http\Controllers\InterpretationController::class, 'index'])->middleware('can:ver-interpretaciones')->name('interpretations.legacy');
    // Hospital Escuela F1: catálogo CIE + plantillas de reporte.
    // Autocomplete de pacientes (Meilisearch) para la bandeja médica — reusa el de recepción.
    Route::get('/interpretations/patients/search', [PatientsController::class, 'autocomplete'])->middleware('can:ver-interpretaciones')->name('interpretations.patients-search');
    Route::get('/medical-catalogs/search', [\App\Http\Controllers\MedicalCatalogController::class, 'search'])->middleware('can:ver-interpretaciones')->name('medical-catalogs.search');
    Route::post('/medical-catalogs', [\App\Http\Controllers\MedicalCatalogController::class, 'store'])->middleware('can:escribir-interpretacion')->name('medical-catalogs.store');
    Route::get('/report-templates', [\App\Http\Controllers\ReportTemplateController::class, 'index'])->middleware('can:ver-interpretaciones')->name('report-templates.index');
    Route::post('/report-templates', [\App\Http\Controllers\ReportTemplateController::class, 'store'])->middleware('can:escribir-interpretacion')->name('report-templates.store');
    Route::delete('/report-templates/{id}', [\App\Http\Controllers\ReportTemplateController::class, 'destroy'])->middleware('can:escribir-interpretacion')->name('report-templates.destroy');
    Route::post('/interpretations', [\App\Http\Controllers\InterpretationController::class, 'store'])->middleware(['can:escribir-interpretacion', 'view:proc.interpretacion'])->name('interpretations.store');
    // Dictado inteligente: audio → Gemini transcribe + estructura en un solo paso (preview, no persiste).
    Route::post('/interpretations/dictate', [\App\Http\Controllers\InterpretationController::class, 'dictate'])->middleware(['can:escribir-interpretacion', 'ai.balance', 'view:proc.interpretacion'])->name('interpretations.dictate');
    // El Residente: chat sobre el histórico completo del paciente.
    Route::post('/interpretations/resident-chat', [\App\Http\Controllers\InterpretationController::class, 'residentChat'])->middleware(['can:ver-interpretaciones', 'ai.balance', 'view:proc.residente'])->name('interpretations.resident-chat');

    // Informes médicos para aseguradoras: pantalla dividida (PDF oficial + dictado) por procedimiento.
    Route::middleware('can:ver-interpretaciones')->group(function () {
        Route::get('/interpretations/{study}/aseguradoras', [\App\Http\Controllers\InsuranceReportController::class, 'index'])->name('insurance-reports.index');
        Route::get('/insurance-templates/{aseguradoraKey}/pdf', [\App\Http\Controllers\InsuranceReportController::class, 'templatePdf'])->name('insurance-reports.template-pdf');
        Route::get('/insurance-reports/{report}/download', [\App\Http\Controllers\InsuranceReportController::class, 'download'])->name('insurance-reports.download');
    });
    Route::post('/interpretations/{study}/aseguradoras/dictate', [\App\Http\Controllers\InsuranceReportController::class, 'dictate'])->middleware(['can:escribir-interpretacion', 'ai.balance'])->name('insurance-reports.dictate');
    Route::post('/interpretations/{study}/aseguradoras/generate', [\App\Http\Controllers\InsuranceReportController::class, 'generate'])->middleware('can:escribir-interpretacion')->name('insurance-reports.generate');
    Route::post('/interpretations/{id}/approve', [\App\Http\Controllers\InterpretationController::class, 'approve'])->middleware(['can:aprobar-interpretacion', 'view:proc.interpretacion'])->name('interpretations.approve');
    // Máquina de estados: el médico abre el estudio → AGENDADO→EN_PROCESO (silencioso, 204).
    Route::post('/studies/{study}/open', [\App\Http\Controllers\InterpretationController::class, 'open'])->middleware('can:ver-interpretaciones')->name('studies.open');
    // Cancelar estudio con motivo (admin/administrativo/recepción/técnico).
    Route::post('/studies/{study}/cancel', [\App\Http\Controllers\InterpretationController::class, 'cancel'])->middleware('can:cancelar-estudio')->name('studies.cancel');
    // Hospital Escuela: el maestro califica (0-100) la práctica del residente (doble interpretación).
    Route::post('/interpretations/{id}/grade', [\App\Http\Controllers\InterpretationController::class, 'grade'])->middleware('can:gestionar-docencia')->name('interpretations.grade');
    Route::get('/interpretations/{id}/pdf', [\App\Http\Controllers\InterpretationController::class, 'showPdf'])->middleware(['can:ver-interpretaciones', 'view:proc.interpretacion,menu.worklist'])->name('interpretations.pdf');
    // Envío del PDF de resultados al correo del paciente (solo reportes aprobados; queda en audit_log)
    Route::post('/interpretations/{id}/email', [\App\Http\Controllers\InterpretationController::class, 'sendEmail'])->middleware(['can:ver-interpretaciones', 'view:proc.interpretacion,menu.worklist'])->name('interpretations.email');

    // Impresión de documentos del procedimiento sobre el membrete de la clínica (PDF dompdf).
    Route::middleware('can:ver-interpretaciones')->prefix('studies/{id}/print')->name('proc.print.')->group(function () {
        $c = \App\Http\Controllers\ProcedureDocumentController::class;
        // Cada impreso lleva el `view:` de SU pestaña. Son PHI: quien no ve la pestaña tampoco
        // alcanza su PDF escribiendo la URL a mano (defensa en profundidad sobre el gate de rol,
        // que solo dice «este rol entra a Procedimientos», no «este rol ve el kárdex»).
        // El menú Imprimir de Interpretations.vue declara estas mismas llaves en `PRINT_DOCS.tabs`
        // y ProcedureDocumentPrintTest verifica que los dos lados no se separen.
        Route::get('anestesia', [$c, 'anesthesia'])->middleware('view:proc.anestesia')->name('anestesia');
        Route::get('valoracion-preanestesica', [$c, 'preAnesthesia'])->middleware('view:proc.anestesia')->name('valoracion-preanestesica');
        Route::get('hoja-ingreso', [$c, 'admission'])->middleware('view:proc.admision')->name('hoja-ingreso');
        Route::get('nota-egreso', [$c, 'discharge'])->middleware('view:proc.egreso')->name('nota-egreso');
        Route::get('cirugia-segura', [$c, 'checklist'])->middleware('view:proc.checklist')->name('cirugia-segura');
        Route::get('consentimiento', [$c, 'consent'])->middleware('view:proc.consentimientos')->name('consentimiento');
        Route::get('tarjeta-implante', [$c, 'implantCard'])->middleware('view:proc.implantes')->name('tarjeta-implante');
        Route::get('solicitud', [$c, 'requestForm'])->middleware('view:proc.solicitud')->name('solicitud');
        Route::get('fotografias', [$c, 'photos'])->middleware('view:proc.fotografias')->name('fotografias');
        Route::get('nota-quirurgica', [$c, 'surgicalNote'])->middleware('view:proc.notasqx')->name('nota-quirurgica');
        // Las notas clínicas se capturan en CUATRO pestañas y el impreso las recorre todas:
        // basta ver una para poder imprimir el formato.
        Route::get('notas-clinicas', [$c, 'clinicalNotes'])->middleware('view:proc.ingreso,proc.preoperatoria,proc.evoluciones,proc.egreso')->name('notas-clinicas');
        Route::get('kardex', [$c, 'kardex'])->middleware('view:proc.kardex')->name('kardex');
        Route::get('enfermeria', [$c, 'nursing'])->middleware('view:proc.enfermeria')->name('enfermeria');
        Route::get('receta', [$c, 'prescription'])->middleware('view:proc.recetas')->name('receta');
        // RECETA CONTROLADA (COFEPRIS, 29-ago-2026): la misma receta en el formato que exige un
        // medicamento de fracción I–III. Misma guardia de pestaña que la receta normal — es el
        // mismo documento y la misma PHI, solo que impreso para registro.
        Route::get('receta-controlada', [$c, 'controlledPrescription'])->middleware('view:proc.recetas')->name('receta-controlada');
        Route::get('insumos', [$c, 'materials'])->middleware('view:proc.materiales')->name('insumos');
        // CEYE por procedimiento (formatos de la clínica p. 22-23): los llena enfermería
        // quirúrgica con el material del paciente, por eso los abre Insumos o Enfermería.
        Route::get('material-esteril', [$c, 'sterileMaterialCheck'])->middleware('view:proc.materiales,proc.enfermeria')->name('material-esteril');
        Route::get('indicadores-esterilizacion', [$c, 'sterilizationIndicators'])->middleware('view:proc.materiales,proc.enfermeria')->name('indicadores-esterilizacion');
        Route::get('implantes', [$c, 'implants'])->middleware('view:proc.implantes')->name('implantes');
        // Pestañas que no tenían impreso propio (beta test 2026-07-29). Los expone también la
        // Lista de Trabajo, por eso admiten `menu.worklist` como segunda llave.
        Route::get('laboratorios', [$c, 'labs'])->middleware('view:proc.laboratorios,menu.worklist')->name('laboratorios');
        Route::get('archivos', [$c, 'files'])->middleware('view:proc.archivos,menu.worklist')->name('archivos');
        // Formatos del establecimiento que faltaban en el HIS (auditoría 2026-08-03).
        // La ficha de identificación NO lleva guardia de pestaña: es la carátula administrativa
        // del expediente, no la captura de ninguna pestaña.
        Route::get('ficha-identificacion', [$c, 'patientIdCard'])->name('ficha-identificacion');
        Route::get('valoracion-enfermeria', [$c, 'nursingAssessment'])->middleware('view:proc.enfermeria')->name('valoracion-enfermeria');
        Route::get('enfermeria-quirurgica', [$c, 'perioperativeNursing'])->middleware('view:proc.enfermeria')->name('enfermeria-quirurgica');
        Route::get('ucpa', [$c, 'pacu'])->middleware('view:proc.enfermeria,proc.anestesia')->name('ucpa');
        // Documentos legales entregados al paciente (Aviso de Privacidad, Carta de Derechos):
        // el texto vive en Doc. Legales; aquí se imprime en membrete con acuse de recibo.
        // Sin guardia de pestaña: se entregan en admisión, no salen de ninguna captura.
        Route::get('legal/{code}', [$c, 'legalDocument'])->whereIn('code', [
            'privacy_notice', 'patient_rights', 'terms_conditions', 'liability_release',
        ])->name('legal');
        // Hoja de terapias de rehabilitación (SPEC §3). Con `?session=` sale la sesión sola.
        Route::get('terapias', [$c, 'therapies'])->middleware('view:proc.terapias')->name('terapias');
        Route::get('histopatologia/{pathologyStudy}', [$c, 'pathology'])->middleware('view:proc.histopatologia')->name('histopatologia');
        Route::get('histopatologia/{pathologyStudy}/etiqueta', [$c, 'pathologyLabel'])->middleware('view:proc.histopatologia')->name('histopatologia.etiqueta');
        // F3c — formatos de la clínica (p. 8-26) que no tenían impreso propio.
        $fp = \App\Http\Controllers\ClinicalFormPrintController::class;
        // La historia clínica se captura en la pestaña Nota de ingreso; se imprime con la misma
        // guardia que el resto de las notas clínicas (basta ver una de sus pestañas).
        Route::get('historia-clinica', [$fp, 'clinicalHistory'])->middleware('view:proc.ingreso,proc.preoperatoria,proc.evoluciones,proc.egreso')->name('historia-clinica');
        Route::get('registro-enfermeria', [$fp, 'nursingChart'])->middleware('view:proc.enfermeria')->name('registro-enfermeria');
        Route::get('registro-transoperatorio', [$fp, 'transoperative'])->middleware('view:proc.enfermeria')->name('registro-transoperatorio');
        Route::get('corta-estancia', [$fp, 'shortStay'])->middleware('view:proc.enfermeria')->name('corta-estancia');
        // Las indicaciones las escribe el médico (Evoluciones) y las atiende enfermería (Kárdex/Enfermería).
        Route::get('indicaciones', [$fp, 'medicalOrders'])->middleware('view:proc.evoluciones,proc.kardex,proc.enfermeria')->name('indicaciones');
    });

    // Solicitud de Estudio Histopatológico + etiqueta de muestra — auditado (PHI).
    Route::middleware(['can:ver-interpretaciones', 'view:proc.histopatologia'])->group(function () {
        $patc = \App\Http\Controllers\PathologyController::class;
        Route::post('/studies/{study}/pathology', [$patc, 'store'])->middleware('can:editar')->name('proc.pathology.store');
        Route::post('/pathology/{pathologyStudy}/status', [$patc, 'updateStatus'])->middleware('can:editar')->name('proc.pathology.status');
        Route::delete('/pathology/{pathologyStudy}', [$patc, 'destroy'])->middleware('can:eliminar')->name('proc.pathology.destroy');
    });

    // TERAPIAS DE REHABILITACIÓN (SPEC §3) — DENTRO de Procedimientos, no en un módulo
    // aparte (decisión de producto, 2026-08-28). Mismo gate que la estación: el MÉDICO las ve
    // como parte de su vista clínica normal, y `StudyPolicy` (dentro del controlador) corta
    // por unidad/médico asignado igual que con el resto del expediente.
    Route::middleware('can:ver-interpretaciones')->group(function () {
        $tc = \App\Http\Controllers\TherapyController::class;
        Route::get('/studies/{study}/therapies', [$tc, 'index'])->name('proc.therapies.index');
        Route::post('/studies/{study}/therapies', [$tc, 'store'])->middleware('can:editar')->name('proc.therapies.store');
        Route::put('/therapy-sessions/{therapySession}', [$tc, 'update'])->middleware('can:editar')->name('proc.therapies.update');
        Route::post('/therapy-sessions/{therapySession}/attend', [$tc, 'attend'])->middleware('can:editar')->name('proc.therapies.attend');
        Route::delete('/therapy-sessions/{therapySession}', [$tc, 'destroy'])->middleware('can:eliminar')->name('proc.therapies.destroy');
    });

    // Trazabilidad de implantes/prótesis (serie/lote/caducidad) — auditado.
    Route::middleware('can:ver-interpretaciones')->group(function () {
        $ic = \App\Http\Controllers\ImplantController::class;
        Route::get('/studies/{study}/implants', [$ic, 'index'])->middleware('view:proc.implantes')->name('proc.implants.index');
        Route::post('/studies/{study}/implants', [$ic, 'store'])->middleware(['can:editar', 'view:proc.implantes'])->name('proc.implants.store');
        Route::delete('/implants/{implant}', [$ic, 'destroy'])->middleware(['can:eliminar', 'view:proc.implantes'])->name('proc.implants.destroy');
        Route::post('/implants/{implant}/card-delivered', [$ic, 'cardDelivered'])->middleware(['can:editar', 'view:proc.implantes'])->name('proc.implants.card');
        // Plan de seguimiento postoperatorio (controles + NPS).
        $fuc = \App\Http\Controllers\FollowupController::class;
        Route::get('/studies/{study}/followups', [$fuc, 'index'])->name('proc.followups.index');
        Route::post('/studies/{study}/followups/generate', [$fuc, 'generate'])->middleware('can:editar')->name('proc.followups.generate');
        Route::post('/studies/{study}/followups', [$fuc, 'store'])->middleware('can:editar')->name('proc.followups.store');
        Route::post('/followups/{followup}/done', [$fuc, 'done'])->middleware('can:editar')->name('proc.followups.done');
        Route::delete('/followups/{followup}', [$fuc, 'destroy'])->middleware('can:eliminar')->name('proc.followups.destroy');
    });

    // Fotografías clínicas (Pre-QX / Post-QX inmediato / Seguimiento) — dato sensible, servidas
    // por controlador (privado, GCS-ready) con bitácora de acceso PHI. Requiere consentimiento.
    Route::middleware(['can:ver-interpretaciones', 'view:proc.fotografias'])->group(function () {
        $pc = \App\Http\Controllers\ClinicalPhotoController::class;
        Route::get('/studies/{study}/photos', [$pc, 'index'])->name('proc.photos.index');
        Route::post('/studies/{study}/photos', [$pc, 'store'])->middleware('can:editar')->name('proc.photos.store');
        Route::get('/photos/{photo}/file', [$pc, 'file'])->name('photos.file');
        Route::delete('/photos/{photo}', [$pc, 'destroy'])->middleware('can:eliminar')->name('photos.destroy');
    });

    // Archivos del paciente desde Procedimientos (adjuntos del expediente: laboratorios en PDF,
    // estudios externos, cualquier documento). Enfermería los anexa aquí sin necesitar el gate
    // ver-pacientes (mismo criterio que las notas Qx). Acceso a PHI auditado.
    Route::middleware(['can:ver-interpretaciones', 'view:proc.archivos,menu.worklist'])->group(function () {
        $ec = \App\Http\Controllers\ExpedienteController::class;
        Route::get('/studies/{study}/files', [$ec, 'studyFiles'])->name('proc.files.index');
        Route::post('/studies/{study}/files', [$ec, 'storeStudyFile'])->middleware('can:editar')->name('proc.files.store');
        Route::get('/clinical-files/{id}/view', [$ec, 'downloadFile'])->name('proc.files.download');
        Route::delete('/clinical-files/{id}', [$ec, 'destroyFile'])->middleware('can:eliminar')->name('proc.files.destroy');
    });

    // Documentación clínica del procedimiento (anestesia, checklist, consentimientos, enfermería)
    // A1 (revisión 2026-11-23, port adaptado de la clínica §B-7 `9feacce`): ver la pestaña no es
    // escribir en ella. Toda escritura de este bloque exige `can:editar` (fuera dependencia y el
    // capturista «solo agregar»), y las de enfermería y kárdex además la capacidad de SU pestaña
    // en el perfil. En qué procedimiento se escribe lo decide `StudyPolicy::view` dentro de cada
    // controlador (correcciones de la mañana).
    Route::middleware('can:ver-interpretaciones')->group(function () {
        Route::put('/studies/{id}/anesthesia', [\App\Http\Controllers\ProcedureClinicalController::class, 'upsertAnesthesia'])->middleware(['can:editar', 'view:proc.anestesia'])->name('procedures.anesthesia');
        // Recuperación post-anestésica (UCPA): serie de Aldrete, notas firmadas y egreso (F3b).
        Route::put('/studies/{id}/recovery', [\App\Http\Controllers\RecoveryController::class, 'upsert'])->middleware(['can:editar', 'view:proc.enfermeria,proc.anestesia'])->name('procedures.recovery');
        Route::put('/recovery/aldrete-minimo', [\App\Http\Controllers\RecoveryController::class, 'updateMinScore'])->middleware('can:es-admin')->name('procedures.recovery.min');
        // Hoja de Ingreso/Admisión (NOM-004 + NOM-026): la captura recepción/admisión.
        Route::put('/studies/{id}/admission', [\App\Http\Controllers\ProcedureClinicalController::class, 'upsertAdmission'])->middleware(['can:editar', 'view:proc.admision'])->name('procedures.admission');
        Route::put('/studies/{id}/checklist', [\App\Http\Controllers\ProcedureClinicalController::class, 'upsertChecklist'])->middleware(['can:editar', 'view:proc.checklist'])->name('procedures.checklist');
        Route::post('/studies/{id}/consents', [\App\Http\Controllers\ProcedureClinicalController::class, 'storeConsent'])->middleware(['can:editar', 'view:proc.consentimientos'])->name('procedures.consents.store');
        Route::post('/consents/{id}/sign', [\App\Http\Controllers\ProcedureClinicalController::class, 'signConsent'])->middleware(['can:editar', 'view:proc.consentimientos'])->name('procedures.consents.sign');
        Route::post('/studies/{id}/nursing', [\App\Http\Controllers\ProcedureClinicalController::class, 'storeNursing'])->middleware(['can:editar', 'view:proc.enfermeria', 'cap:proc.enfermeria,crear'])->name('procedures.nursing');
        // Horas del trans-operatorio capturadas desde la hoja de enfermería (mismo control que AgendaQX).
        Route::post('/studies/{id}/surgery-times', [\App\Http\Controllers\AgendaQxController::class, 'timesForStudy'])->middleware(['feature.quirofano', 'can:editar', 'cap:proc.enfermeria,editar'])->name('procedures.surgery-times');
        Route::put('/studies/{id}/materials', [\App\Http\Controllers\ProcedureClinicalController::class, 'syncMaterials'])->middleware(['can:editar', 'view:proc.materiales'])->name('procedures.materials');
        // 19-oct: reabrir consumo cerrado + charolas ligadas a la cirugía.
        Route::post('/studies/{id}/materials/reabrir', [\App\Http\Controllers\ProcedureClinicalController::class, 'reopenMaterials'])->middleware(['can:editar', 'view:proc.materiales'])->name('procedures.materials.reopen');
        Route::post('/studies/{id}/charolas', [\App\Http\Controllers\ProcedureClinicalController::class, 'attachTray'])->middleware(['can:editar', 'view:proc.materiales'])->name('procedures.trays.attach');
        Route::delete('/studies/{id}/charolas/{trayId}', [\App\Http\Controllers\ProcedureClinicalController::class, 'detachTray'])->whereNumber('trayId')->middleware(['can:editar', 'view:proc.materiales'])->name('procedures.trays.detach');
        Route::put('/studies/{id}/surgical-note', [\App\Http\Controllers\ProcedureClinicalController::class, 'upsertSurgicalNote'])->middleware(['can:escribir-nota-clinica', 'view:proc.notasqx'])->name('procedures.surgical-note');
        // Diagnósticos CIE + cama del paciente
        Route::post('/studies/{id}/diagnoses', [\App\Http\Controllers\ProcedureClinicalController::class, 'storeDiagnosis'])->middleware('can:editar')->name('procedures.diagnoses.store');
        Route::delete('/diagnoses/{id}', [\App\Http\Controllers\ProcedureClinicalController::class, 'destroyDiagnosis'])->middleware('can:eliminar')->name('procedures.diagnoses.destroy');
        Route::post('/studies/{id}/bed', [\App\Http\Controllers\ProcedureClinicalController::class, 'assignBed'])->middleware('can:editar')->name('procedures.bed.assign');
        Route::delete('/studies/{id}/bed', [\App\Http\Controllers\ProcedureClinicalController::class, 'releaseBed'])->middleware('can:editar')->name('procedures.bed.release');
        // Expediente Quirúrgico (flag propio): notas NOM-004 por estudio + recetas médicas.
        // La nota clínica es un endpoint COMPARTIDO por 4 pestañas (ingreso/preop/
        // evoluciones/egreso): basta ver UNA de ellas para escribir su tipo de nota.
        Route::post('/studies/{id}/clinical-note', [\App\Http\Controllers\ProcedureClinicalController::class, 'storeClinicalNote'])->middleware(['feature.expediente_qx', 'can:escribir-nota-clinica', 'view:proc.ingreso,proc.preoperatoria,proc.evoluciones,proc.egreso'])->name('procedures.clinical-note');
        Route::put('/studies/{id}/prescription', [\App\Http\Controllers\ProcedureClinicalController::class, 'upsertPrescription'])->middleware(['feature.expediente_qx', 'can:escribir-nota-clinica', 'view:proc.recetas'])->name('procedures.prescription');
        // Kárdex de Enfermería (MAR)
        Route::middleware(['feature.expediente_qx', 'view:proc.kardex'])->group(function () {
            Route::put('/studies/{id}/kardex', [\App\Http\Controllers\ProcedureClinicalController::class, 'saveKardex'])->middleware(['can:editar', 'cap:proc.kardex,editar'])->name('procedures.kardex.save');
            Route::post('/studies/{id}/kardex/med', [\App\Http\Controllers\ProcedureClinicalController::class, 'addKardexMed'])->middleware(['can:editar', 'cap:proc.kardex,crear'])->name('procedures.kardex.med');
            Route::post('/kardex-meds/{id}/toggle', [\App\Http\Controllers\ProcedureClinicalController::class, 'toggleKardexMed'])->middleware(['can:editar', 'cap:proc.kardex,editar'])->name('procedures.kardex.toggle');
            Route::delete('/kardex-meds/{id}', [\App\Http\Controllers\ProcedureClinicalController::class, 'destroyKardexMed'])->middleware(['can:editar', 'cap:proc.kardex,editar'])->name('procedures.kardex.destroy');
        });
        Route::get('/cie/search', [\App\Http\Controllers\WardController::class, 'searchCie'])->name('cie.search');
        // F3c — Registro Clínico de Enfermería (p. 12): gráfica horaria, control de líquidos,
        // sondas/catéter y soluciones. Renglones de solo-anexar: se anulan con motivo, no se editan.
        $ncc = \App\Http\Controllers\NursingChartController::class;
        Route::get('/studies/{study}/nursing-chart', [$ncc, 'index'])->name('nursing-chart.index');
        Route::post('/studies/{study}/nursing-vitals', [$ncc, 'storeVitals'])->middleware(['can:editar', 'cap:proc.enfermeria,crear'])->name('nursing-chart.vitals');
        Route::post('/studies/{study}/nursing-fluids', [$ncc, 'storeFluid'])->middleware(['can:editar', 'cap:proc.enfermeria,crear'])->name('nursing-chart.fluids');
        Route::post('/studies/{study}/nursing-devices', [$ncc, 'storeDevice'])->middleware(['can:editar', 'cap:proc.enfermeria,crear'])->name('nursing-chart.devices');
        Route::post('/nursing-devices/{device}/remove', [$ncc, 'removeDevice'])->middleware(['can:editar', 'cap:proc.enfermeria,editar'])->name('nursing-chart.devices.remove');
        Route::post('/studies/{study}/nursing-solutions', [$ncc, 'storeSolution'])->middleware(['can:editar', 'cap:proc.enfermeria,crear'])->name('nursing-chart.solutions');
        Route::post('/nursing-solutions/{solution}/end', [$ncc, 'endSolution'])->middleware(['can:editar', 'cap:proc.enfermeria,editar'])->name('nursing-chart.solutions.end');
        Route::post('/nursing-chart/{kind}/{id}/void', [$ncc, 'void'])->middleware(['can:editar', 'cap:proc.enfermeria,editar'])->whereIn('kind', ['vitals', 'fluids', 'devices', 'solutions'])->whereNumber('id')->name('nursing-chart.void');
        // F3c — Hoja de indicaciones médicas (p. 25): el médico indica y suspende; enfermería
        // se da por enterada y aplica. Nada se edita ni se borra.
        $moc = \App\Http\Controllers\MedicalOrderController::class;
        Route::get('/studies/{study}/medical-orders', [$moc, 'index'])->name('medical-orders.index');
        Route::post('/studies/{study}/medical-orders', [$moc, 'store'])->middleware('can:escribir-nota-clinica')->name('medical-orders.store');
        Route::post('/medical-orders/{order}/acknowledge', [$moc, 'acknowledge'])->middleware('can:editar')->name('medical-orders.acknowledge');
        Route::post('/medical-orders/{order}/apply', [$moc, 'apply'])->middleware('can:editar')->name('medical-orders.apply');
        Route::post('/medical-orders/{order}/suspend', [$moc, 'suspend'])->middleware('can:escribir-nota-clinica')->name('medical-orders.suspend');
        // F3c — precarga de la historia clínica estructurada (p. 8-9).
        Route::get('/studies/{study}/clinical-history/prefill', [\App\Http\Controllers\ClinicalHistoryController::class, 'prefill'])->name('clinical-history.prefill');
        // Laboratorios / estudios preoperatorios (NOM-026): solicitud + resultados externos.
        Route::post('/studies/{id}/lab-orders', [\App\Http\Controllers\LabOrderController::class, 'store'])->middleware(['can:editar', 'view:proc.laboratorios,menu.worklist'])->name('labs.store');
        Route::post('/lab-items/{item}/result', [\App\Http\Controllers\LabOrderController::class, 'result'])->middleware(['can:editar', 'view:proc.laboratorios,menu.worklist'])->name('labs.result');
        Route::delete('/lab-orders/{labOrder}', [\App\Http\Controllers\LabOrderController::class, 'destroy'])->middleware(['can:eliminar', 'view:proc.laboratorios,menu.worklist'])->name('labs.destroy');
        Route::get('/lab-orders/{labOrder}/print', [\App\Http\Controllers\LabOrderController::class, 'print'])->middleware('view:proc.laboratorios,menu.worklist')->name('labs.print');
    });

    // P2 · ADMINISTRACIÓN de la Tarjeta Cliente Frecuente: ajustes, baja/reactivación,
    // reposición del plástico, reverso por contrapartida y caducidad (apagada).
    // Crea o destruye PASIVO de la empresa → mismo gate que catálogos (admin +
    // administrativo + capturista). RECEPCIÓN NO ENTRA, aunque cobre con puntos.
    Route::middleware('can:gestionar-catalogos')->prefix('tarjetas-admin')->name('loyalty.admin.')->group(function () {
        $la = \App\Http\Controllers\LoyaltyAdminController::class;
        Route::get('/', [$la, 'index'])->middleware('view:menu.tarjetas')->name('index');
        Route::get('/{card}/movimientos', [$la, 'movements'])->name('movements');
        // Revisión 2026-11-25 (M5): ajustar, dar de baja, reactivar, revertir y caducar CREAN O
        // DESTRUYEN pasivo de la empresa: es editar. El Capturista («solo agregar») lo hacía.
        Route::post('/{card}/ajuste', [$la, 'adjust'])->name('adjust')->middleware('can:editar');
        Route::post('/{card}/baja', [$la, 'deactivate'])->name('deactivate')->middleware('can:editar');
        Route::post('/{card}/reactivar', [$la, 'reactivate'])->name('reactivate')->middleware('can:editar');
        Route::post('/{card}/reposicion', [$la, 'replace'])->name('replace');
        Route::post('/movimientos/{movement}/reverso', [$la, 'reverse'])->name('reverse')->middleware('can:editar');
        Route::post('/caducidad/simular', [$la, 'simulateExpiry'])->name('expiry.simulate');
        Route::post('/caducidad/aplicar', [$la, 'applyExpiry'])->name('expiry.apply')->middleware('can:editar');
    });

    // LIS (B2, portado del LIS de la familia): captura de resultados CUANTITATIVOS con rangos
    // de referencia por edad/sexo y bandera derivada+pintada server-side. El
    // versionado inmutable vive en Result::record(); aquí solo capa HTTP. Gate
    // propio (capturar-resultado): el químico/técnico captura sin necesitar el
    // gate de interpretaciones.
    Route::post('/results', [\App\Http\Controllers\ResultController::class, 'store'])
        ->middleware('can:capturar-resultado')->name('results.store');
    Route::get('/studies/{study}/results', [\App\Http\Controllers\ResultController::class, 'index'])
        ->middleware('can:capturar-resultado')->name('results.index');
    Route::get('/studies/{study}/capturar', [\App\Http\Controllers\ResultController::class, 'capture'])
        ->middleware('can:capturar-resultado')->name('results.capture');
    // Impreso del reporte de laboratorio (banderas + referencias pintadas server-side).
    Route::get('/studies/{study}/results/print', [\App\Http\Controllers\ResultController::class, 'print'])
        ->middleware('can:capturar-resultado')->name('results.print');

    // URGENCIAS (B8): tablero del día con triage de 5 niveles; conversión a
    // hospitalización reusa Study + camas. Todo con impreso (Hoja de Urgencias).
    Route::middleware('can:ver-urgencias')->group(function () {
        Route::get('/urgencias', [\App\Http\Controllers\EmergencyController::class, 'index'])->name('emergency.index')->middleware('view:menu.urgencias');
        Route::post('/urgencias', [\App\Http\Controllers\EmergencyController::class, 'store'])->name('emergency.store');
        Route::post('/urgencias/{visit}/triage', [\App\Http\Controllers\EmergencyController::class, 'triage'])->name('emergency.triage');
        Route::post('/urgencias/{visit}/estado', [\App\Http\Controllers\EmergencyController::class, 'setStatus'])->name('emergency.status');
        Route::post('/urgencias/{visit}/ingresar', [\App\Http\Controllers\EmergencyController::class, 'admit'])->name('emergency.admit');
        Route::get('/urgencias/{visit}/print', [\App\Http\Controllers\EmergencyController::class, 'print'])->name('emergency.print');
    });

    // BANCO DE SANGRE (B9): inventario de hemocomponentes + solicitudes de
    // transfusión (reserva FEFO), con impreso de solicitud (NOM-253).
    Route::middleware('can:gestionar-banco-sangre')->group(function () {
        Route::get('/banco-sangre', [\App\Http\Controllers\BloodBankController::class, 'index'])->name('bloodbank.index')->middleware('view:menu.banco_sangre');
        Route::post('/banco-sangre/unidades', [\App\Http\Controllers\BloodBankController::class, 'storeUnit'])->name('bloodbank.units.store');
        Route::post('/banco-sangre/solicitudes', [\App\Http\Controllers\BloodBankController::class, 'storeRequest'])->name('bloodbank.requests.store');
        Route::post('/banco-sangre/solicitudes/{transfusionRequest}/reservar', [\App\Http\Controllers\BloodBankController::class, 'reserve'])->name('bloodbank.requests.reserve');
        Route::post('/banco-sangre/solicitudes/{transfusionRequest}/cerrar', [\App\Http\Controllers\BloodBankController::class, 'close'])->name('bloodbank.requests.close');
        Route::get('/banco-sangre/solicitudes/{transfusionRequest}/print', [\App\Http\Controllers\BloodBankController::class, 'print'])->name('bloodbank.requests.print');
    });

    // DIETAS (porte del EMR): censo de dietas por cama, órdenes por episodio
    // (cambio = orden nueva, historial NOM-004), catálogo white-label e
    // impresos (orden DIE- y lista de cocina).
    Route::middleware('can:gestionar-dietas')->group(function () {
        $dc = \App\Http\Controllers\DietController::class;
        Route::get('/dietas', [$dc, 'index'])->name('diets.index')->middleware('view:menu.dietas');
        Route::post('/dietas/tipos', [$dc, 'storeType'])->name('diets.types.store');
        Route::put('/dietas/tipos/{dietType}', [$dc, 'updateType'])->name('diets.types.update');
        Route::get('/dietas/cocina/print', [$dc, 'kitchenPrint'])->name('diets.kitchen.print');
        Route::get('/studies/{study}/diet-orders', [$dc, 'ordersForStudy'])->middleware('view:proc.dieta,menu.dietas')->name('diets.orders.index');
        // Indicar/cambiar dieta = orden clínica (NOM-004): solo quien escribe notas clínicas
        // (médicos/cirujano/anestesiólogo/admin). Enfermería/técnico operan pero no indican.
        Route::post('/studies/{study}/diet-orders', [$dc, 'storeOrder'])->middleware(['can:escribir-nota-clinica', 'view:proc.dieta,menu.dietas'])->name('diets.orders.store');
        Route::post('/diet-orders/{dietOrder}/estado', [$dc, 'setStatus'])->middleware('view:proc.dieta,menu.dietas')->name('diets.orders.status');
        Route::get('/diet-orders/{dietOrder}/print', [$dc, 'print'])->middleware('view:proc.dieta,menu.dietas')->name('diets.orders.print');
    });

    // CONSULTA EXTERNA: agenda del día por consultorio, ciclo de la cita
    // (llegada/espera/consulta) y conversión a episodio (Study, modalidad CON).
    Route::middleware('can:gestionar-consulta-externa')->group(function () {
        $oc = \App\Http\Controllers\OutpatientController::class;
        Route::get('/consulta-externa', [$oc, 'index'])->name('outpatient.index')->middleware('view:menu.consulta_externa');
        Route::post('/citas', [$oc, 'store'])->name('outpatient.store');
        Route::put('/citas/{appointment}', [$oc, 'update'])->name('outpatient.update');
        Route::post('/citas/{appointment}/accion', [$oc, 'action'])->name('outpatient.action');
        Route::get('/citas/{appointment}/print', [$oc, 'print'])->name('outpatient.print');
        Route::get('/consulta-externa/dia/print', [$oc, 'dayPrint'])->name('outpatient.day.print');
        // Revisión 2026-11-25: consultorios y tipos de cita son CATÁLOGO (el manual de Admisión
        // dice que se dan de alta en Catálogos → Consultorios). Antes los editaba cualquiera con
        // acceso a Consulta Externa, médicos incluidos.
        Route::middleware('can:gestionar-catalogos')->group(function () use ($oc) {
            Route::post('/consulta-externa/consultorios', [$oc, 'storeRoom'])->name('outpatient.rooms.store');
            Route::put('/consulta-externa/consultorios/{consultingRoom}', [$oc, 'updateRoom'])->middleware('can:editar')->name('outpatient.rooms.update');
            Route::post('/consulta-externa/tipos', [$oc, 'storeType'])->name('outpatient.types.store');
            Route::put('/consulta-externa/tipos/{appointmentType}', [$oc, 'updateType'])->middleware('can:editar')->name('outpatient.types.update');
        });
    });

    // INTERCONSULTAS: bandeja transversal al episodio (urgencias/hosp/consulta);
    // la respuesta se sella como ClinicalNote 'interconsulta' NOM-004. ITC- impreso.
    Route::middleware('can:gestionar-interconsultas')->group(function () {
        $icc = \App\Http\Controllers\InterconsultController::class;
        Route::get('/interconsultas', [$icc, 'index'])->name('interconsults.index')->middleware('view:menu.interconsultas');
        Route::post('/interconsultas', [$icc, 'store'])->name('interconsults.store');
        Route::post('/interconsultas/{interconsultation}/atender', [$icc, 'attend'])->name('interconsults.attend');
        Route::post('/interconsultas/{interconsultation}/responder', [$icc, 'respond'])->name('interconsults.respond');
        Route::post('/interconsultas/{interconsultation}/cancelar', [$icc, 'cancel'])->name('interconsults.cancel');
        Route::get('/interconsultas/{interconsultation}/print', [$icc, 'print'])->name('interconsults.print');
    });

    // Catalogs (Services, Payers, Users) — C-2: solo gestión administrativa
    Route::middleware('can:gestionar-catalogos')->group(function () {
        Route::get('/catalogs', [\App\Http\Controllers\CatalogController::class, 'index'])->name('catalogs.index')->middleware('view:menu.catalogos');
        Route::get('/servicios', [\App\Http\Controllers\CatalogController::class, 'index'])->name('catalogs.services');
        Route::get('/dependencias', [\App\Http\Controllers\CatalogController::class, 'index'])->name('catalogs.payers');
        Route::get('/u', [\App\Http\Controllers\CatalogController::class, 'index'])->name('catalogs.users');
        Route::get('/estudios/categorias', [\App\Http\Controllers\CatalogController::class, 'index'])->name('catalogs.services.legacy');
        Route::post('/catalogs/services', [\App\Http\Controllers\CatalogController::class, 'storeService'])->name('catalogs.services.store');
        Route::post('/catalogs/payers', [\App\Http\Controllers\CatalogController::class, 'storePayer'])->name('catalogs.payers.store');
        // Categorías / subcategorías de producto (dos niveles). Alimentan la
        // clasificación del catálogo de Inventarios y la bandera de medicamento.
        Route::post('/catalogs/product-categories', [\App\Http\Controllers\CatalogController::class, 'storeProductCategory'])->name('catalogs.product-categories.store');
        Route::post('/catalogs/product-subcategories', [\App\Http\Controllers\CatalogController::class, 'storeProductSubcategory'])->name('catalogs.product-subcategories.store');
        // Tipos de terapia de rehabilitación (SPEC §3): catálogo editable, no enum.
        Route::post('/catalogs/therapy-types', [\App\Http\Controllers\CatalogController::class, 'storeTherapyType'])->name('catalogs.therapy-types.store');
        Route::post('/catalogs/pathologists', [\App\Http\Controllers\CatalogController::class, 'storePathologist'])->name('catalogs.pathologists.store');
        Route::post('/catalogs/hospital-charges', [\App\Http\Controllers\CatalogController::class, 'storeHospitalCharge'])->name('catalogs.hospital-charges.store');
        Route::post('/catalogs/equipment', [\App\Http\Controllers\CatalogController::class, 'storeEquipment'])->name('catalogs.equipment.store');
        Route::post('/catalogs/branches', [\App\Http\Controllers\CatalogController::class, 'storeBranch'])->name('catalogs.branches.store');
        // Modalidades / Departamentos (catálogo white label: define departamentos y procedimientos).
        Route::post('/catalogs/modalities', [\App\Http\Controllers\CatalogController::class, 'storeModality'])->name('catalogs.modalities.store');
        // Borrado en 3 niveles unificado para TODOS los catálogos (borra si no hay referencias,
        // si no da de baja). {type} ∈ services|payers|equipment|doctors|rooms|surgeons|
        // anesthesiologists|nurses|branches|modalities.
        // Sustituye a la antigua ruta catalogs.branches.destroy (destroyBranch ya no existe).
        Route::delete('/catalogs/{type}/{id}', [\App\Http\Controllers\CatalogController::class, 'destroyCatalog'])
            ->whereIn('type', ['services', 'payers', 'equipment', 'doctors', 'rooms', 'consulting-rooms', 'surgeons', 'anesthesiologists', 'nurses', 'branches', 'modalities', 'therapy-types', 'pathologists', 'hospital-charges'])
            ->whereNumber('id')->middleware('can:eliminar')->name('catalogs.destroy');
        // Alta/edición de usuarios y PINs: SOLO admin (cierre de auditoría M-001: con solo
        // 'gestionar-catalogos', Administrativo/Capturista podían crear usuarios con rol
        // Admin o re-asignar PINs de cobro → escalada de privilegios).
        Route::post('/catalogs/users', [\App\Http\Controllers\CatalogController::class, 'storeUser'])->middleware('can:es-admin')->name('catalogs.users.store');
        Route::post('/catalogs/users/{id}/pin', [\App\Http\Controllers\CatalogController::class, 'updatePin'])->middleware('can:es-admin')->name('catalogs.users.pin');
        // Catálogo de Quirófanos (recurso AgendaQX) — solo si el módulo de quirófanos está activo.
        Route::post('/catalogs/operating-rooms', [\App\Http\Controllers\CatalogController::class, 'storeOperatingRoom'])
            ->middleware('feature.quirofano')->name('catalogs.operating-rooms.store');
        // Consultorios en renta (agendas de consultorio). Máximo 10.
        Route::post('/catalogs/consulting-rooms', [\App\Http\Controllers\CatalogController::class, 'storeConsultingRoom'])->name('catalogs.consulting-rooms.store');
        // Catálogos SEPARADOS de personal quirúrgico (cirujanos/anestesiólogos/enfermeras).
        Route::post('/catalogs/staff', [\App\Http\Controllers\CatalogController::class, 'storeStaff'])
            ->middleware('feature.quirofano')->name('catalogs.staff.store');
        // Médicos tratantes (catálogo Doctor) con firma autógrafa.
        Route::post('/catalogs/doctors', [\App\Http\Controllers\CatalogController::class, 'storeDoctor'])->name('catalogs.doctors.store');
        Route::get('/catalogs/doctors/{id}/signature', [\App\Http\Controllers\CatalogController::class, 'doctorSignature'])->name('catalogs.doctors.signature');
        // Preview de la firma autógrafa del personal quirúrgico.
        Route::get('/catalogs/staff/{type}/{id}/signature', [\App\Http\Controllers\CatalogController::class, 'staffSignature'])
            ->name('catalogs.staff.signature');
    });

    // Finances — C-2: solo gestión administrativa
    Route::middleware('can:ver-finanzas')->group(function () {
        Route::get('/finances', [\App\Http\Controllers\FinanceController::class, 'index'])->name('finances.index')->middleware('view:menu.finanzas');
        Route::get('/finanzas', [\App\Http\Controllers\FinanceController::class, 'index'])->name('finances.legacy');
        Route::get('/finanzas/control', [\App\Http\Controllers\FinanceController::class, 'index'])->name('finances.control.legacy');
        Route::get('/finanzas/cheques', [\App\Http\Controllers\FinanceController::class, 'index'])->name('finances.cheques.legacy');
        Route::get('/finanzas/cuentas', [\App\Http\Controllers\FinanceController::class, 'index'])->name('finances.cuentas.legacy');
        Route::post('/finances/accounts', [\App\Http\Controllers\FinanceController::class, 'storeBankAccount'])->name('finances.accounts.store');
        Route::post('/finances/entries', [\App\Http\Controllers\FinanceController::class, 'storeEntry'])->name('finances.entries.store');
    });

    // Corte de caja por cajero (cada quien imprime el suyo; admin/recepción ven todos + maestro).
    Route::middleware('can:ver-corte')->group(function () {
        Route::get('/corte', [\App\Http\Controllers\CorteController::class, 'index'])->name('corte.index')->middleware('view:menu.corte');
    });

    // Reports (Directivo, Modalidades, Corte de Caja, Sabana) — C-2
    Route::middleware('can:ver-reportes')->group(function () {
        Route::get('/reports', [\App\Http\Controllers\ReportController::class, 'index'])->name('reports.index')->middleware('view:menu.reportes');
        Route::get('/reporte', [\App\Http\Controllers\ReportController::class, 'index'])->name('reports.legacy');
        Route::get('/reports/export', [\App\Http\Controllers\ReportController::class, 'export'])->name('reports.export');
    });

    // REPORTE SEMANAL DE TERAPIAS (SPEC §3) — segunda puerta al MISMO motor de reportes.
    // Gate propio (`ver-reporte-terapias` = admin + médico + enfermería, decisión de producto
    // 2026-08-28) porque `ver-reportes` abre la sábana, el corte y la rentabilidad: el dinero
    // de la casa, que ni el médico ni la enfermera miran. El controlador fuerza el tipo, así
    // que entrar por aquí NO destapa los otros diez reportes escribiendo `?tipo=`.
    Route::middleware('can:ver-reporte-terapias')->group(function () {
        Route::get('/reportes/terapias', [\App\Http\Controllers\ReportController::class, 'therapies'])
            ->name('reports.therapies')->middleware('view:menu.reporte_terapias');
        Route::get('/reportes/terapias/export', [\App\Http\Controllers\ReportController::class, 'therapiesExport'])
            ->name('reports.therapies.export');
    });

    // Captura asistida por IA: foto de identificación → borrador de datos del paciente.
    Route::post('/patients/scan-id', [\App\Http\Controllers\AiCaptureController::class, 'scanPatientId'])
        ->middleware('ai.balance')->name('patients.scan-id');

    // Dictado inteligente GENÉRICO: audio + esquema de campos de cualquier sección → valores por campo.
    // Disponible en todo el sistema (cualquier autenticado con saldo); el front declara los campos.
    Route::post('/ai/dictate-form', [\App\Http\Controllers\AiDictationController::class, 'dictateForm'])
        ->middleware('ai.balance')->name('ai.dictate-form');

    // Créditos de IA (panel: saldo, resumen de uso, recarga). Vista → Admin + Capturista
    // (antes la ruta quedaba abierta a cualquier autenticado). Las recargas (dinero) → solo Admin.
    Route::middleware('can:ver-creditos')->group(function () {
        Route::get('/ai-credits', [\App\Http\Controllers\AiCreditController::class, 'index'])->name('ai-credits.index')->middleware('view:menu.creditos');
        Route::get('/creditos-ia', [\App\Http\Controllers\AiCreditController::class, 'index'])->name('ai-credits.legacy')->middleware('view:menu.creditos');
    });
    Route::post('/ai-credits/recharge', [\App\Http\Controllers\AiCreditController::class, 'rechargeManual'])->middleware('can:es-admin')->name('ai-credits.recharge');
    Route::post('/ai-credits/stripe-intent', [\App\Http\Controllers\AiCreditController::class, 'createStripeIntent'])->middleware('can:es-admin')->name('ai-credits.stripe-intent');

    // Patients & Clinical History — C-2: matriz de pantalla
    Route::middleware('can:ver-pacientes')->group(function () {
        Route::get('/patients', [\App\Http\Controllers\PatientsController::class, 'index'])->name('patients.index')->middleware('view:menu.pacientes');
        Route::get('/pacientes', [\App\Http\Controllers\PatientsController::class, 'index'])->name('patients.legacy');
        Route::post('/patients', [\App\Http\Controllers\PatientsController::class, 'store'])->name('patients.store')->middleware('cap:menu.pacientes,crear');
        Route::get('/patients/history', [\App\Http\Controllers\PatientsController::class, 'history'])->name('patients.history');
        // PRE-REGISTROS del portal del paciente: la bandeja de Admisión (ver PatientRegistrationController).
        $pr = \App\Http\Controllers\PatientRegistrationController::class;
        Route::get('/pre-registros', [$pr, 'index'])->name('pre-registros.index')->middleware('view:menu.pacientes');
        Route::get('/pre-registros/{registro}', [$pr, 'show'])->name('pre-registros.show')->middleware('view:menu.pacientes');
        Route::get('/pre-registros/{registro}/archivos/{fileId}', [$pr, 'downloadFile'])->name('pre-registros.file')->middleware('view:menu.pacientes')->whereNumber('fileId');
        Route::post('/pre-registros/{registro}/crear-expediente', [$pr, 'createPatient'])->name('pre-registros.create')->middleware('cap:menu.pacientes,crear');
        Route::post('/pre-registros/{registro}/vincular', [$pr, 'linkPatient'])->name('pre-registros.link')->middleware('cap:menu.pacientes,crear');
        Route::post('/pre-registros/{registro}/devolver', [$pr, 'reject'])->name('pre-registros.reject')->middleware('cap:menu.pacientes,editar');
        Route::post('/pre-registros/{registro}/contrasena', [$pr, 'resetPassword'])->name('pre-registros.password')->middleware('cap:menu.pacientes,editar');
        // Export CSV del HISTÓRICO con los mismos filtros de la pantalla: lo que se ve es
        // lo que sale. Mismo gate de vista que la pantalla que refleja (`menu.pacientes`).
        // Ojo con los dos nombres parecidos que YA existen en este árbol y no son esto:
        //   · `patients.history`  → JSON del historial de UN paciente (modal de la tabla).
        //   · `patients.export`   → portabilidad ARCO de UN paciente (ArcoController).
        // Este es el tercero: extracción masiva del listado, y por eso va auditado.
        Route::get('/patients/history-export', [\App\Http\Controllers\PatientsController::class, 'exportHistory'])
            ->name('patients.history-export')->middleware('view:menu.pacientes');
        Route::get('/historial', [\App\Http\Controllers\PatientsController::class, 'history'])->name('patients.history.legacy');

        // Estado de cuenta por paciente (read-only, impreso). Revisión 2026-11-25: cargos,
        // descuentos y pagos de TODAS las unidades del paciente; es de quien cobra (mismo gate que
        // la cuenta del procedimiento y el recibo), no de cualquiera que abra el padrón.
        Route::get('/patients/{patient}/statement', [\App\Http\Controllers\PatientStatementController::class, 'print'])->middleware('can:cobrar')->name('patients.statement');

        // Export de portabilidad de datos (ARCO / LFPDPPP) — JSON consolidado, auditado.
        // Revisión 2026-11-25: el expediente completo (CURP, domicilio, antecedentes, diagnósticos,
        // pagos) lo saca quien atiende las solicitudes ARCO (`gestionar-legales`, como la pantalla
        // de Derechos ARCO), no cualquiera que vea el padrón (almacén y enfermería incluidos).
        Route::get('/patients/{patient}/export', [\App\Http\Controllers\ArcoController::class, 'exportPatient'])->middleware('can:gestionar-legales')->name('patients.export');

        // Expediente clínico (CR multimodal): resumen, antecedentes, notas, adjuntos
        Route::get('/patients/{id}/expediente', [\App\Http\Controllers\ExpedienteController::class, 'show'])->name('expediente.show');

        // Seguimientos activos (pin verde del header): pines POR USUARIO. El controlador
        // aplica ownership del pin y PatientPolicy::view al fijar y al listar.
        Route::get('/pinned-patients', [\App\Http\Controllers\PinnedPatientsController::class, 'index'])->name('pinned.index');
        Route::post('/pinned-patients/{patient}', [\App\Http\Controllers\PinnedPatientsController::class, 'store'])->name('pinned.store');
        Route::patch('/pinned-patients/{pinnedPatient}', [\App\Http\Controllers\PinnedPatientsController::class, 'update'])->name('pinned.update');
        Route::delete('/pinned-patients/{pinnedPatient}', [\App\Http\Controllers\PinnedPatientsController::class, 'destroy'])->name('pinned.destroy');
        // Revisión 2026-11-25: alergias, antecedentes y archivos son escrituras clínicas: `can:editar`
        // (fuera dependencia y el capturista «solo agregar»), igual que el resto del expediente (A1).
        Route::post('/patients/{id}/allergies', [\App\Http\Controllers\ExpedienteController::class, 'storeAllergy'])->middleware('can:editar')->name('expediente.allergies.store');
        Route::delete('/allergies/{id}', [\App\Http\Controllers\ExpedienteController::class, 'destroyAllergy'])->middleware('can:eliminar')->name('expediente.allergies.destroy');
        Route::post('/patients/{id}/antecedents', [\App\Http\Controllers\ExpedienteController::class, 'storeAntecedent'])->middleware('can:editar')->name('expediente.antecedents.store');
        Route::delete('/antecedents/{id}', [\App\Http\Controllers\ExpedienteController::class, 'destroyAntecedent'])->middleware('can:eliminar')->name('expediente.antecedents.destroy');
        Route::post('/patients/{id}/files', [\App\Http\Controllers\ExpedienteController::class, 'storeFile'])->middleware('can:editar')->name('expediente.files.store');
        Route::get('/clinical-files/{id}', [\App\Http\Controllers\ExpedienteController::class, 'downloadFile'])->name('expediente.files.download');
        // M6: alta explícita de la Tarjeta Cliente Frecuente (la implícita ocurre en el
        // primer cobro de caja). Vive con el expediente porque la tarjeta es del paciente.
        Route::post('/patients/{id}/loyalty-card', [\App\Http\Controllers\ExpedienteController::class, 'enrollLoyaltyCard'])->name('expediente.loyalty-card.store');
        // Tarjeta FÍSICA imprimible (CR-80). Cuelga del EXPEDIENTE, no del menú: en el
        // legacy la pantalla vivía suelta en el menú y en un año no se imprimió ninguna.
        // Abrirla DA DE ALTA la tarjeta si no existe. `can:cobrar` porque entregar
        // plástico es mover el programa de puntos, igual que el monedero de abajo.
        Route::get('/patients/{id}/loyalty-card/print', [\App\Http\Controllers\ExpedienteController::class, 'printLoyaltyCard'])
            ->middleware('can:cobrar')->name('expediente.loyalty-card.print');
        // P2 · MONEDERO DE OTRA PERSONA: saldo de un expediente (JSON) para que la caja
        // pueda pagar con los puntos de un familiar. Solo CONSULTA; el candado real del
        // canje (saldo del dueño, tarjeta activa) vive en `PaymentController::store`.
        Route::get('/loyalty/wallet/{patient}', function (\App\Models\Patient $patient, \App\Domain\Loyalty\Services\LoyaltyService $loyalty) {
            $card = $loyalty->cardFor($patient);

            return response()->json([
                'id' => $patient->id,
                'name' => $patient->full_name,
                'balance' => $loyalty->balanceFor($patient),
                'active' => (bool) ($card?->active ?? false),
                'has_card' => (bool) $card,
            ]);
        })->middleware('can:cobrar')->name('loyalty.wallet');
    });

    // Notas clínicas: solo médicos/admin (NOM-004). FUERA del grupo ver-pacientes:
    // el médico escribe notas quirúrgicas desde Procedimientos aunque no vea Pacientes.
    Route::post('/patients/{id}/notes', [\App\Http\Controllers\ExpedienteController::class, 'storeNote'])->middleware('can:escribir-nota-clinica')->name('expediente.notes.store');
    // Impreso de una nota del expediente (historia clínica, referencia/traslado…) — PHI auditado.
    // mismo gate que el impreso de notas-clínicas del procedimiento (routes proc.print, línea ~147).
    Route::get('/clinical-notes/{id}/print', [\App\Http\Controllers\ExpedienteController::class, 'printNote'])->middleware('can:ver-interpretaciones')->name('expediente.notes.print');
    Route::post('/clinical-notes/{id}/finalize', [\App\Http\Controllers\ExpedienteController::class, 'finalizeNote'])->middleware('can:escribir-nota-clinica')->name('expediente.notes.finalize');

    // Alta rápida de paciente (usada por AgendaQX y otros formularios de alta).
    Route::post('/patients/quick', [\App\Http\Controllers\PatientsController::class, 'quickStore'])->name('patients.quick');

    // AgendaQX — agenda exclusiva de QUIRÓFANOS (módulo quirúrgico). Gateada por el feature flag
    // `quirofano_enabled` + can:ver-agenda-qx (recepción/admin + médicos cirujanos).
    Route::middleware(['feature.quirofano', 'can:ver-agenda-qx'])->group(function () {
        Route::get('/agenda-qx', [\App\Http\Controllers\AgendaQxController::class, 'index'])->name('agendaqx.index')->middleware('view:menu.agenda_qx');
        // AGENDAS (19-oct): la misma pantalla con lista desplegable de agenda (quirófanos,
        // cada consultorio en renta, todas). Mismo permiso que AgendaQX; crear pide `crear`.
        Route::get('/agendas', [\App\Http\Controllers\AgendaQxController::class, 'index'])->name('agendas.index')->middleware('view:menu.agenda_qx');
        Route::get('/agendas/citas', [\App\Http\Controllers\AppointmentController::class, 'events'])->name('agendas.citas');
        Route::post('/agendas/citas', [\App\Http\Controllers\AppointmentController::class, 'store'])->name('agendas.citas.store')->middleware('cap:menu.agenda_qx,crear');
        Route::put('/agendas/citas/{appointment}', [\App\Http\Controllers\AppointmentController::class, 'update'])->whereNumber('appointment')->name('agendas.citas.update')->middleware('cap:menu.agenda_qx,editar');
        // Revisión 2026-11-25: cambiar el estatus (cancelar incluido) es editar la cita, no mirarla.
        Route::post('/agendas/citas/{appointment}/estatus', [\App\Http\Controllers\AppointmentController::class, 'status'])->whereNumber('appointment')->name('agendas.citas.status')->middleware('cap:menu.agenda_qx,editar');
        Route::put('/agendas/predeterminada', [\App\Http\Controllers\AppointmentController::class, 'setDefault'])->name('agendas.default');
        Route::get('/agenda-qx/events', [\App\Http\Controllers\AgendaQxController::class, 'events'])->name('agendaqx.events');
        Route::get('/agenda-qx/reportes', [\App\Http\Controllers\AgendaQxController::class, 'reports'])->name('agendaqx.reports');
        // Bitácora/Libro de quirófano imprimible (verificación COFEPRIS) — PHI auditado.
        Route::get('/agenda-qx/bitacora', [\App\Http\Controllers\AgendaQxController::class, 'printLog'])->name('agendaqx.bitacora');
        Route::post('/agenda-qx/surgeries', [\App\Http\Controllers\AgendaQxController::class, 'store'])->name('agendaqx.store')->middleware('cap:menu.agenda_qx,crear');
        // M1 (revisión 2026-11-23): confirmar, tiempos y estatus los autoriza el controlador
        // (`AgendaQxController::puedeOperar`): quien gestiona la agenda o el equipo de ESA cirugía.
        // No cabe en un middleware porque depende de la cirugía.
        Route::post('/agenda-qx/surgeries/{surgery}/confirm', [\App\Http\Controllers\AgendaQxController::class, 'confirm'])->name('agendaqx.confirm');
        Route::post('/agenda-qx/surgeries/{surgery}/times', [\App\Http\Controllers\AgendaQxController::class, 'times'])->name('agendaqx.times');
        Route::post('/agenda-qx/surgeries/{surgery}/status', [\App\Http\Controllers\AgendaQxController::class, 'updateStatus'])->name('agendaqx.status');
    });

    // Motor de alertas: campana de la topbar (JSON) + alertas manuales entre usuarios.
    Route::get('/alerts', [\App\Http\Controllers\AlertController::class, 'index'])->name('alerts.index');
    Route::post('/alerts', [\App\Http\Controllers\AlertController::class, 'store'])->name('alerts.store');
    Route::post('/alerts/read', [\App\Http\Controllers\AlertController::class, 'markRead'])->name('alerts.read');

    // API FHIR R4 de LECTURA (interoperabilidad NOM-024) — autenticada, PHI auditado.
    Route::middleware('can:ver-pacientes')->prefix('fhir')->name('fhir.')->group(function () {
        $f = \App\Http\Controllers\FhirController::class;
        Route::get('Patient/{patient}', [$f, 'patient'])->name('patient');
        Route::get('Encounter', [$f, 'encounters'])->name('encounters');
        Route::get('Procedure', [$f, 'procedures'])->name('procedures');
        Route::get('Observation', [$f, 'observations'])->name('observations');
        Route::get('DiagnosticReport', [$f, 'diagnosticReports'])->name('diagnostic-reports');
        Route::get('AllergyIntolerance', [$f, 'allergies'])->name('allergies');
        Route::get('Condition', [$f, 'conditions'])->name('conditions');
        Route::get('MedicationRequest', [$f, 'medicationRequests'])->name('medication-requests');
        Route::get('DocumentReference', [$f, 'documentReferences'])->name('document-references');
        Route::get('metadata', [$f, 'metadata'])->name('metadata');
    });

    // Autoguardado transversal de formularios (form_drafts)
    // Revisión 2026-11-25: la clave es corta y con caracteres de formulario (`expediente.nota.15`).
    Route::get('/drafts/{formKey}', [\App\Http\Controllers\FormDraftController::class, 'show'])->where('formKey', '[A-Za-z0-9._-]{1,100}')->name('drafts.show');
    Route::put('/drafts/{formKey}', [\App\Http\Controllers\FormDraftController::class, 'store'])->where('formKey', '[A-Za-z0-9._-]{1,100}')->middleware('throttle:120,1,borradores')->name('drafts.store');
    Route::delete('/drafts/{formKey}', [\App\Http\Controllers\FormDraftController::class, 'destroy'])->where('formKey', '[A-Za-z0-9._-]{1,100}')->name('drafts.destroy');

    // PERSONAL — expediente laboral, asistencia y horas (art. 132 LFT). Detrás hay
    // información laboral de compañeros de trabajo (NSS, CURP, incapacidades): se queda
    // en administración, y el feature flag la apaga EN BACKEND (404), no solo en el menú.
    Route::middleware(['can:gestionar-personal', 'feature.personal'])->prefix('personal')->name('personal.')->group(function () {
        Route::get('/', [\App\Http\Controllers\PersonalController::class, 'index'])->name('index')->middleware('view:menu.personal');
        Route::post('/empleados', [\App\Http\Controllers\PersonalController::class, 'store'])->name('empleados.store')->middleware('cap:menu.personal,crear');
        Route::put('/empleados/{employee}', [\App\Http\Controllers\PersonalController::class, 'update'])->name('empleados.update')->middleware('cap:menu.personal,editar');
        Route::post('/empleados/{employee}/baja', [\App\Http\Controllers\PersonalController::class, 'baja'])->name('empleados.baja')->middleware('cap:menu.personal,editar');
        // Cambiar de horario ABRE un registro nuevo con vigencia; no pisa el anterior.
        Route::post('/empleados/{employee}/horario', [\App\Http\Controllers\PersonalController::class, 'asignarHorario'])->name('empleados.horario')->middleware('cap:menu.personal,editar');
        // La corrección de checadas NO edita el evento: inserta uno manual con motivo.
        Route::post('/empleados/{employee}/checada', [\App\Http\Controllers\PersonalController::class, 'corregir'])->name('checada')->middleware('cap:menu.personal,editar');

        Route::get('/asistencia', [\App\Http\Controllers\PersonalController::class, 'asistencia'])->name('asistencia');
        Route::get('/semana', [\App\Http\Controllers\PersonalController::class, 'semana'])->name('semana');
        Route::get('/horarios', [\App\Http\Controllers\PersonalController::class, 'horarios'])->name('horarios');
        Route::get('/incidencias', [\App\Http\Controllers\PersonalController::class, 'incidencias'])->name('incidencias');
        Route::post('/incidencias', [\App\Http\Controllers\PersonalController::class, 'guardarIncidencia'])->name('incidencias.store')->middleware('cap:menu.personal,crear');
        // Una incidencia mal capturada reescribe la asistencia de esos días y, sin esta ruta,
        // no había forma de deshacerlo desde el sistema (hallado en el beta test 04-sep-2026).
        Route::delete('/incidencias/{incidencia}', [\App\Http\Controllers\PersonalController::class, 'cancelarIncidencia'])->name('incidencias.destroy')->middleware('cap:menu.personal,eliminar');
        // El registro de jornada del art. 132: lo que se entrega a la autoridad.
        Route::get('/registro-jornada', [\App\Http\Controllers\PersonalController::class, 'registroJornada'])->name('registro');
    });

    // MÉDICOS CREDENCIALIZADOS (§3 de la spec de la clínica) — lista clasificada en
    // especialistas / generales / anestesiólogos, expediente del médico y sus documentos.
    //
    // Tres candados en capas, porque el documento reparte este apartado en tres niveles:
    //   · `can:ver-medicos`      → quién entra siquiera (admisión y enfermería incluidas).
    //   · `can:gestionar-medicos` → quién da de alta y edita (admin + admisión, NO enfermería:
    //     el baseline de `editar` es "todos menos capturista", y sin este gate enfermería
    //     habría podido reescribir la ficha de un médico).
    //   · `cap:menu.medicos,*`    → la capacidad configurable por usuario/rol encima del gate.
    // Los datos bancarios/fiscales NO se gatean aquí sino dentro del controlador: no son una
    // ruta, son un pedazo de la respuesta que simplemente no se arma sin permiso.
    // CONVENIOS en SOLO LECTURA. Sin rutas de escritura a propósito: quien
    // administra convenios lo sigue haciendo en Catálogos, con su gate.
    Route::get('/convenios', [\App\Http\Controllers\AgreementController::class, 'index'])
        ->middleware(['can:ver-convenios', 'view:menu.convenios'])->name('convenios.index');

    Route::middleware('can:ver-medicos')->prefix('medicos')->name('medicos.')->group(function () {
        Route::get('/', [\App\Http\Controllers\DoctorController::class, 'index'])->name('index')->middleware('view:menu.medicos');
        // SOLICITUDES DE CREDENCIALIZACIÓN — la cerradura de la puerta pública `/registro`.
        // Van ANTES de `/{doctor}`: si no, «solicitudes» se leería como el id de un médico.
        Route::get('/solicitudes', [\App\Http\Controllers\CredentialRequestController::class, 'index'])->name('solicitudes.index')->middleware('view:menu.medicos');
        Route::get('/solicitudes/{solicitud}', [\App\Http\Controllers\CredentialRequestController::class, 'show'])->name('solicitudes.show')->middleware('view:menu.medicos');
        Route::get('/solicitudes/{solicitud}/documentos/{document}', [\App\Http\Controllers\CredentialRequestController::class, 'download'])->name('solicitudes.download')->middleware('view:menu.medicos');
        Route::post('/solicitudes/{solicitud}/aprobar', [\App\Http\Controllers\CredentialRequestController::class, 'approve'])->name('solicitudes.approve')->middleware(['can:gestionar-medicos', 'cap:menu.medicos,crear']);
        Route::post('/solicitudes/{solicitud}/rechazar', [\App\Http\Controllers\CredentialRequestController::class, 'reject'])->name('solicitudes.reject')->middleware(['can:gestionar-medicos', 'cap:menu.medicos,editar']);
        Route::get('/{doctor}', [\App\Http\Controllers\DoctorController::class, 'show'])->name('show')->middleware('view:menu.medicos');
        Route::post('/', [\App\Http\Controllers\DoctorController::class, 'store'])->name('store')->middleware(['can:gestionar-medicos', 'cap:menu.medicos,crear']);
        Route::put('/{doctor}', [\App\Http\Controllers\DoctorController::class, 'update'])->name('update')->middleware(['can:gestionar-medicos', 'cap:menu.medicos,editar']);
        // FIRMA AUTÓGRAFA — vive donde vive el expediente credencializado, no en Catálogos.
        // Hasta el 02-sep-2026 sólo se podía cargar desde Catálogos → «Médicos tratantes», una
        // pestaña que duplicaba esta pantalla; el manual ya decía que era aquí (§4.3).
        Route::post('/{doctor}/firma', [\App\Http\Controllers\DoctorController::class, 'storeSignature'])->name('firma.store')->middleware(['can:gestionar-medicos', 'cap:menu.medicos,editar']);
        Route::get('/{doctor}/firma', [\App\Http\Controllers\DoctorController::class, 'showSignature'])->name('firma.show')->middleware('view:menu.medicos');
        Route::post('/{doctor}/documentos', [\App\Http\Controllers\DoctorController::class, 'storeDocument'])->name('documentos.store')->middleware(['can:gestionar-medicos', 'cap:menu.medicos,crear']);
        // La descarga la puede hacer quien VE el módulo (enfermería necesita comprobar una
        // cédula); los documentos sensibles se filtran por tipo dentro del controlador.
        Route::get('/{doctor}/documentos/{document}', [\App\Http\Controllers\DoctorController::class, 'downloadDocument'])->name('documentos.download')->middleware('view:menu.medicos');
        Route::delete('/{doctor}/documentos/{document}', [\App\Http\Controllers\DoctorController::class, 'destroyDocument'])->name('documentos.destroy')->middleware(['can:gestionar-medicos', 'cap:menu.medicos,eliminar']);
    });

    // Inventory — C-2: admin/administrativo + técnico
    Route::middleware('can:gestionar-inventario')->group(function () {
        Route::get('/inventory', [\App\Http\Controllers\InventoryController::class, 'index'])->name('inventory.index')->middleware('view:menu.inventarios');
        // CEYE: cargas de esterilización + trazabilidad carga→procedimiento
        // Revisión 2026-11-25: el gate del grupo solo dice «entra a Inventarios»; la jefa de
        // enfermería entra a CONSULTAR (su manual: las cargas las opera el almacén). Registrar una
        // carga pide `crear`; capturar su resultado o ligarla a un procedimiento, `editar`.
        Route::post('/ceye/loads', [\App\Http\Controllers\CeyeController::class, 'storeLoad'])->name('ceye.loads.store')->middleware('cap:menu.inventarios,crear');
        Route::post('/ceye/loads/{id}/status', [\App\Http\Controllers\CeyeController::class, 'setStatus'])->name('ceye.loads.status')->middleware('cap:menu.inventarios,editar');
        Route::post('/ceye/loads/{id}/link-study', [\App\Http\Controllers\CeyeController::class, 'linkStudy'])->name('ceye.loads.link')->middleware('cap:menu.inventarios,editar');
        Route::post('/ceye/loads/{id}/link-tray', [\App\Http\Controllers\CeyeController::class, 'linkTray'])
            ->whereNumber('id')->name('ceye.loads.link-tray')->middleware('cap:menu.inventarios,editar');
        // Charolas quirúrgicas (19-oct).
        Route::post('/inventory/charolas', [\App\Http\Controllers\SurgicalTrayController::class, 'store'])->name('trays.store')->middleware('cap:menu.inventarios,crear');
        Route::put('/inventory/charolas/{tray}', [\App\Http\Controllers\SurgicalTrayController::class, 'update'])->name('trays.update')->middleware('cap:menu.inventarios,editar');
        Route::post('/inventory/charolas/{tray}/estado', [\App\Http\Controllers\SurgicalTrayController::class, 'status'])->name('trays.status')->middleware('cap:menu.inventarios,editar');
        Route::delete('/inventory/charolas/{tray}', [\App\Http\Controllers\SurgicalTrayController::class, 'destroy'])->name('trays.destroy')->middleware('cap:menu.inventarios,eliminar');
        Route::post('/ceye/loads/{id}/link-piece', [\App\Http\Controllers\CeyeController::class, 'linkPiece'])
            ->whereNumber('id')->name('ceye.loads.link-piece')->middleware('cap:menu.inventarios,editar');
        // Piezas del instrumental reutilizable: alta, uso, ciclo por CEYE y retiro
        // (tipos de producto, 2026-09-23). Los desechables no pasan por aquí.
        Route::post('/inventory/pieces', [\App\Http\Controllers\MaterialPieceController::class, 'store'])
            ->name('inventory.pieces.store')->middleware('cap:menu.inventarios,crear');
        Route::post('/inventory/pieces/{id}/uso', [\App\Http\Controllers\MaterialPieceController::class, 'use'])
            ->whereNumber('id')->name('inventory.pieces.use')->middleware('cap:menu.inventarios,editar');
        Route::post('/inventory/pieces/{id}/mover', [\App\Http\Controllers\MaterialPieceController::class, 'move'])
            ->whereNumber('id')->name('inventory.pieces.move')->middleware('cap:menu.inventarios,editar');
        Route::post('/inventory/pieces/{id}/retirar', [\App\Http\Controllers\MaterialPieceController::class, 'retire'])
            ->whereNumber('id')->name('inventory.pieces.retire')->middleware('cap:menu.inventarios,editar');
        // Camas y carro rojo (gestión)
        // Dar de ALTA camas y carros rojos es catálogo del almacén (`crear`). Cambiar el estado de
        // una cama y la revisión del carro rojo los hace la jefa de enfermería con su puesto de
        // consulta (su manual, cap-05): se quedan con el gate del grupo, acotados a su unidad.
        Route::post('/ward/beds', [\App\Http\Controllers\WardController::class, 'storeBed'])->name('ward.beds.store')->middleware('cap:menu.inventarios,crear');
        Route::post('/ward/beds/{id}/status', [\App\Http\Controllers\WardController::class, 'setBedStatus'])->name('ward.beds.status');
        Route::post('/ward/crash-carts', [\App\Http\Controllers\WardController::class, 'storeCart'])->name('ward.carts.store')->middleware('cap:menu.inventarios,crear');
        Route::post('/ward/crash-carts/{id}/check', [\App\Http\Controllers\WardController::class, 'storeCartCheck'])->name('ward.carts.check');
        Route::post('/inventory/materials', [\App\Http\Controllers\InventoryController::class, 'storeMaterial'])->name('inventory.materials.store')->middleware('cap:menu.inventarios,crear');
        // Edición del catálogo: sin esto, clasificar (categoría, fracción COFEPRIS,
        // caducidad, código de barras) los productos que YA existen era imposible
        // sin tocar la base a mano, y corregir un costo obligaba a duplicarlos.
        Route::put('/inventory/materials/{id}', [\App\Http\Controllers\InventoryController::class, 'updateMaterial'])
            ->whereNumber('id')->name('inventory.materials.update')->middleware('cap:menu.inventarios,editar');
        Route::post('/inventory/stock', [\App\Http\Controllers\InventoryController::class, 'addStock'])->name('inventory.stock.add')->middleware('cap:menu.inventarios,crear');
        // Revisión 2026-11-25: un traspaso mueve existencias de dos unidades: es editar.
        Route::post('/inventory/transfer', [\App\Http\Controllers\InventoryController::class, 'transfer'])->name('inventory.transfer')->middleware('cap:menu.inventarios,editar');
        // Configuración del módulo (factor de precio de venta, correo de salida del
        // almacén, reposición automática). No depende del inventario avanzado: el
        // factor de venta aplica al catálogo básico igual.
        Route::post('/inventory/config', [\App\Http\Controllers\InventoryController::class, 'updateConfig'])
            ->name('inventory.config')->middleware('cap:menu.inventarios,editar');
        // Inventario avanzado (flag propio): proveedores, almacenes y órdenes de compra.
        Route::middleware('feature.inventario_avanzado')->group(function () {
            Route::post('/inventory/suppliers', [\App\Http\Controllers\InventoryController::class, 'storeSupplier'])->name('inventory.suppliers.store')->middleware('cap:menu.inventarios,crear');
            Route::post('/inventory/warehouses', [\App\Http\Controllers\InventoryController::class, 'storeWarehouse'])->name('inventory.warehouses.store')->middleware('cap:menu.inventarios,crear');
            Route::post('/inventory/purchase-orders', [\App\Http\Controllers\InventoryController::class, 'storePurchaseOrder'])->name('inventory.po.store')->middleware('cap:menu.inventarios,crear');
            // Reposición automática por mínimo de existencias (el mismo motor que
            // corre solo tras cada consumo y en el comando programado).
            Route::post('/inventory/purchase-orders/auto', [\App\Http\Controllers\InventoryController::class, 'generatePurchaseOrders'])
                ->name('inventory.po.auto')->middleware('cap:menu.inventarios,crear');
            // Revisión 2026-11-25: autorizar y RECIBIR (mete existencia) no es de quien solo consulta.
            Route::post('/inventory/purchase-orders/{id}/status', [\App\Http\Controllers\InventoryController::class, 'updatePurchaseOrderStatus'])->name('inventory.po.status')->middleware('cap:menu.inventarios,editar');
            // Cotización previa (requisito para mandar a autorizar) y envío al
            // proveedor desde el correo de salida configurable.
            Route::post('/inventory/purchase-orders/{id}/quotes', [\App\Http\Controllers\InventoryController::class, 'storeQuote'])
                ->whereNumber('id')->name('inventory.po.quotes')->middleware('cap:menu.inventarios,crear');
            Route::post('/inventory/purchase-orders/{id}/send', [\App\Http\Controllers\InventoryController::class, 'sendPurchaseOrder'])
                ->whereNumber('id')->name('inventory.po.send')->middleware('cap:menu.inventarios,editar');
            // Facturas de proveedor ligadas a su orden: pendientes de pago y pago.
            Route::post('/inventory/supplier-invoices', [\App\Http\Controllers\InventoryController::class, 'storeSupplierInvoice'])
                ->name('inventory.supplier-invoices.store')->middleware('cap:menu.inventarios,crear');
            // Revisión 2026-11-25: «El pago lo registra administración» (manual de Almacén, cap-05).
            // El almacén carga la factura; marcarla PAGADA pide además el gate de Finanzas.
            Route::post('/inventory/supplier-invoices/{id}/pay', [\App\Http\Controllers\InventoryController::class, 'paySupplierInvoice'])
                ->whereNumber('id')->name('inventory.supplier-invoices.pay')->middleware(['cap:menu.inventarios,editar', 'can:ver-finanzas']);
            // El PDF/imagen de la cotización o la factura. Pasa por el controlador
            // y no por disco público: lleva precios pactados con el proveedor.
            Route::get('/inventory/attachments/{tipo}/{id}', [\App\Http\Controllers\InventoryController::class, 'downloadAttachment'])
                ->whereIn('tipo', ['quote', 'invoice'])->whereNumber('id')
                ->middleware('view:menu.inventarios')->name('inventory.attachments');
        });

        // ── LIBRO DE CONTROL de medicamentos controlados (COFEPRIS) ────────────
        // decisión de producto del 29-ago-2026. Cuelga del gate del ALMACÉN porque quien
        // lleva el libro es quien lleva la farmacia, pero tiene VISTA PROPIA
        // (`menu.libro_controlados`) para que un perfil pueda concederla o quitarla sin
        // abrir todo el inventario — y al revés: alguien que administra el almacén no
        // necesariamente debe leer nombres de pacientes con psicotrópicos.
        //
        // SOLO LECTURA E IMPRESIÓN: no hay POST, PUT ni DELETE, y es a propósito. Los
        // asientos los escriben los hechos (finalizar una receta, mover el almacén). Un
        // libro de control que se puede corregir a mano no prueba nada.
        $cb = \App\Http\Controllers\ControlledBookController::class;
        Route::get('/libro-controlados', [$cb, 'index'])
            ->name('controlled-book.index')->middleware('view:menu.libro_controlados');
        Route::get('/libro-controlados/imprimir', [$cb, 'print'])
            ->name('controlled-book.print')->middleware('view:menu.libro_controlados');
    });

    // ── PROVEEDORES (SPEC §3) — pantalla propia, fuera de Inventarios ──────────
    // Se separa de `/inventory` a propósito: la matriz de la clínica da «ver proveedores»
    // a Admisión y a la Enfermera quirúrgica, que no entran al almacén. Ver y GESTIONAR
    // son dos permisos distintos: los datos bancarios sólo salen del servidor para quien
    // pasa `gestionar-proveedores` (el controlador los omite, no los enmascara).
    Route::middleware('can:ver-proveedores')->group(function () {
        $sc = \App\Http\Controllers\SupplierController::class;
        Route::get('/proveedores', [$sc, 'index'])->name('suppliers.index')->middleware('view:menu.proveedores');

        Route::middleware('can:gestionar-proveedores')->group(function () use ($sc) {
            Route::post('/proveedores', [$sc, 'store'])
                ->name('suppliers.store')->middleware('cap:menu.proveedores,crear');
            Route::put('/proveedores/{supplier}', [$sc, 'update'])
                ->whereNumber('supplier')->name('suppliers.update')->middleware('cap:menu.proveedores,editar');
            // Bancarios: ruta propia y capacidad de EDICIÓN aunque el proveedor sea nuevo.
            // Cambiar una CLABE no es «capturar un proveedor más».
            Route::put('/proveedores/{supplier}/bancarios', [$sc, 'updateBank'])
                ->whereNumber('supplier')->name('suppliers.bank')->middleware('cap:menu.proveedores,editar');
            // Qué vende cada proveedor (contra el catálogo de productos ya clasificado).
            Route::post('/proveedores/{supplier}/productos', [$sc, 'storeProduct'])
                ->whereNumber('supplier')->name('suppliers.products.store')->middleware('cap:menu.proveedores,crear');
            Route::delete('/proveedores/{supplier}/productos/{material}', [$sc, 'destroyProduct'])
                ->whereNumber('supplier')->whereNumber('material')
                ->name('suppliers.products.destroy')->middleware('cap:menu.proveedores,eliminar');
        });
    });

    // Legal Documents — C-2
    Route::middleware('can:gestionar-legales')->group(function () {
        Route::get('/documentoslegales', [\App\Http\Controllers\LegalDocumentController::class, 'index'])->name('legals.index')->middleware('view:menu.legales');
        Route::post('/documentoslegales/{id}', [\App\Http\Controllers\LegalDocumentController::class, 'update'])->middleware(['can:editar','cap:menu.legales,editar'])->name('legals.update');
    });

    // Cotizaciones / presupuestos (comercial, previo al cobro).
    Route::middleware('can:facturar')->group(function () {
        $qc = \App\Http\Controllers\QuoteController::class;
        Route::get('/cotizaciones', [$qc, 'index'])->name('quotes.index')->middleware('view:menu.cotizaciones');
        Route::post('/cotizaciones', [$qc, 'store'])->name('quotes.store')->middleware('cap:menu.cotizaciones,crear');
        // Permisos FINOS del módulo (cap:menu.cotizaciones,…) además de la acción transversal:
        // antes bastaba `accion.editar` para cambiar estatus aunque el perfil solo VIERA cotizaciones.
        Route::put('/cotizaciones/{quote}', [$qc, 'update'])->middleware(['can:editar', 'cap:menu.cotizaciones,editar'])->name('quotes.update');
        Route::post('/cotizaciones/{quote}/status', [$qc, 'updateStatus'])->middleware(['can:editar', 'cap:menu.cotizaciones,editar'])->name('quotes.status');
        Route::post('/cotizaciones/{quote}/cirugia', [$qc, 'linkSurgery'])->middleware(['can:editar', 'cap:menu.cotizaciones,editar'])->name('quotes.surgery');
        Route::delete('/cotizaciones/{quote}', [$qc, 'destroy'])->middleware(['can:eliminar', 'cap:menu.cotizaciones,eliminar'])->name('quotes.destroy');
        Route::get('/cotizaciones/{quote}/print', [$qc, 'print'])->middleware('view:menu.cotizaciones')->name('quotes.print');
    });

    // Derechos ARCO (LFPDPPP): registro de solicitudes (área de privacidad/legales).
    Route::middleware('can:gestionar-legales')->group(function () {
        $ac = \App\Http\Controllers\ArcoController::class;
        Route::get('/arco', [$ac, 'index'])->name('arco.index')->middleware('view:menu.arco');
        Route::post('/arco', [$ac, 'store'])->middleware('cap:menu.arco,crear')->name('arco.store');
        // Revisión 2026-11-25 (A1): resolver o rechazar una solicitud es EDITARLA en su pantalla.
        Route::post('/arco/{arco}/status', [$ac, 'updateStatus'])->middleware(['can:editar', 'cap:menu.arco,editar'])->name('arco.status');
    });

    // BITÁCORAS POR ÁREA (especificación de la clínica, §3): «una pestaña por área».
    //
    // El gate `ver-bitacoras` abre la PANTALLA. Lo que decide en qué área puede escribir
    // cada quien NO se ve aquí: vive en el controlador (ámbito `log_area_user` +
    // capacidad `scope.bitacoras_todas` de la jefa de enfermería) y se comprueba en cada
    // escritura, porque un menú oculto se salta escribiendo la URL y un `abort` no.
    //
    // El CATÁLOGO de áreas lleva `can:gestionar-catalogos` encima a propósito: la jefa sube
    // bitácoras en todas las áreas, pero inventar áreas es gestión de catálogos.
    Route::middleware('can:ver-bitacoras')->group(function () {
        $bc = \App\Http\Controllers\LogBookController::class;
        Route::get('/bitacoras', [$bc, 'index'])->name('logbook.index')->middleware('view:menu.bitacoras');
        Route::post('/bitacoras', [$bc, 'store'])->name('logbook.store')->middleware('cap:menu.bitacoras,crear');
        Route::put('/bitacoras/{logEntry}', [$bc, 'update'])->whereNumber('logEntry')->name('logbook.update')->middleware(['can:editar', 'cap:menu.bitacoras,editar']);
        Route::delete('/bitacoras/{logEntry}', [$bc, 'destroy'])->whereNumber('logEntry')->name('logbook.destroy')->middleware(['can:eliminar', 'cap:menu.bitacoras,eliminar']);

        // REVISIÓN Y COMPLEMENTOS (decisión de producto 2026-08-29). Quién puede hacerlo es
        // la JEFATURA, y eso NO se comprueba aquí con un `can:editar` cualquiera: lo verifica
        // el controlador contra `scope.bitacoras_todas`, que es el permiso que en esta casa
        // se llama jefatura. Complementar es AGREGAR, así que pide `crear`, no `editar`: no
        // reescribe nada del capturista.
        Route::post('/bitacoras/{logEntry}/complemento', [$bc, 'storeNote'])->whereNumber('logEntry')->name('logbook.notes.store')->middleware('cap:menu.bitacoras,crear');
        Route::put('/bitacoras/{logEntry}/revision', [$bc, 'review'])->whereNumber('logEntry')->name('logbook.review')->middleware('cap:menu.bitacoras,crear');

        // FIRMA DIGITAL (médico + jefatura). Pide `ver` y no `crear`/`editar` a propósito:
        // el MÉDICO firma y no captura bitácoras — pedirle capacidad de escritura sobre el
        // módulo le abriría el alta y la edición que justamente no le tocan. Quién puede
        // firmar con cada rol lo decide `User::canSignLogEntryAs()`.
        //
        // ⚠️ NO HAY, NI DEBE HABER, RUTA PARA BORRAR UNA FIRMA. Es registro con valor
        // probatorio ante verificación sanitaria: si hay que corregir, se agrega una nota
        // posterior. Una prueba vigila que esta ausencia no se revierta por descuido.
        Route::post('/bitacoras/{logEntry}/firma', [$bc, 'sign'])->whereNumber('logEntry')->name('logbook.sign')->middleware('view:menu.bitacoras');

        // IMPRESO por área y periodo, membretado (ClinicIdentity) y con las firmas al pie.
        // Solo pide alcanzar la pantalla: lo que se imprime es lo que ya se puede leer ahí.
        Route::get('/bitacoras/impreso', [$bc, 'print'])->name('logbook.print')->middleware('view:menu.bitacoras');

        // Adjuntos («y adjuntos si aplica»). La descarga solo pide ver la pantalla: el
        // ámbito acota QUIÉN ESCRIBE, no quién consulta — una bitácora existe para que el
        // turno siguiente se entere.
        Route::post('/bitacoras/{logEntry}/adjuntos', [$bc, 'storeAttachment'])->whereNumber('logEntry')->name('logbook.attachments.store')->middleware('cap:menu.bitacoras,crear');
        Route::get('/bitacoras/adjuntos/{attachment}', [$bc, 'downloadAttachment'])->name('logbook.attachments.download')->middleware('view:menu.bitacoras');
        Route::delete('/bitacoras/adjuntos/{attachment}', [$bc, 'destroyAttachment'])->name('logbook.attachments.destroy')->middleware(['can:eliminar', 'cap:menu.bitacoras,eliminar']);

        // Catálogo de áreas + ámbitos. Esto es lo que evita tener que tocar código el día
        // que enfermería y biomédica entreguen su clasificación definitiva.
        Route::middleware('can:gestionar-catalogos')->group(function () use ($bc) {
            Route::post('/bitacoras/areas', [$bc, 'storeArea'])->name('logbook.areas.store')->middleware('cap:menu.bitacoras,crear');
            Route::put('/bitacoras/areas/{logArea}', [$bc, 'updateArea'])->name('logbook.areas.update')->middleware(['can:editar', 'cap:menu.bitacoras,editar']);
            Route::delete('/bitacoras/areas/{logArea}', [$bc, 'destroyArea'])->name('logbook.areas.destroy')->middleware(['can:eliminar', 'cap:menu.bitacoras,eliminar']);
            Route::put('/bitacoras/areas/{logArea}/ambito', [$bc, 'saveAreaUsers'])->name('logbook.areas.scope')->middleware(['can:editar', 'cap:menu.bitacoras,editar']);
        });
    });

    // Marketing (Admin Panel) — C-2
    Route::middleware('can:gestionar-marketing')->group(function () {
        Route::get('/marketing', [\App\Http\Controllers\MarketingPageController::class, 'index'])->name('marketing.index')->middleware('view:menu.marketing');
        Route::get('/mk', [\App\Http\Controllers\MarketingPageController::class, 'index'])->name('marketing.legacy')->middleware('view:menu.marketing');
        Route::post('/marketing', [\App\Http\Controllers\MarketingPageController::class, 'store'])->name('marketing.store')->middleware('cap:menu.marketing,crear');
        // CRM ligero: embudo de leads.
        $lc = \App\Http\Controllers\LeadController::class;
        Route::post('/marketing/leads', [$lc, 'store'])->name('leads.store')->middleware('cap:menu.marketing,crear');
        Route::post('/marketing/leads/{lead}', [$lc, 'update'])->name('leads.update')->middleware('can:editar');
        Route::post('/marketing/leads/{lead}/convert', [$lc, 'convert'])->name('leads.convert')->middleware('can:editar');
        Route::delete('/marketing/leads/{lead}', [$lc, 'destroy'])->name('leads.destroy')->middleware('can:eliminar');
        Route::post('/marketing/{id}', [\App\Http\Controllers\MarketingPageController::class, 'update'])->middleware('can:editar')->name('marketing.update');
        Route::delete('/marketing/{id}', [\App\Http\Controllers\MarketingPageController::class, 'destroy'])->middleware('can:eliminar')->name('marketing.destroy');
    });

});

// Webhook de Stripe para recargas de créditos de IA (público; firma verificada en el controlador, CSRF exento).
Route::post('/stripe/webhook', [\App\Http\Controllers\AiCreditController::class, 'stripeWebhook'])->name('stripe.webhook');

// Public Marketing Campaign Views
Route::get('/mk/ver/{slug}', [\App\Http\Controllers\MarketingPageController::class, 'showPublic'])->name('marketing.public');
Route::get('/mk/ver/slug/{slug}', [\App\Http\Controllers\MarketingPageController::class, 'showPublic'])->name('marketing.public.legacy');

// Verificación pública del QR que lleva el pie de cada impreso. Sin PHI; throttle por IP
// para que el código opaco no se pueda barrer a fuerza bruta.
Route::get('/impreso/{code}', [\App\Http\Controllers\PrintVerificationController::class, 'show'])
    ->middleware(['portal.secure', 'throttle:30,1,impreso-qr'])->where('code', '[A-Za-z0-9-]{12,20}')->name('prints.verify');

// ══════════════════════════════════════════════════════════════════════════════════════
// PORTAL PÚBLICO DE RESULTADOS (02-sep-2026)
//
// Obligación transversal del contrato: cada sistema entrega resultados a la paciente por
// portal web Y por impresos con folio trazable. La clínica tenía la mitad —los impresos, el
// modelo `ResultToken`, el correo— y le faltaba el portal; su ausencia era además la causa
// de que los 62 PDF de diagnóstico dieran 500, porque la plantilla nombraba una ruta
// que no existía.
//
// NO hay «usuario = expediente, contraseña = fecha de nacimiento»: eso es una credencial
// adivinable sobre identificadores enumerables. El acceso es por TOKEN OPACO de un solo uso
// —entregado por QR, correo o el mostrador— y la fecha de nacimiento actúa como SEGUNDO
// factor detrás del token, que es cosa distinta.
//
// La solicitud de enlace responde SIEMPRE lo mismo, exista o no el correo (anti-enumeración),
// y lleva throttle. Todo el portal va con cabeceras noindex/no-store: es PHI.
// ══════════════════════════════════════════════════════════════════════════════════════
Route::middleware('portal.secure')->group(function () {
    $rp = \App\Http\Controllers\ResultPortalController::class;

    Route::get('/resultados', [$rp, 'index'])->name('results.portal');
    Route::post('/resultados/solicitar-enlace', [$rp, 'requestLink'])
        ->middleware('throttle:3,1,resultados-enlace')->name('results.request-link');
    Route::get('/resultados/ver/{token}', [$rp, 'accessByToken'])->name('results.token');
    Route::get('/resultados/verificar', [$rp, 'verifyForm'])->name('results.verify');
    Route::post('/resultados/verificar', [$rp, 'verify'])
        ->middleware('throttle:10,1,resultados-verificar')->name('results.verify.submit');
    Route::get('/resultados/dashboard', [$rp, 'dashboard'])->name('results.dashboard');
    Route::post('/resultados/logout', [$rp, 'logout'])->name('results.logout');
    Route::get('/resultados/pdf/{studyId}', [$rp, 'downloadPdf'])->name('results.pdf');
});

// ══════════════════════════════════════════════════════════════════════════════════════
// PORTAL DEL PACIENTE — auto-registro (pre-registro que Admisión valida). Cuentas propias
// (guard `patient`), nunca del personal. Ver PatientPortalController.
// ══════════════════════════════════════════════════════════════════════════════════════
Route::middleware('portal.secure')->prefix('portal')->name('portal.')->group(function () {
    $pp = \App\Http\Controllers\PatientPortalController::class;

    Route::get('/aviso-de-privacidad', [$pp, 'privacyNotice'])->name('privacy');
    Route::get('/registro', [$pp, 'showRegister'])->name('register');
    Route::post('/registro', [$pp, 'register'])->middleware('throttle:20,10,portal-registro')->name('register.store');
    Route::get('/entrar', [$pp, 'showLogin'])->name('login');
    Route::post('/entrar', [$pp, 'login'])->middleware('throttle:10,1,portal-entrar')->name('login.attempt');

    Route::middleware('patient.auth')->group(function () use ($pp) {
        Route::get('/', [$pp, 'home'])->name('home');
        Route::put('/mis-datos', [$pp, 'save'])->middleware('throttle:60,1,portal-guardar')->name('save');
        Route::post('/mis-datos/enviar', [$pp, 'submit'])->middleware('throttle:20,1,portal-enviar')->name('submit');
        Route::post('/estudios', [$pp, 'uploadFile'])->middleware('throttle:60,10,portal-estudios')->name('files.store');
        Route::delete('/estudios/{fileId}', [$pp, 'deleteFile'])->whereNumber('fileId')->name('files.destroy');
        Route::get('/estudios/{fileId}', [$pp, 'downloadFile'])->whereNumber('fileId')->name('files.show');
        Route::post('/salir', [$pp, 'logout'])->name('logout');
    });
});

// Documentos firmados con e.firma + verificación pública del QR (Cumplimiento 2026).
require __DIR__.'/signing.php';
