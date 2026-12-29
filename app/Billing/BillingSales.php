<?php

namespace App\Billing;

use App\Models\SubscriptionCharge;
use App\PaymentEnvironment;
use App\PaymentStatus;
use App\SubscriptionChargeStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Facades\DB;

abstract readonly class BillingSales
{
    final public function __construct(public ?string $from = null, public ?string $to = null) {}

    /** @return array{from: ?string, to: ?string} */
    public function filters(): array
    {
        return ['from' => $this->from, 'to' => $this->to];
    }

    protected function matchBuyer(Query $buyers, string $search): Query
    {
        if ($search === '') {
            return $buyers;
        }

        return $buyers->where(function (Query $matches) use ($search): void {
            $matches->whereSearchLike('workspaces.name', '%'.$search.'%')
                ->orWhereSearchLike('workspaces.public_id', '%'.$search.'%');
        });
    }

    public function previousPeriod(): ?static
    {
        $period = SalesComparison::previousPeriod($this->from, $this->to);

        return $period === null ? null : new static($period['from'], $period['to']);
    }

    /** Count each fulfilled charge once at the price and quantity fixed at checkout. */
    protected function confirmedCharges(): Query
    {
        $charges = SubscriptionCharge::query()
            ->where('subscription_charges.status', SubscriptionChargeStatus::Paid)
            ->whereNotNull('subscription_charges.paid_at')
            ->where('subscription_charges.currency_code', 'AOA')
            ->where('subscription_charges.amount_minor', '>', 0)
            ->where(function (Builder $charge): void {
                $charge->whereNull('extra_documents')->orWhere('extra_documents', '>', 0);
            })
            ->whereHas('hostedPayment', function (Builder $payment): void {
                $payment->where('provider', 'wipay')
                    ->where('environment', PaymentEnvironment::Production)
                    ->where('status', PaymentStatus::Paid)
                    ->whereNotNull('paid_at')->whereNotNull('fulfilled_at')
                    ->whereColumn('payments.workspace_id', 'subscription_charges.workspace_id')
                    ->whereColumn('payments.amount_minor', 'subscription_charges.amount_minor')
                    ->whereColumn('payments.currency_code', 'subscription_charges.currency_code');
            })
            ->toBase();

        return $this->inPeriod($charges);
    }

    protected function inPeriod(Query $charges): Query
    {
        if ($this->from !== null) {
            $charges->where('subscription_charges.paid_at', '>=', CarbonImmutable::parse($this->from, 'Africa/Luanda')->startOfDay());
        }
        if ($this->to !== null) {
            $charges->where('subscription_charges.paid_at', '<', CarbonImmutable::parse($this->to, 'Africa/Luanda')->startOfDay()->addDay());
        }

        return $charges;
    }

    /**
     * @return array{granularity: string, points: list<array{from: string, to: string, sales_count: int, revenue_minor: int}>}|null
     */
    protected function buildTrend(Query $charges): ?array
    {
        $period = $this->trendPeriodExpression();
        $rows = $charges->selectRaw("{$period} AS period_start, COUNT(*) AS sales_count, SUM(amount_minor) AS revenue_minor")
            ->groupByRaw($period)->orderBy('period_start')->get();
        if ($rows->isEmpty()) {
            return null;
        }

        $timeline = $this->trendIntervals($rows->first()->period_start, $rows->last()->period_start);
        $points = [];
        $index = 0;
        foreach ($timeline['intervals'] as [$start, $until]) {
            $count = $revenue = 0;
            while (isset($rows[$index]) && $rows[$index]->period_start <= $until->toDateTimeString()) {
                $count += (int) $rows[$index]->sales_count;
                $revenue += (int) $rows[$index]->revenue_minor;
                $index++;
            }
            $points[] = [
                'from' => $start->toIso8601String(), 'to' => $until->toIso8601String(),
                'sales_count' => $count, 'revenue_minor' => $revenue,
            ];
        }

        return ['granularity' => $timeline['granularity'], 'points' => $points];
    }

    /** @return literal-string */
    protected function trendPeriodExpression(): string
    {
        return $this->from !== null && $this->from === $this->to ? match (DB::getDriverName()) {
            'sqlite' => "strftime('%Y-%m-%d %H:00:00', subscription_charges.paid_at)",
            'pgsql' => "date_trunc('hour', subscription_charges.paid_at)",
            default => "DATE_FORMAT(subscription_charges.paid_at, '%Y-%m-%d %H:00:00')",
        } : 'DATE(subscription_charges.paid_at)';
    }

    /** @return array{granularity: string, intervals: list<array{CarbonImmutable, CarbonImmutable}>} */
    protected function trendIntervals(string $first, string $last): array
    {
        $start = CarbonImmutable::parse($this->from ?? $first, 'Africa/Luanda')->startOfDay();
        $end = $this->to !== null
            ? CarbonImmutable::parse($this->to, 'Africa/Luanda')->endOfDay()
            : max(CarbonImmutable::now('Africa/Luanda'), CarbonImmutable::parse($last, 'Africa/Luanda'))->endOfDay();
        $days = (int) $start->diffInDays($end->startOfDay()) + 1;
        $granularity = match (true) {
            $this->from !== null && $this->from === $this->to => 'hour',
            $days <= 45 => 'day',
            $days <= 180 => 'week',
            $days <= 1096 => 'month',
            default => 'year',
        };
        $yearsPerPoint = (int) ceil(($end->year - $start->year + 1) / 36);

        $intervals = [];
        while ($start <= $end) {
            $until = min($end, match ($granularity) {
                'hour' => $start->endOfHour(),
                'day' => $start->endOfDay(),
                'week' => $start->endOfWeek(CarbonImmutable::SUNDAY),
                'month' => $start->endOfMonth(),
                'year' => $start->addYearsNoOverflow($yearsPerPoint - 1)->endOfYear(),
            });
            $intervals[] = [$start, $until];
            $start = $until->addMicrosecond();
        }

        return ['granularity' => $granularity, 'intervals' => $intervals];
    }
}
