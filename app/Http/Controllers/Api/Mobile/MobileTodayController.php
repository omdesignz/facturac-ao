<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Actions\MobileHomeContext;
use App\Analytics\DailyCloseSummary;
use App\Analytics\DashboardQuery;
use App\Analytics\TodayDecisions;
use App\Models\CatalogueItem;
use App\Models\LegalEntity;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class MobileTodayController
{
    public function __construct(
        private readonly DashboardQuery $dashboard,
        private readonly TodayDecisions $decisions,
        private readonly DailyCloseSummary $close,
    ) {}

    public function __invoke(Request $request, MobileHomeContext $context): JsonResponse
    {
        /** @var LegalEntity $legalEntity */
        $legalEntity = $request->attributes->get('currentLegalEntity');
        $now = CarbonImmutable::now();

        $collections = $this->dashboard->collections($legalEntity);
        $kpis = $this->dashboard->mobileKpis($legalEntity, $now, $collections);
        $lowStock = Gate::allows('viewAny', CatalogueItem::class) ? $this->dashboard->lowStock($legalEntity) : null;

        $data = [
            'now' => $now->toIso8601String(),
            'currency_code' => $legalEntity->currency_code,
            'receivables' => [
                'outstanding_minor' => $kpis['outstanding_minor'],
                'overdue_minor' => $kpis['overdue_minor'],
                'overdue_count' => $kpis['overdue_count'],
            ],
            'sales_today' => [
                'billed_minor' => $kpis['billed_today_minor'],
                'issued_count' => $kpis['issued_today'],
                // Money in today, as the daily close counts it, for the widget's day summary.
                'received_minor' => $this->close->receivedOn($legalEntity, $now),
            ],
            'billing_trend' => $this->dashboard->billingTrend($legalEntity, $now),
            'debtors' => array_map(fn (array $customer): array => [
                'customer_public_id' => $customer['customer_public_id'],
                'name' => $customer['name'],
                'outstanding_minor' => $customer['outstanding_minor'],
            ], $collections['customers']),
            'decisions' => $this->decisions->for($this->dashboard->focus($legalEntity, $now, fiscalOnly: true), $collections, $lowStock),
        ];

        if ($request->query('include') !== 'home') {
            return response()->json(['data' => $data]);
        }

        /** @var Workspace $workspace */
        $workspace = $request->attributes->get('currentWorkspace');
        /** @var User $user */
        $user = $request->user();

        return response()->json(['data' => $data, ...$context->overview($workspace, $legalEntity, $user)]);
    }
}
