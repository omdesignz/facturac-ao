<?php

namespace App\Billing;

/**
 * @phpstan-type Figures array{sales_count: int, revenue_minor: int}
 * @phpstan-type Sources array{subscriptions: Figures, document_packs: Figures, establishments: Figures}
 *
 * @phpstan-import-type Plan from SubscriptionPlanSales
 * @phpstan-import-type Breakdown from SubscriptionPlanSales
 * @phpstan-import-type Trend from SubscriptionPlanSales
 */
final readonly class PlatformRevenue extends BillingSales
{
    public function subscriptions(): SubscriptionPlanSales
    {
        return new SubscriptionPlanSales($this->from, $this->to);
    }

    /**
     * @return array{total: Figures, sources: Sources, plans: list<Plan>, subscriptionBreakdown: Breakdown, subscriptionTrend: ?Trend, comparison: array{from: ?string, to: ?string, total: SalesComparison, sources: array<string, SalesComparison>}|null}
     */
    public function summary(): array
    {
        $sources = $this->bySource();
        $previousPeriod = $this->previousPeriod();
        $comparison = null;
        if ($previousPeriod !== null) {
            $previous = $previousPeriod->bySource();
            $changes = [];
            foreach ($sources as $source => $figures) {
                $changes[$source] = SalesComparison::totals([$figures], [$previous[$source]]);
            }

            $comparison = [
                ...$previousPeriod->filters(),
                'total' => SalesComparison::totals(array_values($sources), array_values($previous)),
                'sources' => $changes,
            ];
        }

        $plans = $this->subscriptions()->plans();

        return [
            'total' => [
                'sales_count' => array_sum(array_column($sources, 'sales_count')),
                'revenue_minor' => array_sum(array_column($sources, 'revenue_minor')),
            ],
            'sources' => $sources,
            'plans' => $plans,
            'subscriptionBreakdown' => SubscriptionPlanSales::breakdownTotals($plans, $comparison !== null),
            'subscriptionTrend' => SubscriptionPlanSales::combinedTrend($plans),
            'comparison' => $comparison,
        ];
    }

    /** @return array{granularity: string, points: list<array{from: string, to: string, sales_count: int, revenue_minor: int}>}|null */
    public function trend(): ?array
    {
        return $this->buildTrend($this->confirmedCharges());
    }

    /** @return Sources */
    private function bySource(): array
    {
        $source = "CASE WHEN extra_documents IS NOT NULL THEN 'document_packs'
            WHEN establishment_public_id IS NOT NULL THEN 'establishments' ELSE 'subscriptions' END";
        $rows = $this->confirmedCharges()
            ->selectRaw("{$source} AS source, COUNT(*) AS sales_count, SUM(amount_minor) AS revenue_minor")
            ->groupByRaw($source)->get()->keyBy('source');

        return [
            'subscriptions' => [
                'sales_count' => (int) ($rows['subscriptions']->sales_count ?? 0),
                'revenue_minor' => (int) ($rows['subscriptions']->revenue_minor ?? 0),
            ],
            'document_packs' => [
                'sales_count' => (int) ($rows['document_packs']->sales_count ?? 0),
                'revenue_minor' => (int) ($rows['document_packs']->revenue_minor ?? 0),
            ],
            'establishments' => [
                'sales_count' => (int) ($rows['establishments']->sales_count ?? 0),
                'revenue_minor' => (int) ($rows['establishments']->revenue_minor ?? 0),
            ],
        ];
    }
}
