<?php

namespace App\Analytics;

use App\ExpenseCategory;
use App\Fiscal\Documents\CurrentAgtState;
use App\FiscalDocumentStatus;
use App\FiscalDocumentType;
use App\Models\FiscalDocument;
use App\Models\LegalEntity;
use App\Models\StockLevel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Everything the dashboard shows, read from the same queries the analytics and
 * debts pages use, so the three can never disagree about a number.
 *
 * The page ranks one document above everything else. The order is the order of
 * urgency: a document the AGT marked invalid, then one waiting in contingency,
 * then the most overdue invoice, and on a quiet day simply the latest one.
 */
class DashboardQuery
{
    public function __construct(
        private ReceivablesQuery $receivables,
        private AgingQuery $aging,
        private DocumentSnapshot $snapshot,
        private ReminderHistory $reminders,
        private SupplyHistory $inventory,
    ) {}

    /**
     * @return array{from:string,to:string,pending:int,totals:list<array{currency:string,amount:string,count:int,suppliers:int}>}|null
     */
    public function monthlyExpenses(LegalEntity $company, CarbonImmutable $now): ?array
    {
        $today = $now->setTimezone('Africa/Luanda');
        $from = $today->startOfMonth()->toDateString();
        $totals = $company->expenses()->where('workspace_id', $company->workspace_id)
            ->where('document_date', '>=', $from)
            ->where('document_date', '<', $today->addDay()->toDateString())
            ->toBase()
            ->selectRaw('currency_code, COUNT(*) AS quantity, COUNT(DISTINCT supplier_id) AS suppliers, SUM(gross_total_minor) AS gross')
            ->selectRaw('SUM(CASE WHEN category = ? THEN 1 ELSE 0 END) AS pending', [ExpenseCategory::Uncategorised->value])
            ->groupBy('currency_code')->orderBy('currency_code')->get();
        if ($totals->isEmpty()) {
            return null;
        }

        return [
            'from' => $from, 'to' => $today->toDateString(), 'pending' => (int) $totals->sum('pending'),
            'totals' => array_values($totals->map(fn (object $total): array => [
                'currency' => $total->currency_code, 'amount' => (string) $total->gross,
                'count' => (int) $total->quantity, 'suppliers' => (int) $total->suppliers,
            ])->all()),
        ];
    }

    /**
     * Today's figures, each against something a reader can check.
     *
     * Billed today is compared with the same weekday last week rather than with
     * yesterday: a Monday is not a Sunday, and that comparison would mislead
     * every week.
     *
     * @return array{billed_today_minor: int, billed_last_week_minor: int, issued_today: int, credit_notes_today: int, valid_today: int, pending_today: int, invalid_today: int, attention_count: int, outstanding_minor: int, overdue_minor: int, overdue_count: int}
     */
    public function kpis(LegalEntity $legalEntity, CarbonImmutable $now): array
    {
        $all = $this->receivables->forLegalEntity($legalEntity);
        $today = $this->onDay($all, $now);
        $sales = $this->receivables->sales($today);

        $overall = $this->receivables->summarise($all->clone());

        return [
            'billed_today_minor' => $sales['billed_minor'],
            'billed_last_week_minor' => $this->receivables->sales($this->onDay($all, $now->subWeek()))['billed_minor'],
            'issued_today' => $sales['issued_count'],
            'credit_notes_today' => $today->clone()
                ->where('document_type', FiscalDocumentType::CreditNote)
                ->count(),
            'valid_today' => CurrentAgtState::matching($today->clone(), ['valid'])->count(),
            'pending_today' => CurrentAgtState::matching($today->clone(), [...CurrentAgtState::ACTIVE, 'contingency'])->count(),
            'invalid_today' => CurrentAgtState::matching($today->clone(), ['invalid', 'rejected', 'cancelled', 'failed'])->count(),
            'attention_count' => CurrentAgtState::matching($all->clone(), CurrentAgtState::ATTENTION)->count(),
            'outstanding_minor' => $overall['outstanding_minor'],
            'overdue_minor' => $overall['overdue_minor'],
            'overdue_count' => $overall['overdue_count'],
        ];
    }

