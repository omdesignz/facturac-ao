<?php

namespace App\Analytics;

use App\Models\LegalEntity;
use DateTimeImmutable;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

/**
 * @phpstan-type Sheet array{note:string,columns:array<string,string>,rows:iterable<array<int,mixed>>}
 */
final class FinanceWorkbook
{
    /** @param array<string, Sheet> $sheets */
    public function download(LegalEntity $company, string $title, string $filename, array $sheets): Response
    {
        return response($this->bytes($company, $title, $sheets), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$filename.'.xlsx"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @param array<string, Sheet> $sheets */
    public function bytes(LegalEntity $company, string $title, array $sheets): string
    {
        $path = tempnam(sys_get_temp_dir(), 'facturac-');
        if ($path === false) {
            throw new RuntimeException('Ficheiro temporário indisponível.');
        }
        $book = new Spreadsheet;
        try {
            $book->getProperties()->setCreator('facturac.ao')->setTitle($title)->setCompany($company->legal_name);
            $book->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10);
            $cells = 0;
            foreach ($sheets as $name => $data) {
                $sheet = $name === array_key_first($sheets) ? $book->getActiveSheet() : $book->createSheet();
                $sheet->setTitle($name);
                $this->populate($sheet, $title, $company, $data, $cells);
            }
            $book->setActiveSheetIndex(0);
            (new Xlsx($book))->save($path);
            $bytes = file_get_contents($path);
            if ($bytes === false) {
                throw new RuntimeException('Não foi possível gerar o Excel.');
            }

            return $bytes;
        } finally {
            $book->disconnectWorksheets();
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    /** @param Sheet $data */
    private function populate(Worksheet $sheet, string $title, LegalEntity $company, array $data, int &$cells): void
    {
        $columns = $data['columns'];
        $last = Coordinate::stringFromColumnIndex(count($columns));
        $sheet->setShowGridlines(false);
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setFitToWidth(1)->setFitToHeight(0);
        $lines = [$title.' · '.$sheet->getTitle(), $company->legal_name.' · NIF '.$company->tax_identification_number.' · '.now('Africa/Luanda')->format('d/m/Y H:i').' (Luanda)', $data['note']];
        foreach ($lines as $offset => $caption) {
            $n = $offset + 1;
            $sheet->mergeCells("A{$n}:{$last}{$n}");
            $sheet->setCellValueExplicit('A'.$n, $caption, DataType::TYPE_STRING);
            $sheet->getRowDimension($n)->setRowHeight($offset === 0 ? 34 : 31);
            $sheet->getStyle('A'.$n)->getAlignment()->setWrapText(true)->setVertical('center');
            $sheet->getStyle('A'.$n)->getFont()->setBold($offset === 0)->setSize($offset === 0 ? 17 : 10)->getColor()->setRGB($offset === 0 ? '173B3A' : '526264');
        }
        $types = array_values($columns);
        foreach (array_keys($columns) as $index => $label) {
            $col = Coordinate::stringFromColumnIndex($index + 1);
            $width = match ($types[$index]) {
                'wide' => 43, 'text' => 28, 'date' => 15, 'money' => 23, default => 13,
            };
            $sheet->getColumnDimension($col)->setWidth(max($width, mb_strlen($label) + 5));
            $sheet->setCellValueExplicit($col.'5', $label, DataType::TYPE_STRING);
        }
        $sheet->getRowDimension(5)->setRowHeight(23);
        $sheet->getStyle("A5:{$last}5")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('173B3A');
        $sheet->getStyle("A5:{$last}5")->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $sheet->freezePane('B6');
        $n = 5;
        foreach ($data['rows'] as $row) {
            $n++;
            $cells += count($columns);
            if ($cells > 100000) {
                throw ValidationException::withMessages(['export' => 'Este extracto excede o limite de exportação. Reduza o período.']);
            }
            $height = 21;
            foreach ($row as $index => $value) {
                if ($value === null) {
                    continue;
                }
                $col = Coordinate::stringFromColumnIndex($index + 1);
                $type = $types[$index];
                $kind = DataType::TYPE_NUMERIC;
                if ($type === 'date') {
                    $value = Date::dateTimeToExcel(new DateTimeImmutable($value));
                } elseif ($type === 'money') {
                    $digits = ltrim((string) $value, '-');
                    if (strlen($digits) > 15) {
                        $value = substr((string) $value, 0, -2).','.substr($digits, -2);
                        $kind = DataType::TYPE_STRING;
                    } else {
                        $value = (int) $value / 100;
                    }
                } elseif ($type !== 'number') {
                    $kind = DataType::TYPE_STRING;
                    $value = (string) $value;
                    $width = max(10, (int) $sheet->getColumnDimension($col)->getWidth() - 4);
                    $height = max($height, min(195, 16 * (int) ceil(mb_strwidth($value) / $width) + 5));
                }
                $sheet->setCellValueExplicit($col.$n, $value, $kind);
            }
            $sheet->getRowDimension($n)->setRowHeight($height);
            if ($n % 2 === 0) {
                $sheet->getStyle("A{$n}:{$last}{$n}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F2F7F7');
            }
        }
        if ($n > 5) {
            $sheet->setAutoFilter("A5:{$last}{$n}");
            foreach ($types as $index => $type) {
                $col = Coordinate::stringFromColumnIndex($index + 1);
                $style = $sheet->getStyle("{$col}6:{$col}{$n}");
                $style->getAlignment()->setVertical('center')->setWrapText(true);
                if (in_array($type, ['date', 'money'], true)) {
                    $style->getNumberFormat()->setFormatCode($type === 'date' ? 'dd/mm/yyyy' : '#,##0.00;[Red](#,##0.00);0.00');
                }
            }
        } else {
            $sheet->mergeCells("A6:{$last}6")->setCellValueExplicit('A6', 'Sem registos no período.', DataType::TYPE_STRING);
        }
    }
}
