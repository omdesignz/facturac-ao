<?php

namespace Database\Factories;

use App\Models\LegalEntity;
use App\Models\Supplier;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Supplier> */
class SupplierFactory extends Factory
{
    public function definition(): array
    {
        return [
            'legal_entity_id' => LegalEntity::factory()->configured(),
            'workspace_id' => fn (array $attributes): int => LegalEntity::query()->whereKey($attributes['legal_entity_id'])->firstOrFail()->workspace_id,
            'name' => fake()->company(),
            'tax_identification_number' => fake()->unique()->numerify('5#########'),
        ];
    }
}
