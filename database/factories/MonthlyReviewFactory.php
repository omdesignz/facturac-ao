<?php

namespace Database\Factories;

use App\Models\LegalEntity;
use App\Models\MonthlyReview;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MonthlyReview> */
class MonthlyReviewFactory extends Factory
{
    public function definition(): array
    {
        return [
            'legal_entity_id' => LegalEntity::factory()->configured(),
            'workspace_id' => fn (array $attrs): int => LegalEntity::query()->findOrFail($attrs['legal_entity_id'])->workspace_id,
            'month' => now('Africa/Luanda')->format('Y-m'), 'checks' => [], 'fingerprint' => str_repeat('0', 64),
        ];
    }
}
