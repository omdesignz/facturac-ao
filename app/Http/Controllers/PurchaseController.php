<?php

namespace App\Http\Controllers;

use App\Actions\ImportReceivedInvoices;
use App\Actions\SupplierDirectory;
use App\Analytics\PayablesQuery;
use App\ExpenseCategory;
use App\Http\Requests\ImportExpensesRequest;
use App\Http\Requests\PurchaseIndexRequest;
use App\Http\Requests\StoreSupplierRequest;
use App\Http\Requests\UpdateExpenseRequest;
use App\Models\Expense;
use App\Models\LegalEntity;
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
            'supplier' => $supplier ? SupplierDirectory::identity($supplier) : null,
            'totals' => $totals->map(fn ($parts, string $currency): array => [
                'currency' => $currency, 'gross' => (string) BigInteger::sum(0, ...$parts->pluck('gross')), 'tax' => (string) BigInteger::sum(0, ...$parts->pluck('tax')),
                'categories' => $parts->map(fn (object $part): array => ['category' => $part->category, 'gross' => (string) $part->gross]),
            ])->values(),
            'expenses' => $expenses->through(fn (Expense $expense): array => [
                'id' => $expense->public_id, 'supplier' => SupplierDirectory::identity($expense->supplier),
                'number' => $expense->document_no, 'type' => $expense->document_type,
                'date' => $expense->document_date->toDateString(), 'currency' => $expense->currency_code,
                'net' => $expense->net_total_minor, 'tax' => $expense->tax_payable_minor, 'gross' => $expense->gross_total_minor,
                'category' => $expense->category->value, 'note' => $expense->note,
                'importedAt' => $expense->created_at->setTimezone('Africa/Luanda')->format('d/m/Y H:i'),
                'revision' => $expense->revision, 'due' => $expense->due_on?->toDateString(), 'open' => $expense->outstandingMinor(),
            ]),
        ]);
    }

    public function suppliers(PurchaseIndexRequest $request, SupplierDirectory $directory): Response
    {
        $company = $this->company($request);
        $search = trim((string) $request->validated('search'));
        $sort = $request->validated('sort') ?? 'recent';
        $created = $request->session()->get('created_supplier');
        $suppliers = $directory->page($company, $search, $sort, is_string($created) ? $created : null);

        Inertia::encryptHistory();

        return Inertia::render('Purchases/Suppliers', [
            'company' => $company->public_id,
            'canAdd' => $request->user()->can('createSupplier', $company),
            'canImport' => $request->user()->can('manageAgtConnection', $company),
            'search' => $search,
            'sort' => $sort,
            'suppliers' => $suppliers->withQueryString(),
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

    public function storeSupplier(StoreSupplierRequest $request, SupplierDirectory $directory): RedirectResponse
    {
        $company = $this->company($request);
        $supplier = $directory->register($company, $request->user(), $request->validated('company'),
            $request->validated('name'), $request->validated('nif'));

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
}
