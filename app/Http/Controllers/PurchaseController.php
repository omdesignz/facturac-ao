<?php

namespace App\Http\Controllers;

use App\Actions\ImportReceivedInvoices;
use App\Analytics\PayablesQuery;
use App\ExpenseCategory;
use App\Http\Requests\ImportExpensesRequest;
use App\Http\Requests\PurchaseIndexRequest;
use App\Http\Requests\StoreSupplierRequest;
use App\Http\Requests\UpdateExpenseRequest;
use App\Models\Expense;
use App\Models\LegalEntity;
use App\Models\Supplier;
use App\Models\Workspace;
use Brick\Math\BigInteger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PurchaseController extends Controller
{
    public function expenses(PurchaseIndexRequest $request): Response
    {
        $company = $this->company($request);
        $filters = $request->safe()->only(['search', 'category', 'from', 'to', 'supplier', 'expense', 'selection', 'payment', 'due_by']);
        $supplier = $request->filled('supplier') ? $company->suppliers()->where('public_id', $filters['supplier'])->firstOrFail() : null;
        $query = $company->expenses()->where('workspace_id', $company->workspace_id)
            ->when($supplier, fn ($query) => $query->where('supplier_id', $supplier->id))
            ->when($request->filled('expense'), fn ($query) => $query->where('public_id', $filters['expense']))
            ->when(isset($filters['selection']), fn ($query) => $query->whereIn('public_id', $filters['selection']))
            ->when(($filters['payment'] ?? null) === 'open', fn ($query) => $query->whereRaw('('.PayablesQuery::OPEN.') > 0'))
            ->when(($filters['payment'] ?? null) === 'pending', fn ($query) => $query->whereNull('due_on')->where('paid_minor', 0))
            ->when(($filters['payment'] ?? null) === 'paid', fn ($query) => $query->where('paid_minor', '>', 0)->whereColumn('paid_minor', 'gross_total_minor'))
            ->when($request->filled('due_by'), fn ($query) => $query->whereDate('due_on', '<=', $filters['due_by']))
            ->when($request->filled('category'), fn ($query) => $query->where('category', $filters['category']))
            ->when($request->filled('from'), fn ($query) => $query->where('document_date', '>=', $filters['from']))
            ->when($request->filled('to'), fn ($query) => $query->whereDate('document_date', '<=', $filters['to']))
            ->when($request->filled('search'), function ($query) use ($filters): void {
                $pattern = '%'.$filters['search'].'%';
                $query->where(function ($nested) use ($pattern): void {
                    $nested->whereSearchLike('document_no', $pattern)
                        ->orWhereSearchLike('document_key', $pattern);
                    $nested->orWhereHas('supplier', function ($supplier) use ($pattern): void {
                        $supplier->where(function ($match) use ($pattern): void {
                            $match->whereSearchLike('name', $pattern)
                                ->orWhereSearchLike('tax_identification_number', $pattern);
                        });
                    });
                });
            });

        $totals = (clone $query)->toBase()->selectRaw('currency_code, category, SUM(gross_total_minor) AS gross, SUM(tax_payable_minor) AS tax')
            ->groupBy('currency_code', 'category')->orderBy('currency_code')->orderByDesc('gross')->get()->groupBy('currency_code');
        $expenses = $query->with('supplier:id,public_id,name,tax_identification_number')
            ->orderByDesc('document_date')->orderByDesc('id')->paginate(20)->withQueryString();

        Inertia::encryptHistory();

        return Inertia::render('Purchases/Expenses', [
            'canImport' => $request->user()->can('manageAgtConnection', $company),
            'today' => now('Africa/Luanda')->toDateString(),
            'categories' => ExpenseCategory::options(),
            'filters' => $filters,
            'supplier' => $supplier ? $this->supplier($supplier) : null,
            'totals' => $totals->map(fn ($parts, string $currency): array => [
                'currency' => $currency, 'gross' => (string) BigInteger::sum(0, ...$parts->pluck('gross')), 'tax' => (string) BigInteger::sum(0, ...$parts->pluck('tax')),
                'categories' => $parts->map(fn (object $part): array => ['category' => $part->category, 'gross' => (string) $part->gross]),
            ])->values(),
            'expenses' => $expenses->through(fn (Expense $expense): array => [
                'id' => $expense->public_id, 'supplier' => $this->supplier($expense->supplier),
                'number' => $expense->document_no, 'type' => $expense->document_type,
                'date' => $expense->document_date->toDateString(), 'currency' => $expense->currency_code,
                'net' => $expense->net_total_minor, 'tax' => $expense->tax_payable_minor, 'gross' => $expense->gross_total_minor,
                'category' => $expense->category->value, 'note' => $expense->note,
                'importedAt' => $expense->created_at->setTimezone('Africa/Luanda')->format('d/m/Y H:i'),
                'revision' => $expense->revision, 'due' => $expense->due_on?->toDateString(), 'open' => $expense->outstandingMinor(),
            ]),
        ]);
    }

    public function suppliers(PurchaseIndexRequest $request): Response
    {
        $company = $this->company($request);
        $search = trim((string) $request->validated('search'));
        $sort = $request->validated('sort') ?? 'recent';
        $created = $request->session()->get('created_supplier');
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
            ->orderByRaw('CASE WHEN name IS NULL THEN 1 ELSE 0 END')->orderBy('name')->orderBy('id')->paginate(20)->withQueryString();
        $itemCounts = DB::table('expense_items as l')->join('expenses as e', 'e.id', '=', 'l.expense_id')
            ->where('l.workspace_id', $company->workspace_id)->where('l.legal_entity_id', $company->id)
            ->whereIn('e.supplier_id', $suppliers->getCollection()->pluck('id'))
            ->selectRaw('e.supplier_id, COUNT(DISTINCT l.supply_item_id) as items')->groupBy('e.supplier_id')->pluck('items', 'supplier_id');
        $amounts = $company->expenses()->where('workspace_id', $company->workspace_id)
            ->whereIn('supplier_id', $suppliers->getCollection()->pluck('id'))
            ->toBase()->selectRaw('supplier_id, currency_code, SUM(gross_total_minor) AS gross, SUM('.PayablesQuery::OPEN.') AS outstanding, SUM(CASE WHEN due_on IS NULL AND paid_minor = 0 THEN 1 ELSE 0 END) AS unchecked')
            ->groupBy('supplier_id', 'currency_code')->orderBy('currency_code')->get()->groupBy('supplier_id');

        Inertia::encryptHistory();

        return Inertia::render('Purchases/Suppliers', [
            'company' => $company->public_id,
            'canAdd' => $request->user()->can('createSupplier', $company),
            'canImport' => $request->user()->can('manageAgtConnection', $company),
            'search' => $search,
            'sort' => $sort,
            'suppliers' => $suppliers->through(fn (Supplier $supplier): array => [
                ...$this->supplier($supplier),
                'count' => (int) $supplier->expenses_count, 'items' => (int) $itemCounts->get($supplier->id, 0),
                'lastDate' => $supplier->expenses_max_document_date ? substr((string) $supplier->expenses_max_document_date, 0, 10) : null,
                'totals' => $amounts->get($supplier->id, collect())->map(fn (object $sum): array => [
                    'currency' => $sum->currency_code, 'gross' => (string) $sum->gross, 'open' => (string) $sum->outstanding, 'unchecked' => (int) $sum->unchecked,
                ]),
            ]),
        ]);
    }

    public function store(ImportExpensesRequest $request, ImportReceivedInvoices $imports): JsonResponse
    {
        $results = $imports->execute($this->company($request), $request->user(), $request->validated('items'));

        return response()->json(['expenses' => $results])->header('Cache-Control', 'private, no-store');
    }

    public function update(UpdateExpenseRequest $request, string $expense): RedirectResponse
    {
        $company = $this->company($request);
        DB::transaction(function () use ($request, $company, $expense): void {
            $record = $company->expenses()->where('workspace_id', $company->workspace_id)
                ->where('public_id', $expense)->lockForUpdate()->firstOrFail();
            if ($record->category->value === $request->validated('category') && $record->note === $request->validated('note')) {
                return;
            }
            if ($record->revision !== $request->integer('revision')) {
                throw ValidationException::withMessages(['revision' => 'Outra pessoa alterou a despesa. Actualize a página antes de guardar.']);
            }
            $record->fill($request->safe()->only(['category', 'note']));
            $record->revision++;
            $record->save();
            activity()->performedOn($record)->causedBy($request->user())->event('expense.updated')
                ->withProperties(['workspace_id' => $company->workspace_id])->log('Classificação da despesa actualizada');
        });

        return back()->with('success', 'Despesa actualizada.');
    }

    public function storeSupplier(StoreSupplierRequest $request): RedirectResponse
    {
        $company = $this->company($request);
        abort_unless($company->public_id === $request->validated('company'), 409);

        $supplier = DB::transaction(function () use ($company, $request): Supplier {
            $locked = LegalEntity::query()->where('workspace_id', $company->workspace_id)
                ->lockForUpdate()->findOrFail($company->id);
            Gate::authorize('createSupplier', $locked);
            $nif = $request->validated('nif');
            if (strtoupper((string) $locked->tax_identification_number) === $nif) {
                throw ValidationException::withMessages(['nif' => 'O NIF do fornecedor deve ser diferente do NIF da sua empresa.']);
            }
            $supplier = $locked->suppliers()->firstOrCreate(
                ['workspace_id' => $locked->workspace_id, 'tax_identification_number' => $nif],
                ['name' => $request->validated('name')],
            );
            if (! $supplier->wasRecentlyCreated) {
                throw ValidationException::withMessages(['nif' => 'Já existe um fornecedor com este NIF nesta empresa. Procure-o na lista.']);
            }
            activity()->performedOn($supplier)->causedBy($request->user())->event('supplier.created')
                ->withProperties(['workspace_id' => $locked->workspace_id, 'legal_entity_id' => $locked->id])
                ->log('Fornecedor adicionado à lista');

            return $supplier;
        });

        return redirect()->route('suppliers.index')->with('created_supplier', $supplier->public_id)
            ->with('success', 'Fornecedor adicionado.');
    }

    private function company(Request $request): LegalEntity
    {
        $workspace = $request->attributes->get('currentWorkspace');
        abort_unless($workspace instanceof Workspace, 403);
        $company = $workspace->legalEntities()->oldest('id')->firstOrFail();
        Gate::authorize('viewPurchases', $company);

        return $company;
    }

    /** @return array{id:string,name:?string,nif:string} */
    private function supplier(Supplier $supplier): array
    {
        return ['id' => $supplier->public_id, 'name' => $supplier->name, 'nif' => $supplier->tax_identification_number];
    }
}
