<?php

namespace App\Notifications;

use App\Models\WorkspaceInvitation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

final class WorkspaceAdministratorInvitation extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $invitation, private readonly string $workspaceName)
    {
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function shouldSend(AnonymousNotifiable $notifiable, string $channel): bool
    {
        $recipient = $notifiable->routeNotificationFor('mail');
        $invitation = WorkspaceInvitation::query()->where('public_id', $this->invitation)->pending()->first();

        return is_string($recipient) && $invitation?->forRecipient($recipient) === true;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $name = Str::of($this->workspaceName)->replaceMatches('/[^\pL\pM\pN ,&-]/u', ' ')->squish()->limit(100, '…');

        return (new MailMessage)
            ->subject('Convite de administração · facturac.ao')
            ->greeting('Convite para a equipa')
            ->line(($name->isEmpty() ? 'Uma empresa' : 'A empresa «'.$name.'»').' convida-o a participar no Facturac como administrador.')
            ->line('Terá acesso à gestão de toda a empresa, incluindo a escolha de representantes por estabelecimento.')
            ->line('Entre ou crie uma conta com este email. Confirme a autenticação em dois passos e reveja o convite antes de aceitar.')
            ->action('Rever convite', route('team.invitation', $this->invitation))
            ->line('O convite é válido por 72 horas a partir do envio. Se não reconhece a empresa, ignore este email. Nunca partilhe a sua chave da AGT.');
    }
}
