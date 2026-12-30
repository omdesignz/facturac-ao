<?php

namespace Database\Factories;

use App\AgentAbility;
use App\Models\AgentConnection;
use App\Models\AgentTask;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<AgentTask>
 */
class AgentTaskFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'agent_connection_id' => AgentConnection::factory(), 'ability' => AgentAbility::CustomerProposal,
            'payload' => ['name' => 'Cliente de exemplo'], 'snapshot' => hash('sha256', Str::random(32)),
            'request_hash' => hash('sha256', Str::random(32)), 'expires_at' => now()->addDay(),
        ];
    }
}
