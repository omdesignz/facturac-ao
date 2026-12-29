<?php

namespace App\Http\Controllers;

use App\Actions\CreateCatalogueItem;
use App\CatalogueItemType;
use App\Fiscal\SupportedTaxTreatment;
use App\Http\Requests\StoreCatalogueItemRequest;
use App\Models\CatalogueItem;
use App\Models\LegalEntity;
use App\Models\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Inertia\ScrollMetadata;

class CatalogueItemController extends Controller
{
    /** Matches the default on catalogue_items.stock_scale. */
    private const STOCK_SCALE = 3;

    public function index(Request $request): Response|RedirectResponse
    {
        $legalEntity = $this->legalEntity($request);

        if (! $legalEntity instanceof LegalEntity) {
            return redirect()
                ->route('onboarding')
                ->with('error', 'Conclua primeiro a identidade fiscal da empresa.');
        }

        Gate::authorize('viewAny', CatalogueItem::class);

        $search = trim((string) $request->string('search'));
        $type = (string) $request->string('type');

        if (! in_array($type, ['product', 'service'], true)) {
            $type = '';
        }

        $matching = $legalEntity->catalogueItems()->getQuery()
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($nested) use ($search): void {
                    $nested->whereSearchLike('name', "%{$search}%")
                        ->orWhereSearchLike('code', "%{$search}%")
                        ->orWhereSearchLike('description', "%{$search}%");
                });
            });

        $counts = ['all' => 0, 'product' => 0, 'service' => 0];
        $totals = (clone $matching)->toBase()->selectRaw('type, count(*) as total')->groupBy('type')->get();
        foreach ($totals as $total) {
            $counts[$total->type] = (int) $total->total;
            $counts['all'] += (int) $total->total;
        }

        $items = $matching
            ->when($type !== '', fn ($query) => $query->where('type', $type))
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(15, total: $counts[$type ?: 'all'])
            ->withQueryString();

        return Inertia::render('Catalogue/Index', [
            'taxTreatments' => SupportedTaxTreatment::options($legalEntity),
            'items' => Inertia::scroll([
                'data' => $items->getCollection()
                    ->map(fn (CatalogueItem $item): array => $this->present($item))
                    ->values()
                    ->all(),
                'total' => $items->total(),
            ], metadata: ScrollMetadata::fromPaginator($items)),
            'counts' => $counts,
            'filters' => ['search' => $search, 'type' => $type],
            'types' => array_map(
                fn (CatalogueItemType $case): array => [
                    'value' => $case->value,
                    'label' => $case->label(),
                ],
                CatalogueItemType::cases(),
            ),
            'currencyCode' => $legalEntity->currency_code,
            'canManage' => Gate::allows('create', CatalogueItem::class),
        ]);
    }

    public function store(StoreCatalogueItemRequest $request, CreateCatalogueItem $items): RedirectResponse
    {
        Gate::authorize('create', CatalogueItem::class);
        $legalEntity = $this->legalEntity($request);
        abort_unless($legalEntity instanceof LegalEntity, 404);

        $items->execute($request->user(), $legalEntity, $request->validated(), fn (): array => $this->attributes($request));

        return back()->with('success', 'Artigo guardado.');
    }

    public function update(
        StoreCatalogueItemRequest $request,
        CatalogueItem $catalogueItem,
    ): RedirectResponse {
        Gate::authorize('update', $catalogueItem);
        $catalogueItem->update($this->attributes($request));

        return back()->with('success', 'Artigo actualizado.');
    }

    /**
     * Issued lines keep a copy of the price, but the item itself is retained
     * and deactivated so historical documents stay explainable.
     */
    public function destroy(Request $request, CatalogueItem $catalogueItem): RedirectResponse
    {
        Gate::authorize('delete', $catalogueItem);
        $catalogueItem->update(['is_active' => false]);

        return back()->with('success', 'Artigo desactivado. Deixa de aparecer em novas facturas.');
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(StoreCatalogueItemRequest $request): array
    {
        $validated = $request->validated();
        $reorder = $validated['reorder_level'] ?? null;
        unset($validated['unit_price'], $validated['reorder_level']);

        return [
            ...$validated,
            'unit_price_minor' => $request->unitPriceMinor(),
            // Only meaningful when the item is actually tracked, so switching
            // tracking off clears the threshold rather than leaving a stale one.
            'reorder_level_units' => $validated['tracks_stock'] && $reorder !== null
                ? $request->scaledUnits((string) $reorder, self::STOCK_SCALE)
                : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function present(CatalogueItem $item): array
    {
        return [
            'public_id' => $item->public_id,
            'code' => $item->code,
            'barcode' => $item->barcode,
            'type' => $item->type->value,
            'type_label' => $item->type->label(),
            'name' => $item->name,
            'description' => $item->description,
            'unit_of_measure' => $item->unit_of_measure,
            'unit_price_minor' => $item->unit_price_minor,
            'unit_price' => number_format($item->unit_price_minor / 100, 2, '.', ''),
            'currency_code' => $item->currency_code,
            'tax_type' => $item->tax_type,
            'tracks_stock' => $item->tracks_stock,
            'reorder_level' => $item->reorder_level_units === null
                ? ''
                : rtrim(rtrim(number_format(
                    $item->reorder_level_units / (10 ** $item->stock_scale),
                    $item->stock_scale,
                    '.',
                    '',
                ), '0'), '.'),
            'tax_code' => $item->tax_code,
            'tax_percentage' => $item->tax_percentage,
            'tax_exemption_code' => $item->tax_exemption_code,
            'is_active' => $item->is_active,
        ];
    }

    private function legalEntity(Request $request): ?LegalEntity
    {
        $workspace = $request->attributes->get('currentWorkspace');

        if (! $workspace instanceof Workspace) {
            return null;
        }

        return $workspace->legalEntities()->oldest('id')->first();
    }
}
