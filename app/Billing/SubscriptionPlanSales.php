<?php

namespace App\Billing;

use App\Models\SubscriptionPlan;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * @phpstan-type Figures array{sales_count: int, revenue_minor: int}
 * @phpstan-type Breakdown array{new: Figures, renewals: Figures, comparison: array{new: SalesComparison, renewals: SalesComparison}|null}
 * @phpstan-type Trend array{granularity: string, points: list<array{from: string, to: string, new_revenue_minor: int, renewal_revenue_minor: int}>}
 * @phpstan-type Period array{public_id: string, label: string, sales_count: int, companies_count: int, revenue_minor: int, breakdown: Breakdown, comparison: ?SalesComparison, trend: ?Trend}
 * @phpstan-type Plan array{public_id: string, name: string, sales_count: int, companies_count: int, revenue_minor: int, breakdown: Breakdown, comparison: ?SalesComparison, trend: ?Trend, periods: list<Period>}
 */
final readonly class SubscriptionPlanSales extends BillingSales
{
    /**
     * The catalogue groups billing intervals under one name. A standalone plan
     * retains its own public ID, even when another plan has the same name.
     *
     * @return list<Plan>
     */
    public function plans(): array
    {
        $catalogue = SubscriptionPlan::query()->with('package:id,public_id,name')
            ->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'public_id', 'subscription_package_id', 'name', 'interval']);
        $previous = $this->previousPeriod();
        [$totals, $trends] = $this->periodTotals($previous);
        $periodCompanies = $this->subscriptions()
            ->selectRaw('subscription_plan_id, COUNT(DISTINCT workspace_id) AS companies_count')
            ->groupBy('subscription_plan_id')->pluck('companies_count', 'subscription_plan_id');
        $companyCounts = $this->subscriptions()
            ->join('subscription_plans as plans', 'plans.id', '=', 'subscription_charges.subscription_plan_id')
            ->whereNotNull('plans.subscription_package_id')
            ->selectRaw('plans.subscription_package_id, COUNT(DISTINCT workspace_id) AS companies_count')
            ->groupBy('plans.subscription_package_id')->pluck('companies_count', 'subscription_package_id');

        $groups = [];
        foreach ($catalogue as $plan) {
            $package = $plan->package;
            $key = $package->public_id ?? $plan->public_id;
            $figures = $totals[$plan->id]['selected'] ?? null;
            $before = $totals[$plan->id]['previous'] ?? null;
            $sales = (int) ($figures->sales_count ?? 0);
            $amount = (int) ($figures->revenue_minor ?? 0);
            $companies = (int) ($periodCompanies[$plan->id] ?? 0);
            $groups[$key] ??= [
                'public_id' => $key, 'name' => $package->name ?? $plan->name,
                'companies_count' => $package ? (int) ($companyCounts[$package->id] ?? 0) : $companies,
                'periods' => [],
            ];
            $groups[$key]['periods'][] = [
                'public_id' => $plan->public_id, 'label' => $plan->interval->label(),
                'sales_count' => $sales, 'companies_count' => $companies, 'revenue_minor' => $amount,
                'breakdown' => self::periodBreakdown($figures, $before, $previous !== null),
                'trend' => $trends[$plan->id] ?? null,
                'comparison' => $previous === null ? null : new SalesComparison(
                    $sales, $amount, (int) ($before->sales_count ?? 0), (int) ($before->revenue_minor ?? 0),
                ),
            ];
        }

        $plans = [];
        foreach ($groups as $group) {
            $sales = array_sum(array_column($group['periods'], 'sales_count'));
            $amount = array_sum(array_column($group['periods'], 'revenue_minor'));
            $plans[] = [
                ...$group, 'sales_count' => $sales, 'revenue_minor' => $amount,
                'breakdown' => self::breakdownTotals($group['periods'], $previous !== null),
                'trend' => self::combinedTrend($group['periods']),
                'comparison' => $previous === null ? null : SalesComparison::aggregate(array_column($group['periods'], 'comparison')),
            ];
        }

        return $plans;
    }

    /**
     * All plans share the same Luanda intervals, including gaps between purchases.
     *
     * @param  list<Plan>|list<Period>  $rows
     * @return Trend|null
     */
    public static function combinedTrend(array $rows): ?array
    {
        $trends = array_values(array_filter(array_column($rows, 'trend')));
        if (count($trends) < 2) {
            return $trends[0] ?? null;
        }

        $series = array_column($trends, 'points');
        $totals = [];
        foreach ($series[0] as $index => $point) {
            $interval = array_column($series, $index);
            $totals[] = [
                'from' => $point['from'], 'to' => $point['to'],
                'new_revenue_minor' => array_sum(array_column($interval, 'new_revenue_minor')),
                'renewal_revenue_minor' => array_sum(array_column($interval, 'renewal_revenue_minor')),
            ];
        }

        return ['granularity' => $trends[0]['granularity'], 'points' => $totals];
    }

    /**
     * @param  list<Plan>|list<Period>  $rows
     * @return Breakdown
     */
    public static function breakdownTotals(array $rows, bool $compare): array
    {
        $breakdowns = array_column($rows, 'breakdown');
        $changes = array_column($breakdowns, 'comparison');
        $totals = [];
        foreach (['new', 'renewals'] as $type) {
            $figures = array_column($breakdowns, $type);
            $totals[$type] = [
                'sales_count' => array_sum(array_column($figures, 'sales_count')),
                'revenue_minor' => array_sum(array_column($figures, 'revenue_minor')),
            ];
        }
        $totals['comparison'] = $compare ? [
            'new' => SalesComparison::aggregate(array_column($changes, 'new')),
            'renewals' => SalesComparison::aggregate(array_column($changes, 'renewals')),
        ] : null;

        return $totals;
    }

    /**
     * @param  list<string>  $periodIds
     * @return array{current_page: int, last_page: int, search: string, total: int, data: list<array{public_id: string, name: string, sales_count: int, revenue_minor: int, last_paid_at: string}>}
     */
    public function companies(array $periodIds, int $companyCount, string $search = ''): array
    {
        $buyersQuery = $this->companySales()->whereIn('plans.public_id', $periodIds);
        $page = $this->matchBuyer($buyersQuery, $search)
            ->paginate(perPage: 20, total: $search === '' ? $companyCount : null);

        $buyers = [];
        foreach ($page as $row) {
            $buyers[] = [
                'public_id' => $row->public_id, 'name' => $row->name,
                'sales_count' => (int) $row->sales_count, 'revenue_minor' => (int) $row->revenue_minor,
                'last_paid_at' => CarbonImmutable::parse($row->last_paid_at, 'Africa/Luanda')->toIso8601String(),
            ];
        }

        return ['search' => $search, 'total' => $page->total(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'data' => $buyers];
    }

    /** @return Collection<int, stdClass> */
    public function companiesForExport(int $maximum): Collection
    {
        $buyers = $this->companySales()->addSelect('plans.public_id as period_id')->groupBy('plans.public_id')
            ->orderBy('plans.public_id')->limit($maximum + 1)->get();
        if ($buyers->count() > $maximum) {
            $limit = number_format($maximum, 0, ',', ' ');
            throw ValidationException::withMessages([
                'export' => "A lista de empresas por plano e período excede {$limit} linhas. Seleccione um intervalo de datas menor.",
            ]);
        }

        return $buyers;
    }

    private function subscriptions(): Builder
    {
        return $this->confirmedCharges()->whereNull('subscription_charges.extra_documents')
            ->whereNull('subscription_charges.establishment_public_id');
    }

    /** @return Breakdown */
    private static function periodBreakdown(?stdClass $selected, ?stdClass $previous, bool $compare): array
    {
        $current = self::split($selected);
        $current['comparison'] = null;
        if ($compare) {
            $before = self::split($previous);
            $current['comparison'] = [
                'new' => SalesComparison::totals([$current['new']], [$before['new']]),
                'renewals' => SalesComparison::totals([$current['renewals']], [$before['renewals']]),
            ];
        }

        return $current;
    }

    /** @return array{new: Figures, renewals: Figures} */
    private static function split(?stdClass $figures): array
    {
        $newSales = (int) ($figures->new_sales_count ?? 0);
        $newAmount = (int) ($figures->new_revenue_minor ?? 0);

        return [
            'new' => ['sales_count' => $newSales, 'revenue_minor' => $newAmount],
            'renewals' => [
                'sales_count' => (int) ($figures->sales_count ?? 0) - $newSales,
                'revenue_minor' => (int) ($figures->revenue_minor ?? 0) - $newAmount,
            ],
        ];
    }

    /**
     * Rank each company's paid history across plans once, before splitting the two date ranges.
     *
     * @return array{array<int, array<string, stdClass>>, array<int, Trend>}
     */
    private function periodTotals(?self $previous): array
    {
        $history = (new self(to: $this->to))->subscriptions()
            ->select('subscription_plan_id', 'workspace_id', 'paid_at', 'amount_minor')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY workspace_id ORDER BY paid_at, id) AS purchase_number');

        $range = $previous ? new self($previous->from, $this->to) : $this;
        $charges = $range->inPeriod(DB::query()->fromSub($history, 'subscription_charges'));
        $period = $this->trendPeriodExpression();
        $rows = $charges->select('subscription_plan_id')->selectRaw("{$period} AS period_start")
            ->selectRaw('SUM(CASE WHEN purchase_number = 1 THEN 1 ELSE 0 END) AS new_sales_count')
            ->selectRaw('SUM(CASE WHEN purchase_number = 1 THEN amount_minor ELSE 0 END) AS new_revenue_minor')
            ->selectRaw('COUNT(*) AS sales_count, SUM(amount_minor) AS revenue_minor')
            ->groupBy('subscription_plan_id')->groupByRaw($period)->orderBy('period_start')->get();

        $totals = $selected = [];
        foreach ($rows as $row) {
            $key = $this->from !== null && $row->period_start < $this->from ? 'previous' : 'selected';
            $total = $totals[$row->subscription_plan_id][$key] ??= (object) [
                'sales_count' => 0, 'revenue_minor' => 0, 'new_sales_count' => 0, 'new_revenue_minor' => 0,
            ];
            $total->sales_count += (int) $row->sales_count;
            $total->revenue_minor += (int) $row->revenue_minor;
            $total->new_sales_count += (int) $row->new_sales_count;
            $total->new_revenue_minor += (int) $row->new_revenue_minor;
            if ($key === 'selected') {
                $selected[] = $row;
            }
        }

        return [$totals, $this->trendsByPeriod($selected)];
    }

    /**
     * @param  list<stdClass>  $rows
     * @return array<int, Trend>
     */
    private function trendsByPeriod(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $timeline = $this->trendIntervals($rows[0]->period_start, $rows[array_key_last($rows)]->period_start);
        $points = $ends = [];
        foreach ($timeline['intervals'] as [$start, $end]) {
            $points[] = [
                'from' => $start->toIso8601String(), 'to' => $end->toIso8601String(),
                'new_revenue_minor' => 0, 'renewal_revenue_minor' => 0,
            ];
            $ends[] = $end->toDateTimeString();
        }

        $trends = [];
        $index = 0;
        foreach ($rows as $row) {
            while ($row->period_start > $ends[$index]) {
                $index++;
            }
            $id = $row->subscription_plan_id;
            $trends[$id] ??= ['granularity' => $timeline['granularity'], 'points' => $points];
            $point = $trends[$id]['points'][$index];
            $point['new_revenue_minor'] += (int) $row->new_revenue_minor;
            $point['renewal_revenue_minor'] += (int) $row->revenue_minor - (int) $row->new_revenue_minor;
            $trends[$id]['points'][$index] = $point;
        }

        return $trends;
    }

    private function companySales(): Builder
    {
        return $this->subscriptions()
            ->join('subscription_plans as plans', 'plans.id', '=', 'subscription_charges.subscription_plan_id')
            ->join('workspaces', 'workspaces.id', '=', 'subscription_charges.workspace_id')
            ->select('workspaces.public_id', 'workspaces.name')
            ->selectRaw('COUNT(*) AS sales_count, SUM(subscription_charges.amount_minor) AS revenue_minor, MAX(subscription_charges.paid_at) AS last_paid_at')
            ->groupBy('workspaces.id', 'workspaces.public_id', 'workspaces.name')
            ->orderByDesc('last_paid_at')->orderBy('workspaces.id');
    }
}
