<?php

namespace App\Billing;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use stdClass;

/**
 * @phpstan-import-type Plan from SubscriptionPlanSales
 * @phpstan-import-type Period from SubscriptionPlanSales
 * @phpstan-import-type Breakdown from SubscriptionPlanSales
 * @phpstan-import-type Trend from SubscriptionPlanSales
 */
final class PlatformRevenueWorkbook extends BillingSalesWorkbook
{
    private const string SHARE = '0.00%';

    private const string SUBSCRIPTION_CHANGE = '+0.00#%;[Red]-0.00#%;0%';

    private const int MAX_BUYERS = 20_000;

    public function __construct()
    {
        parent::__construct(
            'Receita da Facturac',
            'Receita bruta em Kz, antes das comissões da WiPay. Cada pagamento conta como uma venda.',
            'Receita',
        );
    }

    public function build(PlatformRevenue $sales): Spreadsheet
    {
        [$report, $trend, $buyers] = DB::transaction(fn (): array => [
            $sales->summary(), $sales->trend(), $sales->subscriptions()->companiesForExport(self::MAX_BUYERS),
        ]);
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($limit !== -1 && $limit < 512 * 1024 * 1024) {
            ini_set('memory_limit', '512M');
        }
        $comparison = $report['comparison'];
        $period = $this->period($sales->from, $sales->to);
        $book = new Spreadsheet;
        $book->getProperties()->setCreator('facturac.ao')->setTitle('Receita da Facturac');
        $summary = $book->getActiveSheet()->setTitle('Resumo');
        $summaryPeriod = $comparison === null ? $period
            : $period.' · Período anterior · '.$this->period($comparison['from'], $comparison['to']);
        $this->heading($summary, $summaryPeriod, [
            'Origem' => 28, 'Vendas' => 16, 'Receita bruta (Kz)' => 26, '% da receita' => 24,
            ...($comparison ? [
                'Vendas anteriores' => 22, 'Variação das vendas' => 24, 'Receita anterior (Kz)' => 26,
                'Variação da receita' => 24, '% da receita anterior' => 25,
            ] : []),
        ]);

        $row = 6;
        $total = $report['total'];
        $sources = ['subscriptions' => 'Subscrições', 'document_packs' => 'Documentos extra'];
        if ($report['sources']['establishments']['sales_count'] > 0
            || ($comparison['sources']['establishments']->previous_sales_count ?? 0) > 0) {
            $sources['establishments'] = 'Activação de locais';
        }
        foreach ([...$sources, 'total' => 'Total'] as $source => $label) {
            $figures = $source === 'total' ? $total : $report['sources'][$source];
            $values = [
                $label, $figures['sales_count'], $figures['revenue_minor'] / 100,
                $this->share($figures['revenue_minor'], $total['revenue_minor']),
            ];
            if ($comparison !== null) {
                $change = $source === 'total' ? $comparison['total'] : $comparison['sources'][$source];
                array_push($values, ...$this->comparisonValues($change));
                $values[] = $this->share($change->previous_revenue_minor, $comparison['total']->previous_revenue_minor);
            }
            $this->row($summary, ++$row, $values);
        }

        $this->finish($summary, $row, [
            'C' => self::MONEY, 'D' => self::SHARE,
            ...($comparison ? ['F' => self::PERCENT, 'G' => self::MONEY, 'H' => self::PERCENT, 'I' => self::SHARE] : []),
        ], hasTotal: true);
        $last = $comparison ? 'I' : 'D';
        $totalStyle = $summary->getStyle("A{$row}:{$last}{$row}");
        $totalStyle->getFont()->setBold(true)->getColor()->setRGB('173B3A');
        $totalStyle->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('DDEFEA');
        $summary->getRowDimension($row)->setRowHeight(22);
        $summary->mergeCells("A11:{$last}11")->setCellValue('A11', $comparison
            ? '«Novo» indica vendas sem actividade no período anterior. O traço indica que não houve receita para calcular a percentagem.'
            : 'Sem período anterior para comparar. Seleccione um intervalo de datas no painel para ver a variação.');
        $summary->getStyle('A11')->getFont()->setSize(10)->getColor()->setRGB('526264');
        $this->subscriptionBreakdown($summary, $report['subscriptionBreakdown']);

        $history = $book->createSheet()->setTitle('Evolução');
        $this->heading($history, $period, [
            'Início' => 27, 'Fim' => 27, 'Vendas' => 16, 'Receita bruta (Kz)' => 26,
        ]);
        $row = 6;
        foreach ($trend['points'] ?? [] as $point) {
            $this->row($history, ++$row, [
                Date::dateTimeToExcel(CarbonImmutable::parse($point['from'])),
                Date::dateTimeToExcel(CarbonImmutable::parse($point['to'])),
                $point['sales_count'], $point['revenue_minor'] / 100,
            ]);
        }
        $this->finish($history, $row, ['A' => self::DATETIME, 'B' => self::DATETIME, 'D' => self::MONEY]);
        $this->subscriptionSheets($book, $report['plans'], $buyers, $period, $summaryPeriod, $comparison !== null);
        $this->subscriptionTrends($book, $period, $report['subscriptionTrend'], $report['plans']);
        $book->setActiveSheetIndex(0);

        return $book;
    }

