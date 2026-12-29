<?php

namespace App\Imports;

use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** @phpstan-type Movement array{date:string,amount:int,description:string,reference:?string,line:int} */
final readonly class BankStatementReader
{
    public function __construct(private StatementSpreadsheet $sheets, private ImportValueNormalizer $values) {}

    /** @return list<Movement> */
    public function read(UploadedFile $file, string $currency): array
    {
        try {
            $xlsx = strtolower($file->getClientOriginalExtension()) === 'xlsx';
            $rows = $xlsx ? $this->sheets->rows($file->getPathname()) : $this->csv($file);
            $result = [];
            $map = [];
            $today = now('Africa/Luanda')->toDateString();
            foreach ($rows as $line => $cells) {
                if (! $map) {
                    if ($line > 32) {
                        break;
                    }
                    $map = $this->columns($cells);
                    if ($map) {
                        foreach (['amount', 'debit', 'credit'] as $field) {
                            if (isset($map[$field])) {
                                $this->checkCurrency($cells[$map[$field]], $currency, $line);
                            }
                        }
                    }

                    continue;
                }
                if (! array_filter($cells, fn ($v) => trim($v) !== '')) {
                    continue;
                }
                $get = fn (string $key): string => isset($map[$key]) ? trim($cells[$map[$key]] ?? '') : '';
                $description = Str::squish($get('description'));
                $reference = Str::squish($get('reference'));
                if ($get('date') === '' && $get('amount') === '' && $get('debit') === '' && $get('credit') === ''
                    && preg_match('/^saldo (inicial|final|anterior|disponivel)$/', $this->clean($description))) {
                    continue;
                }
                if (count($result) >= 2000) {
                    throw new DomainException('Divida o extracto em ficheiros com até 2 000 movimentos.');
                }
                if (mb_strlen($description) > 300 || mb_strlen($reference) > 150 || ($description === '' && $reference === '')
                    || preg_match('/[\x00-\x1f\x7f]/u', $description.$reference)) {
                    throw new DomainException("Confira a descrição e a referência da linha {$line}.");
                }
                $date = $this->date($get('date'), $xlsx);
                if (! $date || $date < '2000-01-01' || $date > $today) {
                    throw new DomainException("A data da linha {$line} é inválida ou futura. Use dia/mês/ano.");
                }
                $unit = strtoupper($get('currency'));
                if ($unit !== '' && $this->unit($unit) !== $currency) {
                    throw new DomainException("A moeda na linha {$line} não corresponde à conta.");
                }
                if (isset($map['amount'])) {
                    $amount = $this->amount($get('amount'), $currency, $line);
                    $side = $this->clean($get('side'));
                    if ($side !== '') {
                        if (in_array($side, ['d', 'db', 'debito', 'deb', 'debit'], true)) {
                            $amount = -abs($amount);
                        } elseif (! in_array($side, ['c', 'cr', 'credito', 'cred', 'credit'], true) || $amount < 0) {
                            throw new DomainException("O sinal da linha {$line} não corresponde à coluna de débito ou crédito.");
                        }
                    }
                } else {
                    $debit = $this->amount($get('debit'), $currency, $line);
                    $credit = $this->amount($get('credit'), $currency, $line);
                    if (($debit !== 0 && $credit !== 0) || $credit < 0) {
                        throw new DomainException("Débito e crédito incompatíveis na linha {$line}.");
                    }
                    $amount = $credit - abs($debit);
                }
                if ($amount === 0) {
                    throw new DomainException("Falta um valor não nulo na linha {$line}.");
                }
                $result[] = ['date' => $date, 'amount' => $amount, 'description' => $description ?: $reference, 'reference' => $reference !== '' ? $reference : null, 'line' => $line];
            }
            if (! $result) {
                throw new DomainException('Não encontrei movimentos. Inclua Data, Descrição e Montante, ou duas colunas para Débito e Crédito.');
            }

            return $result;
        } catch (DomainException $error) {
            throw ValidationException::withMessages(['file' => $error->getMessage()]);
        }
    }

    /** @return array<int,array<int,string>> */
    private function csv(UploadedFile $file): array
    {
        $raw = $file->get();
        if (! is_string($raw) || str_contains($raw, "\0") || str_starts_with($raw, 'PK')) {
            throw new DomainException('Seleccione um ficheiro CSV de texto.');
        }
        if (! mb_check_encoding($raw, 'UTF-8')) {
            $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        }
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }
        $raw = str_replace(["\r\n", "\r"], "\n", $raw);
        $delimiter = null;
        foreach (array_slice(explode("\n", $raw, 34), 0, 32) as $line) {
            foreach ([';', "\t", ','] as $separator) {
                if ($this->columns(array_map('strval', str_getcsv($line, $separator, '"', '')))) {
                    $delimiter = $separator;
                    break 2;
                }
            }
        }
        if ($delimiter === null) {
            throw new DomainException('Use cabeçalhos Data, Descrição e Montante ou Débito e Crédito. Separe as colunas por vírgula, ponto e vírgula ou tabulação.');
        }

        $stream = fopen('php://temp', 'w+b');
        if (! $stream) {
            throw new DomainException('O leitor CSV está indisponível.');
        }
        try {
            fwrite($stream, $raw);
            rewind($stream);
            $rows = [];
            $length = null;
            while (($row = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
                $n = count($rows) + 1;
                $cells = array_map('strval', $row);
                if ($n > 2100 || count($cells) > 48) {
                    throw new DomainException('Use até 2 000 movimentos e 48 colunas por ficheiro.');
                }
                if ($length !== null && count($cells) !== $length && array_filter($cells, fn ($v) => trim($v) !== '')) {
                    throw new DomainException("O número de colunas mudou na linha {$n}. Confira o separador do CSV.");
                }
                if ($length === null && $this->columns($cells)) {
                    $length = count($cells);
                }
                $rows[$n] = $cells;
            }

            return $rows;
        } finally {
            fclose($stream);
        }
    }

    /** @param array<int,string> $cells
     * @return array<string,int>
     */
    private function columns(array $cells): array
    {
        $map = [];
        $duplicate = false;
        foreach ($cells as $column => $value) {
            $header = trim((string) preg_replace('/ (aoa|kz|akz|eur|usd|gbp)$/', '', $this->clean($value)));
            $key = match ($header) {
                'data','data movimento','data do movimento','data mov','data movim','data de movimento','data operacao','data da operacao','data lancamento','data de lancamento','date','booking date','transaction date' => 'date',
                'data valor','data de valor','value date' => 'valueDate',
                'descricao','descricao movimento','descricao do movimento','movimento','descritivo','historico','detalhes','observacoes','operacao','narrativa','description','details','narrative' => 'description',
                'montante','montante movimento','valor','valor movimento','valor do movimento','valor lancamento','amount','movimentacao' => 'amount',
                'debito','debitos','saida','saidas','valor debito','deb','debit' => 'debit',
                'credito','creditos','entrada','entradas','valor credito','cred','credit' => 'credit',
                'moeda','divisa','currency' => 'currency',
                'referencia','ref','referencia bancaria','n documento','n doc','num doc','documento','document','reference','id movimento' => 'reference',
                'd c','c d','sinal','debito credito','credito debito' => 'side',
                default => null,
            };
            if ($key !== null) {
                $duplicate = $duplicate || isset($map[$key]);
                $map[$key] = $column;
            }
        }
        if (! isset($map['date']) && isset($map['valueDate'])) {
            $map['date'] = $map['valueDate'];
        }
        if (! isset($map['date']) || (! isset($map['description']) && ! isset($map['reference']))
            || (! isset($map['amount']) && ! isset($map['credit'],$map['debit']))) {
            return [];
        }
        if ($duplicate || (isset($map['amount']) && (isset($map['credit']) || isset($map['debit'])))) {
            throw new DomainException('Há colunas ambíguas. Conserve apenas uma data de movimento, uma descrição e uma forma de indicar os valores.');
        }

        return $map;
    }

    private function clean(string $s): string
    {
        return trim((string) preg_replace('~[^a-z0-9]+~', ' ', strtolower(Str::ascii($s))));
    }

    private function date(string $value, bool $xlsx): ?string
    {
        if ($xlsx && preg_match('/^\d{5}(?:\.\d+)?$/D', $value)) {
            return CarbonImmutable::parse('1899-12-30', 'UTC')->addDays((int) $value)->toDateString();
        }
        $value = preg_replace('/[T ]\d{2}:\d{2}(?::\d{2})?Z?$/D', '', $value) ?? '';
        if (preg_match('~^(\d{1,2})[./-](\d{1,2})[./-](\d{4})$~D', $value, $m)) {
            [$day,$month,$year] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('~^(\d{4})-(\d{2})-(\d{2})$~D', $value, $m)) {
            [$year,$month,$day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } else {
            return null;
        }

        return checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
    }

    private function unit(string $value): string
    {
        return in_array($value, ['KZ', 'AKZ', 'AOA'], true) ? 'AOA' : $value;
    }

    private function checkCurrency(string $raw, string $currency, int $n): void
    {
        preg_match_all('/(?<![a-z])(AOA|AKZ|KZ|EUR|GBP|USD)(?![a-z])/i', $raw, $matches);
        foreach ($matches[1] as $unit) {
            if ($this->unit(strtoupper($unit)) !== $currency) {
                throw new DomainException("Moeda incompatível na linha {$n}.");
            }
        }
    }

    private function amount(string $raw, string $currency, int $n): int
    {
        if ($raw === '' || $raw === '-' || $raw === '—') {
            return 0;
        }
        $this->checkCurrency($raw, $currency, $n);
        $s = strtoupper(Str::squish($raw));
        $s = trim((string) preg_replace('/^(AOA|AKZ|KZ|EUR|USD|GBP)|(AOA|AKZ|KZ|EUR|USD|GBP)$/', '', $s));
        if (str_contains($s, ' ') && preg_match('/^[+(\-]?\d{1,3}( \d{3})+(?:[.,]\d{1,2})?[)\-]?$/D', $s)) {
            $s = str_replace(' ', '', $s);
        }
        $negative = str_starts_with($s, '-') || str_ends_with($s, '-') || (str_starts_with($s, '(') && str_ends_with($s, ')'));
        if (preg_match('/^\(([\d.,]+)\)$/D', $s, $m) || preg_match('/^([0-9.,]+)-$/D', $s, $m) || preg_match('/^[+-]?([0-9.,]+)$/D', $s, $m)) {
            $v = $m[1];
            if (preg_match('/^\d{1,3}(?:\.\d{3})+,\d{1,2}$/D', $v)) {
                $v = str_replace('.', '', $v);
            } elseif (preg_match('/^\d{1,3}(?:,\d{3})+\.\d{1,2}$/D', $v)) {
                $v = str_replace(',', '', $v);
            }
            try {
                $minor = $this->values->moneyToMinorUnits(str_replace(',', '.', $v));

                return $negative ? -$minor : $minor;
            } catch (DomainException) {
                // Add the statement row number below.
            }
        }
        throw new DomainException("Valor ambíguo na linha {$n}. Use 1 234,56 ou 1234.56.");
    }
}
