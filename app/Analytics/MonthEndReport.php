<?php

namespace App\Analytics;

use App\ExpenseCategory;
use App\Fiscal\Agt\InboxHistory;
use App\Fiscal\Documents\CurrentAgtState;
use App\FiscalDocumentStatus;
use App\FiscalTaxType;
use App\Models\ExpenseAttachment;
use App\Models\ExpensePayment;
use App\Models\FiscalDocumentLineTax;
use App\Models\LegalEntity;
use App\Models\MonthlyReview;
use Brick\Math\BigInteger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;

final readonly class MonthEndReport
{
    public const array MANUAL = ['issued', 'series', 'received', 'support', 'bank', 'vat'];

    public function __construct(
        private FinanceLedger $ledger,
        private ReceivablesQuery $balances,
        private InboxHistory $history,
        private SimplifiedVatReport $simplified,
        private BankMatching $bank,
    ) {}

    /** @return array<string,mixed> */
    public function snapshot(LegalEntity $company, string $month): array
    {
        $today = CarbonImmutable::today('Africa/Luanda');
        $start = CarbonImmutable::parse($month.'-01', 'Africa/Luanda');
        $from = $start->toDateString();
        $to = $start->endOfMonth()->min($today)->toDateString();
        $totals = $sales = $receipts = $expenses = $payments = $receivables = $payables = $proofs = $suppliers = [];
        $invalid = $unknown = $uncategorised = $unchecked = $missing = $taxIncomplete = 0;
        $documents = $this->ledger->documents($company)->whereDate('document_date', '>=', $from)->whereDate('document_date', '<=', $to)
            ->with(['submissions:id,fiscal_document_id,qualified_projection,reducer_version,status'])
            ->addSelect(['vat_minor' => FiscalDocumentLineTax::query()->selectRaw('SUM(tax_contribution_minor)')
                ->whereColumn('fiscal_document_id', 'fiscal_documents.id')->where('tax_type', FiscalTaxType::Vat)])
            ->orderBy('document_date')->orderBy('id');
        foreach ($documents->lazy(200) as $doc) {
            $type = $doc->document_type;
            $ccy = $doc->currency_code;
            $state = CurrentAgtState::status($doc);
            $excluded = $doc->status === FiscalDocumentStatus::Invalid || in_array($doc->agt_document_status, ['A', 'R'], true)
                || in_array($state->value, ['invalid', 'rejected', 'cancelled', 'failed'], true);
            if ($excluded && $doc->agt_document_status !== 'A' && $state->value !== 'cancelled') {
                $invalid++;
            }
            if (! $excluded && $state->value !== 'valid') {
                $unknown++;
            }
            $sign = $excluded ? 0 : ($type->reducesReceivable() ? -1 : (in_array($type->value, BillingDefinition::billableTypes(), true) ? 1 : 0));
            $vat = $doc->getAttribute('vat_minor');
            if ($sign && $vat === null && $doc->tax_payable_minor > 0) {
                $taxIncomplete++;
            }
            $this->add($totals, $ccy, 'sales', $sign * $doc->gross_total_minor);
            $this->add($totals, $ccy, 'vat', $sign * (int) $vat);
            $amount = $this->ledger->payment($doc);
            $this->add($totals, $ccy, 'receipts', $excluded ? 0 : $amount);
            $meta = [$doc->document_date->toDateString(), $doc->document_no, $doc->customer_name, $doc->customer_tax_identification_number, $ccy];
            if (! $type->settlesOtherDocuments()) {
                $sales[] = [...$meta, $doc->net_total_minor, $doc->tax_payable_minor, $doc->gross_total_minor, $sign * $doc->gross_total_minor,
                    $vat === null && $doc->tax_payable_minor > 0 ? null : $sign * (int) $vat, $excluded ? 'Excluído' : $state->label()];
            }
            if ($type->isReceipt()) {
                $receipts[] = [...$meta, $doc->payment_date?->toDateString(), $excluded ? 0 : $amount, $excluded ? 'Excluído' : $state->label()];
            }
        }

        $purchases = $this->ledger->expenses($company)->whereDate('document_date', '>=', $from)->whereDate('document_date', '<=', $to);
        foreach ($purchases->with('supplier')->orderBy('document_date')->orderBy('id')->lazy(200) as $purchase) {
            $supplier = $purchase->supplier;
            $suppliers[$supplier->id] = true;
            if ($purchase->category === ExpenseCategory::Uncategorised) {
                $uncategorised++;
            }
            if (! $supplier->name) {
                $missing++;
            }
            $ccy = $purchase->currency_code;
            $this->add($totals, $ccy, 'expenses', $purchase->gross_total_minor);
            $this->add($totals, $ccy, 'purchaseTax', $purchase->tax_payable_minor);
            $expenses[] = [$purchase->document_date->toDateString(), $purchase->document_no, $supplier->name, $supplier->tax_identification_number,
                $ccy, $purchase->net_total_minor, $purchase->tax_payable_minor, $purchase->gross_total_minor, $purchase->category->label(), $purchase->due_on?->toDateString()];
        }

        $paid = ExpensePayment::query()->whereIn('expense_id', $this->ledger->expenses($company)->select('id'))
            ->whereDate('paid_on', '>=', $from)->whereDate('paid_on', '<=', $to)->whereNull('voided_at');
        foreach ((clone $paid)->with('expense.supplier')->orderBy('paid_on')->orderBy('id')->lazy(200) as $payment) {
            $purchase = $payment->expense;
            $this->add($totals, $purchase->currency_code, 'paid', $payment->amount_minor);
            $payments[] = [$payment->paid_on->toDateString(), $purchase->document_no, $purchase->supplier->name,
                $purchase->supplier->tax_identification_number, $purchase->currency_code, $payment->amount_minor, $payment->reference];
        }

        foreach ($this->ledger->customers($company, $to)->orderBy('document_date')->orderBy('id')->lazy(200) as $doc) {
            $open = $this->balances->outstandingMinor($doc);
            if ($open > 0) {
                $this->add($totals, $doc->currency_code, 'receivable', $open);
                $receivables[] = [$doc->document_date->toDateString(), $doc->document_no, $doc->customer_name, $doc->customer_tax_identification_number,
                    $doc->currency_code, $doc->due_date?->toDateString(), $open];
            }
        }
        foreach ($this->ledger->suppliers($company, $to)->with('supplier')->orderBy('document_date')->orderBy('id')->lazy(200) as $entry) {
            $settled = (int) $entry->getAttribute('settled_minor');
            $open = $entry->gross_total_minor - $settled;
            if ($entry->due_on === null && $entry->paid_minor === 0) {
                if ($entry->document_date->toDateString() >= $from) {
                    $unchecked++;
                }

                continue;
            }
            if ($open > 0) {
                $this->add($totals, $entry->currency_code, 'payable', $open);
                $payables[] = [$entry->document_date->toDateString(), $entry->document_no, $entry->supplier->name, $entry->supplier->tax_identification_number,
                    $entry->currency_code, $entry->due_on?->toDateString(), $open];
            }
        }
        $purchaseIds = $this->ledger->expenses($company)->select('id')->whereDate('document_date', '>=', $from)->whereDate('document_date', '<=', $to);
        $files = ExpenseAttachment::query()->with('expense.supplier')->whereIn('expense_id', $this->ledger->expenses($company)->select('id'))
            ->where(fn ($q) => $q->where(fn ($filter) => $filter->whereNull('expense_payment_id')->whereIn('expense_id', $purchaseIds))
                ->orWhereIn('expense_payment_id', (clone $paid)->select('id')))->orderBy('id');
        foreach ($files->lazy(100) as $file) {
            $proofs[] = [$file->public_id, $file->expense->document_no, $file->expense->supplier->tax_identification_number,
                $file->expense_payment_id ? 'Pagamento' : 'Compra', $file->extension, $file->bytes];
        }
        if ($totals === []) {
            $this->add($totals, $company->currency_code, 'sales', 0);
        }
        ksort($totals);
        $totals = array_values($totals);
        $history = $this->history->monthlyEvidence($company, $from, $to);
        $regime = $company->tax_regime?->label();
        $simplified = $this->simplified->forMonth($company, $month);
        $bank = [];
        $pendingBank = 0;
        $movements = $this->bank->movements($company)->where('booked_on', '>=', $from)->where('booked_on', '<', CarbonImmutable::parse($to)->addDay()->toDateString())->orderBy('booked_on')->orderBy('id');
        foreach ($movements->lazy(200) as $movement) {
            $pendingBank += (int) ($movement->classification === null);
            $bank[] = [$movement->booked_on->toDateString(), $movement->account, $movement->currency_code, $movement->amount_minor,
                $movement->label ?? 'Por rever', $movement->public_id, $movement->revision];
        }
        $details = compact('sales', 'receipts', 'expenses', 'payments', 'receivables', 'payables', 'proofs', 'bank');
        $counts = [...array_map('count', $details), 'suppliers' => count($suppliers), ...compact('pendingBank', 'invalid', 'unknown', 'uncategorised', 'unchecked', 'missing', 'taxIncomplete')];
        $checks = [
            'issued' => ['Conferir as vendas na Caixa AGT', "{$history['issued']} resumos guardados. Compare também vendas de outros programas.", null],
            'series' => ['Verificar séries e numeração', 'Confira cada série utilizada e eventuais saltos na numeração.', null],
            'received' => ['Rever facturas recebidas', "{$history['received']} resumos guardados. {$history['pending']} sem decisão registada. Consulte o mês completo.", null],
            'rejected' => ['Resolver documentos com erro', $invalid ? "{$invalid} documentos excluídos a rever no Monitor AGT." : "Sem recusas em aberto. {$unknown} documentos sem validação confirmada.", $invalid === 0],
            'classified' => ['Classificar as despesas', $uncategorised ? "{$uncategorised} por classificar." : 'Todas as compras do mês estão classificadas.', $uncategorised === 0],
            'support' => ['Conferir fornecedores e comprovativos', "{$missing} compras sem nome do fornecedor. {$unchecked} pagamentos por conferir.", null],
            'bank' => ['Conferir o extracto bancário', $bank ? count($bank)." movimentos importados. {$pendingBank} por rever." : 'Importe o extracto ou confirme a conferência manual das contas.', $bank ? $pendingBank === 0 : null],
            'vat' => ['Rever impostos com o contabilista', 'Confira o regime, as linhas de IVA e o suporte de cada compra. Não há dedução automática.', null],
        ];
        $fingerprint = hash('sha256', json_encode([$company->public_id, $month, $regime, $totals, $counts, $history, $details, $simplified], JSON_THROW_ON_ERROR));
        $review = MonthlyReview::query()->where('workspace_id', $company->workspace_id)->where('legal_entity_id', $company->id)->where('month', $month)->first();
        $stale = $review && $review->fingerprint !== $fingerprint;
        $manual = $stale ? [] : ($review->checks ?? []);
        $steps = [];
        foreach ($checks as $key => [$title,$detail,$automatic]) {
            $steps[] = ['key' => $key, 'title' => $title, 'detail' => $detail, 'manual' => $automatic === null, 'done' => $automatic ?? in_array($key, $manual, true)];
        }
        $summary = [
            'company' => $company->public_id, 'companyName' => $company->legal_name, 'month' => $month, 'from' => $from, 'to' => $to,
            'previous' => $month === '2000-01' ? null : $start->subMonth()->format('Y-m'),
            'next' => $start->isSameMonth($today) ? null : $start->addMonth()->format('Y-m'),
            'current' => $start->isSameMonth($today), 'latest' => $today->format('Y-m'), 'regime' => $regime, 'simplified' => $simplified,
            'counts' => $counts, 'totals' => $totals, 'checks' => $steps, 'fingerprint' => $fingerprint,
            'stale' => $stale, 'revision' => $review->revision ?? 0,
            'completed' => $stale ? null : $review?->completed_at?->setTimezone('Africa/Luanda')->format('d/m/Y H:i'),
            'history' => Arr::except($history, ['version']),
        ];

        return ['summary' => $summary, 'details' => $details];
    }

    /** @param array<string,array<string,string>> $totals */
    private function add(array &$totals, string $ccy, string $field, int $amount): void
    {
        $totals[$ccy] ??= ['currency' => $ccy, ...array_fill_keys(['sales', 'expenses', 'receipts', 'paid', 'receivable', 'payable', 'vat', 'purchaseTax'], '0')];
        $totals[$ccy][$field] = (string) BigInteger::of($totals[$ccy][$field])->plus($amount);
    }
}
