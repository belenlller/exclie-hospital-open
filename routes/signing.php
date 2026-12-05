<?php

use App\Domain\Signing\Services\DocumentTypes;
use App\Http\Controllers\Signing\EfirmaController;
use App\Http\Controllers\Signing\PublicDocumentVerificationController;
use App\Http\Controllers\Signing\SignedDocumentController;
use Illuminate\Support\Facades\Route;

/*
| Documentos firmados con e.firma del SAT (Cumplimiento 2026). Configurar/firmar/cancelar con sesión y detrás de
| SigningRollout (Setting firma_electronica_enabled + rol médico); ver = StudyPolicy. La verificación del QR es
| pública, sin login y con throttle.
*/
Route::middleware('auth')->group(function () {
    Route::prefix('configuracion/efirma')->name('efirma.')->group(function () {
        Route::get('/', [EfirmaController::class, 'show'])->name('show');
        Route::put('/datos', [EfirmaController::class, 'updateProfile'])->name('profile');
        Route::post('/', [EfirmaController::class, 'store'])->middleware('throttle:10,60,efirma-alta')->name('store');
        Route::post('/desbloquear', [EfirmaController::class, 'unlock'])->middleware('throttle:10,1,efirma-desbloqueo')->name('unlock');
        Route::post('/bloquear', [EfirmaController::class, 'lock'])->name('lock');
        // Solo en modo demostración: certificado ficticio «SIN VALIDEZ» para recorrer el flujo completo.
        Route::post('/demostracion', [EfirmaController::class, 'demo'])->middleware('throttle:10,60,efirma-demo')->name('demo');
    });

    Route::get('/studies/{study}/documentos-firmados', [SignedDocumentController::class, 'index'])
        ->middleware('can:ver-interpretaciones')->name('signed-documents.index');
    Route::get('/patients/{patient}/documentos-firmados', [SignedDocumentController::class, 'byPatient'])
        ->whereNumber('patient')->name('signed-documents.patient');
    Route::middleware('throttle:30,1,firma-documentos')->group(function () {
        Route::post('/documentos-firmados/{kind}/{id}', [SignedDocumentController::class, 'sign'])
            ->whereIn('kind', array_keys(DocumentTypes::SOURCES))->whereNumber('id')->name('signed-documents.sign');
        Route::post('/studies/{study}/documentos-firmados/{slug}', [SignedDocumentController::class, 'narrative'])
            ->whereIn('slug', array_keys(DocumentTypes::NARRATIVE_SLUGS))->name('signed-documents.narrative');
        Route::post('/documentos-firmados/{issuedDocument:uuid}/cancelar', [SignedDocumentController::class, 'cancel'])->name('signed-documents.cancel');
    });
    Route::get('/documentos-firmados/{issuedDocument:uuid}', [SignedDocumentController::class, 'show'])->name('signed-documents.show');
    // Cadena original completa (datos personales y clínicos): solo con sesión y permiso sobre el expediente (M5).
    Route::get('/documentos-firmados/{issuedDocument:uuid}/cadena.txt', [SignedDocumentController::class, 'canonical'])->name('signed-documents.canonical');
});

Route::middleware('throttle:30,1,verificacion-qr')->prefix('v')->name('verify.')->group(function () {
    Route::get('/{token}', [PublicDocumentVerificationController::class, 'show'])->name('document');
    Route::get('/{token}/sello.txt', [PublicDocumentVerificationController::class, 'seal'])->name('document.seal');
    Route::get('/{token}/certificado.cer', [PublicDocumentVerificationController::class, 'certificate'])->name('document.cert');
    Route::get('/{token}/constancia-nom151.tsr', [PublicDocumentVerificationController::class, 'nom151'])->name('document.nom151');
});
