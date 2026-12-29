<?php

namespace App\Http\Controllers;

use App\Actions\ReconcileStatement;
use App\Analytics\BankMatching;
use App\Http\Requests\DecideMovementRequest;
use App\Http\Requests\PreviewStatementRequest;
use App\Http\Requests\ReconciliationIndexRequest;
use App\Models\BankMovement;
use App\Support\FinanceAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class ReconciliationController extends Controller
{
    public function index(ReconciliationIndexRequest $request, BankMatching $bank): Response
    {
        $company = FinanceAccess::company($request);
        $filters = $request->validated();
        $month = $filters['month'] ?? null;
        $status = $filters['status'] ?? 'pending';
        $query = $bank->movements($company);
        $accounts = (clone $query)->whereIn('id', (clone $query)->selectRaw('MAX(id)')->groupBy('account_key'))
            ->get(['account_key', 'account', 'currency_code'])->map(fn (BankMovement $row): array => [
                'value' => $row->account_key, 'label' => $row->account, 'currency' => $row->currency_code,
            ])->sortBy('label')->values();
        if ($month) {
            $start = CarbonImmutable::parse($month.'-01', 'Africa/Luanda');
            $query->where('booked_on', '>=', $start->toDateString())->where('booked_on', '<', $start->addMonth()->toDateString());
        }
        foreach (['account' => 'account_key', 'batch' => 'batch_id'] as $key => $column) {
            if (isset($filters[$key])) {
                $query->where($column, $filters[$key]);
            }
        }
        $total = (clone $query)->count();
        $pending = (clone $query)->whereNull('classification')->count();
        if ($status === 'pending') {
            $query->whereNull('classification');
        } elseif ($status === 'reviewed') {
            $query->whereNotNull('classification');
        }
        $results = match ($status) {
            'pending' => $pending,
            'reviewed' => $total - $pending,
            default => $total,
        };
        $page = min($request->integer('page', 1), max(1, (int) ceil($results / 15)));
        $rows = $query->orderByDesc('booked_on')->orderByDesc('id')->paginate(15, page: $page, total: $results)
            ->appends($request->safe()->except('page'));
        $suggestions = $bank->suggestions($company, array_values($rows->items()));
        Inertia::encryptHistory();

        return Inertia::render('Purchases/Reconciliation', [
            'company' => $company->public_id, 'currency' => $company->currency_code, 'latest' => now('Africa/Luanda')->format('Y-m'),
            'filters' => ['account' => $filters['account'] ?? null, 'batch' => $filters['batch'] ?? null, 'month' => $month, 'status' => $status],
            'accounts' => $accounts, 'total' => $total, 'pending' => $pending, 'categories' => BankMatching::MANUAL,
            'movements' => $rows->through(fn (BankMovement $row): array => [
                'id' => $row->public_id, 'date' => $row->booked_on->toDateString(), 'amount' => $row->amount_minor,
                'currency' => $row->currency_code, 'account' => $row->account, 'description' => $row->description, 'reference' => $row->reference,
                'revision' => $row->revision, 'category' => $row->classification, 'label' => $row->label, 'note' => $row->note,
                'reviewedAt' => $row->reviewed_at?->setTimezone('Africa/Luanda')->format('d/m/Y H:i'),
                'options' => $suggestions[$row->public_id] ?? [],
            ]),
        ]);
    }

    public function preview(PreviewStatementRequest $request, ReconcileStatement $action): JsonResponse
    {
        return response()->json($action->preview(FinanceAccess::company($request), $request))->header('Cache-Control', 'private, no-store');
    }

    public function store(PreviewStatementRequest $request, ReconcileStatement $action): RedirectResponse
    {
        $result = $action->save(FinanceAccess::company($request), $request);

        return to_route('bank.index', ['batch' => $result['batch']])->with('success',
            $result['count'] === 1 ? 'Um movimento importado.' : $result['count'].' movimentos importados.');
    }

    public function decide(DecideMovementRequest $request, string $movement, ReconcileStatement $action): RedirectResponse
    {
        $action->decide(FinanceAccess::company($request), $movement, $request);

        return back()->with('success', $request->validated('classification') === 'reopen' ? 'Movimento reaberto.' : 'Movimento conferido.');
    }
}
