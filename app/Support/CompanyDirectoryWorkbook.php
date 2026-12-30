<?php

namespace App\Support;

use App\LegalEntityStatus;
use DateTimeImmutable;
use DOMDocument;
use DOMElement;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Shared\StringHelper;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use XMLWriter;
use ZipArchive;

final class CompanyDirectoryWorkbook
{
    private const array COLUMNS = [
        'Empresa' => 40, 'Registada por' => 32, 'Email' => 40, 'Telefone da empresa' => 25,
        'NIF ou BI' => 22, 'Estado do perfil' => 25, 'Conta' => 23, 'Consulta do NIF' => 30,
        'Registo em Luanda' => 24, 'Nome comercial' => 35, 'Espaço' => 34, 'Email verificado' => 22,
    ];

    /** @param iterable<array<string,mixed>> $companies */
    public function download(iterable $companies, bool $filtered): StreamedResponse
    {
        $now = now('Africa/Luanda');
        $book = new Spreadsheet;
        $book->getProperties()->setCreator('facturac.ao')->setTitle('Empresas registadas');
        $sheet = $book->getActiveSheet()->setTitle('Empresas');
        $sheet->setShowGridlines(false)->freezePane('B5');
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setFitToWidth(1)->setFitToHeight(0);
        $sheet->getDefaultRowDimension()->setRowHeight(21);
        $last = Coordinate::stringFromColumnIndex(count(self::COLUMNS));
        $sheet->mergeCells("A1:{$last}1")->setCellValueExplicit('A1', 'Facturac · Empresas registadas', DataType::TYPE_STRING);
        $sheet->getRowDimension(1)->setRowHeight(32);
        $sheet->getStyle('A1')->getFont()->setSize(18)->setBold(true)->getColor()->setRGB('162D4B');
        $sheet->getStyle('A2')->getFont()->setSize(10)->getColor()->setRGB('475569');
        foreach (array_keys(self::COLUMNS) as $index => $title) {
            $column = Coordinate::stringFromColumnIndex($index + 1);
            $sheet->getColumnDimension($column)->setWidth(self::COLUMNS[$title]);
            $sheet->setCellValueExplicit($column.'4', $title, DataType::TYPE_STRING);
        }
        $sheet->getRowDimension(4)->setRowHeight(24);
        $sheet->getStyle("A4:{$last}4")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('174999');
        $sheet->getStyle("A4:{$last}4")->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $sheet->setCellValueExplicit('I5', 0, DataType::TYPE_NUMERIC);
        $sheet->getStyle('I5')->getNumberFormat()->setFormatCode('dd/mm/yyyy hh:mm');
        $book->garbageCollect();
        $rows = $this->temporaryFile();
        $file = $this->temporaryFile();
        try {
            $count = $this->writeRows($rows, $companies, $sheet->getCell('I5')->getXfIndex());
            $note = ($filtered ? 'Selecção filtrada' : 'Todos os registos').' · '.$count.' '.($count === 1 ? 'registo' : 'registos')
                .' · Uso interno · '.$now->format('d/m/Y H:i').' (Luanda)';
            $sheet->mergeCells("A2:{$last}2")->setCellValueExplicit('A2', $note, DataType::TYPE_STRING);
            $lastCell = $last.($count + 4);
            if ($count > 0) {
                $sheet->setAutoFilter('A4:'.$lastCell);
                $sheet->getAutoFilter()->setEvaluated(true);
            }
            $sheet->setSelectedCell('A1');
            (new Xlsx($book))->setPreCalculateFormulas(false)->save($file);
            $path = $this->path($file);
            $this->insertRows($path, $rows, $lastCell);
            $download = fopen($path, 'rb');
            if ($download === false) {
                throw new RuntimeException('Não foi possível ler o livro de empresas.');
            }
        } finally {
            fclose($rows);
            fclose($file);
            $book->disconnectWorksheets();
        }

        activity('report')->withProperties(['rows' => $count, 'filtered' => $filtered])->log('support.companies.exported');

        return response()->streamDownload(static function () use ($download): void {
            try {
                fpassthru($download);
            } finally {
                fclose($download);
            }
        }, 'facturac-empresas-'.$now->format('Y-m-d-His').'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Keep only one row of contact data in memory. Inline strings preserve leading
     * zeros and never let Excel evaluate a customer-supplied value as a formula.
     *
     * @param  resource  $rows
     * @param  iterable<array<string,mixed>>  $companies
     */
    private function writeRows($rows, iterable $companies, int $dateStyle): int
    {
        $xml = new XMLWriter;
        $xml->openMemory();
        $row = 4;
        foreach ($companies as $company) {
            $row++;
            $xml->startElement('row');
            $xml->writeAttribute('r', (string) $row);
            $registrant = $company['registrant'];
            $values = [
                'A' => $company['name'], 'B' => $registrant['name'] ?? null, 'C' => $registrant['email'] ?? null,
                'D' => $company['phone'], 'E' => $company['nif'],
                'F' => LegalEntityStatus::tryFrom($company['status'])?->label() ?? 'Perfil por preencher',
                'G' => $company['review_label'], 'H' => $company['nif_label'],
                'I' => $company['registered_at'], 'J' => $company['trade_name'], 'K' => $company['workspace'],
                'L' => $registrant ? ($company['email_verified'] ? 'Sim' : 'Não') : null,
            ];
            foreach ($values as $column => $value) {
                if ($value === null) {
                    continue;
                }
                $xml->startElement('c');
                $xml->writeAttribute('r', $column.$row);
                if ($column === 'I') {
                    $xml->writeAttribute('s', (string) $dateStyle);
                    $xml->writeElement('v', (string) Date::dateTimeToExcel(new DateTimeImmutable($value)));
                } else {
                    $xml->writeAttribute('t', DataType::TYPE_INLINE);
                    $xml->startElement('is');
                    $xml->startElement('t');
                    $xml->writeAttribute('xml:space', 'preserve');
                    $xml->text(StringHelper::controlCharacterPHP2OOXML($value));
                    $xml->endElement();
                    $xml->endElement();
                }
                $xml->endElement();
            }
            $xml->endElement();
            $this->write($rows, $xml->outputMemory());
        }

        return $row - 4;
    }

    /**
     * PhpSpreadsheet produces the layout, styles and workbook metadata. Substitute
     * the date sample in its small worksheet with the privately spooled rows.
     *
     * @param  resource  $rows
     */
    private function insertRows(string $path, $rows, string $lastCell): void
    {
        $entry = 'xl/worksheets/sheet1.xml';
        $archive = new ZipArchive;
        if ($archive->open($path) !== true) {
            throw new RuntimeException('Não foi possível abrir o livro de empresas.');
        }
        $worksheet = $this->temporaryFile();
        try {
            $document = new DOMDocument;
            $document->loadXML((string) $archive->getFromName($entry), LIBXML_NONET | LIBXML_NOBLANKS);
            $sample = $document->getElementsByTagName('sheetData')->item(0)?->lastChild;
            if (! $sample instanceof DOMElement || $sample->getAttribute('r') !== '5') {
                throw new RuntimeException('Modelo de exportação de empresas inválido.');
            }
            $document->getElementsByTagName('dimension')->item(0)?->setAttribute('ref', 'A1:'.$lastCell);
            $sample->replaceWith($document->createComment('company-rows'));
            [$header, $footer] = explode('<!--company-rows-->', (string) $document->saveXML(), 2);
            $this->write($worksheet, $header);
            $bytes = ftell($rows);
            if (! rewind($rows) || stream_copy_to_stream($rows, $worksheet) !== $bytes) {
                throw new RuntimeException('Não foi possível copiar os registos de empresas.');
            }
            $this->write($worksheet, $footer);
            if (! fflush($worksheet) || ! $archive->addFile($this->path($worksheet), $entry) || ! $archive->close()) {
                throw new RuntimeException('Não foi possível concluir o livro de empresas.');
            }
        } finally {
            fclose($worksheet);
        }
    }

    /** @return resource */
    private function temporaryFile()
    {
        $file = tmpfile();
        if ($file === false) {
            throw new RuntimeException('Não foi possível preparar a exportação de empresas.');
        }

        return $file;
    }

    /** @param resource $file */
    private function path($file): string
    {
        return stream_get_meta_data($file)['uri'] ?? throw new RuntimeException('Ficheiro temporário indisponível.');
    }

    /** @param resource $file */
    private function write($file, string $bytes): void
    {
        if (fwrite($file, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Não foi possível escrever o livro de empresas.');
        }
    }
}
