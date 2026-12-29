<?php

namespace App\Analytics;

use App\CatalogueItemType;
use App\Models\CatalogueItem;
use App\Models\ExpenseItem;
use App\Models\LegalEntity;
use App\Models\SupplyItem;
use Brick\Math\BigInteger;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use stdClass;

final readonly class SupplyHistory
{
    public function __construct(private ExpenseItems $items) {}

    /** @param array<string,mixed> $filters
     * @return array<string,mixed>
     */
    public function index(LegalEntity $company, array $filters): array
    {
        $supplier = isset($filters['supplier']) ? $company->suppliers()->where('workspace_id', $company->workspace_id)
            ->where('public_id', $filters['supplier'])->firstOrFail() : null;
        $mode = $filters['filter'] ?? 'all';
        $place = $filters['place'] ?? null;
        $search = trim($filters['search'] ?? '');
        $pattern = '%'.$search.'%';
        $base = $this->purchases($company)->when($supplier, fn (Builder $q) => $q->where('s.id', $supplier->id));
        $groups = (clone $base)->selectRaw('l.supply_item_id, COUNT(DISTINCT e.supplier_id) as suppliers, COUNT(DISTINCT e.id) as invoices, MAX(e.document_date) as purchased')
            ->groupBy('l.supply_item_id');
        $low = $this->levels($company, $place)->join('supply_items as si', 'si.catalogue_item_id', '=', 'b.catalogue_item_id')
            ->where('si.legal_entity_id', $company->id)->where('si.workspace_id', $company->workspace_id)
            ->whereColumn('si.unit', 'c.unit_of_measure')->whereColumn('si.type', 'c.type')
            ->whereColumn('b.quantity_units', '<=', 'c.reorder_level_units')
            ->selectRaw('b.catalogue_item_id, COUNT(*) as places')->groupBy('b.catalogue_item_id');

        $rows = DB::table('supply_items as i')->joinSub($groups, 'g', 'g.supply_item_id', '=', 'i.id')
            ->leftJoinSub($low, 'lo', 'lo.catalogue_item_id', '=', 'i.catalogue_item_id')
            ->where('i.workspace_id', $company->workspace_id)->where('i.legal_entity_id', $company->id)
            ->when($mode === 'low', fn (Builder $q) => $q->whereNotNull('lo.catalogue_item_id'))
            ->when(in_array($mode, ['product', 'service'], true), fn (Builder $q) => $q->where('i.type', $mode))
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $matches) => $matches
                ->whereSearchLike('i.name', $pattern)
                ->orWhereIn('i.id', (clone $base)->select('l.supply_item_id')
                    ->where(fn (Builder $q) => $q->whereSearchLike('s.name', $pattern)->orWhereSearchLike('s.tax_identification_number', $pattern)))
                ->orWhereIn('i.catalogue_item_id', $company->catalogueItems()->select('id')->whereSearchLike('code', $pattern))))
            ->orderByDesc('g.purchased')->orderBy('i.name')->orderBy('i.id')
            ->paginate(18, ['i.id', 'i.public_id', 'i.name', 'i.unit', 'i.type', 'lo.places', 'g.invoices', 'g.suppliers', 'g.purchased'])->withQueryString();

        $recent = $base->whereIn('l.supply_item_id', $rows->getCollection()->pluck('id'))
            ->select(['l.supply_item_id', 'e.currency_code', 'e.document_date', 's.name', 's.tax_identification_number'])
            ->selectRaw('SUM(l.base_milli) as base_milli, SUM(l.net_minor) as net_minor')
            ->groupBy('l.supply_item_id', 'e.currency_code', 'e.document_date', 'e.id', 's.name', 's.tax_identification_number', 'l.pack_milli')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY l.supply_item_id, e.currency_code ORDER BY e.document_date DESC, e.id DESC, MAX(l.position) DESC) as sequence_no');
        $last = DB::query()->fromSub($recent, 'p')->where('sequence_no', 1)->orderBy('currency_code')->get()->groupBy('supply_item_id');

        return [
            'company' => $company->public_id, 'search' => $search, 'filter' => $mode, 'place' => $place, 'places' => $this->items->places($company),
            'supplier' => $supplier ? ['id' => $supplier->public_id, 'name' => $supplier->name, 'nif' => $supplier->tax_identification_number] : null,
            'rows' => $rows->through(fn (stdClass $row): array => [
                'id' => $row->public_id, 'name' => $row->name, 'unit' => $row->unit, 'type' => $row->type,
                'low' => (int) $row->places, 'suppliers' => (int) $row->suppliers, 'invoices' => (int) $row->invoices,
                'last' => $last->get($row->id, collect())->map(fn (stdClass $cost): array => [
                    'date' => $cost->document_date, 'supplier' => $cost->name ?? $cost->tax_identification_number,
                    'net' => (int) $cost->net_minor, 'base' => (int) $cost->base_milli, 'currency' => $cost->currency_code,
                ])->values(),
            ]),
        ];
    }

    /** @return array<string,mixed> */
    public function detail(LegalEntity $company, SupplyItem $item, ?string $place): array
    {
        $catalogue = $item->catalogueItem;
        $locations = $catalogue && $item->matches($catalogue) ? $this->levels($company)
            ->where('b.catalogue_item_id', $catalogue->id)->orderBy('p.name')
            ->get(['p.public_id', 'p.name', 'b.quantity_units', 'b.quantity_scale', 'c.reorder_level_units'])
            ->map(fn (stdClass $level): array => [
                'id' => $level->public_id, 'name' => $level->name, 'units' => (string) $level->quantity_units, 'scale' => (int) $level->quantity_scale,
                'threshold' => $level->reorder_level_units !== null ? (string) $level->reorder_level_units : null,
                'low' => $level->reorder_level_units !== null && $level->quantity_units <= $level->reorder_level_units,
            ])->sortByDesc('low')->values()->all() : [];
        $today = now('Africa/Luanda')->startOfDay();
        $history = $item->purchases()->where('expense_items.workspace_id', $company->workspace_id)
            ->join('expenses', 'expenses.id', '=', 'expense_items.expense_id')->select('expense_items.*')
            ->with(['expense.supplier', 'stockMovement.establishment'])
            ->orderByDesc('expenses.document_date')->orderByDesc('expenses.id')->orderByDesc('expense_items.position')
            ->paginate(20)->withQueryString();

        return [
            'company' => $company->public_id, 'today' => $today->toDateString(), 'recentFrom' => $today->copy()->subDays(89)->toDateString(),
            'currency' => $company->currency_code, 'place' => $place,
            'item' => [
                'id' => $item->public_id, 'name' => $item->name, 'type' => $item->type->value, 'unit' => $item->unit,
                'catalogue' => $catalogue ? ['code' => $catalogue->code, 'active' => $catalogue->is_active && $item->matches($catalogue),
                    'tracked' => $catalogue->tracks_stock, 'hasThreshold' => $catalogue->reorder_level_units !== null] : null,
            ],
            'levels' => $locations,
            'options' => ! $catalogue && Gate::allows('create', CatalogueItem::class) ? $this->items->options($company, link: $item) : null,
            'offers' => $this->comparison($company, $item),
            'history' => $history->through(fn (ExpenseItem $line): array => [
                'id' => $line->public_id, 'expense' => $line->expense->public_id, 'number' => $line->expense->document_no, 'type' => $line->expense->document_type,
                'date' => $line->expense->document_date->toDateString(), 'supplier' => $line->expense->supplier->name ?? $line->expense->supplier->tax_identification_number,
                'currency' => $line->expense->currency_code, 'pack' => $line->pack_milli, 'quantity' => $line->quantity_milli,
                'base' => $line->base_milli, 'net' => $line->net_minor, 'received' => $line->stockMovement?->establishment->name,
            ]),
        ];
    }

    /** Each package size has a separate last price. Multiple matching lines on one invoice form a single observation.
     * @return list<array<string,mixed>>
     */
    private function comparison(LegalEntity $company, SupplyItem $item): array
    {
        $fields = ['s.public_id', 's.name', 's.tax_identification_number', 'e.currency_code', 'e.document_date', 'e.id', 'e.public_id as invoice', 'l.pack_milli'];
        $rows = $this->purchases($company)->where('l.supply_item_id', $item->id)
            ->select($fields)->selectRaw('SUM(l.net_minor) as net, SUM(l.base_milli) as base')
            ->groupBy('s.public_id', 's.name', 's.tax_identification_number', 'e.currency_code', 'e.document_date', 'e.id', 'e.public_id', 'l.pack_milli')
            ->orderByDesc('e.document_date')->orderByDesc('e.id')->orderBy('l.pack_milli')->cursor();

        $offers = [];
        foreach ($rows as $row) {
            $key = $row->public_id.'|'.$row->currency_code.'|'.$row->pack_milli;
            $sample = ['date' => $row->document_date, 'expense' => $row->invoice, 'net' => (int) $row->net, 'base' => (int) $row->base];
            if (! isset($offers[$key])) {
                $offers[$key] = [
                    'id' => $row->public_id, 'name' => $row->name, 'nif' => $row->tax_identification_number, 'pack' => (int) $row->pack_milli,
                    'currency' => $row->currency_code, 'last' => $sample, 'previous' => null, 'count' => 0, 'net' => '0', 'base' => '0',
                ];
            } elseif ($offers[$key]['previous'] === null) {
                $offers[$key]['previous'] = $sample;
            }
            $offers[$key]['count']++;
            $offers[$key]['net'] = (string) BigInteger::of($offers[$key]['net'])->plus((string) $row->net);
            $offers[$key]['base'] = (string) BigInteger::of($offers[$key]['base'])->plus((string) $row->base);
        }

        return array_values($offers);
    }

    /** @param list<int> $catalogueIds
     * @return Collection<int,stdClass>
     */
    public function sources(LegalEntity $company, array $catalogueIds): Collection
    {
        if ($catalogueIds === [] || ! Gate::allows('viewPurchases', $company)) {
            return collect();
        }

        return $this->purchases($company)->join('supply_items as i', 'l.supply_item_id', '=', 'i.id')
            ->join('catalogue_items as c', 'i.catalogue_item_id', '=', 'c.id')
            ->whereIn('i.catalogue_item_id', $catalogueIds)->whereColumn('c.unit_of_measure', 'i.unit')
            ->whereColumn('c.type', 'i.type')->where('c.legal_entity_id', $company->id)->where('c.workspace_id', $company->workspace_id)
            ->select(['i.public_id', 'i.catalogue_item_id'])->selectRaw('COUNT(DISTINCT s.id) as suppliers')
            ->groupBy('i.public_id', 'i.catalogue_item_id')->get()->keyBy('catalogue_item_id');
    }

    private function purchases(LegalEntity $company): Builder
    {
        return DB::table('expense_items as l')->join('expenses as e', 'l.expense_id', '=', 'e.id')
            ->join('suppliers as s', 'e.supplier_id', '=', 's.id')
            ->where('l.workspace_id', $company->workspace_id)->where('l.legal_entity_id', $company->id)
            ->where('e.workspace_id', $company->workspace_id)->where('e.legal_entity_id', $company->id)
            ->where('s.workspace_id', $company->workspace_id)->where('s.legal_entity_id', $company->id);
    }

    private function levels(LegalEntity $company, ?string $place = null): Builder
    {
        return DB::table('stock_levels as b')->join('catalogue_items as c', 'b.catalogue_item_id', '=', 'c.id')
            ->join('establishments as p', 'b.establishment_id', '=', 'p.id')
            ->where('b.workspace_id', $company->workspace_id)->where('b.legal_entity_id', $company->id)
            ->where('p.workspace_id', $company->workspace_id)->where('p.legal_entity_id', $company->id)->where('p.is_active', true)
            ->where('c.workspace_id', $company->workspace_id)->where('c.legal_entity_id', $company->id)
            ->where('c.type', CatalogueItemType::Product->value)->where('c.tracks_stock', true)->where('c.is_active', true)
            ->whereColumn('b.quantity_scale', 'c.stock_scale')->when($place, fn (Builder $q) => $q->where('p.public_id', $place));
    }
}
