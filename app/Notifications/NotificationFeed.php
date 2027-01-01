<?php

namespace App\Notifications;

use App\Models\User;
use App\NotificationTopic;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;

/**
 * Reads what has already been sent to a user.
 *
 * Scoped to the workspace they are in, plus anything about the account itself.
 * A user who keeps books for two companies should not be shown one company's
 * rejected documents while working in the other — and should still be told when
 * support opened their account, which belongs to neither.
 */
class NotificationFeed
{
    /**
     * @return Builder<DatabaseNotification>
     */
    public function forUser(User $user, ?int $workspaceId, ?NotificationTopic $topic = null): Builder
    {
        return DatabaseNotification::query()
            ->where('notifiable_type', $user->getMorphClass())
            ->where('notifiable_id', $user->getKey())
            ->when(
                $workspaceId !== null,
                fn (Builder $query) => $query->where(function (Builder $nested) use ($workspaceId): void {
                    if (DB::getDriverName() === 'pgsql') {
                        $nested->whereRaw("(CAST(data AS jsonb)->>'workspace_id' IS NULL OR CAST(data AS jsonb)->>'workspace_id' = CAST(? AS text))", [$workspaceId]);

                        return;
                    }
                    $nested->whereNull('data->workspace_id')
                        ->orWhere('data->workspace_id', $workspaceId);
                }),
            )
            ->when($topic, function (Builder $query, NotificationTopic $topic): void {
                $query->where(function (Builder $filter) use ($topic): void {
                    $postgres = DB::getDriverName() === 'pgsql';
                    $storedTopic = $postgres ? DB::raw("CAST(data AS jsonb)->>'topic'") : 'data->topic';
                    $storedType = $postgres ? DB::raw("CAST(data AS jsonb)->>'type'") : 'data->type';
                    $filter->where($storedTopic, $topic->value);
                    foreach (NotificationContent::EVENTS as $event => [$class, $legacyTopic]) {
                        if ($topic === $legacyTopic) {
                            $filter->orWhere(fn (Builder $legacy) => $legacy
                                ->whereNull($storedTopic)
                                ->where(fn (Builder $row) => $row->where('type', $class)->orWhere($storedType, $event)));
                        }
                    }
                });
            })
            ->latest('created_at')
            ->latest('id');
    }

    public function unreadCount(User $user, ?int $workspaceId): int
    {
        return $this->forUser($user, $workspaceId)->whereNull('read_at')->count();
    }

    /**
     * The most recent notifications, ready to render.
     *
     * @return list<array<string, mixed>>
     */
    public function recent(User $user, ?int $workspaceId, int $limit = 8): array
    {
        return array_values($this->forUser($user, $workspaceId)
            ->limit($limit)
            ->get()
            ->map(fn (DatabaseNotification $row): array => $this->present($row))
            ->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function present(DatabaseNotification $row): array
    {
        /** @var array<string, mixed> $data */
        $data = NotificationContent::complete($row->type, $row->data);

        $topic = is_string($data['topic'] ?? null) ? NotificationTopic::tryFrom($data['topic']) : null;

        return [
            'id' => (string) $row->id,
            'topic' => $topic?->value,
            'topic_label' => $topic?->label(),
            // The words come from the row rather than being rebuilt here: a
            // notification about a document deleted since must still read the
            // way it did when it was sent.
            'title' => NotificationContent::title($data) ?? $topic?->label()
                ?? (isset($data['workspace_id']) ? 'Actualização da empresa' : 'Actualização da conta'),
            'body' => is_string($data['body'] ?? null) ? $data['body'] : '',
            'url' => $data['url'] ?? null,
            'tone' => (string) ($data['tone'] ?? 'neutral'),
            'read' => $row->read_at !== null,
            'created_at' => $row->created_at?->toIso8601String(),
        ];
    }
}
