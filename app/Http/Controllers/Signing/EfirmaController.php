<?php

namespace App\Http\Controllers\Signing;

use App\Domain\Signing\Actions\UploadSigningCertificateAction;
use App\Domain\Signing\DTOs\UploadSigningCertificateDTO;
use App\Domain\Signing\Services\DemoCertificateFactory;
use App\Domain\Signing\Services\SigningDemo;
use App\Domain\Signing\Services\SigningRollout;
use App\Domain\Signing\Services\SnapshotParts;
use App\Domain\Signing\Services\UnlockVault;
use App\Http\Controllers\Controller;
use App\Http\Requests\Signing\UnlockSigningKeyRequest;
use App\Http\Requests\Signing\UpdateSignerProfileRequest;
use App\Http\Requests\Signing\UploadSigningCertificateRequest;
use App\Models\SigningCertificate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Configuración → e.firma: datos profesionales, subir la e.firma una vez, desbloquear por jornada, bloquear. */
class EfirmaController extends Controller
{
    public function show(Request $request, UnlockVault $vault): Response
    {
        abort_unless(SigningRollout::enabledFor($request->user()), 403);
        $user = $request->user();
        // Una e.firma pausada por el re-chequeo OCSP (sin respuesta del SAT) se sigue mostrando con su estado.
        $cert = SigningCertificate::activeFor($user)
            ?? SigningCertificate::where('user_id', $user->id)->where('status', SigningCertificate::STATUS_BLOCKED)->latest('id')->first();
        $unlock = $cert ? $vault->isOpen($user, $request) : null;

        return Inertia::render('Efirma', [
            'certificate' => $cert ? [
                'rfc' => $cert->subject_rfc,
                'nombre' => $cert->subject_name,
                'serie' => $cert->serial_number,
                'vigente_desde' => $cert->valid_from->toDateString(),
                'vigente_hasta' => $cert->valid_to->toDateString(),
                'revocacion' => $cert->revocation_status,
                'usable' => $cert->isUsable(),
                'estado' => $cert->status,
                'demo' => $cert->is_demo,
            ] : null,
            'unlockedUntil' => $unlock?->expires_at?->toIso8601String(),
            'profile' => $user->only(['rfc', 'curp', 'degree_institution']),
            // Firma H4 (2026-11-25): cédula y especialidad salen del registro de Médicos que
            // administra el hospital; aquí solo se enseñan.
            'credencial' => ($cred = SnapshotParts::credentialed($user)) ? [
                'cedula' => $cred->professional_id, 'especialidad' => $cred->specialty,
                'cedula_especialidad' => $cred->specialty_license, 'institucion' => $cred->university,
            ] : null,
            'missingProfile' => SnapshotParts::missingIssuerData($user),
            'establishmentReady' => ! empty(SnapshotParts::establishment()['domicilio']),
            'custodyReady' => UploadSigningCertificateAction::custodyReady(),
            // Modo demostración: qué exigirá la instalación real y la contraseña del certificado demo (solo aquí).
            'demo' => SigningDemo::active() ? [
                'requirements' => SigningDemo::REQUIREMENTS,
                'password' => SigningDemo::PASSWORD,
                'certificate' => (bool) $cert?->is_demo,
            ] : null,
            'unlockHours' => (int) config('signing.unlock_hours'),
            'consentVersion' => config('signing.custody_consent_version'),
            // Revisión 2026-11-25: el consentimiento decía «servicio de llaves administrado» aunque la
            // custodia fuera LOCAL (llave derivada de APP_KEY en el servidor), que es la que usa la
            // demostración. Ahora dice la que de verdad se usa.
            'custodia' => app(\App\Domain\Signing\Contracts\KeyCustodian::class) instanceof \App\Domain\Signing\Services\KmsKeyCustodian ? 'kms' : 'local',
        ]);
    }

    public function updateProfile(UpdateSignerProfileRequest $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validated();
        // El RFC debe ser el de la e.firma en custodia: cambiarlo con una e.firma activa la dejaría inservible.
        // También si está pausada por el re-chequeo OCSP (revisión 2026-11-25, H4): no deja de ser la suya.
        $cert = SigningCertificate::activeFor($user)
            ?? SigningCertificate::where('user_id', $user->id)->where('status', SigningCertificate::STATUS_BLOCKED)->latest('id')->first();
        if ($cert && $cert->subject_rfc !== $data['rfc']) {
            return back()->withErrors(['rfc' => "Tu e.firma en custodia es del RFC {$cert->subject_rfc}. Para cambiar el RFC sube primero la e.firma nueva."]);
        }
        $user->forceFill($data)->save();

        return back()->with('success', 'Datos profesionales actualizados.');
    }

    public function store(UploadSigningCertificateRequest $request, UploadSigningCertificateAction $action): RedirectResponse
    {
        $action->execute($request->user(), UploadSigningCertificateDTO::fromRequest($request));

        return back()->with('success', 'e.firma validada y guardada. Desbloquéala con tu contraseña para empezar a firmar.');
    }

    /** Modo demostración: genera y custodia un certificado ficticio «SIN VALIDEZ» para el médico. */
    public function demo(Request $request, UploadSigningCertificateAction $action, DemoCertificateFactory $factory): RedirectResponse
    {
        $user = $request->user();
        abort_unless(SigningRollout::enabledFor($user) && SigningDemo::active(), 404);
        if (! $user->rfc) {
            $user->forceFill(['rfc' => SigningDemo::RFC])->save();
        }
        $demo = $factory->make($user->rfc);
        $action->execute($user, new UploadSigningCertificateDTO($demo['cer'], $demo['key'], $demo['password'], $request->ip()));

        return back()->with('success', 'Certificado de DEMOSTRACIÓN cargado (sin validez legal). Desbloquéalo con la contraseña '.SigningDemo::PASSWORD.'.');
    }

    public function unlock(UnlockSigningKeyRequest $request, UnlockVault $vault): RedirectResponse|JsonResponse
    {
        $cookie = $vault->unlock($request->user(), (string) $request->input('password'), $request);
        if ($request->expectsJson()) {
            return response()->json(['unlocked' => true])->withCookie($cookie);
        }

        return back()->with('success', 'Firma desbloqueada por '.config('signing.unlock_hours').' horas en este navegador.')->withCookie($cookie);
    }

    public function lock(Request $request, UnlockVault $vault): RedirectResponse
    {
        $vault->lock($request->user());

        return back()->with('success', 'Firma bloqueada.')->withCookie(cookie()->forget(config('signing.unlock_cookie')));
    }
}
