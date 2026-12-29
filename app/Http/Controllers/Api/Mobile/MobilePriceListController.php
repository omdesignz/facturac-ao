<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Actions\MobilePriceLists;
use App\Actions\MobileRequests;
use App\Http\Requests\AssignMobilePriceListRequest;
use App\Http\Requests\MobileListRequest;
use App\Http\Requests\MobileVersionRequest;
use App\Http\Requests\SaveMobilePriceListRequest;
use App\Http\Requests\SaveMobilePricesRequest;
use App\Models\CatalogueItem;
use App\Models\Customer;
use App\Models\LegalEntity;
use App\Models\PriceList;
use App\Support\MobileRevision;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final readonly class MobilePriceListController
{
    public function __construct(private MobilePriceLists $prices, private MobileRequests $requests, private MobileRevision $revision) {}

    private function entity(Request $request, bool $manage = false): LegalEntity
    {
        $entity = $request->attributes->get('currentLegalEntity');
        abort_unless($entity instanceof LegalEntity, 404);
        Gate::authorize($manage ? 'create' : 'viewAny', Customer::class);

        return $entity;
    }

    /** @return array<string,mixed> */
    private function record(PriceList $list, bool $allowed, bool $detail = false): array
    {
        return [
            ...$list->only(['public_id', 'name', 'description', 'is_default', 'is_active', 'currency_code']),
            'item_count' => (int) $list->getAttribute('items_count'), 'customer_count' => (int) $list->getAttribute('customers_count'),
            'can_manage' => $allowed,
            'version' => $detail ? $this->prices->version($list) : null,
        ];
    }

    public function setup(Request $request): JsonResponse
    {
        $entity = $this->entity($request);

        return response()->json(['data' => [
            'company_name' => $entity->legal_name, 'currency_code' => $entity->currency_code,
            'can_manage' => Gate::allows('create', Customer::class),
            'recovery_scope' => $this->revision->for('price-recovery', [$entity->workspace_id, $entity->id, $request->user()->id]),
        ]]);
    }

    public function index(MobileListRequest $request): JsonResponse
    {
        $page = $this->prices->query($this->entity($request))->withCount(['items', 'customers'])
            ->when($request->search() !== '', fn ($query) => $query->whereSearchLike('name', '%'.$request->search().'%'))
            ->orderByDesc('is_default')->orderBy('name')->orderBy('id')->paginate(25);
        $manager = Gate::allows('create', Customer::class);

        return $request->pageOf($page, array_values($page->getCollection()->map(fn (PriceList $list): array => $this->record($list, $manager))->all()));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $list = $this->prices->query($this->entity($request))->withCount(['items', 'customers'])->where('public_id', $id)->firstOrFail();

        return response()->json(['data' => $this->record($list, Gate::allows('create', Customer::class), true)]);
    }

    public function recover(Request $request, string $key): JsonResponse
    {
        $entity = $this->entity($request, true);
        $reference = $this->requests->find($entity, $request->user(), 'price-list', $key);
        $list = $reference === null ? null : $this->prices->query($entity)->withCount(['items', 'customers'])->where('public_id', $reference->record_public_id)->first();

        return response()->json(['data' => ['state' => $reference === null ? 'not_visible' : ($list === null ? 'deleted' : 'found'), 'list' => $list === null ? null : $this->record($list, true, true)]]);
    }

    public function save(SaveMobilePriceListRequest $request, ?string $id = null): JsonResponse
    {
        $saved = $this->prices->save($this->entity($request, true), $request->user(), $request, $id);

        return $this->show($request, $saved);
    }

    public function items(MobileListRequest $request, string $id): JsonResponse
    {
        $entity = $this->entity($request);
        $list = $this->prices->query($entity)->where('public_id', $id)->firstOrFail();
        $search = '%'.$request->search().'%';
        $page = $entity->catalogueItems()->where('workspace_id', $entity->workspace_id)
            ->where('is_active', true)->where('currency_code', $list->currency_code)
            ->when($request->search() !== '', fn ($query) => $query->where(function (Builder $items) use ($search): void {
                $items->whereSearchLike('name', $search)->orWhereSearchLike('code', $search);
            }))
            ->orderBy('name')->orderBy('id')->paginate(25);
        $prices = $list->items()->whereIn('catalogue_item_id', $page->getCollection()->pluck('id'))->get()->keyBy('catalogue_item_id');
        $rows = $page->getCollection()->map(function (CatalogueItem $item) use ($prices): array {
            $price = $prices->get($item->id);

            return [
                'catalogue_item' => $item->public_id, 'code' => $item->code, 'name' => $item->name, 'unit_of_measure' => $item->unit_of_measure, 'currency_code' => $item->currency_code,
                'list_price_minor' => $item->unit_price_minor, 'unit_price_minor' => $price?->unit_price_minor, 'note' => $price?->note,
            ];
        });

        return $request->pageOf($page, array_values($rows->all()));
    }

    public function prices(SaveMobilePricesRequest $request, string $id): JsonResponse
    {
        $this->prices->prices($this->entity($request, true), $id, $request);

        return $this->show($request, $id);
    }

    /** @return array<string,mixed> */
    private function customer(Customer $client): array
    {
        $list = $client->priceList;
        abort_if($list !== null && ($list->workspace_id !== $client->workspace_id || $list->legal_entity_id !== $client->legal_entity_id), 409);

        return ['public_id' => $client->public_id, 'name' => $client->name, 'is_active' => $client->is_active, 'price_list_public_id' => $list?->public_id, 'price_list_name' => $list?->name];
    }

    public function customers(MobileListRequest $request, string $id): JsonResponse
    {
        $entity = $this->entity($request);
        $list = $this->prices->query($entity)->where('public_id', $id)->firstOrFail();
        $page = $entity->customers()->where('workspace_id', $entity->workspace_id)->with('priceList')
            ->when($request->query('scope') !== 'all', fn ($query) => $query->where('price_list_id', $list->id))
            ->when($request->search() !== '', fn ($query) => $query->whereSearchLike('name', '%'.$request->search().'%'))
            ->orderBy('name')->orderBy('id')->paginate(25);

        return $request->pageOf($page, array_values($page->getCollection()->map($this->customer(...))->all()));
    }

    public function assign(AssignMobilePriceListRequest $request, string $id, string $customer): JsonResponse
    {
        $saved = $this->prices->assign($this->entity($request, true), $id, $customer, $request);

        return response()->json(['data' => $this->customer($saved)]);
    }

    public function destroy(MobileVersionRequest $request, string $id): JsonResponse
    {
        $this->prices->delete($this->entity($request, true), $id, $request->validated('expected_version'));

        return response()->json(['data' => ['deleted' => true]]);
    }
}
