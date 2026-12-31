<?php

namespace App\Billing;

use App\Models\Establishment;
use App\Models\SubscriptionCharge;
use App\Models\WorkspaceSubscription;
use App\SubscriptionInterval;
use App\WorkspaceSubscriptionStatus;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Validation\ValidationException;

final readonly class EstablishmentProration
{
    private const int REVIEW_SECONDS = 900;

    public function __construct(private EstablishmentBilling $billing, private Encrypter $encrypter) {}

    /** @return array<string, mixed> */
    public function offer(Establishment $site, ?string $review = null): array
    {
        $now = CarbonImmutable::now('Africa/Luanda')->startOfSecond();
        $at = $review === null ? $now : CarbonImmutable::createFromTimestamp((int) explode('.', $review, 2)[0], 'Africa/Luanda');
        if ($at->isFuture() || $now->getTimestamp() - $at->getTimestamp() >= self::REVIEW_SECONDS) {
            throw new DomainException('A proposta expirou. Actualize a página para rever o valor proporcional.');
        }
        $subscription = $this->billing->subscription($site->workspace_id, $now);
        if ($subscription === null || $site->is_active || $site->is_head_office || $subscription->plan->currency_code !== 'AOA') {
            throw new DomainException('Escolha um estabelecimento inactivo e uma assinatura em vigor.');
        }
        if ($site->hasPendingSeriesRequest()) {
            throw new DomainException('Aguarde a conclusão do pedido de série deste estabelecimento.');
        }
        $periods = $this->billing->periods($subscription, $at);
        $next = $this->billing->activeCount($site->workspace_id) + 1;
        $amount = 0;
        $breakdown = [];
        foreach ($periods as $period) {
            if ($period['places'] >= $next) {
                continue;
            }

            $cost = $this->portion($subscription->plan->interval, $period['unit'], $period['from'], $period['until'], $at);
            $amount += $cost;
            $breakdown[] = [
                'starts_at' => max($at, $period['from'])->toIso8601String(), 'ends_at' => $period['until']->toIso8601String(),
                'amount_minor' => $cost, 'unit_amount_minor' => $period['unit'],
            ];
        }
        if ($breakdown === []) {
            throw new DomainException('Já existe um lugar disponível. Active o estabelecimento sem pagamento na lista de estabelecimentos.');
        }
        if ($amount < SubscriptionCouponPricer::MINIMUM_CHARGE_MINOR || $amount > (int) config('billing.wipay.maximum_amount_minor')) {
            throw new DomainException('O valor proporcional está fora dos limites da WiPay. Reveja a assinatura antes de pagar.');
        }

        $current = $periods[0];
        $offer = [
            'establishment_public_id' => $site->public_id, 'code' => $site->code, 'name' => $site->name,
            'plan' => $subscription->plan->name, 'interval' => $subscription->plan->interval->label(),
            'establishment_count' => $next, 'amount_minor' => $amount,
            'monthly_document_limit' => $current['limit'] === null ? null
                : $current['limit'] + ($current['places'] < $next ? $current['unit_limit'] : 0),
            'renewal_amount_minor' => $subscription->plan->amount_minor * $next,
            'renewal_unit_amount_minor' => $subscription->plan->amount_minor,
            'unit_amount_minor' => $current['unit'], 'starts_at' => $at->toIso8601String(),
            'expires_at' => min($at->addSeconds(self::REVIEW_SECONDS), $periods[0]['until'])->toIso8601String(),
            'ends_at' => $subscription->current_period_ends_at?->toIso8601String(),
            'breakdown' => $breakdown,
        ];
        $revision = $at->timestamp.'.'.hash_hmac('sha256', json_encode([
            'establishment', $site->workspace_id, $site->legal_entity_id, $site->updated_at?->timestamp,
            $subscription->public_id, $subscription->subscription_plan_id, $periods, $offer,
        ], JSON_THROW_ON_ERROR), $this->encrypter->getKey());
        if ($review !== null && ($now >= $periods[0]['until'] || ! hash_equals($revision, $review))) {
            throw new DomainException('A assinatura ou o estabelecimento mudou. Actualize a página e reveja o valor.');
        }

        return [...$offer, 'revision' => $revision];
    }

    /**
     * Called with the workspace locked. The client never supplies the amount or the covered period.
     *
     * @return array<string, mixed>
     */
    public function charge(int $workspaceId, string $publicId, string $revision): array
    {
        $site = Establishment::query()->where('workspace_id', $workspaceId)->where('public_id', $publicId)->lockForUpdate()->firstOrFail();
        try {
            $offer = $this->offer($site, $revision);
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['establishment_revision' => $exception->getMessage()]);
        }

        $subscription = $this->billing->subscription($workspaceId, CarbonImmutable::now('Africa/Luanda'));
        if ($subscription === null) {
            throw new DomainException('A assinatura terminou. Renove antes de activar outro estabelecimento.');
        }

        return [
            'subscription_plan_id' => $subscription->subscription_plan_id,
            'workspace_subscription_id' => $subscription->id,
            'amount_minor' => $offer['amount_minor'], 'establishment_count' => $offer['establishment_count'],
            'unit_amount_minor' => $offer['unit_amount_minor'], 'establishment_public_id' => $publicId,
            'period_starts_at' => CarbonImmutable::parse($offer['starts_at']),
            'period_ends_at' => CarbonImmutable::parse($offer['ends_at']),
            'establishment_proration' => [
                'legal_entity_id' => $site->legal_entity_id, 'code' => $site->code, 'name' => $site->name,
                'breakdown' => $offer['breakdown'],
                'revision' => $revision, 'period_start' => $subscription->current_period_started_at?->timestamp,
            ],
        ];
    }

    /** Never activate a replacement site or roll a late payment into a new period. */
    public function activate(?WorkspaceSubscription $subscription, SubscriptionCharge $charge): bool
    {
        if ($subscription === null || $subscription->id !== $charge->workspace_subscription_id
            || $subscription->subscription_plan_id !== $charge->subscription_plan_id
            || $subscription->status !== WorkspaceSubscriptionStatus::Active
            || $subscription->current_period_started_at?->timestamp !== ($charge->establishment_proration['period_start'] ?? null)
            || $subscription->current_period_ends_at?->timestamp !== $charge->period_ends_at->timestamp
            || ! $charge->period_ends_at->isFuture()
            || $charge->establishment_count !== $this->billing->activeCount($charge->workspace_id) + 1) {
            return false;
        }
        $site = Establishment::query()->where('workspace_id', $charge->workspace_id)
            ->where('public_id', $charge->establishment_public_id)->lockForUpdate()->first();
        if ($site === null || $site->is_active || $site->is_head_office || $site->hasPendingSeriesRequest()
            || $site->legal_entity_id !== ($charge->establishment_proration['legal_entity_id'] ?? null)
            || $site->name !== ($charge->establishment_proration['name'] ?? null)
            || $site->code !== ($charge->establishment_proration['code'] ?? null)) {
            return false;
        }
        $site->forceFill(['is_active' => true])->save();

        return true;
    }

    /** Price actual elapsed calendar intervals in integer cêntimos. Free-day grants can span several intervals. */
    private function portion(SubscriptionInterval $interval, int $unit, CarbonImmutable $from, CarbonImmutable $until, CarbonImmutable $at): int
    {
        if ($unit < 1 || $unit > intdiv(PHP_INT_MAX, 32_000_000)) {
            throw new DomainException('O preço deste período não permite a activação de outro estabelecimento.');
        }
        $amount = 0;
        for ($start = $from; $start < $until; $start = $end) {
            $end = $interval->advance($start);
            $duration = $end->getTimestamp() - $start->getTimestamp();
            $remaining = min($until, $end)->getTimestamp() - max($at, $start)->getTimestamp();
            if ($remaining > 0) {
                $amount += intdiv($unit * $remaining + intdiv($duration, 2), $duration);
            }
        }

        return $amount;
    }
}
