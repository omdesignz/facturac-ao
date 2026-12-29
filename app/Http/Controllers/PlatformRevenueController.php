<?php

namespace App\Http\Controllers;

use App\Billing\PlatformRevenueWorkbook;
use App\Billing\SalesComparison;
use App\Http\Controllers\Concerns\DownloadsBillingWorkbooks;
use App\Http\Requests\FilterBillingSalesRequest;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class PlatformRevenueController extends Controller
{
    use DownloadsBillingWorkbooks;

    public function index(FilterBillingSalesRequest $request): Response
    {
        Inertia::encryptHistory();
        $sales = $request->platformRevenue();

        return Inertia::render('Support/Revenue', [
            'filters' => $sales->filters(),
            'recentPeriod' => SalesComparison::lastThirtyDays($sales->to),
            ...$sales->summary(),
            'trend' => $sales->trend(),
        ]);
    }

    public function plan(FilterBillingSalesRequest $request, string $plan, ?string $period = null): Response
    {
        Inertia::encryptHistory();
        $sales = $request->platformRevenue()->subscriptions();
        $selected = collect($sales->plans())->firstWhere('public_id', $plan);
        abort_if($selected === null, 404);
        $periods = array_column($selected['periods'], null, 'public_id');
        abort_if($period !== null && ! isset($periods[$period]), 404);
        $periodIds = $period === null ? array_keys($periods) : [$period];
        $companies = $period === null ? $selected['companies_count'] : $periods[$period]['companies_count'];

        return Inertia::render('Support/SubscriptionPlanSales', [
            'filters' => $sales->filters(),
            'recentPeriod' => SalesComparison::lastThirtyDays($sales->to),
            'previousPeriod' => SalesComparison::previousPeriod($sales->from, $sales->to),
            'plan' => $selected,
            'period' => $period,
            'companies' => fn () => $sales->companies($periodIds, $companies, $request->buyer()),
        ]);
    }

    public function exportExcel(FilterBillingSalesRequest $request, PlatformRevenueWorkbook $workbook): BinaryFileResponse
    {
        $sales = $request->platformRevenue();
        $filename = 'receita-facturac-'.($sales->from ?? 'inicio').'-'.($sales->to ?? 'hoje').'.xlsx';

        return $this->downloadWorkbook($request, $workbook->build($sales), $filename, 'platform revenue exported to Excel');
    }
}