    /**
     * @param  Trend|null  $overall
     * @param  list<Plan>  $plans
     */
    private function subscriptionTrends(Spreadsheet $book, string $period, ?array $overall, array $plans): void
    {
        $sheet = $book->createSheet()->setTitle('Subscrições');
        $columns = ['Período' => 24, 'Início' => 24, 'Fim' => 24, 'Novas subscrições (Kz)' => 26, 'Renovações (Kz)' => 24];
        $this->heading($sheet, $period, $columns);
        $sheet->freezePane('B5');
        $sheet->setCellValue('A3', 'A primeira subscrição paga de cada empresa conta como nova. Os pagamentos seguintes contam como renovações.');
        $sheet->getColumnDimension('F')->setWidth(3);
        if ($overall === null) {
            $this->row($sheet, 7, ['Sem subscrições pagas no período seleccionado.']);

            return;
        }

        $top = 6;
        $groups = [['name' => 'Todos os planos', 'trend' => $overall], ...$plans];
        foreach ($groups as $group) {
            $title = $group['name'];
            $label = isset($group['public_id']) ? $title.' · '.$group['public_id'] : $title;
            $sheet->mergeCells("A{$top}:E{$top}");
            $this->row($sheet, $top, [$label]);
            $sheet->getStyle("A{$top}")->getFont()->setSize(12)->setBold(true)->getColor()->setRGB('173B3A');
            $sheet->getRowDimension($top)->setRowHeight(24);
            $header = $top + 1;
            $this->row($sheet, $header, array_keys($columns));
            $style = $sheet->getStyle("A{$header}:E{$header}");
            $style->getFont()->setBold(true)->getColor()->setRGB('173B3A');
            $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('DDEFEA');
            $last = $header;
            foreach ($overall['points'] as $index => $point) {
                $start = CarbonImmutable::parse($point['from']);
                $end = CarbonImmutable::parse($point['to']);
                $periodLabel = match ($overall['granularity']) {
                    'hour' => $start->format('H:i'),
                    'day' => $start->format('d/m/Y'),
                    'month' => $start->format('m/Y'),
                    'year' => $start->year === $end->year ? $start->format('Y') : $start->year.' – '.$end->year,
                    default => $start->format('d/m').' – '.$end->format('d/m/Y'),
                };
                $values = $group['trend']['points'][$index] ?? null;
                $this->row($sheet, ++$last, [
                    $periodLabel, Date::dateTimeToExcel($start), Date::dateTimeToExcel($end),
                    ($values['new_revenue_minor'] ?? 0) / 100, ($values['renewal_revenue_minor'] ?? 0) / 100,
                ]);
            }
            $first = $header + 1;
            $sheet->getStyle("B{$first}:C{$last}")->getNumberFormat()->setFormatCode(self::DATETIME);
            $sheet->getStyle("D{$first}:E{$last}")->getNumberFormat()->setFormatCode(self::MONEY);
            SubscriptionRevenueCharts::add($sheet, $title, $header, $last);
            $top = max($last + 3, $top + SubscriptionRevenueCharts::HEIGHT + 2);
        }
    }

