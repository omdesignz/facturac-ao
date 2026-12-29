<?php

namespace App\Analytics;

use App\Models\Expense;
use App\Models\LegalEntity;
use App\Models\Supplier;
use Brick\Math\BigInteger;
use Carbon\CarbonImmutable;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

final class PayablesQuery
{
    public const string OPEN = 'CASE WHEN due_on IS NOT NULL OR paid_minor > 0 THEN gross_total_minor - paid_minor ELSE 0 END';

    /** @return array<string,mixed>|null */
    public function upcoming(LegalEntity $company, CarbonImmutable $today): ?array
    {
        $day = $today->setTimezone('Africa/Luanda')->startOfDay();
        $end = $day->addDays(30)->toDateString();
        $query = $company->expenses()->where('workspace_id', $company->workspace_id)
            ->whereNotNull('due_on')->whereDate('due_on', '<=', $end)->whereColumn('paid_minor', '<', 'gross_total_minor');
        $totals = (clone $query)->toBase()->selectRaw('currency_code, COUNT(*) AS items, SUM(gross_total_minor - paid_minor) AS pending')
            ->groupBy('currency_code')->orderBy('currency_code')->get();
        if ($totals->isEmpty()) {
            return null;
        }
        $items = $query->with('supplier:id,name,tax_identification_number')->orderBy('due_on')->orderBy('id')->limit(5)->get();

        return [
            'from' => $day->toDateString(), 'to' => $end, 'count' => (int) $totals->sum('items'),
            'totals' => $totals->map(fn (object $total): array => ['currency' => $total->currency_code, 'open' => (string) $total->pending])->all(),
            'items' => $items->map(fn (Expense $expense): array => [
                'id' => $expense->public_id, 'supplier' => $expense->supplier->name ?: $expense->supplier->tax_identification_number,
                'number' => $expense->document_no, 'due' => $expense->due_on?->toDateString(),
                'open' => $expense->outstandingMinor(), 'currency' => $expense->currency_code,
            ])->all(),
        ];
    }

    public function statement(LegalEntity $company, Supplier $supplier, FinanceWorkbook $workbook): Response
    {
        $query = $company->expenses()->where('workspace_id', $company->workspace_id)->where('supplier_id', $supplier->id)
            ->with(['payments' => fn ($q) => $q->orderBy('paid_on')->orderBy('id')])->orderBy('document_date')->orderBy('id');
        if ((clone $query)->count() > 9000) {
            throw ValidationException::withMessages(['export' => 'O extracto é demasiado extenso. Exporte o fecho mensal por período.']);
        }
        $totals = $rows = $payments = [];
        foreach ($query->lazy(200) as $entry) {
            $currency = $entry->currency_code;
            $open = $entry->outstandingMinor();
            $totals[$currency] ??= [$currency, 0, '0', '0', '0', '0'];
            $totals[$currency][1]++;
            foreach ([$entry->gross_total_minor, $entry->paid_minor, $open ?? 0, $open === null ? $entry->gross_total_minor : 0] as $index => $amount) {
                $totals[$currency][$index + 2] = (string) BigInteger::of($totals[$currency][$index + 2])->plus($amount);
            }
            $rows[] = [$entry->document_date->toDateString(), $entry->document_no, $entry->category->label(), $entry->due_on?->toDateString(),
                $currency, $entry->gross_total_minor, $entry->paid_minor, $open, $open === null ? 'Por conferir' : ($open === 0 ? 'Liquidada' : 'Em aberto')];
            foreach ($entry->payments as $payment) {
                $payments[] = [$payment->paid_on->toDateString(), $entry->document_no, $currency, $payment->amount_minor,
                    $payment->voided_at ? 'Estornado' : 'Registado', $payment->reference, $payment->voided_at?->setTimezone('Africa/Luanda')->toDateString()];
            }
        }
        ksort($totals);
        $label = ($supplier->name ?: 'Fornecedor').' · NIF '.$supplier->tax_identification_number;

        return $workbook->download($company, 'Conta do fornecedor', 'extracto-fornecedor-'.now('Africa/Luanda')->format('Ymd'), [
            'Saldos' => ['note' => $label.' · As compras por conferir ficam fora do saldo em aberto.',
                'columns' => ['Moeda' => 'code', 'Documentos' => 'number', 'Compras' => 'money', 'Pago' => 'money', 'Em aberto' => 'money', 'Por conferir' => 'money'], 'rows' => array_values($totals)],
            'Compras' => ['note' => $label, 'columns' => ['Compra' => 'date', 'Documento' => 'text', 'Categoria' => 'text', 'Vencimento' => 'date', 'Moeda' => 'code', 'Total' => 'money', 'Pago' => 'money', 'Saldo' => 'money', 'Estado' => 'text'], 'rows' => $rows],
            'Pagamentos' => ['note' => $label.' · Os estornos não contam como pagamentos.', 'columns' => ['Pagamento' => 'date', 'Documento' => 'text', 'Moeda' => 'code', 'Valor' => 'money', 'Estado' => 'text', 'Referência' => 'wide', 'Estorno' => 'date'], 'rows' => $payments],
        ]);
    }
}
