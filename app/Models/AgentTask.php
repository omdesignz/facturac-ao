<?php

namespace App\Models;

use App\AgentAbility;
use Carbon\CarbonImmutable;
use Database\Factories\AgentTaskFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property AgentAbility $ability
 * @property array<string,mixed>|null $payload
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $decided_at
 * @property-read AgentConnection $connection
 */
#[Fillable(['agent_connection_id', 'request_hash', 'ability', 'payload', 'snapshot', 'expires_at'])]
#[Hidden(['request_hash', 'snapshot', 'payload'])]
class AgentTask extends Model
{
    /** @use HasFactory<AgentTaskFactory> */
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

    /** @return BelongsTo<AgentConnection,$this> */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(AgentConnection::class, 'agent_connection_id');
    }

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['ability' => AgentAbility::class, 'payload' => 'encrypted:array', 'expires_at' => 'immutable_datetime', 'decided_at' => 'immutable_datetime'];
    }
}
