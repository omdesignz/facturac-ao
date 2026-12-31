<?php

namespace App\Models;

use App\WorkspaceRole;
use Carbon\CarbonImmutable;
use Database\Factories\WorkspaceMembershipFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * @property int $id
 * @property int $workspace_id
 * @property int $user_id
 * @property WorkspaceRole $role
 * @property bool $is_active
 * @property int $access_version
 * @property CarbonImmutable $joined_at
 * @property-read Workspace $workspace
 * @property-read User $user
 */
#[Fillable(['workspace_id', 'user_id', 'role', 'is_active', 'joined_at'])]
class WorkspaceMembership extends Model
{
    /** @use HasFactory<WorkspaceMembershipFactory> */
    use HasFactory, LogsActivity;

    protected $attributes = ['access_version' => 0];

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @param Builder<self> $query */
    #[Scope]
    protected function eligibleRepresentative(Builder $query): void
    {
        $query->where('is_active', true)->whereIn('role', [WorkspaceRole::Owner, WorkspaceRole::Administrator])
            ->whereHas('user', fn (Builder $user) => $user->whereNotNull('email_verified_at')
                ->whereNotNull('two_factor_secret')->whereNotNull('two_factor_confirmed_at'));
    }

    public function teamReference(): string
    {
        return hash_hmac('sha256', implode(':', [
            'team', $this->workspace_id, $this->id, $this->user_id, $this->joined_at->getTimestamp(), $this->access_version,
        ]), config()->string('app.key'));
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('workspace-membership')
            ->logFillable()
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'role' => WorkspaceRole::class,
            'is_active' => 'boolean',
            'access_version' => 'integer',
            'joined_at' => 'immutable_datetime',
        ];
    }
}
