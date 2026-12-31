<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\WorkspaceInvitation;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<WorkspaceInvitation> */
class WorkspaceInvitationFactory extends Factory
{
    /** @return array<string,mixed> */
    public function definition(): array
    {
        return [
            'invited_by' => User::factory()->withWorkspace()->state([
                'two_factor_secret' => 'example', 'two_factor_confirmed_at' => now(),
            ]),
            'workspace_id' => fn (array $attributes): int => (int) User::query()->findOrFail($attributes['invited_by'])->current_workspace_id,
            'email' => Str::lower(fake()->safeEmail()),
            'expires_at' => now()->addDays(3),
        ];
    }
}
