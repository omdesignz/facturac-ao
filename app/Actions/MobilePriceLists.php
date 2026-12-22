<?php

namespace App\Actions;

use App\Http\Requests\AssignMobilePriceListRequest;
use App\Http\Requests\SaveMobilePriceListRequest;
use App\Http\Requests\SaveMobilePricesRequest;
use App\Models\Customer;
use App\Models\LegalEntity;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\User;
use App\Support\MobileRevision;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class MobilePriceLists
{
    public function __construct(private MobileRevision $revision, private MobileRequests $requests) {}

    /** @return Builder<PriceList> */
    public function query(LegalEntity $entity): Builder
    {
        return PriceList::query()->where('workspace_id', $entity->workspace_id)->where('legal_entity_id', $entity->id);
    }

    /** The web can edit child prices without touching the parent timestamp. */
    public function version(PriceList $list): string
    {
        $items = $list->items()->orderBy('catalogue_item_id')->toBase()->get(['catalogue_item_id', 'unit_price_minor', 'currency_code', 'note']);
        $customers = $list->customers()->orderBy('id')->pluck('id');

        return $this->revision->for('price-list', [$list->public_id, $list->name, $list->description, $list->currency_code, $list->is_default, $list->is_active, $items, $customers]);
    }

    private function conflict(): never
    {
        throw new HttpResponseException(response()->json(['error' => ['code' => 'PRICE_LIST_CHANGED', 'message' => 'A tabela ou os clientes mudaram. Actualize antes de continuar.']], 409));
    }

    private function lock(LegalEntity $entity, string $id): PriceList
    {
        return $this->query($entity)->where('public_id', $id)->lockForUpdate()->firstOrFail();
    }

    private function check(PriceList $list, string $expected): void
    {
        if (! hash_equals($this->version($list), $expected)) {
            $this->conflict();
        }
    }

    public function save(LegalEntity $entity, User $user, SaveMobilePriceListRequest $request, ?string $id): string
    {
        $data = $request->safe()->only(['name', 'description', 'is_default', 'is_active']);
        $write = function () use ($id, $request, $entity, $data): string {
            LegalEntity::query()->whereKey($entity->id)->lockForUpdate()->firstOrFail();
            $list = $id === null ? new PriceList(['workspace_id' => $entity->workspace_id, 'legal_entity_id' => $entity->id, 'currency_code' => $entity->currency_code, 'is_default' => false]) : $this->lock($entity, $id);
            if ($list->exists) {
                if ($list->name === $data['name'] && $list->description === $data['description'] && $list->is_default === (bool) $data['is_default'] && $list->is_active === (bool) $data['is_active']) {
                    return $list->public_id;
                }
                $this->check($list, $request->validated('expected_version'));
            }
            if ($this->query($entity)->where('name', $data['name'])->when($list->exists, fn (Builder $query) => $query->whereKeyNot($list->id))->exists()) {
                throw ValidationException::withMessages(['name' => 'Já existe uma tabela com este nome.']);
            }
            if (($list->is_default || $data['is_default']) && ! $data['is_active']) {
                throw ValidationException::withMessages(['is_active' => 'Para desactivar esta tabela, escolha primeiro outra tabela padrão.']);
            }
            $list->fill(['name' => $data['name'], 'description' => $data['description'], 'is_active' => $data['is_active']])->save();
            if ($data['is_default'] && ! $list->is_default) {
                $list->makeDefault();
            }

            return $list->public_id;
        };

        return $id === null ? $this->requests->create($entity, $user, 'price-list', $request->validated('client_key'), $data, $write) : DB::transaction($write);
    }

    public function prices(LegalEntity $entity, string $id, SaveMobilePricesRequest $request): void
    {
        DB::transaction(function () use ($entity, $id, $request): void {
            $list = $this->lock($entity, $id);
            $rows = $request->prices();
            $items = $entity->catalogueItems()->where('workspace_id', $entity->workspace_id)->where('currency_code', $list->currency_code)
                ->where('is_active', true)->whereIn('public_id', array_column($rows, 'catalogue_item'))->orderBy('id')->lockForUpdate()->get()->keyBy('public_id');
            $old = $list->items()->whereIn('catalogue_item_id', $items->pluck('id'))->lockForUpdate()->get()->keyBy('catalogue_item_id');
            $changes = [];
            foreach ($rows as $index => $row) {
                $item = $items->get($row['catalogue_item']);
                if ($item === null) {
                    throw ValidationException::withMessages(['prices.'.$index.'.catalogue_item' => 'Escolha um artigo activo na moeda da tabela.']);
                }
                $current = $old->get($item->id);
                if ($row['unit_price_minor'] !== $current?->unit_price_minor || ($row['unit_price_minor'] !== null && $row['note'] !== $current?->note)) {
                    $changes[$item->id] = $row;
                }
            }
            if ($changes === []) {
                return;
            }
            $this->check($list, $request->validated('expected_version'));
            $remove = [];
            $upserts = [];
            foreach ($changes as $itemId => $row) {
                if ($row['unit_price_minor'] === null) {
                    $remove[] = $itemId;
                } else {
                    $upserts[] = ['price_list_id' => $list->id, 'catalogue_item_id' => $itemId, 'workspace_id' => $entity->workspace_id, 'legal_entity_id' => $entity->id, 'unit_price_minor' => $row['unit_price_minor'], 'note' => $row['note'], 'currency_code' => $list->currency_code];
                }
            }
            if ($remove !== []) {
                $list->items()->whereIn('catalogue_item_id', $remove)->delete();
            }
            if ($upserts !== []) {
                PriceListItem::query()->upsert($upserts, ['price_list_id', 'catalogue_item_id'], ['unit_price_minor', 'currency_code', 'note']);
            }
        });
    }

    public function assign(LegalEntity $entity, string $id, string $customerId, AssignMobilePriceListRequest $request): Customer
    {
        return DB::transaction(function () use ($entity, $id, $customerId, $request): Customer {
            $list = $this->lock($entity, $id);
            $customer = $entity->customers()->where('workspace_id', $entity->workspace_id)->where('public_id', $customerId)->lockForUpdate()->firstOrFail();
            Gate::authorize('update', $customer);
            $assign = $request->boolean('assigned');
            $target = $assign ? $list->id : null;
            if ($customer->price_list_id === $target) {
                return $customer;
            }
            if ($customer->priceList?->public_id !== $request->validated('expected_price_list_public_id') || (! $assign && $customer->price_list_id !== $list->id)) {
                $this->conflict();
            }
            if ($assign && (! $list->is_active || ! $customer->is_active)) {
                throw ValidationException::withMessages(['assigned' => 'A tabela e o cliente têm de estar activos.']);
            }
            $customer->update(['price_list_id' => $target]);

            return $customer->unsetRelation('priceList');
        });
    }

    public function delete(LegalEntity $entity, string $id, string $version): void
    {
        DB::transaction(function () use ($entity, $id, $version): void {
            $list = $this->lock($entity, $id);
            $this->check($list, $version);
            $list->delete();
        });
    }
}
