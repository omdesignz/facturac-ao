<?php

namespace Database\Factories;

use App\Models\PortalGrant;
use App\Models\PortalSubmission;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<PortalSubmission> */
class PortalSubmissionFactory extends Factory
{
    public function definition(): array
    {
        $grant = fn (array $attrs): PortalGrant => PortalGrant::query()->whereKey($attrs['portal_grant_id'])->firstOrFail();

        return [
            'portal_grant_id' => PortalGrant::factory(),
            'workspace_id' => fn (array $attrs): int => $grant($attrs)->workspace_id,
            'legal_entity_id' => fn (array $attrs): int => $grant($attrs)->legal_entity_id,
            'customer_id' => fn (array $attrs): int => $grant($attrs)->customer_id,
            'reference' => 'FT EX/1', 'kind' => 'correction', 'message' => 'Rever a designação.',
            'target' => (string) Str::ulid(), 'request_id' => (string) Str::uuid(),
        ];
    }
}
