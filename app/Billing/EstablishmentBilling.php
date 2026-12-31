<?php

namespace App\Billing;

use App\Models\Establishment;
use App\Models\SubscriptionCharge;
use App\Models\Workspace;
use App\Models\WorkspaceSubscription;
use App\SubscriptionChargeStatus;
use App\WorkspaceSubscriptionStatus;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * An extra place must be covered through every prepaid period. Standing one down
 * frees its place until renewal without cancelling, extending or refunding a term.
 *
 * @phpstan-type Period array{from:CarbonImmutable, until:CarbonImmutable, places:int, unit:int, limit:?int, unit_limit:?int, id:?int}
 * @phpstan-type Coverage array{active:int, covered:int, can_activate:bool, can_purchase:bool, pending:bool, ends_at:?string}
 */
final class EstablishmentBilling
{
    /** Use the checkout lock before taking the entity or establishment lock. */
    public static function lock(int $workspaceId): void
    {
        Workspace::query()->whereKey($workspaceId)->lockForUpdate()->firstOrFail();
    }

    /** @return Coverage */
    public function overview(int $workspaceId): array
    {
        $now = CarbonImmutable::now('Africa/Luanda');
        $subscription = $this->subscription($workspaceId, $now);
        $active = $this->activeCount($workspaceId);
        $covered = $subscription === null ? 1 : min(array_column($this->periods($subscription, $now), 'places'));
        $pending = $this->pending($workspaceId) !== null;

        return [
            'active' => $active, 'covered' => $covered, 'pending' => $pending,
            'can_activate' => ! $pending && $active < $covered,
            'can_purchase' => $subscription !== null && ! $pending && $active >= $covered,
            'ends_at' => $subscription?->current_period_ends_at?->toIso8601String(),
        ];
    }

    public function activeCount(int $workspaceId): int
    {
        return Establishment::query()->where('workspace_id', $workspaceId)->where('is_active', true)->count();
    }

    public function guard(Establishment $site, bool $remove = false): void
    {
        $wasActive = $site->exists && $site->getOriginal('is_active');
        $willActivate = ! $remove && $site->is_active;
        $pending = $this->pending($site->workspace_id);
        if ($pending !== null && (($pending->establishment_public_id !== null && $pending->establishment_public_id === $site->public_id)
            || $wasActive !== $willActivate)) {
            if (! $wasActive && $willActivate && $site->is_head_office && $this->activeCount($site->workspace_id) === 0) {
                return;
            }
            throw ValidationException::withMessages([
                'is_active' => 'Aguarde a confirmação do pagamento em Assinatura antes de alterar os estabelecimentos abrangidos.',
            ]);
        }
        if ($wasActive || ! $willActivate) {
            return;
        }

        $coverage = $this->overview($site->workspace_id);
        if (! $coverage['can_activate']) {
            throw ValidationException::withMessages([
                'is_active' => $coverage['can_purchase']
                    ? 'Guarde o estabelecimento inactivo. Um administrador pode rever e pagar o valor proporcional para o activar.'
                    : 'Guarde este local inactivo. Para activar mais do que um estabelecimento, escolha um plano em Plano e cobrança.',
            ]);
        }
    }

    private function pending(int $workspaceId): ?SubscriptionCharge
    {
        return SubscriptionCharge::query()->where('workspace_id', $workspaceId)
            ->where('active_checkout_key', (string) $workspaceId)->whereNull('extra_documents')
            ->where(fn (Builder $query): Builder => $query->whereNull('establishment_public_id')->orWhere('period_ends_at', '>', now()))->first();
    }

    /** Under the workspace lock, let the next checkout proceed without losing late payment evidence. */
    public static function releaseExpired(int $workspaceId): void
    {
        SubscriptionCharge::query()->where('workspace_id', $workspaceId)
            ->where('active_checkout_key', (string) $workspaceId)->whereNotNull('establishment_public_id')
            ->where('period_ends_at', '<=', now())->whereNull('paid_at')
            ->update(['status' => SubscriptionChargeStatus::Review, 'active_checkout_key' => null, 'failure_code' => 'establishment_expired']);
    }

