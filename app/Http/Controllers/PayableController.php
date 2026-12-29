<?php

namespace App\Http\Controllers;

use App\Actions\ManagePayable;
use App\Analytics\FinanceWorkbook;
use App\Analytics\PayablesQuery;
use App\Http\Requests\ExpenseAttachmentRequest;
use App\Http\Requests\RecordExpensePaymentRequest;
use App\Http\Requests\UpdatePayableRequest;
use App\Http\Requests\VoidExpensePaymentRequest;
use App\Models\ExpenseAttachment;
use App\Models\ExpensePayment;
use App\Support\FinanceAccess;
use App\Support\PrivateEvidence;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as FileResponse;

class PayableController extends Controller
{
    public function show(Request $request, string $expense): Response
    {
        $company = FinanceAccess::company($request);
        $record = $company->expenses()->where('workspace_id', $company->workspace_id)
            ->with(['supplier', 'payments' => fn ($q) => $q->orderByDesc('paid_on')->orderByDesc('id'), 'attachments' => fn ($q) => $q->latest('id')])
            ->where('public_id', $expense)->firstOrFail();
        $payments = $record->payments->keyBy('id');
        Inertia::encryptHistory();

        return Inertia::render('Purchases/Payable', [
            'company' => $company->public_id, 'today' => now('Africa/Luanda')->toDateString(),
            'expense' => [
                'id' => $record->public_id, 'number' => $record->document_no, 'type' => $record->document_type,
                'date' => $record->document_date->toDateString(), 'currency' => $record->currency_code,
                'gross' => $record->gross_total_minor, 'paid' => $record->paid_minor, 'open' => $record->outstandingMinor(),
                'due' => $record->due_on?->toDateString(), 'reminder' => $record->reminder_days,
                'revision' => $record->payable_revision, 'category' => $record->category->label(),
                'supplier' => ['id' => $record->supplier->public_id, 'name' => $record->supplier->name, 'nif' => $record->supplier->tax_identification_number],
            ],
            'payments' => $payments->map(fn (ExpensePayment $p): array => [
                'id' => $p->public_id, 'date' => $p->paid_on->toDateString(), 'amount' => $p->amount_minor,
                'reference' => $p->reference, 'voided' => $p->voided_at?->setTimezone('Africa/Luanda')->toDateString(), 'reason' => $p->void_reason,
            ])->values(),
            'attachments' => $record->attachments->map(fn (ExpenseAttachment $file): array => [
                'id' => $file->public_id, 'extension' => $file->extension, 'bytes' => $file->bytes,
                'payment' => $payments->get($file->expense_payment_id)?->public_id,
                'date' => $file->created_at->setTimezone('Africa/Luanda')->toDateString(),
            ]),
        ]);
    }

    public function schedule(UpdatePayableRequest $request, string $expense, ManagePayable $ledger): RedirectResponse
    {
        $ledger->schedule(FinanceAccess::company($request), $request->user(), $expense, [
            'revision' => $request->integer('revision'), 'due_on' => $request->validated('due_on'),
            'reminder_days' => $request->filled('reminder_days') ? $request->integer('reminder_days') : null,
        ]);

        return back()->with('success', 'Vencimento actualizado.');
    }

    public function pay(RecordExpensePaymentRequest $request, string $expense, ManagePayable $ledger): RedirectResponse
    {
        $ledger->pay(FinanceAccess::company($request), $request->user(), $expense, [
            'revision' => $request->integer('revision'), 'request_id' => $request->validated('request_id'),
            'amount_minor' => $request->integer('amount_minor'), 'paid_on' => $request->validated('paid_on'), 'reference' => $request->validated('reference'),
        ]);

        return back()->with('success', 'Pagamento registado na conta do fornecedor.');
    }

    public function reverse(VoidExpensePaymentRequest $request, string $expense, string $payment, ManagePayable $ledger): RedirectResponse
    {
        $ledger->void(FinanceAccess::company($request), $request->user(), $expense, $payment, $request->integer('revision'), $request->validated('reason'));

        return back()->with('success', 'Registo estornado. O comprovativo permanece disponível.');
    }

    public function attach(ExpenseAttachmentRequest $request, string $expense, ManagePayable $ledger): RedirectResponse
    {
        $ledger->attach(FinanceAccess::company($request), $request->user(), $expense, $request->validated('payment'), $request->file('file'));

        return back()->with('success', 'Comprovativo guardado.');
    }

    public function download(Request $request, string $expense, string $attachment, PrivateEvidence $files): FileResponse
    {
        $company = FinanceAccess::company($request);
        $record = $company->expenses()->where('workspace_id', $company->workspace_id)->where('public_id', $expense)->firstOrFail();
        $file = $record->attachments()->where('public_id', $attachment)->firstOrFail();

        return $files->download($company->workspace_id, $company->id, $file->path, $file->public_id, $file->extension);
    }

    public function statement(Request $request, string $supplier, PayablesQuery $query, FinanceWorkbook $workbook): FileResponse
    {
        $company = FinanceAccess::company($request);
        $record = $company->suppliers()->where('workspace_id', $company->workspace_id)->where('public_id', $supplier)->firstOrFail();

        return $query->statement($company, $record, $workbook);
    }
}