    /** @param Breakdown $breakdown */
    private function subscriptionBreakdown(Worksheet $sheet, array $breakdown): void
    {
        $comparison = $breakdown['comparison'];
        $last = $comparison ? 'I' : 'D';
        $sheet->mergeCells("A13:{$last}13")->setCellValue('A13', 'Receita de subscrições');
        $sheet->getStyle('A13')->getFont()->setBold(true)->setSize(14)->getColor()->setRGB('173B3A');
        $sheet->getRowDimension(13)->setRowHeight(26);
        $this->row($sheet, 14, [
            'Tipo de compra', 'Compras', 'Receita bruta (Kz)', '% das subscrições',
            ...($comparison ? [
                'Compras anteriores', 'Variação das compras', 'Receita anterior (Kz)', 'Variação da receita', '% da receita anterior',
            ] : []),
        ]);
        $header = $sheet->getStyle("A14:{$last}14");
        $header->getFont()->setBold(true)->getColor()->setRGB('173B3A');
        $header->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('DDEFEA');
        $sheet->getStyle("B14:{$last}14")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $total = $breakdown['new']['revenue_minor'] + $breakdown['renewals']['revenue_minor'];
        $previousTotal = array_sum(array_column($comparison ?? [], 'previous_revenue_minor'));
        $row = 14;
        foreach (['new' => 'Novas subscrições', 'renewals' => 'Renovações'] as $type => $label) {
            $figures = $breakdown[$type];
            $values = [
                $label, $figures['sales_count'], $figures['revenue_minor'] / 100, $this->share($figures['revenue_minor'], $total),
            ];
            if ($comparison !== null) {
                array_push($values, ...$this->comparisonValues($comparison[$type]));
                $values[] = $this->share($comparison[$type]->previous_revenue_minor, $previousTotal);
            }
            $this->row($sheet, ++$row, $values);
        }
        $sheet->getStyle('C15:C16')->getNumberFormat()->setFormatCode(self::MONEY);
        $sheet->getStyle('D15:D16')->getNumberFormat()->setFormatCode(self::SHARE);
        if ($comparison !== null) {
            $sheet->getStyle('F15:F16')->getNumberFormat()->setFormatCode(self::PERCENT);
            $sheet->getStyle('G15:G16')->getNumberFormat()->setFormatCode(self::MONEY);
            $sheet->getStyle('H15:H16')->getNumberFormat()->setFormatCode(self::SUBSCRIPTION_CHANGE);
            $sheet->getStyle('I15:I16')->getNumberFormat()->setFormatCode(self::SHARE);
        }
        $sheet->mergeCells('A18:D18')->setCellValue('A18', 'Só a primeira subscrição paga de cada empresa conta como nova.');
        $sheet->mergeCells('A19:D19')->setCellValue('A19', 'Os pagamentos seguintes são renovações, mesmo quando a empresa muda de plano ou periodicidade.');
        $sheet->getStyle('A18:D19')->getFont()->setSize(10)->getColor()->setRGB('526264');
    }