    public function subscription(int $workspaceId, CarbonImmutable $now): ?WorkspaceSubscription
    {
        return WorkspaceSubscription::query()->with('plan')->where('workspace_id', $workspaceId)
            ->where('status', WorkspaceSubscriptionStatus::Active)
            ->where('current_period_started_at', '<=', $now)->where('current_period_ends_at', '>', $now)->first();
    }

    /**
     * @param  Collection<int, SubscriptionCharge>  $charges
     */
    public static function seats(?SubscriptionCharge $base, Collection $charges, CarbonImmutable $until): int
    {
        $purchased = $charges->filter(fn (SubscriptionCharge $charge): bool => $charge->establishment_public_id !== null
            && $charge->period_ends_at >= $until)->max('establishment_count');

        return max(1, (int) $base?->establishment_count, (int) $purchased);
    }

    /**
     * Grandfathered sites keep the company's original allowance. Only newly
     * purchased places multiply it, starting in their respective paid periods.
     *
     * @param  Collection<int, SubscriptionCharge>  $charges
     */
    public static function allowance(?SubscriptionCharge $base, WorkspaceSubscription $subscription, Collection $charges, CarbonImmutable $until): ?int
    {
        $limit = $base === null ? $subscription->plan->monthlyDocumentLimit() : $base->monthly_document_limit;
        $seats = self::seats($base, $charges, $until);
        if ($base === null) {
            // A direct grant has no historical charge. Each paid addition earns just one more allowance.
            $seats = 1 + $charges->filter(fn (SubscriptionCharge $charge): bool => $charge->establishment_public_id !== null
                && $charge->period_ends_at >= $until)->unique('establishment_count')->count();
        } elseif ($base->unit_amount_minor === null) {
            $seats -= max(0, (int) $base->establishment_count - 1);
        }

        return $limit === null ? null : $limit * $seats;
    }

    /** @return non-empty-list<Period> */
    public function periods(WorkspaceSubscription $subscription, CarbonImmutable $now): array
    {
        $end = $subscription->current_period_ends_at;
        $begin = $subscription->current_period_started_at;
        if ($begin === null || $end === null || $now < $begin || $now >= $end) {
            throw new DomainException('A assinatura já não cobre este período.');
        }

        $charges = $subscription->charges()->with('couponRedemption')
            ->where('workspace_id', $subscription->workspace_id)
            ->where('subscription_plan_id', $subscription->subscription_plan_id)
            ->where('status', SubscriptionChargeStatus::Paid)->whereNull('extra_documents')
            ->where('period_starts_at', '>=', $begin)->where('period_ends_at', '<=', $end)
            ->where('period_ends_at', '>', $now)->orderBy('period_starts_at')->orderBy('id')->get();

        $periods = [];
        $cursor = $begin;
        foreach ($charges->whereNull('establishment_public_id') as $charge) {
            if ($charge->period_starts_at > max($cursor, $now)) {
                $periods[] = $this->period($subscription, null, $charges, $cursor, $charge->period_starts_at);
            }
            if ($charge->period_starts_at < $cursor || $charge->period_starts_at >= $charge->period_ends_at) {
                throw new DomainException('Há períodos sobrepostos na assinatura. Contacte o apoio antes de activar outro estabelecimento.');
            }
            $cursor = $charge->period_ends_at;
            $periods[] = $this->period($subscription, $charge, $charges, $charge->period_starts_at, $cursor);
        }
        if ($cursor < $end) {
            $periods[] = $this->period($subscription, null, $charges, $cursor, $end);
        }
        if ($periods === []) {
            throw new DomainException('Não foi possível determinar o período activo. Contacte o apoio.');
        }

        return $periods;
    }

    /**
     * @param  Collection<int, SubscriptionCharge>  $charges
     * @return Period
     */
    private function period(WorkspaceSubscription $subscription, ?SubscriptionCharge $charge, Collection $charges, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $unit = $charge->unit_amount_minor ?? $charge->couponRedemption->list_amount_minor
            ?? $charge->amount_minor ?? $subscription->plan->amount_minor;

        return [
            'from' => $from, 'until' => $until,
            'places' => self::seats($charge, $charges, $until),
            'unit' => $unit, 'limit' => self::allowance($charge, $subscription, $charges, $until),
            'unit_limit' => $charge === null ? $subscription->plan->monthlyDocumentLimit() : $charge->monthly_document_limit,
            'id' => $charge?->id,
        ];
    }
}
