<?php

namespace Database\Factories;

use App\Models\Customer;
use App\Models\PortalGrant;
use App\Support\CustomerPortalAccess;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** @extends Factory<PortalGrant> */
class PortalGrantFactory extends Factory
{
    public function definition(): array
    {
        $customer = fn (array $attrs): Customer => Customer::query()->whereKey($attrs['customer_id'])->firstOrFail();

        return [
            'customer_id' => Customer::factory(),
            'workspace_id' => fn (array $attrs): int => $customer($attrs)->workspace_id,
            'legal_entity_id' => fn (array $attrs): int => $customer($attrs)->legal_entity_id,
            'issued_by' => fn (array $attrs) => $customer($attrs)->workspace->created_by_user_id,
            'token_hash' => hash('sha256', Str::random(64)),
            'code_hash' => Hash::make((string) random_int(100000, 999999)),
            'identity_hash' => fn (array $attrs): string => CustomerPortalAccess::identity($customer($attrs)),
            'expires_at' => now()->addWeek(),
        ];
    }
}
