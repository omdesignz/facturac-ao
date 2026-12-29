<?php

namespace App\Billing;

use App\AgtEnvironment;
use App\Billing\WiPay\WiPayConfiguration;
use App\Exceptions\FiscalFinalizationBlocked;
use App\Exceptions\SubscriptionRequired;
use App\FiscalDocumentType;
use App\Models\DocumentPack;
use App\Models\FiscalDocument;
use App\Models\SubscriptionCharge;
use App\Models\Workspace;
use App\Models\WorkspaceSubscription;
use App\Notifications\MonthlyDocumentLimitReached;
use App\SubscriptionChargeStatus;
use App\SubscriptionFeature;
use App\WorkspaceSubscriptionStatus;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\Cache;

/**
 * @phpstan-type DocumentUsage array{limit: int|null, extra_documents: int, used: int, remaining: int|null, near_limit: bool, packs_available: bool, resets_at: string, sandbox_usage?: bool}
 * @phpstan-type Access array{status: string, plan_name: string|null, trial_ends_at: string|null, features: array<string, bool>, document_usage: DocumentUsage|null}
 */
final class SubscriptionAccess
{
    private const int DOCUMENT_WARNING_PERCENT = 90;

    public function allows(int $workspaceId, SubscriptionFeature $feature): bool
    {
        return $this->status($workspaceId, withUsage: false)['features'][$feature->value];
    }

    public function require(int $workspaceId, SubscriptionFeature $feature): void
    {
        if (! $this->allows($workspaceId, $feature)) {
            throw new SubscriptionRequired($feature);
        }
    }

    /** @return Access */
    public function status(int $workspaceId, bool $withUsage = true): array
    {
        $subscription = WorkspaceSubscription::query()->with('plan')->where('workspace_id', $workspaceId)->first();
        $access = $this->entitlements($workspaceId, $subscription);
        if ($withUsage && $subscription !== null && $access['status'] === 'active') {
            $now = CarbonImmutable::now('Africa/Luanda');
            $access['document_usage'] = $this->documentUsage($subscription, $now);
        }

        return $access;
    }

    /** Called under the workspace checkout lock so a second purchase cannot race payment fulfilment. */
    public function lockForDocumentPack(int $workspaceId): WorkspaceSubscription
    {
        $subscription = WorkspaceSubscription::query()->with('plan')
            ->where('workspace_id', $workspaceId)->lockForUpdate()->first();
        $access = $this->entitlements($workspaceId, $subscription);
        $now = CarbonImmutable::now('Africa/Luanda');

        if ($subscription === null || $access['status'] !== 'active'
            || ! $access['features'][SubscriptionFeature::Invoicing->value]
            || ($this->documentUsage($subscription, $now, includeUnlimited: false)['remaining'] ?? null) !== 0) {
            throw new DomainException('Só pode comprar documentos extra quando atingir o limite mensal de um plano activo.');
        }

        return $subscription;
    }

    /**
     * Called inside the issuance transaction after resolving the series. All series
     * in a workspace share one subscription lock and the exact time stored on issue.
     * Snapshot the threshold here. A later recount could miss it after another sale.
     *
     * @return array{CarbonImmutable, MonthlyDocumentLimitReached|null}
     */
    public function authorizeIssuance(FiscalDocument $document): array
    {
        $production = $document->environment === AgtEnvironment::Production->value;
        $subscription = WorkspaceSubscription::query()->with('plan')
            ->where('workspace_id', $document->workspace_id)
            ->when($production, fn ($query) => $query->lockForUpdate())->first();
        $issuedAt = CarbonImmutable::now('Africa/Luanda');
        $features = $this->entitlements($document->workspace_id, $subscription)['features'];
        if (! $features[SubscriptionFeature::Invoicing->value]) {
            throw new SubscriptionRequired(SubscriptionFeature::Invoicing);
        }
        if ($document->document_type === FiscalDocumentType::SalesTicket && ! $features[SubscriptionFeature::Pos->value]) {
            throw new SubscriptionRequired(SubscriptionFeature::Pos);
        }

        if (! $production || $subscription?->status !== WorkspaceSubscriptionStatus::Active) {
            return [$issuedAt, null];
        }

        $usage = $this->documentUsage($subscription, $issuedAt, includeUnlimited: false, forIssuance: true);
        if ($usage === null || $usage['limit'] === null) {
            return [$issuedAt, null];
        }

        $reason = $this->issuanceLimitReason($document->environment, $usage);
        if ($reason !== null) {
            throw FiscalFinalizationBlocked::because($reason);
        }

        $limit = $usage['limit'];
        $used = $usage['used'] + 1;
        $threshold = match ($used) {
            $limit => 100,
            $this->warningCount($limit) => self::DOCUMENT_WARNING_PERCENT,
            default => null,
        };

        return [$issuedAt, $threshold === null ? null : new MonthlyDocumentLimitReached(
            workspace: $document->workspace_id,
            companyName: $document->workspace->name,
            threshold: $threshold,
            used: $used,
            limit: $limit,
            resetsAt: $issuedAt->startOfMonth()->addMonth(),
        )];
    }

    private function warningCount(int $limit): int
    {
        return (int) ceil($limit * self::DOCUMENT_WARNING_PERCENT / 100);
    }

