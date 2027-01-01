<?php

namespace App\Notifications;

use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class SubscriptionActivated extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $subscriptionPublicId,
        public readonly string $planName,
        public readonly string $periodEndsAt,
        public readonly string $paymentReferencePublicId,
        public readonly string $paymentMethod = 'WiPay',
        public readonly ?int $workspaceId = null,
    ) {
        $this->afterCommit();
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Assinatura '.(string) config('app.name').' activada')
            ->greeting('Pagamento confirmado')
            ->line("A assinatura do plano {$this->planName} está activa.")
            ->line($this->paymentMethod === 'é-Kwanza'
                ? 'A equipa Facturac verificou o pagamento WiPay no é-Kwanza e registou-o no histórico de cobrança.'
                : 'A confirmação foi recebida através de '.$this->paymentMethod.' e registada no histórico de cobrança.')
            ->action('Ver plano e cobrança', route('billing.show'))
            ->line($this->paymentMethod === 'é-Kwanza'
                ? 'O pagamento já foi aplicado. Não precisa de pagar novamente.'
                : 'Não responda com comprovativos: o estado é confirmado directamente pelo provedor.');
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $data = [
            'type' => 'subscription_activated',
            'subscription_public_id' => $this->subscriptionPublicId,
            'plan_name' => $this->planName,
            'period_ends_at' => $this->periodEndsAt,
            'payment_reference_public_id' => $this->paymentReferencePublicId,
        ];

        if (isset($this->workspaceId)) {
            $data['workspace_id'] = $this->workspaceId;
            $end = CarbonImmutable::parse($this->periodEndsAt)->setTimezone('Africa/Luanda')->format('d/m/Y');
            $data['body'] = "Plano {$this->planName} · Acesso até {$end}.";
            $data['url'] = route('billing.show');
        }

        return NotificationContent::complete(self::class, $data);
    }
}