    /**
     * Hoje already needs the grouped ledger to show debtors. Use the same
     * snapshot for the three balances and omit web-only AGT counters.
     *
     * @param  array{outstanding_minor: int, overdue_minor: int, overdue_count: int}  $collections
     * @return array{billed_today_minor: int, issued_today: int, outstanding_minor: int, overdue_minor: int, overdue_count: int}
     */
    public function mobileKpis(LegalEntity $legalEntity, CarbonImmutable $now, array $collections): array
    {
        $sales = $this->receivables->sales($this->onDay($this->receivables->forLegalEntity($legalEntity), $now));

        return [
            'billed_today_minor' => $sales['billed_minor'],
            'issued_today' => $sales['issued_count'],
            'outstanding_minor' => $this->receivables->netOutstanding($legalEntity, $collections['outstanding_minor']),
            'overdue_minor' => $collections['overdue_minor'],
            'overdue_count' => $collections['overdue_count'],
        ];
    }

    /**
     * The one document the page leads with, or null before anything is issued.
     *
     * @return array<string, mixed>|null
     */
    public function focus(LegalEntity $legalEntity, CarbonImmutable $now, bool $fiscalOnly = false): ?array
    {
        $issued = $this->receivables->forLegalEntity($legalEntity);

        $candidates = [
            'invalid' => fn (): ?FiscalDocument => CurrentAgtState::matching($issued->clone(), ['invalid', 'rejected', 'cancelled', 'failed'])
                ->latest('issued_at')
                ->latest('id')
                ->first(),
            'contingency' => fn (): ?FiscalDocument => CurrentAgtState::matching($issued->clone(), ['contingency'])
                ->latest('issued_at')
                ->latest('id')
                ->first(),
            'overdue' => fn (): ?FiscalDocument => $this->mostOverdue($legalEntity, $now),
            'latest' => fn (): ?FiscalDocument => $issued->clone()
                ->latest('issued_at')
                ->latest('id')
                ->first(),
        ];

        foreach ($candidates as $reason => $find) {
            if ($fiscalOnly && ! in_array($reason, ['invalid', 'contingency'], true)) {
                continue;
            }

            $document = $find();

            if ($document instanceof FiscalDocument) {
                return $this->present($document, $reason, $now);
            }
        }

        return null;
    }

    /**
     * Standing problems, counted, so the review can say what needs doing.
     *
     * @return array{attention_count: int, in_flight_count: int, overdue_count: int, drafts_open: int}
     */
    public function review(LegalEntity $legalEntity, int $overdueCount): array
    {
        $documents = FiscalDocument::query()->where('legal_entity_id', $legalEntity->id);

        return [
            'attention_count' => CurrentAgtState::matching($documents->clone(), CurrentAgtState::ATTENTION)->count(),
            'in_flight_count' => CurrentAgtState::matching($documents->clone(), CurrentAgtState::ACTIVE)->count(),
            'overdue_count' => $overdueCount,
            'drafts_open' => $documents->clone()->where('status', FiscalDocumentStatus::Draft)->count(),
        ];
    }

