<?php

namespace App\Billing\WiPay;

use App\Models\Payment;
use App\Models\SubscriptionCharge;
use App\Models\User;
use App\PaymentEnvironment;
use App\PaymentStatus;
use App\SubscriptionChargeStatus;
use App\SubscriptionInterval;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

final class WiPayReconciliationQueue
{
    /** @return Builder<Payment> */
    public function pending(WiPayConfiguration $merchant): Builder
    {
        return $this->payments()
            ->where('client_fingerprint', $merchant->fingerprint())
            ->whereIn('status', [PaymentStatus::Pending, PaymentStatus::Review])
            ->where(fn (Builder $query) => $query->whereNull('failure_code')->orWhere('failure_code', 'callback_missing'))
            ->whereNotNull('request_started_at')->whereNotNull('checkout_url')
            ->whereNull('finalized_at')->whereNull('fulfilled_at')->whereNull('paid_at')
            ->where(fn (Builder $query) => $query->whereNull('provider_payment_id')->orWhereNull('provider_checkout_id'))
            ->where(fn (Builder $query) => $query->whereNotNull('provider_payment_id')->orWhereNotNull('provider_checkout_id'))
            ->whereHas('events', fn (Builder $event) => $event->where('event_type', 'checkout-created'))
            ->whereDoesntHave('events', fn (Builder $event) => $event->where('event_type', 'like', 'callback-%'))
            ->whereDoesntHave('reconciliation')
            ->whereHasMorph('payable', [SubscriptionCharge::class], fn (Builder $charge) => $charge
                ->whereNotNull('active_checkout_key')->whereNull('paid_at')->whereNull('failed_at')
                ->where(fn (Builder $query): Builder => $query->whereNull('establishment_public_id')->orWhere('period_ends_at', '>', now()))
                ->whereIn('status', [SubscriptionChargeStatus::Pending, SubscriptionChargeStatus::Review])
                ->whereColumn('subscription_charges.workspace_id', 'payments.workspace_id')
                ->whereColumn('subscription_charges.amount_minor', 'payments.amount_minor')
                ->whereColumn('subscription_charges.currency_code', 'payments.currency_code'));
    }

    /** @return array{counts:array<string,int>,payments:LengthAwarePaginator<int,array<string,mixed>>} */
    public function overview(WiPayConfiguration $merchant, string $view, string $search): array
    {
        $pending = $this->pending($merchant);
        $history = $this->payments()->whereHas('reconciliation');
        $conflicts = $this->payments()->where(function (Builder $query): void {
            $query->where(fn (Builder $manual): Builder => $manual->whereHas('reconciliation')->where('failure_code', 'callback_conflict'))
                ->orWhere('failure_code', 'establishment_review')
                ->orWhere(fn (Builder $expired): Builder => $expired->whereIn('status', [PaymentStatus::Pending, PaymentStatus::Review])
                    ->whereHasMorph('payable', [SubscriptionCharge::class], fn (Builder $charge): Builder => $charge
                        ->whereNotNull('establishment_public_id')->where('period_ends_at', '<=', now())));
        });
        $counts = ['pending' => $pending->count(), 'history' => $history->count(), 'conflicts' => $conflicts->count()];
        $query = match ($view) {
            'history' => $history,
            'conflicts' => $conflicts,
            default => $pending,
        };

        if ($search !== '') {
            $query->where(fn (Builder $matches) => $matches
                ->where('public_id', strtolower($search))
                ->orWhereHas('workspace', fn (Builder $workspace) => $workspace->whereSearchLike('name', '%'.$search.'%')));
        }

        $payments = $query->with(['workspace:id,name', 'payable.plan', 'reconciliation'])
            ->orderByDesc($view === 'pending' ? 'request_started_at' : 'finalized_at')->orderByDesc('id')
            ->paginate(20)->appends(['view' => $view, 'search' => $search]);
        $reviewers = User::query()->whereKey($payments->getCollection()
            ->map(fn (Payment $payment) => $payment->reconciliation?->safe_context['reviewer_id'] ?? null)
            ->filter()->unique()->values()->all())->pluck('name', 'id');

        return [
            'counts' => $counts,
            'payments' => $payments->through(fn (Payment $payment): array => $this->present(
                $payment, $reviewers->get($payment->reconciliation?->safe_context['reviewer_id'] ?? 0),
            )),
        ];
    }

    /** @return Builder<Payment> */
    private function payments(): Builder
    {
        return Payment::query()->where('provider', 'wipay')->where('environment', PaymentEnvironment::Production)
            ->where('currency_code', 'AOA')->where('amount_minor', '>', 0)
            ->where('payable_type', (new SubscriptionCharge)->getMorphClass());
    }

    /** @return array<string,mixed> */
    private function present(Payment $payment, ?string $reviewer): array
    {
        $charge = $payment->payable;
        $event = $payment->reconciliation;
        $description = $charge instanceof SubscriptionCharge ? $charge->description() : 'Cobrança indisponível';
        if ($charge instanceof SubscriptionCharge && $charge->extra_documents === null && $charge->establishment_public_id === null) {
            foreach (SubscriptionInterval::ordered() as $interval) {
                if ($interval->advance($charge->period_starts_at)->equalTo($charge->period_ends_at)) {
                    $description .= ' · '.$interval->label();
                    break;
                }
            }
        }

        return [
            'reference' => $payment->public_id,
            'company' => $payment->workspace->name,
            'description' => $description,
            'isPack' => $charge instanceof SubscriptionCharge && $charge->extra_documents !== null,
            'isEstablishment' => $charge instanceof SubscriptionCharge && $charge->establishment_public_id !== null,
            'needsReview' => $payment->failure_code === 'establishment_review',
            'amountMinor' => $payment->amount_minor,
            'requestedAt' => $payment->request_started_at?->setTimezone('Africa/Luanda')->toIso8601String(),
            'phoneEnding' => $event === null ? substr($payment->customer_identifier, -4) : null,
            'reconciliation' => $event === null ? null : [
                'order' => $event->ekwanza_order,
                'transactionId' => $event->reconciled_transaction_id,
                'reviewer' => $reviewer,
                'reviewedAt' => $event->occurred_at->toIso8601String(),
                'processedAt' => $payment->paid_at?->toIso8601String(),
                'confirmed' => $payment->provider_payment_id !== null,
                'conflict' => $payment->failure_code === 'callback_conflict',
            ],
        ];
    }
}
