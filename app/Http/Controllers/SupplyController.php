<?php

namespace App\Http\Controllers;

use App\Actions\ManageExpenseItems;
use App\Actions\PurchaseSuggestions;
use App\Analytics\ExpenseItems;
use App\Analytics\SupplyHistory;
use App\Http\Requests\LinkSupplyItemRequest;
use App\Http\Requests\ReceiveExpenseItemRequest;
use App\Http\Requests\RecordExpenseItemRequest;
use App\Http\Requests\RemoveExpenseItemRequest;
use App\Http\Requests\StorePurchaseSuggestionsRequest;
use App\Http\Requests\SupplyIndexRequest;
use App\Http\Requests\SupplyOptionsRequest;
use App\Models\LegalEntity;
use App\Models\SupplyItem;
use App\Support\FinanceAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SupplyController extends Controller
{
    public function index(SupplyIndexRequest $request, SupplyHistory $history): Response
    {
        Inertia::encryptHistory();

        return Inertia::render('Purchases/Prices', $history->index(FinanceAccess::company($request), $request->validated()));
    }

    public function show(SupplyIndexRequest $request, string $supply, SupplyHistory $history): Response
    {
        $company = FinanceAccess::company($request);
        Inertia::encryptHistory();

        return Inertia::render('Purchases/Compare', $history->detail($company, $this->supply($company, $supply), $request->validated('place')));
    }

    public function options(SupplyOptionsRequest $request, ExpenseItems $items): JsonResponse
    {
        $company = FinanceAccess::company($request);
        $link = $request->filled('supply') ? $this->supply($company, $request->validated('supply')) : null;

        return response()->json(['company' => $company->public_id, 'options' => $items->options($company, (string) $request->validated('search'), $link)]);
    }

    public function items(Request $request, string $expense, ExpenseItems $items): Response
    {
        Inertia::encryptHistory();

        return Inertia::render('Purchases/Items', $items->forExpense(FinanceAccess::company($request), $expense));
    }

    public function suggest(StorePurchaseSuggestionsRequest $request, string $expense, PurchaseSuggestions $suggestions): JsonResponse
    {
        $suggestions->attach(FinanceAccess::company($request), $request->user(), $expense, $request->validated('token'));

        return response()->json(['id' => $expense]);
    }

    public function record(RecordExpenseItemRequest $request, string $expense, ManageExpenseItems $items): RedirectResponse
    {
        $items->record(FinanceAccess::company($request), $request->user(), $expense, $request->validated());

        return back()->with('success', 'Preço de compra guardado. O stock não mudou.');
    }

    public function remove(RemoveExpenseItemRequest $request, string $expense, string $line, ManageExpenseItems $items): RedirectResponse
    {
        $items->remove(FinanceAccess::company($request), $request->user(), $expense, $line, $request->integer('revision'));

        return back()->with('success', 'Associação removida. A despesa continua intacta.');
    }

    public function link(LinkSupplyItemRequest $request, string $supply, ManageExpenseItems $items): RedirectResponse
    {
        $items->link(FinanceAccess::company($request), $request->user(), $supply, $request->validated('catalogue'));

        return back()->with('success', 'Artigo ligado ao catálogo. O preço de venda e o stock não mudaram.');
    }

    public function receive(ReceiveExpenseItemRequest $request, string $expense, string $line, ManageExpenseItems $items): RedirectResponse
    {
        $items->receive(FinanceAccess::company($request), $request->user(), $expense, $line,
            $request->integer('revision'), $request->validated('catalogue'), $request->validated('establishment'));

        return back()->with('success', 'Entrada registada no stock.');
    }

    private function supply(LegalEntity $company, string $id): SupplyItem
    {
        return $company->supplyItems()->where('workspace_id', $company->workspace_id)->where('public_id', $id)->whereHas('purchases')->firstOrFail();
    }
}
