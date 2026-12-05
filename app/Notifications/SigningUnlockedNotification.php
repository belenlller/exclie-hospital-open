<?php

namespace App\Notifications;

use App\Support\Institution;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Aviso al médico cada vez que se desbloquea su e.firma (custodia: el titular debe enterarse de cada uso).
 * Síncrona, como el resto de las notificaciones del HIS (no hay worker de cola en Cloud Run).
 */
class SigningUnlockedNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly string $when,
        private readonly string $until,
        private readonly ?string $ip,
        private readonly string $device,
    ) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Tu e.firma se desbloqueó en '.Institution::displayName())
            ->greeting('Hola')
            ->line("Tu e.firma se desbloqueó para firmar el {$this->when}, hasta las {$this->until}.")
            ->line('Desde: '.($this->ip ?: 'IP desconocida').' · '.$this->device)
            ->line('Si no fuiste tú, entra a Configuración → e.firma y da clic en "Bloquear ahora", cambia tu contraseña y avisa a sistemas.')
            ->action('Revisar mi e.firma', route('efirma.show'));
    }
}
