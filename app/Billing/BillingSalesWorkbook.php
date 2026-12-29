<?php

namespace App\Billing;

use Carbon\CarbonImmutable;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Table;
use PhpOffice\PhpSpreadsheet\Worksheet\Table\TableStyle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

abstract class BillingSalesWorkbook
{
    protected const string MONEY = '#,##0.00';

    protected const string PERCENT = '+0.00%;[Red]-0.00%;0%';

    protected const string DATETIME = 'dd/mm/yyyy hh:mm:ss';

    protected function __construct(
        private readonly string $title,
        private readonly string $note,
        private readonly string $tablePrefix,
    ) {}

    /** @return list<int|float|string> */
    protected function comparisonValues(SalesComparison $comparison): array
    {
        return [
            $comparison->previous_sales_count,
            $comparison->sales_change_percent === null ? 'Novo' : $comparison->sales_change_percent / 100,
            ...$this->revenueComparisonValues($comparison),
        ];
    }

    /** @return list<int|float|string> */
    protected function revenueComparisonValues(SalesComparison $comparison): array
    {
        return [
            $comparison->previous_revenue_minor / 100,
            $comparison->revenue_change_percent === null ? 'Novo' : $comparison->revenue_change_percent / 100,
        ];
    }

    protected function period(?string $from, ?string $to): string
    {
        $from = $from ? CarbonImmutable::parse($from)->format('d/m/Y') : null;
        $to = $to ? CarbonImmutable::parse($to)->format('d/m/Y') : null;

        return match (true) {
            $from && $to => "De {$from} a {$to}",
            $from !== null => "Desde {$from}",
            $to !== null => "Até {$to}",
            default => 'Todo o histórico',
        };
    }

    /** @param array<string, int> $columns */
    protected function heading(Worksheet $sheet, string $period, array $columns): void
    {
        $last = Coordinate::stringFromColumnIndex(count($columns));
        $sheet->setShowGridlines(false);
        $sheet->freezePane('B7');
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setFitToWidth(1)->setFitToHeight(0);
        $sheet->getRowDimension(1)->setRowHeight(34);
        $sheet->getStyle('A1')->getFont()->setSize(20)->setBold(true)->getColor()->setRGB('173B3A');
        $sheet->getStyle("A2:{$last}4")->getFont()->setSize(10)->getColor()->setRGB('526264');
        foreach ([
            1 => $this->title.' · '.$sheet->getTitle(),
            2 => $period.' · Pagamentos confirmados em produção · Hora de Luanda',
            3 => $this->note,
            4 => 'facturac.ao · Exportado em '.now('Africa/Luanda')->format('d/m/Y H:i'),
        ] as $row => $text) {
            $sheet->mergeCells("A{$row}:{$last}{$row}")->setCellValueExplicit('A'.$row, $text, DataType::TYPE_STRING);
        }
        $this->row($sheet, 6, array_keys($columns));
        foreach (array_values($columns) as $index => $width) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($index + 1))->setWidth($width);
        }
    }

    /** @param list<string|int|float> $values */
    protected function row(Worksheet $sheet, int $row, array $values): void
    {
        foreach ($values as $index => $value) {
            $sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($index + 1).$row, $value,
                is_string($value) ? DataType::TYPE_STRING : DataType::TYPE_NUMERIC);
        }
    }

    /** @param array<string, string> $formats */
    protected function finish(Worksheet $sheet, int $lastRow, array $formats, bool $hasTotal = false): void
    {
        $sheet->setSelectedCell('A1');
        if ($lastRow === 6) {
            $sheet->setCellValueExplicit('A7', 'Sem vendas no período seleccionado.', DataType::TYPE_STRING);

            return;
        }
        $last = $sheet->getHighestDataColumn(6);
        $tableEnd = $hasTotal ? $lastRow - 1 : $lastRow;
        $table = new Table("A6:{$last}{$tableEnd}", $this->tablePrefix.$sheet->getTitle());
        $table->setStyle((new TableStyle)->setTheme(TableStyle::TABLE_STYLE_MEDIUM2)->setShowRowStripes(true));
        $sheet->addTable($table);
        foreach ($formats as $column => $format) {
            $sheet->getStyle("{$column}7:{$column}{$lastRow}")->getNumberFormat()->setFormatCode($format);
        }
    }
}
