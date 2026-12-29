<?php

namespace Database\Factories;

use App\Models\DocumentPack;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DocumentPack>
 */
class DocumentPackFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'quantity' => fake()->numberBetween(1, 200),
            'amount_minor' => fake()->numberBetween(100, 500_000),
            'is_active' => true,
            'revision' => 1,
        ];
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
