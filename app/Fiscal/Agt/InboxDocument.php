<?php

namespace App\Fiscal\Agt;

use App\Fiscal\Calculation\FiscalCalculator;
use DomainException;

final readonly class InboxDocument
{
    public const string NUMBER = '~\A[A-Z]{2} [A-Z0-9._-]+/(?!0+\z)[0-9]{1,30}\z~';

    public function __construct(private FiscalCalculator $calculator) {}

    /** A canonical key is for matching only. Preserve the number supplied to AGT. */
    public static function key(string $number, string $type): string
    {
        if (! preg_match('/\A[A-Z]{2}\z/', $type)) {
            return '';
        }
        $series = preg_replace('/^'.$type.'\s+/', '', strtoupper(trim($number)));
        if (! preg_match('~^([A-Z0-9._-]+)\s*/\s*0*([1-9][0-9]*)$~D', (string) $series, $parts)) {
            return '';
        }

        return $type.' '.$parts[1].'/'.$parts[2];
    }

    /** @param array<string,mixed> $review
     * @param  array<string,mixed>  $entry
     * @return array<string,mixed>
     */
    public function row(array $review, array $entry, string $direction): array
    {
        $production = array_key_exists('documentEntryResult', $entry);
        $rejected = in_array('R', [$entry['customerAcceptance'] ?? null, $entry['documentConfirmStatus'] ?? null], true);
        $document = $entry;
        if ($production) {
            $document = $entry['documentEntryResult'];
            if (is_array($document) && array_is_list($document) && count($document) === 1) {
                $document = $document[0];
            }
            if (! is_array($document) || array_is_list($document) || isset($entry['documentInfo'])) {
                throw new DomainException;
            }
            $entry = $document + $entry;
        }
        $info = $document['documentInfo'] ?? $document;
        if (! is_array($info)) {
            throw new DomainException;
        }
        $supplier = $this->supplier($document, $production, $direction, $review['nif']);
        $number = $info['documentNo'] ?? null;
        $date = $info['documentDate'] ?? null;
        $type = $info['documentType'] ?? null;
        $totals = $info['documentTotals'] ?? ($production ? $info : null);
        $currency = $totals['currency']['currencyCode'] ?? $totals['currencyCode'] ?? 'AOA';
        $status = $info['documentStatus'] ?? null;
        $validation = $entry['validationStatus'] ?? $info['validationStatus'] ?? null;
        if ($validation === '') {
            $validation = null;
        }
        if (! in_array($validation, [null, 'V', 'P'], true)) {
            throw new DomainException;
        }
        $acceptance = $entry['customerAcceptance'] ?? $info['customerAcceptance'] ?? null;
        if ($rejected || in_array('R', [
            $entry['documentConfirmStatus'] ?? null, $info['documentConfirmStatus'] ?? null,
            $entry['customerAcceptance'] ?? null, $info['customerAcceptance'] ?? null,
        ], true)) {
            $acceptance = 'R';
        }
        if ($production && $acceptance === '') {
            $acceptance = null;
        }
        $summary = $production && ($supplier === '' || ! isset($totals['grossTotal'], $totals['netTotal'], $totals['taxPayable']) || ! in_array($status, ['N', 'C', 'A'], true));
        if (! is_string($type) || ! preg_match('/^[A-Z]{2}$/D', $type) || ! is_string($number) || (! str_starts_with($number, $type.' ') && ! ($production && preg_match('/^[A-Za-z0-9._-]+\/[0-9]+$/D', $number))) || mb_strlen($number) > 60
            || ! is_string($date) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4)) || $date < $review['start'] || $date > $review['end']
            || ! is_array($totals) || ! is_string($currency) || ! preg_match('/^[A-Z]{3}$/D', $currency)
            || ! in_array($acceptance, [null, 'N', 'V', 'R'], true) || (! $summary && ! in_array($status, ['N', 'C', 'A'], true))) {
            throw new DomainException;
        }

        if ((! $summary && ! isset($totals['netTotal'], $totals['grossTotal'], $totals['taxPayable']))
            || ($summary && ! isset($totals['netTotal']) && ! isset($totals['grossTotal']))) {
            throw new DomainException;
        }

        $corrects = $info['rejectedDocumentNo'] ?? null;
        if ($corrects !== null && (! is_string($corrects) || mb_strlen($corrects) > 60)) {
            throw new DomainException;
        }

        return [
            ...($corrects ? ['corrects' => $corrects] : []),
            'summary' => $summary, 'supplier' => $supplier, 'number' => $number, 'date' => $date, 'type' => $type, 'currency' => $currency,
            'gross' => isset($totals['grossTotal']) ? $this->amount($totals['grossTotal']) : null,
            'tax' => isset($totals['taxPayable']) ? $this->amount($totals['taxPayable']) : null,
            'net' => isset($totals['netTotal']) ? $this->amount($totals['netTotal']) : null,
            'status' => in_array($status, ['N', 'C', 'A'], true) ? $status : null, 'acceptance' => $acceptance,
            ...($validation !== null ? ['validation' => $validation] : []),
            ...(isset($entry['paymentList']) ? ['payments' => $this->links($entry['paymentList'])] : []),
            ...(isset($entry['referenceList']) ? ['references' => $this->links($entry['referenceList'])] : []),
        ];
    }

    /**
     * Only the production document entry uses taxRegistrationNumber for the issuer.
     * The same field on the search envelope identifies the querying company.
     *
     * @param  array<string,mixed>  $document
     */
    private function supplier(array $document, bool $production, string $direction, string $nif): string
    {
        $received = $direction === 'RECEBIDAS';
        $sources = isset($document['documentInfo']) ? [$document, $document['documentInfo']] : [$document];
        $buyer = false;
        $candidates = [];
        foreach ($sources as $source) {
            foreach (['customerTaxId', 'customerTaxID'] as $field) {
                if ($received && isset($source[$field])) {
                    if ($source[$field] !== $nif) {
                        throw new DomainException;
                    }
                    $buyer = true;
                }
            }
            $candidates[] = $source['supplierTaxRegistrationNumber'] ?? '';
            $candidates[] = $source['issuerTaxRegistrationNumber'] ?? '';
        }
        if ($production && (! $received || $buyer)) {
            $candidates[] = $document['taxRegistrationNumber'] ?? '';
        }

        $supplier = '';
        foreach ($candidates as $value) {
            if ($value === '') {
                continue;
            }
            if (! is_string($value) || ! preg_match('/^[A-Za-z0-9]{1,15}$/D', $value) || ($supplier !== '' && $supplier !== $value)) {
                throw new DomainException;
            }
            $supplier = $value;
        }
        if ((! $received && $supplier !== $nif) || (! $production && $supplier === '')) {
            throw new DomainException;
        }

        return $supplier;
    }

    public function text(mixed $value, int $limit): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_string($value) || mb_strlen($value) > $limit || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', $value)) {
            throw new DomainException;
        }

        return $value;
    }

    public function amount(mixed $amount): int
    {
        if (! is_int($amount) && ! is_float($amount) && ! is_string($amount)) {
            throw new DomainException;
        }
        if (is_float($amount) && (! is_finite($amount) || $amount > 9999999999999.99 || round($amount, 2) !== $amount)) {
            throw new DomainException;
        }
        $minor = $this->calculator->parseDecimal(is_float($amount) ? number_format($amount, 2, '.', '') : (string) $amount, 2);
        if ($minor > 9007199254740991) {
            throw new DomainException;
        }

        return $minor;
    }

    /** @return list<string> */
    public function links(mixed $links): array
    {
        if ($links === ['']) {
            return [];
        }
        if (! is_array($links) || ! array_is_list($links) || count($links) > 1000) {
            throw new DomainException;
        }
        $result = [];
        foreach ($links as $link) {
            $number = is_string($link) ? $link : (data_get($link, 'documentNo') ?? data_get($link, 'reference') ?? data_get($link, 'paymentDocumentNo') ?? data_get($link, 'referenceDocumentNo'));
            if (! is_string($number) || trim($number) === '' || mb_strlen($number) > 60 || preg_match('/[\x00-\x1F\x7F]/', $number)) {
                throw new DomainException;
            }
            $result[] = trim($number);
        }

        return array_values(array_unique($result));
    }
}
