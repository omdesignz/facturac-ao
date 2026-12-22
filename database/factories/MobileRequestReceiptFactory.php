<?php

namespace Database\Factories;

use App\Models\LegalEntity;
use App\Models\MobileRequestReceipt;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MobileRequestReceipt> */
final class MobileRequestReceiptFactory extends Factory
{
    /** @return array<string,mixed> */
    public function definition(): array
    {
        return [
            'legal_entity_id' => LegalEntity::factory(),
            'workspace_id' => fn (array $values): int => LegalEntity::query()->findOrFail((int) $values['legal_entity_id'])->workspace_id,
            'created_by_user_id' => User::factory(),
            'operation' => 'agt-series',
            'client_key' => fake()->uuid(),
            'input_version' => hash('sha256', fake()->uuid()),
        ];
    }
}
