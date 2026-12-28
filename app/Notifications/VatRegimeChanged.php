<?php

namespace App\Notifications;

use App\Models\LegalEntity;
use App\Models\User;
use App\Models\WorkspaceMembership;
use App\NotificationTopic;
use App\TaxRegime;
use Illuminate\Notifications\Messages\MailMessage;

final class VatRegimeChanged extends WorkspaceNotification
{
    public function __construct(
        private readonly int $workspace,
        private readonly int $company,
        private readonly string $workspacePublicId,
        private readonly string $identity,
        private readonly int $revision,
        private readonly TaxRegime $previous,
        private readonly TaxRegime $current,
        private readonly bool $observed,
        private readonly string $date,
    ) {
        parent::__construct();
    }

    public function topic(): NotificationTopic
    {
        return NotificationTopic::VatRegimeChanged;
    }

    public function workspaceId(): int
    {
        return $this->workspace;
    }

    public function dedupeKey(): string
    {
        return 'vat:'.$this->company.':'.$this->revision;
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        if (! $notifiable instanceof User) {
            return false;
        }
        $membership = WorkspaceMembership::query()->where('workspace_id', $this->workspace)
            ->where('user_id', $notifiable->id)->where('is_active', true)->first();

        return $membership?->role->canManageWorkspace() === true
            && ($entity = LegalEntity::query()->where('workspace_id', $this->workspace)->whereKey($this->company)->first()) !== null
            && $this->identity === $entity->vatObservationBinding()
            && in_array($channel, $notifiable->notificationChannels($this->topic()), true);
    }

    public function title(): string
    {
        return 'Reveja o regime de IVA da empresa';
    }

    public function body(): string
    {
        $source = $this->observed ? 'A consulta anterior indicava' : 'O perfil da empresa indicava';

        return "Em {$this->date}, a AGT indicou {$this->current->label()}. {$source} {$this->previous->label()}. O Facturac manteve as definições da empresa. Confirme o regime antes de facturar.";
    }

    public function url(): string
    {
        return route('company-setup.show', ['workspace' => $this->workspacePublicId, 'section' => 'profile']);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $name = LegalEntity::query()->where('workspace_id', $this->workspace)->whereKey($this->company)->value('legal_name');

        return (new MailMessage)->subject($this->title())->line((string) $name)
            ->line($this->body())->action('Rever dados da empresa', $this->url());
    }

    /** @return array<string,mixed> */
    public function toPush(User $notifiable): array
    {
        $payload = parent::toPush($notifiable);
        $payload['aps']['alert'] = ['title' => $this->title(), 'body' => 'Abra o Facturac para consultar o aviso da AGT.'];

        return $payload;
    }
}
