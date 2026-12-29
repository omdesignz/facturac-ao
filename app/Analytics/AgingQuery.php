<?php

namespace App\Analytics;

use App\Models\Customer;
use App\Models\FiscalDocument;
use App\Models\LegalEntity;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * How old the money owed is, per customer.
 *
 * Aging is the difference between "we are owed a lot" and "we are owed a lot
 * from March", which is the only version anyone can act on. Buckets are counted
 * from the due date, not the issue date: a 90-day invoice issued in January is
 * not late in February.
 *
 * @phpstan-type CustomerAging array{customer_public_id: string|null, name: string, credit_limit_minor: int|null, payment_terms_days: int, outstanding_minor: int, overdue_minor: int, document_count: int, overdue_count: int, oldest_days_past_due: int, last_opened_by_customer_at: string|null, buckets: array<string, int>, over_limit: bool}
 */
class AgingQuery
{
    /**
     * Bucket boundaries in days past due, and what to call each one.
     *
     * @return list<array{key: string, label: string, from: int, to: int|null}>
     */
    public static function buckets(): array
    {
        return [
            ['key' => 'current', 'label' => 'Por vencer', 'from' => -100000, 'to' => 0],
            ['key' => 'd1_30', 'label' => '1–30 dias', 'from' => 1, 'to' => 30],
            ['key' => 'd31_60', 'label' => '31–60 dias', 'from' => 31, 'to' => 60],
            ['key' => 'd61_90', 'label' => '61–90 dias', 'from' => 61, 'to' => 90],
            ['key' => 'd90_plus', 'label' => 'Mais de 90 dias', 'from' => 91, 'to' => null],
        ];
    }

    public function __construct(private ReceivablesQuery $receivables) {}

    /**
     * Every customer with money outstanding, oldest debt first.
     *
     * @return list<CustomerAging>
     */
    public function byCustomer(LegalEntity $legalEntity): array
    {
        $today = CarbonImmutable::now('Africa/Luanda')->startOfDay();

        return $this->present($this->balances($legalEntity, $today), $today);
    }

    /**
     * Only the first few debtors are displayed on Hoje. Compute the company
     * totals before limiting the rows so they still cover every open invoice.
     *
     * @return array{customers: list<CustomerAging>, customer_count: int, totals: list<array{key: string, label: string, total_minor: int}>, outstanding_minor: int, overdue_minor: int, overdue_count: int}
     */
    public function overview(LegalEntity $legalEntity, int $limit): array
    {
        $today = CarbonImmutable::now('Africa/Luanda')->startOfDay();
        $balances = $this->balances($legalEntity, $today, max(1, $limit));
        $company = $balances->first();
        $buckets = [
            'current' => (int) ($company->all_current ?? 0),
            'd1_30' => (int) ($company->all_1_30 ?? 0),
            'd31_60' => (int) ($company->all_31_60 ?? 0),
            'd61_90' => (int) ($company->all_61_90 ?? 0),
            'd90_plus' => (int) ($company->all_90_plus ?? 0),
        ];
        $outstanding = array_sum($buckets);

        return [
            'customers' => $limit > 0 ? $this->present($balances, $today) : [],
            'customer_count' => (int) ($company->customer_count ?? 0),
            'totals' => $this->totals([['buckets' => $buckets]]),
            'outstanding_minor' => $outstanding,
            'overdue_minor' => $outstanding - $buckets['current'],
            'overdue_count' => (int) ($company->all_overdue_count ?? 0),
        ];
    }

    /** @return Collection<int, stdClass> */
    private function balances(LegalEntity $legalEntity, CarbonImmutable $today, ?int $limit = null): Collection
    {
        $date = $today->toDateString();
        $month = $today->subDays(30)->toDateString();
        $twoMonths = $today->subDays(60)->toDateString();
        $threeMonths = $today->subDays(90)->toDateString();

        // Rank only unpaid documents. The customer may have been renamed
        // since the name was printed on the first invoice still outstanding.
        $open = DB::query()->fromSub($this->receivables->agingBalances($legalEntity), 'b')
            ->where('b.outstanding_minor', '>', 0)
            ->select('b.*')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY b.customer_id ORDER BY b.id) AS position');

