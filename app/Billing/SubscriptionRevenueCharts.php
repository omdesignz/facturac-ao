<?php

namespace App\Billing;

use PhpOffice\PhpSpreadsheet\Chart\Chart;
use PhpOffice\PhpSpreadsheet\Chart\DataSeries;
use PhpOffice\PhpSpreadsheet\Chart\DataSeriesValues;
use PhpOffice\PhpSpreadsheet\Chart\Legend;
use PhpOffice\PhpSpreadsheet\Chart\PlotArea;
use PhpOffice\PhpSpreadsheet\Chart\Title;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

final class SubscriptionRevenueCharts
{
    public const int HEIGHT = 17;

    public static function add(Worksheet $sheet, string $title, int $header, int $last): void
    {
        $prefix = "'".$sheet->getTitle()."'!";
        $first = $header + 1;
        $count = $last - $header;
        $labels = $values = [];
        foreach (['D' => '2A78D6', 'E' => 'EB6834'] as $column => $colour) {
            $reference = $prefix.'$'.$column.'$';
            $labels[] = new DataSeriesValues(DataSeriesValues::DATASERIES_TYPE_STRING, $reference.$header, null, 1);
            $values[] = new DataSeriesValues(
                DataSeriesValues::DATASERIES_TYPE_NUMBER,
                $reference.$first.':$'.$column.'$'.$last,
                '#,##0.00', $count, fillColor: $colour,
            );
        }
        $categories = new DataSeriesValues(DataSeriesValues::DATASERIES_TYPE_STRING, $prefix.'$A$'.$first.':$A$'.$last, null, $count);
        $columns = new DataSeries(
            DataSeries::TYPE_BARCHART, DataSeries::GROUPING_CLUSTERED, [0, 1],
            $labels, [$categories], $values, DataSeries::DIRECTION_COL,
        );
        $chart = new Chart(
            'Subscricoes'.$header, new Title($title), new Legend(Legend::POSITION_BOTTOM),
            new PlotArea(null, [$columns]), yAxisLabel: new Title('Receita bruta (Kz)'),
        );
        $chart->setTopLeftPosition('G'.($header - 1));
        $chart->setBottomRightPosition('Q'.($header - 1 + self::HEIGHT));
        $sheet->addChart($chart);
    }
}
