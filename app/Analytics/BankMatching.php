<?php

namespace App\Analytics;

use App\FiscalDocumentType;
use App\Models\BankMovement;
use App\Models\ExpensePayment;
use App\Models\LegalEntity;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/** @phpstan-type Candidate array{classification:string,target:?string,label:string,date:?string,reason:string,score:int} */
final readonly class BankMatching
{
    public const array MANUAL = [
        'fee' => 'Comissão bancária',
        'transfer' => 'Transferência entre contas',
        'other' => 'Outro movimento',
    ];

    public function __construct(private FinanceLedger $ledger, private ReceivablesQuery $balances) {}

    /** @return Builder<BankMovement> */
    public function movements(LegalEntity $company): Builder
    {
        return BankMovement::query()->where('workspace_id', $company->workspace_id)->where('legal_entity_id', $company->id);
    }

    /**
     * Match only the exact signed amount and currency. References and dates rank
     * the options, but cannot bypass a manual review or change a ledger balance.
     *
     * @param  list<BankMovement>  $rows
     * @return array<string,list<Candidate>>
     */
    public function suggestions(LegalEntity $company, array $rows): array
    {
        $byCurrency = $suggestions = [];
        foreach ($rows as $row) {
            if ($row->classification !== null) {
                continue;
            }
            $byCurrency[$row->currency_code][$row->amount_minor][] = $row;
            if ($row->amount_minor < 0 && preg_match('/\b(comissao|comissoes|encargos bancarios|despesas bancarias|tarifas?|bank fees?)\b/', $this->words($row->description))) {
                $suggestions[$row->public_id][] = [
                    'classification' => 'fee', 'target' => null, 'label' => self::MANUAL['fee'], 'date' => null,
                    'reason' => 'Descrição do banco', 'score' => 40,
                ];
            }
        }
        foreach ($byCurrency as $currency => $amounts) {
            $dates = [];
            foreach ($amounts as $entries) {
                foreach ($entries as $row) {
                    $dates[] = $row->booked_on;
                }
            }
            $period = [min($dates)->subDays(90)->toDateString(), max($dates)->addDays(8)->toDateString()];
            $credits = array_filter(array_keys($amounts), fn (int $v): bool => $v > 0);
            $debits = array_map('abs', array_filter(array_keys($amounts), fn (int $v): bool => $v < 0));

            if ($credits) {
                $claimed = $this->claimed($company, 'document');
                $open = $this->ledger->customers($company, now('Africa/Luanda')->toDateString())
                    ->where('currency_code', $currency)->where('document_date', '>=', $period[0])->where('document_date', '<', $period[1])
                    ->whereNotIn('public_id', $claimed)
                    ->where(fn ($q) => $q->whereIn('gross_total_minor', $credits)->orWhereHas('settledBy')->orWhereHas('adjustments'));
                foreach ($open->lazyById(100) as $doc) {
                    foreach ($amounts[$this->balances->outstandingMinor($doc)] ?? [] as $row) {
                        $this->rank($suggestions, $row, 'document', $doc->public_id, $doc->document_no, $doc->customer_name, $doc->document_date);
                    }
                }
                $receipts = $this->ledger->sales($company)->where('currency_code', $currency)
                    ->whereIn('document_type', [FiscalDocumentType::InvoiceReceipt, FiscalDocumentType::SalesTicket, FiscalDocumentType::Receipt])
                    ->whereNotIn('public_id', $claimed)
                    ->whereDoesntHave('settlements.settledDocument', fn ($q) => $q->whereIn('public_id', $claimed))
                    ->whereRaw('COALESCE(payment_date, document_date) >= ? AND COALESCE(payment_date, document_date) < ?', $period)
                    ->where(fn ($q) => $q->whereIn('gross_total_minor', $credits)->orWhereIn('payment_amount_minor', $credits));
                foreach ($receipts->lazyById(100) as $doc) {
                    foreach ($amounts[$this->ledger->payment($doc)] ?? [] as $row) {
                        $this->rank($suggestions, $row, 'document', $doc->public_id, $doc->document_no, $doc->customer_name, $doc->payment_date ?? $doc->document_date);
                    }
                }
            }
            if ($debits) {
                $eligible = $this->ledger->expenses($company)->where('currency_code', $currency)
                    ->whereNotIn('public_id', $this->claimed($company, 'expense'));
                $expenses = (clone $eligible)->where('document_date', '>=', $period[0])->where('document_date', '<', $period[1])->whereIn('gross_total_minor', $debits)
                    ->where('paid_minor', 0)->whereDoesntHave('payments', fn ($q) => $q->whereNull('voided_at'))->with('supplier');
                foreach ($expenses->lazyById(100) as $item) {
                    foreach ($amounts[-$item->gross_total_minor] ?? [] as $row) {
                        $this->rank($suggestions, $row, 'expense', $item->public_id, $item->document_no, $item->supplier->name, $item->document_date);
                    }
                }
                $payments = ExpensePayment::query()->whereIn('expense_id', $eligible->select('id'))
                    ->whereNotIn('public_id', $this->claimed($company, 'payment'))->whereNull('voided_at')
                    ->where('paid_on', '>=', $period[0])->where('paid_on', '<', $period[1])->whereIn('amount_minor', $debits)->with('expense.supplier');
                foreach ($payments->lazyById(100) as $payment) {
                    $item = $payment->expense;
                    foreach ($amounts[-$payment->amount_minor] ?? [] as $row) {
                        $this->rank($suggestions, $row, 'payment', $payment->public_id, $item->document_no, $item->supplier->name, $payment->paid_on, $payment->reference);
                    }
                }
            }
        }

        return $suggestions;
    }

    /** @return Builder<BankMovement> */
    private function claimed(LegalEntity $company, string $type): Builder
    {
        return $this->movements($company)->where('classification', $type)->whereNotNull('target')->select('target');
    }

    /** @param array<string,list<Candidate>> $suggestions */
    private function rank(array &$suggestions, BankMovement $row, string $kind, string $id, string $number, ?string $party,
        CarbonImmutable $date, ?string $reference = null): void
    {
        $distance = (int) $date->diffInDays($row->booked_on, false);
        if ($distance < -7 || $distance > 90) {
            return;
        }
        $text = ' '.$this->words($row->reference.' '.$row->description).' ';
        $hasRef = false;
        foreach ([$number, $reference] as $value) {
            $words = $this->words($value ?? '');
            if (strlen($words) >= 4 && str_contains($text, ' '.$words.' ')) {
                $hasRef = true;
            }
        }
        $who = $this->words($party ?? '');
        $hasParty = strlen($who) >= 4 && str_contains($text, ' '.$who.' ');
        $score = ($hasRef ? 90 : 0) + ($hasParty ? 30 : 0) + max(0, 20 - abs($distance)) + ($kind === 'payment' ? 5 : 0);
        $reason = match (true) {
            $hasRef => 'Valor e referência',
            $hasParty => 'Valor e nome',
            $distance === 0 => 'Valor e data',
            default => 'Mesmo valor',
        };
        $list = $suggestions[$row->public_id] ?? [];
        $list[] = ['classification' => $kind, 'target' => $id, 'label' => ($kind === 'payment' ? 'Pagamento · ' : '').$number.($party ? ' · '.$party : ''),
            'date' => $date->toDateString(), 'reason' => $reason, 'score' => $score];
        usort($list, fn (array $a, array $b): int => [$b['score'], $b['date'], $b['target']] <=> [$a['score'], $a['date'], $a['target']]);
        $suggestions[$row->public_id] = array_slice($list, 0, 8);
    }

    private function words(string $value): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower(Str::ascii($value))));
    }
}