    /** @param  DocumentUsage|null  $usage */
    public function issuanceLimitReason(string $environment, ?array $usage): ?string
    {
        if ($environment !== AgtEnvironment::Production->value || ($usage['remaining'] ?? null) !== 0) {
            return null;
        }

        $reset = CarbonImmutable::parse($usage['resets_at'])->format('d/m/Y');

        $options = $usage['packs_available'] ? 'comprar documentos extra em Assinatura ou ' : '';

        return "Atingiu o limite mensal de emissão em produção ({$usage['limit']}). Pode {$options}voltar a emitir em {$reset}.";
    }

    /** @return DocumentUsage|null */
    private function documentUsage(WorkspaceSubscription $subscription, CarbonImmutable $now, bool $includeUnlimited = true, bool $forIssuance = false): ?array
    {
        $charges = $subscription->charges()
            ->where('workspace_id', $subscription->workspace_id)
            ->where('status', SubscriptionChargeStatus::Paid)
            ->where('period_starts_at', '<=', $now)
            ->where('period_ends_at', '>', $now)
            ->latest('id')
            ->get(['subscription_plan_id', 'period_starts_at', 'monthly_document_limit', 'extra_documents', 'documents_already_issued']);

        $period = $charges->first(fn (SubscriptionCharge $charge): bool => $charge->extra_documents === null
            && $charge->subscription_plan_id === $subscription->subscription_plan_id
            && $charge->period_starts_at >= $subscription->current_period_started_at);

        // A paid period with a null limit is unlimited. Only direct grants have no plan charge.
        $limit = $period === null ? $subscription->plan->monthlyDocumentLimit() : $period->monthly_document_limit;
        if ($limit === null && ! $includeUnlimited) {
            return null;
        }

        $used = $this->issuedThisMonth($subscription->workspace_id, $now, AgtEnvironment::Production);
        $sandboxUsage = false;
        $extra = 0;
        if ($limit !== null) {
            $packs = $charges->whereNotNull('extra_documents');
            $extra = (int) $packs->sum('extra_documents');
            if (! $forIssuance && app()->environment('staging') && app(WiPayConfiguration::class)->isAvailable()
                && config('agt.environments.production.enabled') === false) {
                $consumed = Cache::get('wipay:staging:used-extras:'.$subscription->workspace_id.':'.$now->format('Y-m'));
                if (is_int($consumed) && $consumed >= 0) {
                    $used = max($used, $limit + min($extra, $consumed));
                    $sandboxUsage = true;
                }
            }
            // A downgrade can leave a company over its new cap. Each pack must still unlock its full quantity.
            $unlocked = $packs->max(fn (SubscriptionCharge $pack): int => (int) $pack->documents_already_issued + (int) $pack->extra_documents);
            $limit = max($limit + $extra, (int) $unlocked);
        }

        $usage = [
            'limit' => $limit,
            'extra_documents' => $extra,
            'used' => $used,
            'remaining' => $limit === null ? null : max(0, $limit - $used),
            'packs_available' => $limit !== null && $used >= $limit && DocumentPack::available()->exists(),
            'near_limit' => $limit !== null && $used < $limit && $used >= $this->warningCount($limit),
            'resets_at' => $now->startOfMonth()->addMonth()->toIso8601String(),
        ];

        if ($sandboxUsage) {
            $usage['sandbox_usage'] = true;
        }

        return $usage;
    }

    public function issuedThisMonth(int $workspaceId, CarbonImmutable $now, AgtEnvironment $environment): int
    {
        $start = $now->startOfMonth();

        return FiscalDocument::query()->where('workspace_id', $workspaceId)
            ->where('environment', $environment->value)
            ->where('issued_at', '>=', $start)->where('issued_at', '<', $start->addMonth())
            ->count();
    }

    /** @return Access */
    private function entitlements(int $workspaceId, ?WorkspaceSubscription $subscription): array
    {
        $features = array_fill_keys(array_column(SubscriptionFeature::cases(), 'value'), false);
        $result = ['status' => 'expired', 'plan_name' => null, 'trial_ends_at' => null, 'features' => $features, 'document_usage' => null];
        if ($subscription !== null && $subscription->status !== WorkspaceSubscriptionStatus::Pending) {
            $result['plan_name'] = $subscription->plan->name;
            if ($subscription->status !== WorkspaceSubscriptionStatus::Active
                || $subscription->current_period_started_at === null
                || $subscription->current_period_started_at->isFuture()
                || $subscription->current_period_ends_at === null
                || ! $subscription->current_period_ends_at->isFuture()) {
                return $result;
            }

            $result['status'] = 'active';
            $limits = $subscription->plan->limits ?? [];
            foreach (SubscriptionFeature::cases() as $feature) {
                // Preserve already-sold legacy plans until their paid period expires.
                $result['features'][$feature->value] = ! array_key_exists('entitlement_version', $limits)
                    || (($limits['entitlement_version'] === 1) && ($limits[$feature->key()] ?? false) === true);
            }

            return $result;
        }

        $workspace = Workspace::find($workspaceId);
        if ($workspace === null) {
            return $result;
        }
        $trialEndsAt = $workspace->created_at?->copy()->addDays((int) config('subscriptions.trial_days', 14));
        $result['trial_ends_at'] = $trialEndsAt?->toIso8601String();
        if ($workspace->created_at !== null && ! $workspace->created_at->isFuture() && $trialEndsAt?->isFuture()) {
            $result['status'] = 'trial';
            $result['features'] = array_fill_keys(array_keys($features), true);
        }

        return $result;
    }
}
