<?php

namespace App\Notifications;

use App\Models\Expense;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use App\NotificationTopic;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Notification;

final class SupplierPaymentDue extends WorkspaceNotification
{
    public function __construct(
        private readonly int $workspace,
        private readonly int $entity,
        private readonly string $expense,
        private readonly string $due,
        private readonly int $days,
    ) {
        parent::__construct();
    }

    public function topic(): NotificationTopic
    {
        return NotificationTopic::SupplierPaymentDue;
    }

    public function workspaceId(): int
    {
        return $this->workspace;
    }

    public function sendToWorkspace(Workspace $workspace, ?User $except = null): void
    {
        if ($workspace->id !== $this->workspace) {
            return;
        }
        $users = $workspace->memberships()->with('user')->where('is_active', true)->get()
            ->filter(fn (WorkspaceMembership $member): bool => $this->topic()->isFor($member->role) && $member->user_id !== $except?->id)
            ->map(fn (WorkspaceMembership $member): User => $member->user);
        Notification::send($users, $this);
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        if (! $notifiable instanceof User) {
            return false;
        }
        $membership = $notifiable->workspaceMemberships()->where('workspace_id', $this->workspace)->where('is_active', true)->first();

        return $membership && $this->topic()->isFor($membership->role)
            && in_array($channel, $notifiable->notificationChannels($this->topic()), true)
            && $this->due >= now('Africa/Luanda')->toDateString()
            && Expense::query()->where('workspace_id', $this->workspace)->where('legal_entity_id', $this->entity)
                ->where('public_id', $this->expense)->whereDate('due_on', $this->due)->where('reminder_days', $this->days)
                ->whereColumn('paid_minor', '<', 'gross_total_minor')->exists();
    }

    public function title(): string
    {
        return 'Pagamento a fornecedor';
    }

    public function body(): string
    {
        return 'Uma despesa em aberto vence em '.implode('/', array_reverse(explode('-', $this->due))).'. Consulte o saldo e os comprovativos.';
    }

    public function url(): string
    {
        return route('payables.show', $this->expense);
    }

    public function dedupeKey(): string
    {
        return "supplier:{$this->expense}:{$this->due}";
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject($this->title())->line($this->body())->action('Ver despesa', $this->url());
    }
}
