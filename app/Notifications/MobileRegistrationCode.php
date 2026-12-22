<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Cache;

class MobileRegistrationCode extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public const LIFETIME_MINUTES = 10;

    public int $tries = 3;

    public function __construct(
        public readonly string $code,
        private readonly string $key,
        private readonly string $challengeId,
    ) {
        $this->afterCommit();
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [5, 30];
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        $current = Cache::get($this->key);

        return is_array($current) && $current['id'] === $this->challengeId && $current['expires'] > now()->getTimestamp();
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Código de confirmação do facturac.ao')
            ->greeting('Confirme o seu e-mail')
            ->line('Introduza este código na aplicação facturac.ao para continuar o registo.')
            ->line('**'.$this->code.'**')
            ->line('O código é válido durante '.self::LIFETIME_MINUTES.' minutos. Não o partilhe com ninguém.')
            ->line('Se não pediu este código, pode ignorar este e-mail. A sua conta não será alterada.');
    }
}