    /**
     * @param  list<Plan>  $plans
     * @param  Collection<int, stdClass>  $buyers
     */
    private function subscriptionSheets(Spreadsheet $book, array $plans, Collection $buyers, string $period, string $summaryPeriod, bool $compare): void
    {
        $totals = $book->createSheet()->setTitle('Planos');
        $periods = $book->createSheet()->setTitle('Períodos');
        $companies = $book->createSheet()->setTitle('Empresas');
        $columns = [
            'Compras' => 14, 'Empresas' => 15, 'Receita bruta (Kz)' => 24,
            'Novas subscrições (Kz)' => 27,
            ...($compare ? ['Novas · anterior (Kz)' => 26, 'Novas · variação da receita' => 31] : []),
            'Renovações (Kz)' => 23,
            ...($compare ? ['Renovações · anterior (Kz)' => 31, 'Renovações · variação da receita' => 37] : []),
            'Novas subscrições' => 23, 'Renovações' => 18,
        ];
        $changes = $compare ? [
            'Compras anteriores' => 22, 'Variação das compras' => 25,
            'Receita anterior (Kz)' => 25, 'Variação da receita' => 24,
        ] : [];
        $this->heading($totals, $summaryPeriod, ['Plano' => 32, ...$columns, ...$changes, 'ID do plano' => 34]);
        $this->heading($periods, $summaryPeriod, [
            'Plano' => 32, 'Periodicidade' => 20, ...$columns, ...$changes, 'ID do plano' => 34, 'ID da periodicidade' => 34,
        ]);
        $this->heading($companies, $period, [
            'Plano' => 32, 'Periodicidade' => 20, 'Empresa' => 40, 'Compras' => 14, 'Total pago (Kz)' => 24,
            'Última compra' => 26, 'ID da empresa' => 34, 'ID do plano' => 34, 'ID da periodicidade' => 34,
        ]);
        $changeNote = $compare ? ' Nas colunas de variação, «Novo» indica que não houve compras no período anterior.' : '';
        $totals->setCellValue('A3', 'Cada empresa conta uma vez por plano. Só a primeira subscrição paga na Facturac conta como nova.'.$changeNote);
        $periods->setCellValue('A3', 'Os pagamentos seguintes são renovações, mesmo quando a empresa muda de plano ou periodicidade.'.$changeNote);
        $companies->setCellValue('A3', 'Cada linha reúne as compras de uma empresa para o mesmo plano e a mesma periodicidade.');

        $planRow = $periodRow = $buyerRow = 6;
        $byPeriod = $buyers->groupBy('period_id');
        foreach ($plans as $plan) {
            $this->row($totals, ++$planRow, [$plan['name'], ...$this->subscriptionValues($plan), $plan['public_id']]);
            foreach ($plan['periods'] as $option) {
                $this->row($periods, ++$periodRow, [
                    $plan['name'], $option['label'], ...$this->subscriptionValues($option),
                    $plan['public_id'], $option['public_id'],
                ]);
                foreach ($byPeriod[$option['public_id']] ?? [] as $company) {
                    $this->row($companies, ++$buyerRow, [
                        $plan['name'], $option['label'], $company->name, (int) $company->sales_count,
                        $company->revenue_minor / 100, Date::dateTimeToExcel(CarbonImmutable::parse($company->last_paid_at, 'Africa/Luanda')),
                        $company->public_id, $plan['public_id'], $option['public_id'],
                    ]);
                }
            }
        }

        $this->finish($totals, $planRow, [
            'D' => self::MONEY, 'E' => self::MONEY, 'F' => self::MONEY,
            ...($compare ? [
                'G' => self::SUBSCRIPTION_CHANGE, 'H' => self::MONEY, 'I' => self::MONEY, 'J' => self::SUBSCRIPTION_CHANGE,
                'N' => self::PERCENT, 'O' => self::MONEY, 'P' => self::PERCENT,
            ] : []),
        ]);
        $this->finish($periods, $periodRow, [
            'E' => self::MONEY, 'F' => self::MONEY, 'G' => self::MONEY,
            ...($compare ? [
                'H' => self::SUBSCRIPTION_CHANGE, 'I' => self::MONEY, 'J' => self::MONEY, 'K' => self::SUBSCRIPTION_CHANGE,
                'O' => self::PERCENT, 'P' => self::MONEY, 'Q' => self::PERCENT,
            ] : []),
        ]);
        $this->finish($companies, $buyerRow, ['E' => self::MONEY, 'F' => self::DATETIME]);
        if ($planRow > 6) {
            $totals->getStyle(($compare ? 'Q7:Q' : 'I7:I').$planRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $periods->getStyle(($compare ? 'R7:S' : 'J7:K').$periodRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        }
        if ($buyerRow > 6) {
            $companies->getStyle("G7:I{$buyerRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        }
    }

    /**
     * @param  Plan|Period  $sales
     * @return list<int|float|string>
     */
    private function subscriptionValues(array $sales): array
    {
        $breakdown = $sales['breakdown'];
        $changes = $breakdown['comparison'];

        return [
            $sales['sales_count'], $sales['companies_count'], $sales['revenue_minor'] / 100,
            $breakdown['new']['revenue_minor'] / 100,
            ...($changes ? $this->revenueComparisonValues($changes['new']) : []),
            $breakdown['renewals']['revenue_minor'] / 100,
            ...($changes ? $this->revenueComparisonValues($changes['renewals']) : []),
            $breakdown['new']['sales_count'], $breakdown['renewals']['sales_count'],
            ...($sales['comparison'] ? $this->comparisonValues($sales['comparison']) : []),
        ];
    }

    private function share(int $amount, int $total): float|string
    {
        return $total === 0 ? '—' : $amount / $total;
    }
}