    /**
     * Sales documents dated in the current month, with their current balance.
     * Receipts and credit notes remain in the register but are not counted as
     * another sale. All aggregation remains scoped to the company currency.
     *
     * @return array{from: string, to: string, cleared: int, current: int, overdue: int, drafts: int, issued: int, total: int}
     */
    public function documentOverview(LegalEntity $legalEntity, CarbonImmutable $now): array
    {
        $from = $now->startOfMonth()->toDateString();
        $to = $now->toDateString();
        $range = [$from, $now->endOfDay()];
        $counts = $this->receivables->balanceCounts(
            $this->receivables->forLegalEntity($legalEntity)
                ->whereIn('document_type', ReceivablesQuery::billableTypes())
                ->whereBetween('document_date', $range),
        );
        $drafts = FiscalDocument::query()
            ->where('workspace_id', $legalEntity->workspace_id)
            ->where('legal_entity_id', $legalEntity->id)
            ->where('currency_code', $legalEntity->currency_code)
            ->whereIn('document_type', ReceivablesQuery::billableTypes())
            ->where('status', FiscalDocumentStatus::Draft)
            ->whereBetween('document_date', $range)
            ->count();
        $issued = array_sum($counts);

        return [
            'from' => $from,
            'to' => $to,
            ...$counts,
            'drafts' => $drafts,
            'issued' => $issued,
            'total' => $issued + $drafts,
        ];
    }

    /**
     * @return list<array{id:string,number:?string,customer:string,date:string,gross:int,balance:string}>
     */
    public function recentSales(LegalEntity $legalEntity, CarbonImmutable $now): array
    {
        $sales = $this->receivables->forLegalEntity($legalEntity)
            ->whereIn('document_type', ReceivablesQuery::billableTypes())
            ->where('document_date', '<=', $now->endOfDay())
            ->latest('document_date')->latest('issued_at')->latest('id')->limit(5);

        return array_values($this->receivables->withBalances($sales)->get()->map(function (FiscalDocument $document) use ($now): array {
            $balance = match (true) {
                $this->receivables->isReturnedByAgt($document) => 'review',
                $this->receivables->outstandingMinor($document) === 0 => 'cleared',
                $document->due_date && $document->due_date->toDateString() < $now->toDateString() => 'overdue',
                default => 'current',
            };

            return [
                'id' => $document->public_id, 'number' => $document->document_no, 'customer' => $document->customer_name,
                'date' => $document->document_date->toDateString(), 'gross' => $document->gross_total_minor, 'balance' => $balance,
            ];
        })->all());
    }

    /**
     * What was billed on each of the last days, oldest first, with quiet days
     * at zero so a chart spaces them truthfully.
     *
     * @return list<array{date: string, billed_minor: int}>
     */
    public function billingTrend(LegalEntity $legalEntity, CarbonImmutable $now, int $days = 60): array
    {
        $first = $now->subDays($days - 1)->startOfDay();
        $totals = $this->receivables->dailyBilled(
            $this->receivables->forLegalEntity($legalEntity)->whereBetween('document_date', [$first, $now->endOfDay()]),
        );

        return array_map(function (int $offset) use ($first, $totals): array {
            $date = $first->addDays($offset)->toDateString();

            return ['date' => $date, 'billed_minor' => $totals[$date] ?? 0];
        }, range(0, $days - 1));
    }

    /**
     * Who owes the most for the longest, and the age of all debt together.
     *
     * @return array{customers: list<array{customer_public_id: string|null, name: string, outstanding_minor: int, overdue_minor: int, document_count: int, oldest_days_past_due: int, buckets: array<string, int>, recently_reminded: bool}>, customer_count: int, totals: list<array{key: string, label: string, total_minor: int}>, outstanding_minor: int, overdue_minor: int, overdue_count: int}
     */
    public function collections(LegalEntity $legalEntity, int $limit = 4): array
    {
        $overview = $this->aging->overview($legalEntity, $limit);
        $shown = $overview['customers'];
        $recentlyReminded = $this->reminders->recentlyReminded($shown);

        return [
            ...$overview,
            'customers' => array_map(
                fn (array $row): array => [
                    'customer_public_id' => $row['customer_public_id'],
                    'name' => $row['name'],
                    'outstanding_minor' => $row['outstanding_minor'],
                    'overdue_minor' => $row['overdue_minor'],
                    'document_count' => $row['document_count'],
                    'oldest_days_past_due' => $row['oldest_days_past_due'],
                    'buckets' => $row['buckets'],
                    'recently_reminded' => in_array($row['customer_public_id'], $recentlyReminded, true),
                ],
                $shown,
            ),
        ];
    }

