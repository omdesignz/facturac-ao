<?php

namespace Database\Factories;

use App\Models\BankMovement;
use App\Models\LegalEntity;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<BankMovement> */
class BankMovementFactory extends Factory
{
    public function definition(): array
    {
        return [
            'legal_entity_id' => LegalEntity::factory()->configured(),
            'workspace_id' => fn (array $attrs): int => LegalEntity::query()->whereKey($attrs['legal_entity_id'])->firstOrFail()->workspace_id,
            'batch_id' => (string) Str::ulid(), 'account' => 'Conta principal', 'account_key' => hash('sha256', 'principal'),
            'booked_on' => today(), 'amount_minor' => -11400, 'currency_code' => 'AOA', 'description' => 'Pagamento a fornecedor',
            'fingerprint' => hash('sha256', (string) Str::uuid()),
        ];
    }
}
