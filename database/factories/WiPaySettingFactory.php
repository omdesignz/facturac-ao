<?php

namespace Database\Factories;

use App\Models\WiPaySetting;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<WiPaySetting> */
class WiPaySettingFactory extends Factory
{
    /** @return array<string,mixed> */
    public function definition(): array
    {
        return ['id' => WiPaySetting::PLATFORM, 'revision' => 1];
    }

    public function pending(): static
    {
        return $this->state(fn (): array => [
            'pending_credentials' => ['client_id' => 'wp_example_'.fake()->uuid(), 'client_secret' => 'WPS_fake_'.fake()->uuid()],
            'pending_checked_at' => now(),
        ]);
    }
}
