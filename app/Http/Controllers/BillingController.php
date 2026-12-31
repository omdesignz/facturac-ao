<?php

namespace App\Http\Controllers;

use App\Billing\Data\SubscriptionPrice;
use App\Billing\EstablishmentBilling;
use App\Billing\EstablishmentProration;
use App\Billing\WiPay\WiPayConfiguration;
use App\Models\DocumentPack;
use App\Models\EmisPaymentReference;
use App\Models\Payment;
use App\Models\SubscriptionCharge;
use App\Models\SubscriptionCoupon;
use App\Models\SubscriptionPackage;
use App\Models\SubscriptionPlan;
use App\Models\Workspace;
use App\Models\WorkspaceSubscription;
use App\PaymentEnvironment;
use App\PaymentStatus;
use App\SubscriptionCouponDiscountType;
use App\WorkspaceSubscriptionStatus;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class BillingController extends Controller
{
    /** @return list<array{code:string,days:int}> */
    private function assignedCoupons(Workspace $workspace): array
    {
        return array_values(SubscriptionCoupon::query()
            ->join('subscription_coupon_assignments as a', 'a.subscription_coupon_id', '=', 'subscription_coupons.id')
            ->join('legal_entities as e', 'e.id', '=', 'a.legal_entity_id')
            ->where('a.workspace_id', $workspace->id)->whereColumn('e.workspace_id', 'a.workspace_id')
            ->where('subscription_coupons.is_active', true)->where('discount_type', SubscriptionCouponDiscountType::AssignedDays)
            ->whereDoesntHave('redemptions', fn ($query) => $query->where('workspace_id', $workspace->id))
            ->select(['subscription_coupons.*', 'a.identity_hash', 'e.tax_identification_number'])
            ->withCount('heldRedemptions')->get()
            ->filter(fn (SubscriptionCoupon $coupon): bool => ! $coupon->hasExpired()
                && ($coupon->max_redemptions === null || $coupon->held_redemptions_count < $coupon->max_redemptions)
                && hash_equals($coupon->getAttribute('identity_hash'), hash('sha256', (string) $coupon->getAttribute('tax_identification_number'))))
            ->map(fn (SubscriptionCoupon $coupon): array => ['code' => $coupon->code, 'days' => $coupon->grantedFreeDays()])->all());
    }

    public function __invoke(Request $request, WiPayConfiguration $configuration, EstablishmentBilling $billing, EstablishmentProration $proration): Response
    {
        $workspace = $request->attributes->get('currentWorkspace');
        abort_unless($workspace instanceof Workspace, 404);
        Gate::authorize('view', $workspace);
        Inertia::encryptHistory();

        $subscription = WorkspaceSubscription::query()
            ->with('plan')
            ->where('workspace_id', $workspace->id)
            ->first();
        $charges = SubscriptionCharge::query()
            ->with(['plan', 'paymentReference', 'hostedPayment', 'couponRedemption.coupon'])
            ->where('workspace_id', $workspace->id)
            ->latest('id')
            ->limit(20)
            ->get();
        $hostedEnvironment = $configuration->environment;
        $gatewayAvailable = $configuration->isAvailable()
            && ($hostedEnvironment !== PaymentEnvironment::Sandbox || ! app()->isProduction());
        $activePayment = Payment::query()->where('workspace_id', $workspace->id)
            ->whereDoesntHaveMorph('payable', [SubscriptionCharge::class], fn (Builder $charge): Builder => $charge
                ->whereNotNull('establishment_public_id')
                ->where(fn (Builder $site): Builder => $site->whereNull('active_checkout_key')->orWhere('period_ends_at', '<=', now())))
            ->where(function ($query): void {
                $query->whereIn('status', [PaymentStatus::Created, PaymentStatus::Creating, PaymentStatus::Pending, PaymentStatus::Review]);
                $query->orWhere(fn ($settled) => $settled->whereIn('status', [PaymentStatus::Paid, PaymentStatus::Rejected])->whereNull('fulfilled_at'));
            })->latest('id')->first();

        $periodExpired = $subscription?->status === WorkspaceSubscriptionStatus::Active
            && ($subscription->current_period_ends_at === null || ! $subscription->current_period_ends_at->isFuture());

        $canManage = $request->user()?->can('update', $workspace) === true
            && ! $request->session()->has((string) config('impersonation.session.impersonator'));
        $siteBilling = $billing->overview($workspace->id);
        $count = max(1, $siteBilling['active']);
        $offer = null;
        $notice = null;
        if ($request->has('estabelecimento')) {
            abort_unless($canManage, 403);
            $id = $request->query('estabelecimento');
            abort_unless(is_string($id) && Str::isUlid($id), 404);
            $site = $workspace->establishments()->where('public_id', $id)->firstOrFail();
            if ($site->is_active) {
                $notice = 'O estabelecimento já está activo.';
            } elseif ($activePayment === null) {
                try {
                    $offer = $proration->offer($site);
                } catch (DomainException $exception) {
                    $notice = $exception->getMessage();
                }
            }
        }

        return Inertia::render('Billing/Show', [
            'siteBilling' => $siteBilling,
            'siteActivation' => $offer,
            'siteNotice' => $notice,
            'assignedCoupons' => $canManage && $count === 1 ? $this->assignedCoupons($workspace) : [],
            'plans' => SubscriptionPlan::query()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('amount_minor')
                ->get()
                ->map(fn (SubscriptionPlan $plan): array => $this->planProps($plan, $count)),
            'packages' => SubscriptionPackage::offered()
                ->map(fn (SubscriptionPackage $package): array => $this->packageProps($package, $count))
                ->values()
                ->all(),
            'subscription' => $subscription === null ? null : [
                'public_id' => $subscription->public_id,
                'status' => $periodExpired ? 'expired' : $subscription->status->value,
                'status_label' => $periodExpired ? 'Período expirado' : $subscription->status->label(),
                'period_started_at' => $subscription->current_period_started_at?->toIso8601String(),
                'period_ends_at' => $subscription->current_period_ends_at?->toIso8601String(),
                'cancel_at_period_end' => $subscription->cancel_at_period_end,
                'plan' => $this->planProps($subscription->plan, $count),
            ],
            'activePayment' => $activePayment === null ? null : $this->paymentProps($activePayment, $configuration, $gatewayAvailable),
            'documentPacks' => fn () => DocumentPack::available()->orderBy('quantity')->orderBy('amount_minor')
                ->get()->map(fn (DocumentPack $pack): array => $pack->offer()),
            'charges' => $charges->map(fn (SubscriptionCharge $charge): array => [
                'public_id' => $charge->public_id,
                'amount_minor' => $charge->amount_minor,
                'currency_code' => $charge->currency_code,
                'status' => $charge->status->value,
                'status_label' => $charge->displayStatus(),
                'created_at' => $charge->created_at?->toIso8601String(),
                'paid_at' => $charge->paid_at?->toIso8601String(),
                'plan_name' => $charge->description(),
                'establishment_count' => $charge->establishment_count,
                'unit_amount_minor' => $charge->unit_amount_minor,
                'is_establishment' => $charge->establishment_public_id !== null,
                'extra_documents' => $charge->extra_documents,
                'coupon' => $charge->couponRedemption === null ? null : [
                    'code' => $charge->couponRedemption->coupon->code,
                    'list_amount_minor' => $charge->couponRedemption->list_amount_minor,
                    'discount_minor' => $charge->couponRedemption->discount_minor,
                ],
                'payment' => $charge->hostedPayment === null ? null : $this->paymentProps($charge->hostedPayment, $configuration, $gatewayAvailable, $charge),
                'reference' => $charge->paymentReference === null
                    ? null
                    : $this->referenceProps($charge->paymentReference),
            ]),
            'gateway' => [
                'provider' => 'WiPay', 'method' => 'Pagamento online',
                'environment' => $hostedEnvironment->value ?? 'invalid',
                'environment_label' => $hostedEnvironment?->label() ?? 'Configuração inválida',
                'available' => $gatewayAvailable,
                'production_enabled' => $configuration->productionEnabled,
                'maximum_amount_minor' => (int) config('billing.wipay.maximum_amount_minor'),
            ],
            'canManage' => $canManage,
        ]);
    }

    /** @return array<string, mixed> */
    private function packageProps(SubscriptionPackage $package, int $count): array
    {
        return [
            'public_id' => $package->public_id,
            'name' => $package->name,
            'summary' => $package->summary,
            'features' => $package->featureList(),
            'monthly_document_limit' => isset($package->limits['monthly_document_limit']) ? $package->limits['monthly_document_limit'] * $count : null,
            'trial_days' => $package->trial_days,
            'is_featured' => $package->is_featured,
            'plans' => $package->plans->map(fn (SubscriptionPlan $plan): array => [
                ...$this->planProps($plan, $count),
                'months' => $plan->interval->months(),
                'period_label' => $plan->interval->periodLabel(),
                'monthly_equivalent_minor' => intdiv($plan->amount_minor * $count, $plan->interval->months()),
                'saving_percentage' => $package->savingPercentage($plan),
            ])->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function planProps(SubscriptionPlan $plan, int $count): array
    {
        $price = new SubscriptionPrice($plan, $count);

        return [
            'public_id' => $plan->public_id,
            'code' => $plan->code,
            'name' => $plan->name,
            'summary' => $plan->summary,
            'amount_minor' => $price->amountMinor,
            'unit_amount_minor' => $plan->amount_minor,
            'establishment_count' => $count,
            'price_revision' => $price->revision,
            'currency_code' => $plan->currency_code,
            'interval' => $plan->interval->value,
            'interval_label' => $plan->interval->label(),
            'trial_days' => $plan->trial_days,
            'features' => $plan->features ?? [],
            'monthly_document_limit' => $price->monthlyLimit,
            'limits' => array_replace($plan->limits ?? [], ['monthly_document_limit' => $price->monthlyLimit]),
        ];
    }

    /** @return array<string, mixed> */
    private function paymentProps(Payment $payment, WiPayConfiguration $configuration, bool $gatewayAvailable, ?SubscriptionCharge $charge = null): array
    {
        $charge ??= $payment->payable;
        $site = $charge instanceof SubscriptionCharge && $charge->workspace_id === $payment->workspace_id
            && $charge->establishment_public_id !== null ? $charge : null;

        return [
            'public_id' => $payment->public_id,
            'establishment_name' => $site?->establishment_proration['name'] ?? null,
            'extra_documents' => $charge instanceof SubscriptionCharge && $charge->workspace_id === $payment->workspace_id ? $charge->extra_documents : null,
            'provider_id' => $payment->finalized_at !== null ? $payment->provider_payment_id : null,
            'amount_minor' => $payment->amount_minor,
            'currency_code' => $payment->currency_code,
            'status' => $payment->status->value,
            'status_label' => $site?->displayStatus() ?? $payment->status->label(),
            'environment' => $payment->environment->value,
            'paid_at' => $payment->paid_at?->toIso8601String(),
            'retry_after_at' => $payment->retry_after_at?->toIso8601String(),
            'can_resume' => $gatewayAvailable && $payment->environment === $configuration->environment
                && ($site === null || ($site->active_checkout_key !== null && $site->period_ends_at->isFuture()))
                && (($payment->status === PaymentStatus::Pending && $payment->checkout_url !== null)
                    || ($payment->status === PaymentStatus::Created && $payment->client_fingerprint === $configuration->fingerprint())),
        ];
    }

    /** @return array<string, mixed> */
    private function referenceProps(EmisPaymentReference $reference): array
    {
        return [
            'public_id' => $reference->public_id,
            'entity' => $reference->entity,
            'reference' => $reference->reference,
            'amount_minor' => $reference->amount_minor,
            'currency_code' => $reference->currency_code,
            'status' => $reference->status->value,
            'status_label' => $reference->status->label(),
            'expires_at' => $reference->expires_at->toIso8601String(),
            'paid_at' => $reference->paid_at?->toIso8601String(),
            'last_checked_at' => $reference->last_checked_at?->toIso8601String(),
            'environment' => $reference->environment->value,
        ];
    }
}