    /**
     * The tracked item that has run down the furthest below its reorder level,
     * or null when nothing is low. One item, because the page leads with what
     * to do next rather than with a list.
     *
     * @return array{name:string,quantity:int,scale:int,unit:string,reorder_level:int,supply:?string,suppliers:int,place:string,establishment:string}|null
     */
    public function lowStock(LegalEntity $legalEntity): ?array
    {
        $level = StockLevel::query()
            ->select('stock_levels.*')->with(['catalogueItem', 'establishment'])
            ->join('catalogue_items as watched', 'watched.id', '=', 'stock_levels.catalogue_item_id')
            ->where('stock_levels.legal_entity_id', $legalEntity->id)->where('stock_levels.workspace_id', $legalEntity->workspace_id)
            ->where('watched.legal_entity_id', $legalEntity->id)->where('watched.workspace_id', $legalEntity->workspace_id)
            ->whereHas('establishment', fn (Builder $query) => $query->where('is_active', true)
                ->where('legal_entity_id', $legalEntity->id)->where('workspace_id', $legalEntity->workspace_id))
            ->where('watched.tracks_stock', true)->where('watched.is_active', true)
            ->whereColumn('stock_levels.quantity_scale', 'watched.stock_scale')
            ->whereColumn('stock_levels.quantity_units', '<=', 'watched.reorder_level_units')
            ->orderByRaw('CASE WHEN stock_levels.quantity_units < 0 THEN 0 WHEN stock_levels.quantity_units = 0 THEN 1 ELSE 2 END')
            ->orderByRaw('1.0 * stock_levels.quantity_units / NULLIF(watched.reorder_level_units, 0)')
            ->orderBy('stock_levels.id')
            ->first();

        if (! $level instanceof StockLevel) {
            return null;
        }

        $source = $this->inventory->sources($legalEntity, [$level->catalogue_item_id])->get($level->catalogue_item_id);

        return [
            'name' => $level->catalogueItem->name,
            'supply' => $source?->public_id, 'suppliers' => (int) ($source->suppliers ?? 0),
            'scale' => $level->quantity_scale, 'place' => $level->establishment->public_id, 'establishment' => $level->establishment->name,
            'quantity' => $level->quantity_units,
            'unit' => $level->catalogueItem->unit_of_measure,
            'reorder_level' => (int) $level->catalogueItem->reorder_level_units,
        ];
    }

    /**
     * @param  Builder<FiscalDocument>  $query
     * @return Builder<FiscalDocument>
     */
    private function onDay(Builder $query, CarbonImmutable $day): Builder
    {
        // Full instants rather than a date string, for the same reason the
        // analytics periods use them: document_date carries a time on some
        // drivers, and a bare date would drop the end of the day.
        return $query->clone()->whereBetween('document_date', [$day->startOfDay(), $day->endOfDay()]);
    }

    private function mostOverdue(LegalEntity $legalEntity, CarbonImmutable $now): ?FiscalDocument
    {
        // The oldest due dates first, a bounded handful: one of them is almost
        // always still owed, and scanning every past-due invoice to find it
        // would load the whole ledger for one card.
        return $this->receivables
            ->withBalances($this->receivables->forLegalEntity($legalEntity))
            ->whereIn('document_type', ReceivablesQuery::owableTypes())
            ->whereNotNull('due_date')
            ->where('due_date', '<', $now->toDateString())
            ->orderBy('due_date')
            ->limit(25)
            ->get()
            ->first(fn (FiscalDocument $document): bool => $this->receivables->outstandingMinor($document) > 0);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(FiscalDocument $document, string $reason, CarbonImmutable $now): array
    {
        return ['reason' => $reason, ...$this->snapshot->describe($document, $now)];
    }
}
