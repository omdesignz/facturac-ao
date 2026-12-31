<?php

namespace App\Actions;

use App\Billing\Data\SubscriptionPrice;
use App\Billing\EstablishmentBilling;
use App\Billing\EstablishmentProration;
use App\Billing\SubscriptionAccess;
use App\Billing\SubscriptionCouponPricer;
use App\Billing\WiPay\WiPayConfiguration;
use App\BillingPaymentEventType;
use App\EmisPaymentReferenceStatus;
use App\Exceptions\BillingActionRefused;
use App\Models\DocumentPack;
use App\Models\Payment;
use App\Models\SubscriptionCharge;
use App\Models\SubscriptionCoupon;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\WiPaySetting;
use App\Models\Workspace;
use App\Pay4AllEnvironment;
use App\PaymentEnvironment;
use App\PaymentStatus;
use App\SubscriptionChargeStatus;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class StartWiPaySubscriptionCheckout
{
    public function __construct(
        private WiPayConfiguration $configuration,
        private CreateHostedPayment $createPayment,
        private SubscriptionCouponPricer $couponPricer,
        private SubscriptionAccess $access,
        private EstablishmentProration $proration,
    ) {}

    /**
     * @param  string|null  $couponCode  A discount code the customer typed; the charge is created at the discounted amount.
     *
     * @throws BillingActionRefused when the discount code does not apply.
     */
    public function execute(Workspace $workspace, SubscriptionPlan $plan, User $actor, string $customer, ?string $couponCode = null,
        ?string $revision = null, ?int $reviewedAmount = null): Payment
    {
        $couponCode = $couponCode === null || trim($couponCode) === '' ? null : SubscriptionCoupon::normaliseCode($couponCode);

        return $this->start($workspace, $actor, $customer, $plan, $couponCode, revision: $revision, reviewedAmount: $reviewedAmount);
    }

    public function activateEstablishment(Workspace $workspace, User $actor, string $customer, string $site, string $revision): Payment
    {
        return $this->start($workspace, $actor, $customer, site: $site, revision: $revision);
    }

    public function buyDocuments(Workspace $workspace, User $actor, string $customer, string $packPublicId, int $packRevision): Payment
    {
        return $this->start($workspace, $actor, $customer, packPublicId: $packPublicId, packRevision: $packRevision);
    }

    private function start(
        Workspace $workspace,
        User $actor,
        string $customer,
        ?SubscriptionPlan $plan = null,
        ?string $couponCode = null,
        ?string $packPublicId = null,
        ?int $packRevision = null,
        ?string $site = null,
        ?string $revision = null,
        ?int $reviewedAmount = null,
    ): Payment {
        $this->configuration->assertAvailable();

        if (! $actor->can('update', $workspace)
            || ($plan !== null && (! $plan->is_active || $plan->currency_code !== 'AOA'
                || $plan->amount_minor <= 0 || $plan->amount_minor > (int) config('billing.wipay.maximum_amount_minor')))
            || preg_match('/\A9\d{8}\z/', $customer) !== 1) {
            throw new DomainException('Não é possível iniciar este pagamento. Verifique o plano e o telemóvel.');
        }

        if ($this->configuration->environment === PaymentEnvironment::Sandbox && app()->isProduction()) {
            throw new DomainException('Os pagamentos de teste não podem activar assinaturas em produção.');
        }

        $payment = DB::transaction(function () use ($workspace, $plan, $actor, $customer, $couponCode, $packPublicId, $packRevision, $site, $revision, $reviewedAmount): Payment {
            WiPaySetting::assertCurrent($this->configuration);
            Workspace::query()->whereKey($workspace->id)->lockForUpdate()->firstOrFail();
            EstablishmentBilling::releaseExpired($workspace->id);
            $pack = null;
            if ($packPublicId !== null) {
                $pack = DocumentPack::available()->where('public_id', $packPublicId)
                    ->where('revision', $packRevision)->sharedLock()->first();
                if ($pack === null) {
                    throw new DomainException('A oferta de documentos mudou. Reveja os pacotes e o preço antes de pagar.');
                }
            }

            $existing = SubscriptionCharge::query()->with(['hostedPayment', 'paymentReference', 'couponRedemption.coupon'])
                ->where('workspace_id', $workspace->id)->where('active_checkout_key', (string) $workspace->id)
                ->lockForUpdate()->first();

            if ($existing !== null && $this->retireSimulatedCheckout($existing, $actor)) {
                $existing = null;
            }

            if ($existing !== null) {
                if ($existing->hostedPayment === null) {
                    throw new DomainException('Existe uma cobrança antiga por reconciliar. Contacte o apoio antes de iniciar outro pagamento.');
                }

                if ($existing->establishment_public_id !== $site
                    || ($site !== null && ($existing->period_ends_at->isPast() || ($existing->establishment_proration['revision'] ?? null) !== $revision))
                    || $existing->document_pack_id !== $pack?->id || $existing->extra_documents !== $pack?->quantity
                    || ($plan !== null && $existing->subscription_plan_id !== $plan->id)
                    || ($pack !== null && $existing->amount_minor !== $pack->amount_minor)) {
                    throw new DomainException('Conclua ou verifique o pagamento pendente antes de iniciar outra compra.');
                }

                if ($plan !== null) {
                    $price = new SubscriptionPrice($plan, $existing->establishment_count ?? 1);
                    $price->assertReviewed($revision, $reviewedAmount, $existing->amount_minor);
                }
                if ($couponCode !== null && $existing->couponRedemption?->coupon->code !== $couponCode) {
                    throw new DomainException('Conclua ou verifique o pagamento pendente antes de usar um código de desconto.');
                }

                return $existing->hostedPayment;
            }

            $startsAt = CarbonImmutable::now('Africa/Luanda');
            $quote = null;
            if ($site !== null) {
                $purchase = $this->proration->charge($workspace->id, $site, (string) $revision);
            } elseif ($pack !== null) {
                $subscription = $this->access->lockForDocumentPack($workspace->id);
                $purchase = [
                    'subscription_plan_id' => $subscription->subscription_plan_id,
                    'workspace_subscription_id' => $subscription->id,
                    'amount_minor' => $pack->amount_minor, 'document_pack_id' => $pack->id, 'extra_documents' => $pack->quantity,
                    'period_starts_at' => $startsAt, 'period_ends_at' => $startsAt->startOfMonth()->addMonth(),
                ];
            } else {
                $plan = SubscriptionPlan::query()->whereKey($plan?->id)->where('is_active', true)
                    ->where('currency_code', 'AOA')->where('amount_minor', '>', 0)->sharedLock()->firstOrFail();
                $price = SubscriptionPrice::forWorkspace($workspace, $plan);
                $quote = $couponCode === null ? null : $this->couponPricer->quote($workspace, $plan, $couponCode, lockForUpdate: true, price: $price);
                if ($quote?->isFree() === true) {
                    throw BillingActionRefused::because('Este código dá tempo grátis e não precisa de pagamento.');
                }
                $amount = $quote?->amountMinor() ?? $price->amountMinor;
                $price->assertReviewed($revision, $reviewedAmount, $amount);
                $purchase = [
                    'subscription_plan_id' => $plan->id, 'establishment_count' => $price->count,
                    'unit_amount_minor' => $plan->amount_minor, 'amount_minor' => $amount,
                    'monthly_document_limit' => $plan->monthlyDocumentLimit(),
                    'period_starts_at' => $startsAt, 'period_ends_at' => $plan->interval->advance($startsAt),
                ];
            }
            if ($purchase['amount_minor'] > (int) config('billing.wipay.maximum_amount_minor')) {
                throw new DomainException('O total ultrapassa o limite da WiPay. Escolha um período mais curto ou contacte o apoio.');
            }
            $charge = SubscriptionCharge::query()->create([
                ...$purchase,
                'workspace_id' => $workspace->id,
                'created_by_user_id' => $actor->id,
                'checkout_token' => (string) Str::ulid(),
                'active_checkout_key' => (string) $workspace->id,
                'currency_code' => 'AOA',
                'provider_fee_basis_points' => 0,
                'estimated_provider_fee_minor' => 0,
                'status' => SubscriptionChargeStatus::Creating,
                'due_at' => $startsAt->addMinutes(max(5, (int) config('billing.wipay.review_after_minutes'))),
            ]);

            if ($quote !== null) {
                $charge->couponRedemption()->create([
                    'subscription_coupon_id' => $quote->coupon->id,
                    'workspace_id' => $workspace->id,
                    'list_amount_minor' => $quote->listAmountMinor,
                    'discount_minor' => $quote->discountMinor,
                ]);
            }

            return $charge->hostedPayment()->create([
                'workspace_id' => $workspace->id,
                'provider' => 'wipay',
                'environment' => $this->configuration->environment,
                'client_fingerprint' => $this->configuration->fingerprint(),
                'amount_minor' => $charge->amount_minor,
                'currency_code' => $charge->currency_code,
                'customer_identifier' => $customer,
                'status' => PaymentStatus::Created,
            ]);
        }, 5);

        try {
            return $this->createPayment->execute(
                $payment,
                (string) (config('billing.wipay.callback_url') ?: route('webhooks.wipay')),
                route('billing.show'),
            );
        } finally {
            $currentStatus = $payment->fresh()?->status;
            $chargeStatus = match ($currentStatus) {
                PaymentStatus::Pending => SubscriptionChargeStatus::Pending,
                PaymentStatus::Review => SubscriptionChargeStatus::Review,
                default => null,
            };

            if ($chargeStatus !== null) {
                SubscriptionCharge::query()->whereKey($payment->payable_id)->where('workspace_id', $workspace->id)
                    ->whereIn('status', [SubscriptionChargeStatus::Creating, SubscriptionChargeStatus::Pending, SubscriptionChargeStatus::Review])
                    ->update(['status' => $chargeStatus]);
            }
        }
    }

    private function retireSimulatedCheckout(SubscriptionCharge $charge, User $actor): bool
    {
        $reference = $charge->paymentReference;

        if ($charge->hostedPayment !== null || $reference === null
            || $reference->workspace_id !== $charge->workspace_id
            || $reference->provider !== 'pay4all'
            || $reference->environment !== Pay4AllEnvironment::Simulation
            || $reference->status === EmisPaymentReferenceStatus::Paid
            || $charge->status === SubscriptionChargeStatus::Paid) {
            return false;
        }

        $reference->forceFill(['status' => EmisPaymentReferenceStatus::Cancelled])->save();
        $charge->forceFill(['active_checkout_key' => null, 'status' => SubscriptionChargeStatus::Cancelled])->save();
        $reference->events()->create([
            'workspace_id' => $charge->workspace_id,
            'actor_user_id' => $actor->id,
            'event_type' => BillingPaymentEventType::ReferenceCancelled,
            'payload_sha256' => hash('sha256', $reference->public_id.'|pay4all-retired'),
            'safe_context' => ['reason' => 'pay4all_retired'],
            'occurred_at' => now('Africa/Luanda'),
        ]);

        return true;
    }
}
