<?php

namespace App\Fiscal\Agents;

use App\AgentAbility;
use App\Billing\SubscriptionAccess;
use App\LegalEntityStatus;
use App\Models\AgentConnection;
use App\Models\LegalEntity;
use App\Models\User;
use App\Models\WorkspaceMembership;
use App\SubscriptionFeature;

final readonly class AgentAccess
{
    /** @param list<AgentAbility> $abilities */
    private function __construct(
        public AgentConnection $connection,
        public User $actor,
        public LegalEntity $company,
        public array $abilities,
    ) {}

    public static function identity(User $actor, LegalEntity $company): string
    {
        return hash('sha256', json_encode([
            $actor->id, $actor->email, $actor->getAuthPassword(), $actor->getRawOriginal('two_factor_secret'),
            $company->workspace_id, $company->public_id, $company->tax_identification_number,
        ], JSON_THROW_ON_ERROR));
    }

    /** @return list<AgentAbility> */
    public static function available(LegalEntity $company): array
    {
        if (! config('integrations.agents_enabled') || ! in_array($company->status, [
            LegalEntityStatus::Configured, LegalEntityStatus::Homologation, LegalEntityStatus::Active,
        ], true)) {
            return [];
        }

        $features = app(SubscriptionAccess::class)->status($company->workspace_id, withUsage: false)['features'];
        if (! ($features[SubscriptionFeature::Integrations->value] ?? false)) {
            return [];
        }

        return array_values(array_filter(AgentAbility::cases(),
            fn (AgentAbility $ability): bool => $features[$ability->feature()->value] ?? false));
    }

    /** A connection belongs to a fixed fiscal entity. Switching the browser's workspace never retargets it. */
    public static function resolve(AgentConnection $connection): ?self
    {
        if ($connection->revoked_at || ! $connection->expires_at->isFuture()
            || $connection->resource !== AgentAuthorization::resource()) {
            return null;
        }
        $membership = WorkspaceMembership::query()->useWritePdo()->where('workspace_id', $connection->workspace_id)
            ->where('user_id', $connection->user_id)->where('is_active', true)->find($connection->workspace_membership_id);
        if (! $membership?->role->canManageWorkspace()) {
            return null;
        }
        $actor = User::query()->useWritePdo()->find($connection->user_id);
        $company = LegalEntity::query()->useWritePdo()->where('workspace_id', $connection->workspace_id)->find($connection->legal_entity_id);
        if (! $actor || ! $company || ! $actor->hasVerifiedEmail() || ! $actor->hasEnabledTwoFactorAuthentication()
            || ! hash_equals($connection->identity_hash, self::identity($actor, $company))) {
            return null;
        }

        $selected = array_values(array_filter(self::available($company),
            fn (AgentAbility $ability): bool => in_array($ability->value, $connection->abilities, true)));

        return $selected === [] ? null : new self($connection, $actor, $company, $selected);
    }

    public function allows(AgentAbility $ability): bool
    {
        return in_array($ability, $this->abilities, true);
    }
}
