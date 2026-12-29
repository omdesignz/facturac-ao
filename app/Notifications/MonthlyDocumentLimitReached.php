<?php

namespace App\Notifications;

use App\Models\DocumentPack;
use App\Models\NotificationDigest;
use App\Models\User;
use App\Models\Workspace;
use App\NotificationTopic;
use App\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Notification;

final class MonthlyDocumentLimitReached extends WorkspaceNotification
{
    public function __construct(
        public readonly int $workspace,
        public readonly string $companyName,
        public readonly int $threshold,
        public readonly int $used,
        public readonly int $limit,
        public readonly CarbonImmutable $resetsAt,
    ) {
        parent::__construct();
    }

    public function topic(): NotificationTopic
    {
        return NotificationTopic::MonthlyDocumentLimit;
    }

    public function workspaceId(): int
    {
        return $this->workspace;
    }

    public function dedupeKey(): string
    {
        $month = $this->resetsAt->subMonth()->format('Y-m');

        return "document_limit:{$this->workspace}:{$month}:{$this->limit}:{$this->threshold}";
    }

    /** Claim the threshold once, even when multiple series are issuing or a request is replayed. */
    public function sendToAdministrators(): void
    {
        $workspace = Workspace::query()->find($this->workspace);
        if ($workspace === null) {
            return;
        }

        $digest = NotificationDigest::query()->firstOrCreate(
            ['workspace_id' => $this->workspace, 'dedupe_key' => $this->dedupeKey()],
            ['last_sent_at' => now(), 'times_sent' => 1],
        );
        if (! $digest->wasRecentlyCreated) {
            return;
        }

        $recipients = $workspace->users()
            ->wherePivot('is_active', true)
            ->wherePivotIn('role', [WorkspaceRole::Owner->value, WorkspaceRole::Administrator->value])
            ->get();

        Notification::send($recipients, $this);
    }

    /** A role or a channel preference can change while the notification waits in the queue. */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        if (! $notifiable instanceof User || ! $this->resetsAt->isFuture()) {
            return false;
        }

        $membership = $notifiable->workspaceMemberships()
            ->where('workspace_id', $this->workspace)->where('is_active', true)->first();

        return $membership !== null && $this->topic()->isFor($membership->role)
            && in_array($channel, $this->via($notifiable), true);
    }

    public function title(): string
    {
        return $this->threshold === 100
            ? 'Limite mensal de documentos atingido (100%)'
            : "Já utilizou {$this->threshold}% do limite mensal de documentos";
    }

    public function body(): string
    {
        $used = number_format($this->used, 0, ',', ' ');
        $limit = number_format($this->limit, 0, ',', ' ');
        $remaining = $this->limit - $this->used;
        $balance = match ($remaining) {
            0 => DocumentPack::available()->exists()
                ? 'Pode comprar documentos extra ou guardar rascunhos.'
                : 'Pode continuar a guardar rascunhos.',
            1 => 'Resta 1 documento.',
            default => 'Restam '.number_format($remaining, 0, ',', ' ').' documentos.',
        };

        return "Emitiu {$used} de {$limit} em produção. {$balance} O limite renova-se em ".$this->resetsAt->format('d/m/Y').'.';
    }

    public function url(): string
    {
        return route('billing.show');
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->companyName.' — '.$this->title())
            ->greeting($this->title())
            ->line($this->companyName)
            ->line($this->body())
            ->action($this->threshold === 100 && DocumentPack::available()->exists() ? 'Comprar documentos extra' : 'Ver assinatura e planos', $this->url());
    }
}
