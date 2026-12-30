<?php

namespace Database\Factories;

use App\Fiscal\Agents\AgentAccess;
use App\Fiscal\Agents\AgentAuthorization;
use App\Models\AgentClient;
use App\Models\AgentConnection;
use App\Models\LegalEntity;
use App\Models\User;
use App\Models\WorkspaceMembership;
use Illuminate\Database\Eloquent\Factories\Factory;
use Laravel\Fortify\Fortify;

/**
 * @extends Factory<AgentConnection>
 */
class AgentConnectionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'agent_client_id' => AgentClient::factory(),
            'user_id' => User::factory()->withWorkspace()->state([
                'two_factor_secret' => Fortify::currentEncrypter()->encrypt('agent-test'), 'two_factor_confirmed_at' => now(),
            ]),
            'workspace_id' => fn (array $attributes): int => (int) User::findOrFail($attributes['user_id'])->current_workspace_id,
            'workspace_membership_id' => fn (array $attributes): int => WorkspaceMembership::query()->where('user_id', $attributes['user_id'])
                ->where('workspace_id', $attributes['workspace_id'])->sole()->id,
            'legal_entity_id' => fn (array $attributes): int => LegalEntity::factory()->configured()->create(['workspace_id' => $attributes['workspace_id']])->id,
            'identity_hash' => fn (array $attributes): string => AgentAccess::identity(User::findOrFail($attributes['user_id']), LegalEntity::findOrFail($attributes['legal_entity_id'])),
            'resource' => AgentAuthorization::resource(), 'abilities' => ['company_profile'], 'expires_at' => now()->addMonth(), 'connected_at' => now(),
        ];
    }
}
