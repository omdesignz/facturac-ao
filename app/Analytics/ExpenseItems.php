<?php

namespace App\Analytics;

use App\Actions\ManageExpenseItems;
use App\Actions\PurchaseSuggestions;
use App\Billing\SubscriptionAccess;
use App\CatalogueItemType;
use App\Models\CatalogueItem;
use App\Models\Establishment;
use App\Models\Expense;
use App\Models\ExpenseItem;
use App\Models\LegalEntity;
use App\Models\SupplyItem;
use App\SubscriptionFeature;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final readonly class ExpenseItems
{
    public function __construct(private ManageExpenseItems $items, private SubscriptionAccess $access) {}

    /** @return array<string,mixed> */
    public function forExpense(LegalEntity $company, string $expense): array
    {
        $record = $company->expenses()->where('workspace_id', $company->workspace_id)->where('public_id', $expense)
            ->with(['supplier', 'items.supplyItem.catalogueItem', 'items.stockMovement.establishment'])->firstOrFail();
        $lines = $record->items->sortBy('position');
        $inventory = Gate::allows('create', CatalogueItem::class) && $this->access->allows($company->workspace_id, SubscriptionFeature::Inventory);

        return [
            'company' => $company->public_id,
            'expense' => [
                'id' => $record->public_id, 'number' => $record->document_no, 'type' => $record->document_type,
                'currency' => $record->currency_code, 'date' => $record->document_date->toDateString(),
                'net' => $record->net_total_minor, 'remaining' => $record->net_total_minor - $lines->sum('net_minor'),
                'revision' => $record->items_revision,
                'supplier' => ['id' => $record->supplier->public_id, 'name' => $record->supplier->name, 'nif' => $record->supplier->tax_identification_number],
            ],
            'lines' => $lines->map(function (ExpenseItem $line) use ($record, $company, $inventory): array {
                $item = $line->supplyItem;
                $catalogue = $item->catalogueItem;
                $tracked = $catalogue && $item->matches($catalogue) && $catalogue->tracks_stock
                    && $catalogue->is_active && $item->type === CatalogueItemType::Product;
                $currency = $company->currency_code === $record->currency_code && $catalogue?->currency_code === $record->currency_code;
                $eligible = $inventory && $tracked && $currency && $line->received_at === null && $this->items->stockAmounts($line, $catalogue) !== null;

                return [
                    'id' => $line->public_id, 'position' => $line->position, 'source' => $line->suggestion_key ? 'invoice' : 'manual',
                    'item' => $item->public_id, 'name' => $item->name, 'unit' => $item->unit, 'type' => $item->type->value,
                    'quantity' => $line->quantity_milli, 'pack' => $line->pack_milli, 'base' => $line->base_milli, 'net' => $line->net_minor,
                    'receive' => $eligible ? $catalogue->public_id : null,
                    'blocked' => ! $eligible && $tracked && ! $line->received_at ? match (true) {
                        ! $currency => 'Moeda diferente da do stock',
                        ! $inventory => 'Entrada indisponível neste plano ou perfil',
                        default => 'Reveja a precisão e o custo por unidade',
                    } : null,
                    'received' => $line->received_at?->setTimezone('Africa/Luanda')->toDateString(),
                    'place' => $line->stockMovement?->establishment->name,
                ];
            })->values(),
            'places' => $inventory ? $this->places($company) : [],
            'suggestions' => $this->suggestions($record),
            'options' => $this->options($company),
        ];
    }

    /** @return list<array{id:string,name:string}> */
    public function places(LegalEntity $company): array
    {
        return array_values($company->establishments()->where('workspace_id', $company->workspace_id)->where('is_active', true)
            ->orderByDesc('is_head_office')->orderBy('name')->get()
            ->map(fn (Establishment $place): array => ['id' => $place->public_id, 'name' => $place->name])->all());
    }

    /** Only recommend a repeat match if that supplier's code, description, unit, purchase item and pack conversion agree throughout.
     * @return list<array<string,mixed>>
     */
    private function suggestions(Expense $record): array
    {
        $hints = $record->item_suggestions ?? [];
        if ($hints === []) {
            return [];
        }
        $used = $record->items->pluck('position')->all();
        $hints = array_filter($hints, fn (array $hint): bool => ! in_array($hint['position'], $used, true));
        $keys = array_map(fn (array $hint): string => PurchaseSuggestions::key($hint), $hints);
        $known = DB::table('expense_items as l')->join('expenses as e', 'l.expense_id', '=', 'e.id')
            ->join('supply_items as s', 'l.supply_item_id', '=', 's.id')
            ->where('l.workspace_id', $record->workspace_id)->where('l.legal_entity_id', $record->legal_entity_id)
            ->where('e.supplier_id', $record->supplier_id)->whereIn('l.suggestion_key', $keys)
            ->select(['l.suggestion_key', 'l.pack_milli', 's.public_id', 's.name', 's.unit', 's.type'])->distinct()->get()->groupBy('suggestion_key');

        $result = [];
        foreach ($hints as $hint) {
            $matches = $known->get(PurchaseSuggestions::key($hint));
            $match = $matches?->count() === 1 ? $matches->first() : null;
            $result[] = $hint + ['match' => $match ? [
                'id' => $match->public_id, 'name' => $match->name, 'unit' => $match->unit, 'type' => $match->type, 'target' => 'supply',
                'pack' => (int) $match->pack_milli, 'code' => null,
            ] : null];
        }

        return $result;
    }

    /** @return list<array<string,mixed>> */
    public function options(LegalEntity $company, string $search = '', ?SupplyItem $link = null): array
    {
        $items = $company->supplyItems()->where('workspace_id', $company->workspace_id);
        $pattern = '%'.$search.'%';
        $existing = $link ? [] : (clone $items)->with('catalogueItem')->whereHas('purchases')
            ->when($search !== '', fn ($q) => $q->where(function ($nested) use ($pattern): void {
                $nested->whereSearchLike('name', $pattern);
                $nested->orWhereHas('catalogueItem', fn ($query) => $query->whereSearchLike('code', $pattern));
            }))
            ->orderBy('name')->orderBy('id')->limit(24)->get()->map(fn (SupplyItem $item): array => [
                'id' => $item->public_id, 'name' => $item->name, 'unit' => $item->unit, 'target' => 'supply',
                'code' => $item->catalogueItem?->code, 'type' => $item->type->value,
            ])->all();

        $catalogue = $company->catalogueItems()->where('workspace_id', $company->workspace_id)->where('is_active', true)
            ->whereNotIn('id', $items->whereNotNull('catalogue_item_id')
                ->when(! $link, fn ($q) => $q->whereHas('purchases'))->select('catalogue_item_id'))
            ->when($link, fn ($q) => $q->where('type', $link->type)->where('unit_of_measure', $link->unit))
            ->when($search !== '', fn ($q) => $q->where(function ($nested) use ($pattern): void {
                $nested->whereSearchLike('name', $pattern)->orWhereSearchLike('code', $pattern);
            }))
            ->orderBy('name')->orderBy('id')->limit(24)->get()->map(fn (CatalogueItem $item): array => [
                'id' => $item->public_id, 'name' => $item->name, 'unit' => $item->unit_of_measure, 'target' => 'catalogue',
                'code' => $item->code, 'type' => $item->type->value,
            ])->all();

        return [...$existing, ...$catalogue];
    }
}
