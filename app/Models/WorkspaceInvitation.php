<?php

namespace App\Models;

use App\WorkspaceRole;
use Carbon\CarbonImmutable;
use Database\Factories\WorkspaceInvitationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $public_id
 * @property int $workspace_id
 * @property int|null $invited_by
 * @property string $email
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $accepted_at
 * @property CarbonImmutable|null $revoked_at
 * @property-read Workspace $workspace
 */
#[Fillable(['workspace_id', 'invited_by', 'email', 'expires_at'])]
class WorkspaceInvitation extends Model
{
    /** @use HasFactory<WorkspaceInvitationFactory> */
    use HasFactory, HasUlids;

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    /** @return BelongsTo<Workspace,$this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @param Builder<self> $query */
    #[Scope]
    protected function pending(Builder $query): void
    {
        $query->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now());
    }

    /** @param Builder<self> $query */
    #[Scope]
    protected function availableTo(Builder $query, User $user): void
    {
        $query->pending()->where('email', Str::lower(trim($user->email)))
            ->whereExists(WorkspaceMembership::query()->select('id')
                ->whereColumn('workspace_memberships.workspace_id', 'workspace_invitations.workspace_id')
                ->whereColumn('workspace_memberships.user_id', 'workspace_invitations.invited_by')
                ->where('role', WorkspaceRole::Owner)->eligibleRepresentative());
    }

    public function forRecipient(string $email): bool
    {
        return $this->accepted_at === null && $this->revoked_at === null && $this->expires_at->isFuture()
            && $this->email === Str::lower(trim($email)) && $this->invited_by !== null
            && WorkspaceMembership::query()->where('workspace_id', $this->workspace_id)
                ->where('user_id', $this->invited_by)->where('role', WorkspaceRole::Owner)
                ->eligibleRepresentative()->exists();
    }

    public static function intended(): ?string
    {
        $url = session('url.intended');
        if (! is_string($url)) {
            return null;
        }
        $id = Str::afterLast($url, '/');

        return Str::isUlid($id) && $url === route('team.invitation', $id) ? $id : null;
    }

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['expires_at' => 'immutable_datetime', 'accepted_at' => 'immutable_datetime', 'revoked_at' => 'immutable_datetime'];
    }
}
