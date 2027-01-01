<?php

namespace App\Notifications;

use App\Actions\CompanyProfileReminders;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\HtmlString;

class CompleteCompanyProfile extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(private readonly int $workspaceId)
    {
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        return $notifiable instanceof User && $channel === 'mail'
            && app(CompanyProfileReminders::class)->claim($notifiable, $this->workspaceId);
    }

    public function toMail(User $notifiable): MailMessage
    {
        $guide = url(config()->string('user-guide.quick_start'));

        return (new MailMessage)
            ->subject('Falta concluir o perfil da sua empresa')
            ->greeting('Olá,')
            ->line('Pediu que lhe lembrássemos de concluir o perfil da empresa no Facturac.')
            ->line('Tenha à mão o NIF ou o BI usado como NIF e a morada do estabelecimento. Pode rever os dados antes de guardar.')
            ->action('Concluir o perfil da empresa', route('onboarding').'#company-profile')
            ->line(new HtmlString('Precisa de ajuda? Consulte o [guia ilustrado em PDF]('.$guide.') ou responda a este email.'))
            ->line('Este é o único lembrete que vai receber sobre o perfil.');
    }
}