        $totals = DB::query()->fromSub($open, 'o')
            ->groupBy('o.customer_id')
            ->select('o.customer_id')
            ->selectRaw('MAX(CASE WHEN position = 1 THEN customer_name END) AS customer_name')
            ->selectRaw('MIN(due_date) AS oldest_due, MAX(last_opened_by_customer_at) AS last_opened')
            ->selectRaw('COUNT(*) AS document_count')
            ->selectRaw('SUM(CASE WHEN due_date < ? THEN 1 ELSE 0 END) AS overdue_count', [$date])
            ->selectRaw('SUM(CASE WHEN due_date IS NULL OR due_date >= ? THEN outstanding_minor ELSE 0 END) AS not_due', [$date])
            ->selectRaw('SUM(CASE WHEN due_date >= ? AND due_date < ? THEN outstanding_minor ELSE 0 END) AS d1_30', [$month, $date])
            ->selectRaw('SUM(CASE WHEN due_date >= ? AND due_date < ? THEN outstanding_minor ELSE 0 END) AS d31_60', [$twoMonths, $month])
            ->selectRaw('SUM(CASE WHEN due_date >= ? AND due_date < ? THEN outstanding_minor ELSE 0 END) AS d61_90', [$threeMonths, $twoMonths])
            ->selectRaw('SUM(CASE WHEN due_date < ? THEN outstanding_minor ELSE 0 END) AS d90_plus', [$threeMonths]);

        if ($limit !== null) {
            $totals = DB::query()->fromSub($totals, 'g')
                ->select('g.*')
                ->selectRaw('COUNT(*) OVER () AS customer_count, SUM(overdue_count) OVER () AS all_overdue_count')
                ->selectRaw('SUM(not_due) OVER () AS all_current, SUM(d1_30) OVER () AS all_1_30')
                ->selectRaw('SUM(d31_60) OVER () AS all_31_60, SUM(d61_90) OVER () AS all_61_90, SUM(d90_plus) OVER () AS all_90_plus')
                ->orderByRaw('CASE WHEN oldest_due < ? THEN oldest_due ELSE ? END', [$date, $date])
                ->orderByRaw('(not_due + d1_30 + d31_60 + d61_90 + d90_plus) DESC')
                ->orderBy('customer_id')
                ->limit($limit);
        }

