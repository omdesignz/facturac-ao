<?php

namespace App\Models;

use App\AgentAbility;
use Carbon\CarbonImmutable;
use Database\Factories\AgentConnectionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use League\OAuth2\Server\Entities\UserEntityInterface;

/**
 * @property list<string> $abilities
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonImmutable|null $last_used_at
 * @property CarbonImmutable|null $connected_at
 * @property-read AgentClient $client
 */
#[Fillable(['agent_client_id', 'workspace_id', 'legal_entity_id', 'user_id', 'workspace_membership_id', 'identity_hash', 'resource', 'abilities', 'expires_at'])]
#[Hidden(['identity_hash'])]
class AgentConnection extends Model implements UserEntityInterface
{
    /** @use HasFactory<AgentConnectionFactory> */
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

    public function getIdentifier(): string
    {
        return $this->public_id !== '' ? $this->public_id : throw new \LogicException('Missing public identifier.');
    }

    /** @return BelongsTo<AgentClient,$this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(AgentClient::class, 'agent_client_id');
    }

    /** @return HasMany<AgentTask,$this> */
    public function tasks(): HasMany
    {
        return $this->hasMany(AgentTask::class);
    }

    /** @return list<string> */
    public function removedWith(AgentAbility $ability): array
    {
        return array_values(array_intersect($this->abilities,
            array_column([$ability, ...$ability->dependentAbilities()], 'value')));
    }

    public function revoke(): void
    {
        if ($this->revoked_at !== null) {
            return;
        }

        $this->revoked_at = now()->toImmutable();
        $this->save();
        DB::table('agent_credentials')->where('agent_connection_id', $this->id)
            ->whereNull('revoked_at')->update(['revoked_at' => now()]);
        $this->tasks()->where('state', 'pending')->update(['state' => 'cancelled', 'payload' => null, 'decided_at' => now()]);
    }

    /** @return array<string,string> */
    protected function casts(): array
    {
        return [
            'abilities' => 'array', 'expires_at' => 'immutable_datetime',
            'connected_at' => 'immutable_datetime', 'last_used_at' => 'immutable_datetime', 'revoked_at' => 'immutable_datetime',
        ];
    }
}
