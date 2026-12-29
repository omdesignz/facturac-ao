<?php

namespace App\Imports;

use DomainException;
use DOMDocument;
use DOMElement;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use ZipArchive;

/** Read cached scalar cells only. Nothing here resolves a relationship or evaluates a formula. */
final class StatementSpreadsheet
{
    /** @return array<int,array<int,string>> */
    public function rows(string $path): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new DomainException('Não foi possível abrir o XLSX. Exporte o extracto sem palavra-passe.');
        }
        try {
            if ($zip->numFiles > 180) {
                throw new DomainException('O XLSX tem demasiados elementos. Exporte em CSV.');
            }
            $size = 0;
            $entries = [];
            $sheets = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if (! $stat) {
                    throw new DomainException('O XLSX está incompleto.');
                }
                $name = $stat['name'];
                $size += $stat['size'];
                if (isset($entries[strtolower($name)]) || $size > 25 * 1024 * 1024 || $stat['size'] > 6 * 1024 * 1024 || $stat['encryption_method'] !== 0
                    || preg_match('~(?:^/|\.\.|\\\\|vbaProject|externalLinks|embeddings|activeX|\.bin$)~i', $name)) {
                    throw new DomainException('Use um XLSX simples, sem ligações externas, anexos ou macros.');
                }
                $entries[strtolower($name)] = true;
                if (preg_match('~^xl/worksheets/[^/]+\.xml$~D', $name)) {
                    $sheets[] = $name;
                }
            }
            $workbook = $this->xml($zip, 'xl/workbook.xml');
            if (count($sheets) !== 1 || $workbook->getElementsByTagName('sheet')->length !== 1
                || in_array($workbook->getElementsByTagName('workbookPr')->item(0)?->getAttribute('date1904'), ['1', 'true'], true)) {
                throw new DomainException('Use apenas uma folha com os movimentos e datas do calendário de 1900, ou exporte em CSV.');
            }
            $shared = [];
            if (isset($entries['xl/sharedstrings.xml'])) {
                foreach ($this->xml($zip, 'xl/sharedStrings.xml')->getElementsByTagName('si') as $item) {
                    if (count($shared) >= 65000 || strlen($item->textContent) > 2048) {
                        throw new DomainException('Há demasiados textos ou uma célula demasiado longa.');
                    }
                    $shared[] = $item->textContent;
                }
            }
            $sheet = $this->xml($zip, $sheets[0]);
            if ($sheet->getElementsByTagName('f')->length > 0) {
                throw new DomainException('O extracto contém fórmulas. Exporte apenas os valores em CSV ou XLSX.');
            }
            $rows = [];
            foreach ($sheet->getElementsByTagName('row') as $row) {
                $n = (int) $row->getAttribute('r');
                if ($n < 1 || $n > 2100 || isset($rows[$n]) || in_array($row->getAttribute('hidden'), ['true', '1'], true)) {
                    throw new DomainException('A folha contém linhas ocultas, repetidas ou excede o limite de 2 000 movimentos.');
                }
                $rows[$n] = [];
                foreach ($row->getElementsByTagName('c') as $cell) {
                    $address = $cell->getAttribute('r');
                    if (! preg_match('/\A([A-Z]{1,2})'.$n.'\z/', $address, $parts)) {
                        throw new DomainException("Referência inválida na linha {$n}.");
                    }
                    $col = Coordinate::columnIndexFromString($parts[1]) - 1;
                    if ($col >= 48 || isset($rows[$n][$col])) {
                        throw new DomainException("Coluna repetida ou fora do limite na linha {$n}.");
                    }
                    $value = $cell->getElementsByTagName('v')->item(0)->textContent ?? '';
                    $type = $cell->getAttribute('t');
                    $rows[$n][$col] = match ($type) {
                        's' => ctype_digit($value) && isset($shared[(int) $value]) ? $shared[(int) $value] : throw new DomainException("Texto inválido na linha {$n}."),
                        'inlineStr' => $cell->getElementsByTagName('is')->item(0)->textContent ?? '',
                        'n','','d','str','b' => $value,
                        default => throw new DomainException("Célula inválida na linha {$n}."),
                    };
                }
            }

            return $rows;
        } finally {
            $zip->close();
        }
    }

    private function xml(ZipArchive $zip, string $name): DOMDocument
    {
        $xml = $zip->getFromName($name);
        if (! is_string($xml) || $xml === '' || ! mb_check_encoding($xml, 'UTF-8') || str_contains($xml, "\0")
            || preg_match('/<!DOCTYPE|<!ENTITY|<\?xml[^>]+encoding\s*=\s*["\'](?!utf-8)/i', $xml)) {
            throw new DomainException('A estrutura do XLSX é inválida.');
        }
        $tree = new DOMDocument;
        if (! @$tree->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT) || ! $tree->documentElement instanceof DOMElement) {
            throw new DomainException('Não foi possível ler a folha de cálculo.');
        }

        return $tree;
    }
}
