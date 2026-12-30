<?php

namespace App\Actions;

use App\Analytics\PayablesQuery;
use App\Models\LegalEntity;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class SupplierDirectory
{
    /**
     * @return LengthAwarePaginator<int, covariant array{
     *     id: string, name: string|null, nif: string, count: int, items: int, lastDate: string|null,
     *     totals: array<int, array{currency: string, gross: string, open: string, unchecked: int}>
     * }>
     */
    public function page(LegalEntity $company, string $search, string $sort = 'recent', ?string $created = null): LengthAwarePaginator
    {
        $suppliers = $company->suppliers()->where('workspace_id', $company->workspace_id)
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($nested) use ($search): void {
                    $nested->whereSearchLike('name', "%{$search}%")->orWhereSearchLike('tax_identification_number', "%{$search}%");
                });
            })
            ->withCount('expenses')->withMax('expenses', 'document_date')
            ->when(is_string($created) && $search === '' && $sort === 'recent',
                fn ($query) => $query->orderByRaw('CASE WHEN public_id = ? THEN 0 ELSE 1 END', [$created]))
            ->when($sort === 'count', fn ($query) => $query->orderByDesc('expenses_count'))
            ->when($sort === 'recent', fn ($query) => $query->withExists('expenses')->orderByDesc('expenses_exists')->orderByDesc('expenses_max_document_date'))
            ->orderByRaw('CASE WHEN name IS NULL THEN 1 ELSE 0 END')->orderBy('name')->orderBy('id')->paginate(20);
        $itemCounts = DB::table('expense_items as l')->join('expenses as e', 'e.id', '=', 'l.expense_id')
            ->where('l.workspace_id', $company->workspace_id)->where('l.legal_entity_id', $company->id)
            ->whereIn('e.supplier_id', $suppliers->getCollection()->pluck('id'))
            ->selectRaw('e.supplier_id, COUNT(DISTINCT l.supply_item_id) as items')->groupBy('e.supplier_id')->pluck('items', 'supplier_id');
        $amounts = $company->expenses()->where('workspace_id', $company->workspace_id)
            ->whereIn('supplier_id', $suppliers->getCollection()->pluck('id'))
            ->toBase()->selectRaw('supplier_id, currency_code, SUM(gross_total_minor) AS gross, SUM('.PayablesQuery::OPEN.') AS outstanding, SUM(CASE WHEN due_on IS NULL AND paid_minor = 0 THEN 1 ELSE 0 END) AS unchecked')
            ->groupBy('supplier_id', 'currency_code')->orderBy('currency_code')->get()->groupBy('supplier_id');

        return $suppliers->through(fn (Supplier $supplier): array => [
            ...self::identity($supplier),
            'count' => (int) $supplier->expenses_count, 'items' => (int) $itemCounts->get($supplier->id, 0),
            'lastDate' => $supplier->expenses_max_document_date ? substr((string) $supplier->expenses_max_document_date, 0, 10) : null,
            'totals' => $amounts->get($supplier->id, collect())->map(fn (object $sum): array => [
                'currency' => (string) $sum->currency_code, 'gross' => (string) $sum->gross, 'open' => (string) $sum->outstanding, 'unchecked' => (int) $sum->unchecked,
            ])->all(),
        ]);
    }

    public function register(LegalEntity $company, User $actor, string $companyId, string $name, string $nif): Supplier
    {
        abort_unless($company->public_id === $companyId, 409);

        return DB::transaction(function () use ($company, $actor, $name, $nif): Supplier {
            $locked = LegalEntity::query()->where('workspace_id', $company->workspace_id)
                ->lockForUpdate()->findOrFail($company->id);
            Gate::forUser($actor)->authorize('createSupplier', $locked);
            if (strtoupper((string) $locked->tax_identification_number) === $nif) {
                throw ValidationException::withMessages(['nif' => 'O NIF do fornecedor deve ser diferente do NIF da sua empresa.']);
            }
            $supplier = $locked->suppliers()->firstOrCreate(
                ['workspace_id' => $locked->workspace_id, 'tax_identification_number' => $nif],
                ['name' => $name],
            );
            if (! $supplier->wasRecentlyCreated) {
                throw ValidationException::withMessages(['nif' => 'Já existe um fornecedor com este NIF nesta empresa. Procure-o na lista.']);
            }
            activity()->performedOn($supplier)->causedBy($actor)->event('supplier.created')
                ->withProperties(['workspace_id' => $locked->workspace_id, 'legal_entity_id' => $locked->id])
                ->log('Fornecedor adicionado à lista');

            return $supplier;
        });
    }

    /** @return array{id:string,name:?string,nif:string} */
    public static function identity(Supplier $supplier): array
    {
        return ['id' => $supplier->public_id, 'name' => $supplier->name, 'nif' => $supplier->tax_identification_number];
    }
}
