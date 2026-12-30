<?php

namespace App\Actions;

use App\Billing\SubscriptionAccess;
use App\CatalogueItemType;
use App\Fiscal\Calculation\FiscalCalculator;
use App\Models\CatalogueItem;
use App\Models\Expense;
use App\Models\ExpenseItem;
use App\Models\LegalEntity;
use App\Models\StockLevel;
use App\Models\SupplyItem;
use App\Models\User;
use App\StockMovementType;
use App\SubscriptionFeature;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class ManageExpenseItems
{
    public function __construct(private FiscalCalculator $numbers, private RecordStockMovement $stock, private SubscriptionAccess $access) {}

    /** @param array<string,mixed> $input */
    public function record(LegalEntity $company, User $actor, string $expense, array $input): void
    {
        DB::transaction(function () use ($company, $actor, $expense, $input): void {
            $locked = $this->company($company, $actor);
            $record = $this->expense($locked, $expense, (int) $input['revision']);
            $position = (int) $input['position'];
            if ($record->items()->where('position', $position)->exists()) {
                throw ValidationException::withMessages(['position' => 'Esta linha já está associada a um artigo.']);
            }
            if ($record->items()->count() >= 250) {
                throw ValidationException::withMessages(['position' => 'Já associou 250 linhas a esta despesa.']);
            }

            $hint = collect($record->item_suggestions ?? [])->firstWhere('position', $position);
            if (($input['source'] === 'invoice') !== ($hint !== null)) {
                throw ValidationException::withMessages(['position' => 'Reveja as linhas da factura e seleccione uma linha disponível.']);
            }
            $net = $hint['net'] ?? (int) $input['net_minor'];
            $remaining = $record->net_total_minor - (int) $record->items()->sum('net_minor');
            if ($net < 1 || $net > $remaining) {
                throw ValidationException::withMessages(['net_minor' => 'O valor das linhas não pode ultrapassar o total sem impostos da despesa.']);
            }
            $quantity = $hint['quantity'] ?? $this->numbers->parseDecimal($input['quantity'], 3);
            $pack = $this->numbers->parseDecimal($input['pack'], 3);
            [$base, $remainder] = BigInteger::of($quantity)->multipliedBy($pack)->quotientAndRemainder(1000);
            if ($quantity < 1 || $quantity > 100_000_000_000) {
                throw ValidationException::withMessages(['quantity' => 'Indique uma quantidade entre 0,001 e 100 000 000.']);
            }
            if ($pack < 1 || $pack > 100_000_000_000 || ! $remainder->isZero() || $base->isGreaterThan(100_000_000_000)) {
                throw ValidationException::withMessages(['pack' => 'Confirme a conversão. A quantidade final admite até três casas decimais e 100 000 000 de unidades.']);
            }

            $item = $this->resolve($locked, $input);
            $line = $record->items()->create([
                'workspace_id' => $locked->workspace_id, 'legal_entity_id' => $locked->id, 'supply_item_id' => $item->id,
                'recorded_by' => $actor->id, 'position' => $position, 'suggestion_key' => $hint ? PurchaseSuggestions::key($hint) : null,
                'quantity_milli' => $quantity, 'pack_milli' => $pack, 'base_milli' => $base->toInt(), 'net_minor' => $net,
            ]);
            $this->changed($record, $actor, $line, 'expense.item_recorded');
        }, attempts: 3);
    }

    /**
     * Called inside the import transaction, after locking the company. A retry
     * must match the saved positions exactly. It can never amend an expense.
     *
     * @param  array<string,mixed>  $capture
     */
    public function recordReviewed(LegalEntity $company, User $actor, Expense $expense, array $capture): void
    {
        Gate::forUser($actor)->authorize('viewPurchases', $company);
        if ($expense->legal_entity_id !== $company->id || $expense->workspace_id !== $company->workspace_id
            || $capture['confirmed'] !== true || $expense->item_suggestions !== null
            || array_sum(array_column($capture['lines'], 'net_minor')) !== $expense->net_total_minor) {
            throw ValidationException::withMessages(['capture' => 'Confirme as linhas e faça coincidir a soma com o total sem impostos da AGT.']);
        }

        $positions = [];
        foreach ($capture['lines'] as $index => $line) {
            $quantity = $this->numbers->parseDecimal($line['quantity'], 3);
            if ($quantity < 1 || $quantity > 100_000_000_000) {
                throw ValidationException::withMessages(['capture' => 'Confirme a quantidade da linha '.($index + 1).'.']);
            }
            $item = $this->resolve($company, [...$line, 'target' => 'new'], reuse: true);
            $positions[] = [
                'supply_item_id' => $item->id, 'position' => $index + 1, 'quantity_milli' => $quantity,
                'pack_milli' => 1000, 'base_milli' => $quantity, 'net_minor' => $line['net_minor'],
            ];
        }
        if (! $expense->wasRecentlyCreated) {
            $saved = $expense->items()->orderBy('position')->get()
                ->map(fn (ExpenseItem $item): array => $item->only(array_keys($positions[0])))->all();
            if ($saved !== $positions) {
                throw ValidationException::withMessages(['items' => 'Esta despesa já existe com outras linhas. Consulte novamente a Caixa AGT.']);
            }

            return;
        }

        foreach ($positions as $position) {
            $expense->items()->create([
                ...$position, 'workspace_id' => $company->workspace_id,
                'legal_entity_id' => $company->id, 'recorded_by' => $actor->id,
            ]);
        }
        $expense->increment('items_revision');
        activity()->performedOn($expense)->causedBy($actor)->event('expense.lines_reviewed')
            ->withProperties(['workspace_id' => $company->workspace_id, 'source' => $capture['source'], 'count' => count($positions)])
            ->log('Artigos conferidos durante a importação');
    }

    /** @param array<string,mixed> $input */
    private function resolve(LegalEntity $company, array $input, bool $reuse = false): SupplyItem
    {
        $items = $company->supplyItems()->where('workspace_id', $company->workspace_id);
        if ($input['target'] === 'supply') {
            return $items->where('public_id', $input['item'])->firstOrFail();
        }
        if ($input['target'] === 'catalogue') {
            $catalogue = $this->catalogue($company, $input['item']);
            $found = $items->where('catalogue_item_id', $catalogue->id)->first();
            if ($found) {
                if (! $found->matches($catalogue)) {
                    throw ValidationException::withMessages(['item' => 'A unidade ou o tipo do artigo mudou. Reveja o catálogo.']);
                }

                return $found;
            }

            return $company->supplyItems()->create([
                'workspace_id' => $company->workspace_id, 'catalogue_item_id' => $catalogue->id,
                'name' => $catalogue->name, 'unit' => $catalogue->unit_of_measure, 'type' => $catalogue->type,
                'identity' => hash('sha256', 'catalogue:'.$catalogue->public_id),
            ]);
        }

        $name = Str::squish($input['name']);
        $unit = Str::upper(Str::squish($input['unit']));
        $type = CatalogueItemType::from($input['type']);
        if ($name === '' || $unit === '' || mb_strlen($unit) > 20) {
            throw ValidationException::withMessages(['name' => 'Indique o nome e a unidade do artigo.']);
        }
        $identity = SupplyItem::identity($name, $unit, $type);
        $existing = $items->where('identity', $identity)->first();
        if (! $reuse && $existing?->purchases()->exists()) {
            throw ValidationException::withMessages(['name' => 'Já existe um artigo de compra com este nome e unidade. Seleccione-o na lista.']);
        }

        return $existing ?? $company->supplyItems()->create([
            'workspace_id' => $company->workspace_id, 'name' => $name, 'unit' => $unit, 'type' => $type, 'identity' => $identity,
        ]);
    }

    public function link(LegalEntity $company, User $actor, string $supply, string $catalogue): void
    {
        DB::transaction(function () use ($company, $actor, $supply, $catalogue): void {
            $locked = $this->company($company, $actor);
            $item = $locked->supplyItems()->where('workspace_id', $locked->workspace_id)->where('public_id', $supply)->lockForUpdate()->firstOrFail();
            $target = $this->catalogue($locked, $catalogue);
            Gate::forUser($actor)->authorize('update', $target);
            if ($item->catalogue_item_id !== null || ! $item->matches($target)
                || $locked->supplyItems()->where('catalogue_item_id', $target->id)->exists()) {
                throw ValidationException::withMessages(['catalogue' => 'Escolha um artigo livre do mesmo tipo e com a mesma unidade de medida.']);
            }
            $item->catalogueItem()->associate($target);
            $item->save();
            activity()->performedOn($item)->causedBy($actor)->event('supply.linked')
                ->withProperties(['workspace_id' => $locked->workspace_id, 'catalogue' => $target->public_id])->log('Artigo ligado ao catálogo');
        }, attempts: 3);
    }

    public function remove(LegalEntity $company, User $actor, string $expense, string $line, int $revision): void
    {
        DB::transaction(function () use ($company, $actor, $expense, $line, $revision): void {
            $locked = $this->company($company, $actor);
            $record = $this->expense($locked, $expense, $revision);
            $entry = $this->unreceived($record, $line);
            $entry->delete();
            $this->changed($record, $actor, $entry, 'expense.item_removed');
        }, attempts: 3);
    }

    public function receive(LegalEntity $company, User $actor, string $expense, string $line, int $revision, string $catalogue, string $establishment): void
    {
        DB::transaction(function () use ($company, $actor, $expense, $line, $revision, $catalogue, $establishment): void {
            $locked = $this->company($company, $actor);
            $this->access->require($locked->workspace_id, SubscriptionFeature::Inventory);
            $record = $this->expense($locked, $expense, $revision);
            $entry = $this->unreceived($record, $line);
            $item = $this->catalogue($locked, $catalogue);
            Gate::forUser($actor)->authorize('update', $item);
            $place = $locked->establishments()->where('workspace_id', $locked->workspace_id)->where('is_active', true)
                ->where('public_id', $establishment)->firstOrFail();

            if ($item->id !== $entry->supplyItem->catalogue_item_id || ! $entry->supplyItem->matches($item)
                || ! $item->tracks_stock || $item->type !== CatalogueItemType::Product
                || $item->currency_code !== $record->currency_code || $locked->currency_code !== $record->currency_code) {
                throw ValidationException::withMessages(['catalogue' => 'Verifique o artigo, a unidade, a moeda e o controlo de stock.']);
            }
            $level = StockLevel::query()->where('catalogue_item_id', $item->id)->where('establishment_id', $place->id)->lockForUpdate()->first();
            $amounts = $this->stockAmounts($entry, $item);
            if (! $amounts || ($level && $level->quantity_scale !== $item->stock_scale)) {
                throw ValidationException::withMessages(['catalogue' => 'A precisão ou o valor da linha não permite esta entrada directa. Reveja o stock.']);
            }

            $movement = $this->stock->execute(
                item: $item, establishment: $place, type: StockMovementType::Purchase, quantityUnits: $amounts['quantity'],
                actor: $actor, unitCostMicros: $amounts['cost'], reference: $record->document_no.' · '.$entry->position,
            );
            $entry->stockMovement()->associate($movement);
            $entry->received_at = now();
            $entry->save();
            $this->changed($record, $actor, $entry, 'expense.item_received');
        }, attempts: 3);
    }

    /** The stock book prices one base unit in millionths of a minor currency unit.
     * @return array{quantity:int,cost:int}|null
     */
    public function stockAmounts(ExpenseItem $entry, CatalogueItem $item): ?array
    {
        if ($item->stock_scale > 6 || $entry->base_milli < 1) {
            return null;
        }
        [$units, $remainder] = BigInteger::of($entry->base_milli)->multipliedBy(10 ** $item->stock_scale)->quotientAndRemainder(1000);
        $cost = BigInteger::of($entry->net_minor)->multipliedBy(1_000_000_000)->dividedBy($entry->base_milli, RoundingMode::HalfUp);
        if (! $remainder->isZero() || $cost->isZero() || $cost->isGreaterThan(10_000_000_000_000_000)) {
            return null;
        }

        return ['quantity' => $units->toInt(), 'cost' => $cost->toInt()];
    }

    private function catalogue(LegalEntity $company, string $publicId): CatalogueItem
    {
        return $company->catalogueItems()->where('workspace_id', $company->workspace_id)
            ->where('public_id', $publicId)->where('is_active', true)->lockForUpdate()->firstOrFail();
    }

    private function company(LegalEntity $company, User $actor): LegalEntity
    {
        $locked = LegalEntity::query()->where('workspace_id', $actor->current_workspace_id)->lockForUpdate()->findOrFail($company->id);
        Gate::forUser($actor)->authorize('viewPurchases', $locked);

        return $locked;
    }

    private function expense(LegalEntity $company, string $id, int $revision): Expense
    {
        $record = $company->expenses()->where('workspace_id', $company->workspace_id)->where('public_id', $id)->lockForUpdate()->firstOrFail();
        if ($record->items_revision !== $revision) {
            throw ValidationException::withMessages(['revision' => 'As linhas mudaram. Actualize a despesa e volte a conferir.']);
        }

        return $record;
    }

    private function unreceived(Expense $expense, string $id): ExpenseItem
    {
        $item = $expense->items()->where('public_id', $id)->lockForUpdate()->firstOrFail();
        if ($item->received_at !== null) {
            throw ValidationException::withMessages(['line' => 'Esta linha já deu entrada no stock. Consulte os movimentos do artigo.']);
        }

        return $item;
    }

    private function changed(Expense $expense, User $actor, ExpenseItem $entry, string $event): void
    {
        $expense->items_revision++;
        $expense->save();
        activity()->performedOn($expense)->causedBy($actor)->event($event)
            ->withProperties(['workspace_id' => $expense->workspace_id, 'line' => $entry->public_id, 'item' => $entry->supplyItem->public_id])
            ->log('Artigos da despesa actualizados');
    }
}
