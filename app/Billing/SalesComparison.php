<?php

namespace App\Billing;

use Carbon\CarbonImmutable;

final readonly class SalesComparison
{
    public ?float $sales_change_percent;

    public ?float $revenue_change_percent;

    public function __construct(
        public int $sales_count,
        public int $revenue_minor,
        public int $previous_sales_count,
        public int $previous_revenue_minor,
    ) {
        $this->sales_change_percent = self::percent($sales_count, $previous_sales_count);
        $this->revenue_change_percent = self::percent($revenue_minor, $previous_revenue_minor);
    }

    /** @return array{from: string, to: string}|null */
    public static function previousPeriod(?string $from, ?string $to): ?array
    {
        if ($from === null) {
            return null;
        }

        $start = CarbonImmutable::parse($from, 'Africa/Luanda')->startOfDay();
        $end = CarbonImmutable::parse($to, 'Africa/Luanda')->startOfDay();
        if ($end < $start) {
            return null;
        }

        $previousStart = $start->subDays(1 + (int) $start->diffInDays($end));
        if ($previousStart->year < 1) {
            return null;
        }

        return ['from' => $previousStart->toDateString(), 'to' => $start->subDay()->toDateString()];
    }

    /** @return array{from: string, to: string} */
    public static function lastThirtyDays(?string $to): array
    {
        $end = CarbonImmutable::parse($to, 'Africa/Luanda');

        return ['from' => $end->subDays(29)->toDateString(), 'to' => $end->toDateString()];
    }

    /**
     * @param  array<int, array{sales_count: int, revenue_minor: int, ...}>  $current
     * @param  array<int, array{sales_count: int, revenue_minor: int, ...}>  $previous
     */
    public static function totals(array $current, array $previous): self
    {
        return new self(
            array_sum(array_column($current, 'sales_count')),
            array_sum(array_column($current, 'revenue_minor')),
            array_sum(array_column($previous, 'sales_count')),
            array_sum(array_column($previous, 'revenue_minor')),
        );
    }

    /** @param  list<self>  $comparisons */
    public static function aggregate(array $comparisons): self
    {
        return new self(
            array_sum(array_column($comparisons, 'sales_count')),
            array_sum(array_column($comparisons, 'revenue_minor')),
            array_sum(array_column($comparisons, 'previous_sales_count')),
            array_sum(array_column($comparisons, 'previous_revenue_minor')),
        );
    }

    private static function percent(int $current, int $previous): ?float
    {
        if ($current === $previous) {
            return 0.0;
        }

        return $previous === 0 ? null : ($current - $previous) * 100 / $previous;
    }
}