        return DB::query()->fromSub($totals, 't')
            ->leftJoin('customers as c', function (JoinClause $join) use ($legalEntity): void {
                $join->on('c.id', '=', 't.customer_id')
                    ->where('c.workspace_id', $legalEntity->workspace_id)
                    ->where('c.legal_entity_id', $legalEntity->id);
            })
            ->orderBy('t.customer_id')
            ->get(['t.*', 'c.public_id', 'c.credit_limit_minor', 'c.payment_terms_days']);
    }

    /**
     * @param  Collection<int, stdClass>  $balances
     * @return list<CustomerAging>
     */
    private function present(Collection $balances, CarbonImmutable $today): array
    {
        $rows = [];
        foreach ($balances as $balance) {
            $buckets = [
                'current' => (int) $balance->not_due,
                'd1_30' => (int) $balance->d1_30,
                'd31_60' => (int) $balance->d31_60,
                'd61_90' => (int) $balance->d61_90,
                'd90_plus' => (int) $balance->d90_plus,
            ];
            $outstanding = array_sum($buckets);
            $limit = $balance->credit_limit_minor === null ? null : (int) $balance->credit_limit_minor;
            $oldest = $balance->oldest_due === null ? $today : CarbonImmutable::parse($balance->oldest_due, 'Africa/Luanda')->startOfDay();

            $rows[] = [
                'customer_public_id' => $balance->public_id,
                'name' => (string) $balance->customer_name,
                'credit_limit_minor' => $limit,
                'payment_terms_days' => (int) $balance->payment_terms_days,
                'outstanding_minor' => $outstanding,
                'overdue_minor' => $outstanding - $buckets['current'],
                'document_count' => (int) $balance->document_count,
                'overdue_count' => (int) $balance->overdue_count,
                'oldest_days_past_due' => max(0, (int) $oldest->diffInDays($today, false)),
                'last_opened_by_customer_at' => $balance->last_opened === null
                    ? null
                    : CarbonImmutable::parse($balance->last_opened)->toIso8601String(),
                'buckets' => $buckets,
                'over_limit' => $limit !== null && $outstanding > $limit,
            ];
        }

        // Oldest debt first: that is the order anyone chasing money works in.
        uasort($rows, fn (array $a, array $b): int => [
            $b['oldest_days_past_due'], $b['outstanding_minor'],
        ] <=> [$a['oldest_days_past_due'], $a['outstanding_minor']]);

        return array_values($rows);
    }

    /**
     * The totals per bucket across every customer.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{key: string, label: string, total_minor: int}>
     */
    public function totals(array $rows): array
    {
        return array_map(
            function (array $bucket) use ($rows): array {
                $total = 0;

                foreach ($rows as $row) {
                    $total += $row['buckets'][$bucket['key']] ?? 0;
                }

                return [
                    'key' => $bucket['key'],
                    'label' => $bucket['label'],
                    'total_minor' => $total,
                ];
            },
            self::buckets(),
        );
    }

    /**
     * A running statement for one customer: every movement and the balance
     * after it, oldest first, the way a conta corrente is read.
     *
     * @param  Builder<FiscalDocument>  $query
     * @return list<array<string, mixed>>
     */
    public function statement(Builder $query): array
    {
        $documents = $this->receivables
            ->withBalances($query)
            ->with('referencesDocument:id,document_type')
            ->withSum('settlements as receipt_total_minor', 'amount_minor')
            ->orderBy('document_date')
            ->orderBy('id')
            ->get();

        return $this->statementEntries($documents);
    }

    /**
     * @param  iterable<FiscalDocument>  $documents
     * @return list<array<string,mixed>>
     */
    public function statementEntries(iterable $documents): array
    {
        $balance = 0;
        $rows = [];

        foreach ($documents as $document) {
            $type = $document->document_type;
            $movement = 0;

            if ($this->receivables->isBillable($type)) {
                $movement = $type->isPaidOnIssue() || $this->receivables->isReturnedByAgt($document)
                    ? 0
                    : $document->gross_total_minor;
            } elseif ($type->reducesReceivable()) {
                // Crediting a sale paid on issue cancels something that never
                // entered the balance, so it cannot bring the balance down.
                $movement = $document->referencesDocument?->document_type->isPaidOnIssue()
                    ? 0
                    : -$document->gross_total_minor;
            } elseif ($type->settlesOtherDocuments()) {
                // A receipt is what the customer paid, so it moves the balance
                // down by the amount it settled rather than by its own total.
                $movement = -(int) $document->getAttribute('receipt_total_minor');
            }

            if ($movement === 0 && ! $this->receivables->isBillable($type) && ! $type->reducesReceivable()) {
                continue;
            }

            $balance += $movement;

            $rows[] = [
                'public_id' => $document->public_id,
                'document_no' => $document->document_no,
                'document_type_label' => $type->label(),
                'document_date' => $document->document_date->toIso8601String(),
                'due_date' => $document->due_date?->toIso8601String(),
                'movement_minor' => $movement,
                'balance_minor' => $balance,
                'days_past_due' => $this->daysPastDue($document),
                // What is still open on this one document, so "late" is only said of debt.
                'outstanding_minor' => $this->receivables->isBillable($type) ? $this->receivables->outstandingMinor($document) : 0,
            ];
        }

        return $rows;
    }

    /** Negative until the due date passes; zero when there is no due date. */
    private function daysPastDue(FiscalDocument $document): int
    {
        if ($document->due_date === null) {
            return 0;
        }

        return (int) $document->due_date->startOfDay()->diffInDays(
            now('Africa/Luanda')->startOfDay(),
            false,
        );
    }

    /** @return Builder<FiscalDocument> */
    public function forCustomer(Customer $customer): Builder
    {
        return ReceivablesQuery::issued($customer->fiscalDocuments()->getQuery());
    }
}
