<?php

namespace App\Notifications;

use App\Support\Institution;
use App\Support\PublicUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Notificación de restablecimiento de contraseña en español.
 * Usa el token del password broker nativo de Laravel; el link expira según
 * config('auth.passwords.users.expire') (60 minutos por defecto).
 */
class ResetPasswordNotification extends Notification
{
    use Queueable;

    public function __construct(public string $token)
    {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        // Raíz desde APP_URL, nunca desde el host de la petición: con
        // `X-Forwarded-Host` ajeno, `url()` mandaba el token de restablecimiento a otro dominio.
        $url = PublicUrl::route('password.reset', [
            'token' => $this->token,
            'email' => $notifiable->getEmailForPasswordReset(),
        ]);

        $expire = config('auth.passwords.users.expire', 60);

        // Firma con el nombre de la institución que opera la instalación (datos, white label),
        // no con la de otro sistema de la familia.
        $institucion = Institution::displayName();

        return (new MailMessage)
            ->subject('Restablece tu contraseña — '.$institucion)
            ->greeting('Hola, ' . $notifiable->name)
            ->line('Recibimos una solicitud para restablecer la contraseña de tu cuenta.')
            ->action('Restablecer contraseña', $url)
            ->line("Este enlace expira en {$expire} minutos.")
            ->line('Si tú no solicitaste el cambio, ignora este correo: tu contraseña seguirá siendo la misma.')
            ->salutation('— '.$institucion);
    }
}
