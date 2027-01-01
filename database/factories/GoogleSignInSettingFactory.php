<?php

namespace Database\Factories;

use App\Models\GoogleSignInSetting;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<GoogleSignInSetting> */
class GoogleSignInSettingFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['id' => GoogleSignInSetting::PLATFORM, 'revision' => 1, 'login_version' => 1];
    }

    public function pending(): static
    {
        return $this->state(fn (): array => ['pending_credentials' => [
            'client_id' => '10000000-'.fake()->slug().'.apps.googleusercontent.com',
            'client_secret' => 'fixture_'.fake()->uuid(),
        ]]);
    }
}
