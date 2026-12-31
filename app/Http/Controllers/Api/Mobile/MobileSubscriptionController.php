<?php

namespace App\Http\Controllers\Api\Mobile;

use App\AgtEnvironment;
use App\Billing\EstablishmentBilling;
use App\Billing\SubscriptionAccess;
use App\Http\Requests\MobileListRequest;
use App\Models\SubscriptionCharge;
use App\Models\Workspace;
use App\SubscriptionChargeStatus;
use App\SubscriptionFeature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Read-only plan information. Nothing here opens checkout or changes entitlements. */
final class MobileSubscriptionController
{
    private function company(Request $request): Workspace
    {
        $workspace = $request->attributes->get('currentWorkspace');
        abort_unless($workspace instanceof Workspace, 404);
        Gate::authorize('view', $workspace);

        return $workspace;
    }

    public function show(Request $request, SubscriptionAccess $access, EstablishmentBilling $billing): JsonResponse
    {
        $workspace = $this->company($request);
        $status = $access->status($workspace->id);
        $subscription = $status['plan_name'] === null ? null : $workspace->subscriptions()->with('plan')->first();
        $plan = $subscription?->plan;
        $sites = $billing->overview($workspace->id);
        $asOf = now('Africa/Luanda')->toImmutable();
        $start = $asOf->startOfMonth()->toDateString();
        $end = $asOf->toDateString();
        $production = $status['document_usage']['used'] ?? $access->issuedThisMonth($workspace->id, $asOf, AgtEnvironment::Production);
        $usage = [
            ['test_documents', 'Documentos de teste este mês', $access->issuedThisMonth($workspace->id, $asOf, AgtEnvironment::Homologation)],
            ['production_documents', 'Documentos de produção este mês', $production],
            ['customers', 'Clientes activos', $workspace->customers()->where('is_active', true)->count()],
            ['items', 'Artigos activos', $workspace->catalogueItems()->where('is_active', true)->count()],
            ['members', 'Pessoas na equipa', $workspace->memberships()->where('is_active', true)->count()],
        ];

        return response()->json(['data' => [
            'site_billing' => $sites,
            'workspace_public_id' => $workspace->public_id,
            'company_name' => $workspace->name,
            'access_status' => $status['status'],
            'status_label' => match ($status['status']) {
                'active' => 'Activo','trial' => 'Período experimental',default => 'Sem acesso activo'
            },
            'as_of' => $asOf->toIso8601String(),
            'trial_ends_at' => $status['trial_ends_at'],
            'period_started_at' => $subscription?->current_period_started_at?->toIso8601String(),
            'period_ends_at' => $subscription?->current_period_ends_at?->toIso8601String(),
            'cancel_at_period_end' => $subscription->cancel_at_period_end ?? false,
            'plan' => $plan === null ? null : [
                'name' => $plan->name,
                'summary' => $plan->summary,
                'amount_minor' => $plan->amount_minor * max(1, $sites['active']),
                'unit_amount_minor' => $plan->amount_minor,
                'establishment_count' => max(1, $sites['active']),
                'currency_code' => $plan->currency_code,
                'period_label' => $plan->interval->periodLabel(),
            ],
            'features' => array_map(fn (SubscriptionFeature $feature): array => [
                'key' => $feature->value, 'label' => $feature->label(), 'included' => $status['features'][$feature->value],
            ], SubscriptionFeature::cases()),
            'usage_period' => ['from' => $start, 'to' => $end],
            'document_usage' => $status['document_usage'],
            'usage' => array_map(fn (array $item): array => ['key' => $item[0], 'label' => $item[1], 'count' => $item[2]], $usage),
        ]]);
    }

    public function charges(MobileListRequest $request): JsonResponse
    {
        $page = $this->company($request)->subscriptionCharges()->with(['plan', 'hostedPayment', 'paymentReference'])
            ->latest('id')->paginate(25);

        return $request->pageOf($page, array_values($page->getCollection()->map($this->charge(...))->all()));
    }

    /** @return array<string,mixed> */
    private function charge(SubscriptionCharge $charge): array
    {
        $payment = $charge->hostedPayment ?? $charge->paymentReference;
        $recorded = $charge->status === SubscriptionChargeStatus::Paid && $payment !== null &&
            $payment->workspace_id === $charge->workspace_id && $payment->paid_at !== null;

        return [
            'public_id' => $charge->public_id, 'plan_name' => $charge->description(),
            'extra_documents' => $charge->extra_documents,
            'amount_minor' => $charge->amount_minor, 'currency_code' => $charge->currency_code,
            'status' => $charge->status->value, 'status_label' => $charge->displayStatus(),
            'created_at' => $charge->created_at?->toIso8601String(), 'paid_at' => $charge->paid_at?->toIso8601String(),
            'period_starts_at' => $charge->period_starts_at->toIso8601String(),
            'period_ends_at' => $charge->period_ends_at->toIso8601String(),
            'recorded_payment' => $recorded ? [
                'amount_minor' => $payment->amount_minor, 'currency_code' => $payment->currency_code,
                'provider' => $payment->provider,
                'environment' => $payment->environment->value === 'production' ? 'production' : 'sandbox',
            ] : null,
        ];
    }
}
