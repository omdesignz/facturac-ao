<?php

namespace App\Notifications;

use App\Models\User;
use App\Models\Workspace;
use App\NotificationTopic;
use App\WorkspaceRole;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Notification as NotificationFacade;

/**
 * The shape every in-app notification shares.
 *
 * Two things live here because getting them wrong is invisible until someone
 * complains. First, the channels: a topic the user switched off must not
 * arrive, and asking each notification to remember that is how one of them
 * forgets. Second, the envelope: the row that reaches the bell carries its own
 * words and its own link, so the browser never has to know what a
 * `document_rejected` is in order to render one.
 */
abstract class WorkspaceNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct()
    {
        // The event that caused this is usually mid-transaction; queueing
        // before it commits can read a row that never lands.
        $this->afterCommit();
    }

    abstract public function topic(): NotificationTopic;

    abstract public function title(): string;

    abstract public function body(): string;

    /** Where the notification takes you when opened, or null when nowhere useful. */
    abstract public function url(): ?string;

    /**
     * The workspace this concerns, or null for something about the account.
     *
     * The bell filters on it: a user in two companies should not see one
     * company's overdue invoices while working in the other.
     */
    public function workspaceId(): ?int
    {
        return null;
    }

    /** People say kwanzas, not the ISO code. */
    protected function currencyLabel(string $currencyCode): string
    {
        return $currencyCode === 'AOA' ? 'Kz' : $currencyCode;
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return $notifiable instanceof User
            ? $notifiable->notificationChannels($this->topic())
            : ['database'];
    }

    /**
     * What makes this notification the same as one already sent.
     *
     * A nightly sweep would otherwise report the same overdue invoice every
     * morning until it is paid, which trains people to ignore the bell.
     */
    public function dedupeKey(): ?string
    {
        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'topic' => $this->topic()->value,
            'title' => $this->title(),
            'body' => $this->body(),
            'url' => $this->url(),
            'tone' => $this->topic()->tone(),
            'workspace_id' => $this->workspaceId(),
            'dedupe_key' => $this->dedupeKey(),
            'target' => $this->pushTarget(),
        ];
    }

    /**
     * What the phone app opens when the notification is tapped, or null to
     * just open the app. The web link is no use there.
     *
     * @return array{type: 'document'|'customer'|'quote'|'recurring', public_id: string, label: string}|null
     */
    public function pushTarget(): ?array
    {
        return null;
    }

    /**
     * The message Apple shows on the phone, with what the app needs to open
     * the right screen when it is tapped.
     *
     * @return array<string, mixed>
     */
    public function toPush(User $notifiable): array
    {
        $workspace = $this->workspaceId() === null ? null : Workspace::query()->find($this->workspaceId());

        $alert = ['title' => $this->title(), 'body' => $this->body()];

        // Someone who keeps the books for two companies needs to know which
        // one this is about before they open it.
        if ($workspace !== null && $notifiable->workspaces()->count() > 1) {
            $alert['subtitle'] = $workspace->name;
        }

        return array_filter([
            'aps' => [
                'alert' => $alert,
                'sound' => 'default',
                'thread-id' => $this->topic()->value,
            ],
            'topic' => $this->topic()->value,
            'workspace' => $workspace?->public_id,
            'target' => $this->pushTarget(),
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * Sends this to everyone who works in the company it concerns.
     *
     * Each recipient's own preferences still decide the channels, so one
     * person silencing a topic does not silence it for their colleagues.
     */
    public function sendToWorkspace(Workspace $workspace, ?User $except = null): void
    {
        $recipients = $workspace->users()->get()
            ->reject(fn (User $user): bool => $except !== null && $user->is($except))
            // A topic meant for some roles only never reaches the others.
            ->filter(function (User $user): bool {
                $pivot = $user->getRelation('pivot');
                $role = $pivot instanceof Pivot ? $pivot->getAttribute('role') : null;
                $role = $role instanceof WorkspaceRole ? $role : WorkspaceRole::tryFrom((string) $role);

                return $role === null || $this->topic()->isFor($role);
            });

        if ($recipients->isNotEmpty()) {
            NotificationFacade::send($recipients, $this);
        }
    }
}
