<?php

namespace App\Http\Controllers;

use App\Billing\WiPay\WiPayConfiguration;
use App\Models\DocumentPack;
use App\Models\EmisPaymentReference;
use App\Models\Payment;
use App\Models\SubscriptionCharge;
use App\Models\SubscriptionPackage;
use App\Models\SubscriptionPlan;
use App\Models\Workspace;
use App\Models\WorkspaceSubscription;
use App\PaymentEnvironment;
use App\PaymentStatus;
use App\WorkspaceSubscriptionStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class BillingController extends Controller
{
    public function __invoke(Request $request, WiPayConfiguration $configuration): Response
    {
        $workspace = $request->attributes->get('currentWorkspace');
        abort_unless($workspace instanceof Workspace, 404);
        Gate::authorize('view', $workspace);
        Inertia::encryptHistory();

        $subscription = WorkspaceSubscription::query()
            ->with('plan')
            ->where('workspace_id', $workspace->id)
            ->first();
        $sandboxScenarios = $configuration->sandboxScenarios();
        $charges = SubscriptionCharge::query()
            ->with(['plan', 'paymentReference', 'hostedPayment', 'couponRedemption.coupon'])
            ->when($sandboxScenarios !== [], fn ($query) => $query->with([
                'hostedPayment.events' => fn ($events) => $events
                    ->select(['id', 'payment_id', 'safe_context'])
                    ->whereIn('event_type', ['callback-accepted', 'callback-rejected'])
                    ->oldest('id'),
            ]))
            ->where('workspace_id', $workspace->id)
            ->latest('id')
            ->limit(20)
            ->get();
        $hostedEnvironment = $configuration->environment;
        $gatewayAvailable = $configuration->isAvailable()
            && ($hostedEnvironment !== PaymentEnvironment::Sandbox || ! app()->isProduction());
        $activePayment = Payment::query()->where('workspace_id', $workspace->id)
            ->where(function ($query): void {
                $query->whereIn('status', [PaymentStatus::Created, PaymentStatus::Creating, PaymentStatus::Pending, PaymentStatus::Review]);
                $query->orWhere(fn ($settled) => $settled->whereIn('status', [PaymentStatus::Paid, PaymentStatus::Rejected])->whereNull('fulfilled_at'));
            })->latest('id')->first();

        $periodExpired = $subscription?->status === WorkspaceSubscriptionStatus::Active
            && ($subscription->current_period_ends_at === null || ! $subscription->current_period_ends_at->isFuture());

        return Inertia::render('Billing/Show', [
            'plans' => SubscriptionPlan::query()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('amount_minor')
                ->get()
                ->map(fn (SubscriptionPlan $plan): array => $this->planProps($plan)),
            'packages' => SubscriptionPackage::offered()
                ->map(fn (SubscriptionPackage $package): array => $this->packageProps($package))
                ->values()
                ->all(),
            'subscription' => $subscription === null ? null : [
                'public_id' => $subscription->public_id,
                'status' => $periodExpired ? 'expired' : $subscription->status->value,
                'status_label' => $periodExpired ? 'Período expirado' : $subscription->status->label(),
                'period_started_at' => $subscription->current_period_started_at?->toIso8601String(),
                'period_ends_at' => $subscription->current_period_ends_at?->toIso8601String(),
                'cancel_at_period_end' => $subscription->cancel_at_period_end,
                'plan' => $this->planProps($subscription->plan),
            ],
            'activePayment' => $activePayment === null ? null : $this->paymentProps($activePayment, $configuration, $gatewayAvailable),
            'documentPacks' => fn () => DocumentPack::available()->orderBy('quantity')->orderBy('amount_minor')
                ->get()->map(fn (DocumentPack $pack): array => $pack->offer()),
            'charges' => $charges->map(fn (SubscriptionCharge $charge): array => [
                'public_id' => $charge->public_id,
                'amount_minor' => $charge->amount_minor,
                'currency_code' => $charge->currency_code,
                'status' => $charge->status->value,
                'status_label' => $charge->status->label(),
                'created_at' => $charge->created_at?->toIso8601String(),
                'paid_at' => $charge->paid_at?->toIso8601String(),
                'plan_name' => $charge->description(),
                'extra_documents' => $charge->extra_documents,
                'returned' => $sandboxScenarios !== [] && $charge->hostedPayment?->fulfilled_at !== null
                    && $request->query('pagamento') === $charge->hostedPayment->public_id,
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
                'sandbox_scenarios' => $sandboxScenarios,
                'production_enabled' => (bool) config('billing.wipay.production_enabled'),
                'maximum_amount_minor' => (int) config('billing.wipay.maximum_amount_minor'),
            ],
            'canManage' => $request->user()?->can('update', $workspace) === true,
        ]);
    }

    /** @return array<string, mixed> */
    private function packageProps(SubscriptionPackage $package): array
    {
        return [
            'public_id' => $package->public_id,
            'name' => $package->name,
            'summary' => $package->summary,
            'features' => $package->featureList(),
            'monthly_document_limit' => $package->limits['monthly_document_limit'] ?? null,
            'trial_days' => $package->trial_days,
            'is_featured' => $package->is_featured,
            'plans' => $package->plans->map(fn (SubscriptionPlan $plan): array => [
                ...$this->planProps($plan),
                'months' => $plan->interval->months(),
                'period_label' => $plan->interval->periodLabel(),
                'monthly_equivalent_minor' => intdiv($plan->amount_minor, $plan->interval->months()),
                'saving_percentage' => $package->savingPercentage($plan),
            ])->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function planProps(SubscriptionPlan $plan): array
    {
        return [
            'public_id' => $plan->public_id,
            'code' => $plan->code,
            'name' => $plan->name,
            'summary' => $plan->summary,
            'amount_minor' => $plan->amount_minor,
            'currency_code' => $plan->currency_code,
            'interval' => $plan->interval->value,
            'interval_label' => $plan->interval->label(),
            'trial_days' => $plan->trial_days,
            'features' => $plan->features ?? [],
            'monthly_document_limit' => $plan->monthlyDocumentLimit(),
            'limits' => $plan->limits ?? [],
        ];
    }

    /** @return array<string, mixed> */
    private function paymentProps(Payment $payment, WiPayConfiguration $configuration, bool $gatewayAvailable, ?SubscriptionCharge $charge = null): array
    {
        $charge ??= $payment->payable;

        return [
            'public_id' => $payment->public_id,
            'extra_documents' => $charge instanceof SubscriptionCharge && $charge->workspace_id === $payment->workspace_id ? $charge->extra_documents : null,
            'provider_id' => $payment->provider_payment_id,
            'amount_minor' => $payment->amount_minor,
            'currency_code' => $payment->currency_code,
            'status' => $payment->status->value,
            'status_label' => $payment->status->label(),
            'environment' => $payment->environment->value,
            'sandbox_result' => $this->sandboxResult($payment),
            'paid_at' => $payment->paid_at?->toIso8601String(),
            'retry_after_at' => $payment->retry_after_at?->toIso8601String(),
            'can_resume' => $gatewayAvailable && $payment->environment === $configuration->environment
                && (($payment->status === PaymentStatus::Pending && $payment->checkout_url !== null)
                    || ($payment->status === PaymentStatus::Created && $payment->client_fingerprint === $configuration->fingerprint()))
                && $configuration->allowsCustomer($payment->customer_identifier),
        ];
    }

    /** @return array{method: string|null, code: string}|null */
    private function sandboxResult(Payment $payment): ?array
    {
        if ($payment->environment !== PaymentEnvironment::Sandbox || ! $payment->relationLoaded('events')) {
            return null;
        }

        $context = $payment->events->first()?->safe_context;
        $code = $context['reason'] ?? null;
        if (! is_string($code) || ! preg_match('/\A\d{4}\z/', $code)) {
            return null;
        }

        return [
            'method' => match ($context['processor'] ?? null) {
                'emis-reference' => 'Multicaixa por referência',
                'emis-gpo', 'gpo' => 'Multicaixa Express',
                'ekwanza' => 'é-Kwanza',
                default => null,
            },
            'code' => $code,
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
