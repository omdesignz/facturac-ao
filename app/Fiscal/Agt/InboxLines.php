<?php

namespace App\Fiscal\Agt;

use DomainException;
use InvalidArgumentException;
use OverflowException;

final readonly class InboxLines
{
    public function __construct(private InboxDocument $documents) {}

    /**
     * Only use lines that travelled with this exact record in the approved list.
     * An incomplete optional breakdown must not hide a usable summary.
     *
     * @param  array<string,mixed>  $entry
     * @param  array<string,mixed>  $row
     * @return list<array<string,mixed>>
     */
    public function fromListing(array $entry, array $row, string $direction, string $nif): array
    {
        $document = $entry['documentEntryResult'] ?? $entry;
        if (array_is_list($document)) {
            $document = $document[0];
        }
        $info = $document['documentInfo'] ?? $document;
        $number = InboxDocument::key($row['number'], $row['type']);
        if (empty($info['lines']) || $row['summary'] || $number === '' || $row['supplier'] === ''
            || $row['gross'] !== $row['net'] + $row['tax']) {
            return [];
        }

        $buyer = null;
        foreach ([$entry, $document, $info] as $source) {
            foreach (['customerTaxId', 'customerTaxID'] as $field) {
                if (isset($source[$field])) {
                    if (! is_string($source[$field]) || ($buyer !== null && $source[$field] !== $buyer)) {
                        return [];
                    }
                    $buyer = $source[$field];
                }
            }
            foreach (['issuerTaxRegistrationNumber', 'supplierTaxRegistrationNumber'] as $field) {
                if (isset($source[$field]) && $source[$field] !== $row['supplier']) {
                    return [];
                }
            }
            if (($source['documentNo'] ?? $row['number']) !== $row['number']
                || ($source['documentType'] ?? $row['type']) !== $row['type']
                || ($source['documentDate'] ?? $row['date']) !== $row['date']
                || ($source['lines'] ?? $info['lines']) !== $info['lines']
                || ! empty($source['errorCode']) || ! empty($source['errors'])) {
                return [];
            }
        }
        if ($direction === 'RECEBIDAS' ? $buyer !== $nif : $row['supplier'] !== $nif) {
            return [];
        }

        try {
            $lines = $this->parse($info['lines']);
        } catch (DomainException|InvalidArgumentException|OverflowException) {
            return [];
        }

        $net = $tax = 0;
        $completeTax = true;
        foreach ($lines as $line) {
            if ($line['net'] === null || (! $line['description'] && ! $line['code'])) {
                return [];
            }
            $net += $line['net'];
            foreach ($line['taxes'] as $charge) {
                $completeTax = $completeTax && $charge['amount'] !== null;
                $tax += $charge['amount'] ?? 0;
            }
        }

        return $net === $row['net'] && ($completeTax ? $tax === $row['tax'] : $tax <= $row['tax']) ? $lines : [];
    }

    private function decimal(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (! is_scalar($value) || is_bool($value) || ! preg_match('/\A\d{1,15}(?:\.\d{1,9})?\z/', (string) $value)) {
            throw new DomainException;
        }

        return (string) $value;
    }

    /** @return list<array<string,mixed>> */
    public function parse(mixed $lines): array
    {
        if (! is_array($lines) || ! array_is_list($lines) || count($lines) > 1000) {
            throw new DomainException;
        }
        $result = [];
        foreach ($lines as $line) {
            if (! is_array($line) || array_is_list($line) || isset($line['creditAmount'], $line['debitAmount'])) {
                throw new DomainException;
            }
            $taxes = $line['taxes'] ?? [];
            if (! is_array($taxes) || ! array_is_list($taxes) || count($taxes) > 24) {
                throw new DomainException;
            }
            $charges = [];
            foreach ($taxes as $tax) {
                if (! is_array($tax)) {
                    throw new DomainException;
                }
                $charges[] = ['type' => $this->documents->text($tax['taxType'] ?? null, 16), 'code' => $this->documents->text($tax['taxCode'] ?? null, 16),
                    'rate' => $this->decimal($tax['taxPercentage'] ?? null), 'exemption' => $this->documents->text($tax['taxExemptionCode'] ?? null, 32),
                    'amount' => isset($tax['taxContribution']) ? $this->documents->amount($tax['taxContribution']) : null];
            }
            $amount = $line['creditAmount'] ?? $line['debitAmount'] ?? null;
            $result[] = ['description' => $this->documents->text($line['productDescription'] ?? $line['description'] ?? null, 1024),
                'code' => $this->documents->text($line['productCode'] ?? null, 100), 'quantity' => $this->decimal($line['quantity'] ?? null),
                'unit' => $this->documents->text($line['unitOfMeasure'] ?? null, 50), 'price' => $this->decimal($line['unitPrice'] ?? null),
                'net' => $amount !== null ? $this->documents->amount($amount) : null, 'taxes' => $charges,
                'reference' => $this->documents->text(data_get($line, 'referenceInfo.reference'), 60)];
        }

        return $result;
    }
}
