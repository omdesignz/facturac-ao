<?php

namespace Database\Factories;

use App\Models\AgentClient;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AgentClient>
 */
class AgentClientFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'], 'auth_method' => 'none',
        ];
    }
}
