<?php

namespace App\Fiscal\Documents;

use App\AgtEnvironment;
use App\Fiscal\Calculation\FiscalCalculator;
use App\Fiscal\SupportedTaxTreatment;
use App\FiscalTaxType;
use App\Models\FiscalDocument;
use App\Models\FiscalDocumentLine;
use App\Models\FiscalDocumentPrint;
use App\Models\FiscalDocumentSettlement;
use App\Models\PlatformSetting;
use Illuminate\Support\Facades\URL;

/**
 * A fiscal document in the shape a person reads it.
 *
 * The figures are taken from the row rather than recomputed. An issued
 * document is frozen and was signed as it stands; a printed copy that differs
 * from the signed one by a cêntimo of rounding is worse than no copy at all.
 */
class FiscalDocumentPresenter
{
    public function __construct(
        private FiscalCalculator $calculator,
        private AgtQrCode $agtQrCode,
    ) {}

    /**
     * How long a customer's link stays good.
     *
     * Long enough to be useful after the email sits unread for a while, short
     * enough that a forwarded link does not stay open on the customer's ledger
     * indefinitely.
     */
    public const LINK_DAYS = 90;

    /**
     * The printed document. With a print record, the issuer block and the
     * support line come from what was frozen at issue, so a company that has
     * since moved or renamed still prints its old documents as they were.
     *
     * @return array<string, mixed>
     */
    public function forPrint(FiscalDocument $document, ?FiscalDocumentPrint $print = null): array
    {
        $document->loadMissing([
            'lines.taxes',
            'legalEntity',
            'establishment',
            'settlements',
            'withholdings',
        ]);

        $reference = null;
        $version = null;
        if ($print !== null && in_array($print->layout_version, ['v10', 'v11'], true)) {
            $issuer = $print->issuer;
            $reference = $issuer['signature_reference'] ?? null;
            if ($print->fiscal_document_id !== $document->id
                || $print->workspace_id !== $document->workspace_id
                || $print->legal_entity_id !== $document->legal_entity_id
                || ! isset($issuer['verification_url'], $issuer['qr_version'])
                || ($document->environment === AgtEnvironment::Production->value && blank($reference))) {
                throw new PrintRecordMismatch('Missing or inconsistent electronic print evidence.');
            }
            $url = $issuer['verification_url'];
            $version = (int) $issuer['qr_version'];
        } else {
            $url = $this->agtVerificationUrl($document);
        }

        return [
            'public_id' => $document->public_id,
            'document_no' => $document->document_no,
            'document_type' => $document->document_type->value,
            'document_type_label' => $document->document_type->label(),
            'status' => $document->status->value,
            'status_label' => $document->status->label(),
            'agt_accepted' => $document->agt_document_status === 'V',
            'document_date' => $document->document_date->toIso8601String(),
            'due_date' => $document->due_date?->toIso8601String(),
            'goods_available_at' => $document->goods_available_at?->toIso8601String(),
            'goods_available_location' => $document->goods_available_location,
            'footer_text' => app(FiscalPrintFooter::class)->text(
                $document->document_type, $document->software_validation_number,
                availableAt: $document->goods_available_at,
            ),
            'issued_at' => $document->issued_at?->toIso8601String(),
            'currency_code' => $document->currency_code,
            /*
             * Kwanzas per one unit of the document's currency, on the AGT's
             * currency block. Shown to four places because that is what the
             * printed sheet has room for; the figure the arithmetic uses keeps
             * six and is not rounded on the way through.
             */
            'exchange_rate' => number_format($document->exchange_rate_micro / 1_000_000, 4, ',', ' '),
            'is_foreign_currency' => $document->isForeignCurrency(),
            'base_currency_code' => (string) config('fiscal.saft.currency_code', 'AOA'),
            'notes' => $document->notes,
            'payment_method_label' => $document->payment_method?->label(),
            // What a correcting document corrects, and why.
            'references_document_no' => $document->references_document_no,
            'adjustment_reason' => $document->adjustment_reason,

            'company' => $print instanceof FiscalDocumentPrint
                ? array_diff_key($print->issuer, array_flip(['support_email', 'verification_url', 'qr_version', 'signature_reference']))
                : [
                    'legal_name' => $document->legalEntity->legal_name,
                    'trade_name' => $document->legalEntity->trade_name,
                    'tax_identification_number' => $document->legalEntity->tax_identification_number,
                    'establishment' => $document->establishment->name,
                    'address_line' => $document->establishment->address_line,
                    'municipality' => $document->establishment->municipality,
                    'province_code' => $document->establishment->province_code,
                ],

            'customer' => [
                'name' => $document->customer_name,
                'tax_identification_number' => $document->customer_tax_identification_number,
                'address_line' => $document->customer_address,
                'country_code' => $document->customer_country_code,
            ],

            'lines' => array_values($document->lines
                ->map(fn (FiscalDocumentLine $line): array => [
                    'line_number' => $line->line_number,
                    'order_references' => $line->order_references ?? [],
                    'operation_date' => $line->operation_date?->toDateString(),
                    'product_code' => $line->product_code,
                    'product_description' => $line->product_description,
                    'unit_of_measure' => $line->unit_of_measure,
                    'quantity' => $this->decimal($line->quantity_units, $line->quantity_scale),
                    'unit_price_minor' => $line->unit_price_base_minor,
                    'discount_rate' => $this->decimal($line->discount_rate_basis_points, 2),
                    'net_amount_minor' => $line->net_amount_minor,
                    'tax_amount_minor' => $line->tax_amount_minor,
                    'gross_amount_minor' => $line->gross_amount_minor,
                    'tax_rate' => $this->decimal(
                        $line->taxes->first()->tax_rate_basis_points ?? 0,
                        2,
                    ),
                    'tax_exemption_code' => $line->taxes->first()->tax_exemption_code ?? null,
                    'tax_reason' => SupportedTaxTreatment::fromExemption($line->taxes->first()->tax_exemption_code ?? '')?->reason(),
                    /*
                     * The AGT sheet gives excise, VAT and stamp duty a column
                     * each rather than one "tax" figure, because a line can
                     * carry more than one and the reader has to see which.
                     */
                    'taxes_by_type' => $this->lineTaxesByType($line),
                    'operation_type' => $line->operation_type->value,
                ])->all()),

            'tax_summary' => $this->taxSummary($document, in_array($print?->layout_version, ['v9', 'v10', 'v11'], true)),
            'taxes_by_type' => $this->documentTaxesByType($document),
            /*
             * Withholding retained at source by the buyer. The AGT sheet keeps
             * it apart from the totals on purpose — it is informational and is
             * not part of what the customer pays on this document.
             */
            'withholdings' => $this->withholdings($document),
            'withholding_total_minor' => (int) $document->withholdings->sum('amount_minor'),
            'discount_total_minor' => $this->discountTotal($document),

            'totals' => [
                'net_minor' => $document->net_total_minor,
                'tax_minor' => $document->tax_payable_minor,
                'gross_minor' => $document->gross_total_minor,
                'settled_minor' => $this->paidAtIssue($document, $print),
                // The same total in kwanzas, for the currency block. Equal to
                // the gross on the documents that never left the kwanza.
                'gross_base_minor' => $this->calculator->convertedAmount(
                    $document->gross_total_minor,
                    $document->exchange_rate_micro,
                ),
            ],

            /*
             * What makes the printed copy verifiable. The AGT expects a
             * validated program to say so on the document, and the digest is
             * what ties this paper to the record that was filed.
             */
            'authenticity' => [
                'software_validation_number' => $document->software_validation_number,
                'software_product_id' => $document->software_product_id,
                'digest' => $this->shortDigest($document),
                'full_digest' => $document->document_payload_sha256,
                'signature_reference' => $reference,
                'verification_url' => $url,
                'qr_svg' => $url === null ? null : $this->agtQrCode->svg($url, $version),
                // The PDF embeds the PNG the specification names; the web
                // page inlines the vector twin above.
                'qr_data_uri' => $url === null ? null : $this->agtQrCode->pngDataUri($url, $version),
            ],

            'support_email' => $print instanceof FiscalDocumentPrint
                ? $print->issuer['support_email']
                : PlatformSetting::get('support_email'),
        ];
    }

    /**
     * What the buyer keeps back, as the AGT sheet lists it.
     *
     * The base travels with each row. A reader checking the arithmetic needs to
     * see which figure the rate was charged on, because captive VAT and a
     * retention on the same document are charged on different ones.
     *
     * @return list<array<string, mixed>>
     */
    private function withholdings(FiscalDocument $document): array
    {
        $rows = [];

        foreach ($document->withholdings as $withholding) {
            $rows[] = [
                'type' => $withholding->withholding_type->label(),
                'tax' => $withholding->withholding_type->taxLabel(),
                'rate' => $this->decimal($withholding->rate_basis_points, 2),
                'base_minor' => $withholding->base_minor,
                'amount_minor' => $withholding->amount_minor,
            ];
        }

        return $rows;
    }

    /**
     * The documents a receipt pays off, which is what its table lists.
     *
     * RG receipts have no goods lines. New receipt rows use their frozen
     * allocations; historical receipts without snapshots retain their source
     * document presentation.
     *
     * @return list<array<string, mixed>>
     */
    public function settlements(FiscalDocument $document): array
    {
        $rows = [];

        foreach ($document->settlements()->with('settledDocument.lines.taxes')->get() as $settlement) {
            $settled = $settlement->settledDocument;
            $hasAllocation = $settlement->net_amount_minor !== null && $settlement->tax_amount_minor !== null;
            $factor = $hasAllocation && $settled->document_type->reducesReceivable() ? -1 : 1;

            $rows[] = [
                'document_no' => $settlement->settled_document_no,
                'document_type_label' => $settled->document_type->label(),
                'net_minor' => $factor * ($settlement->net_amount_minor ?? $settled->net_total_minor),
                'taxes_by_type' => $hasAllocation
                    ? $this->settlementTaxesByType($settlement, $factor)
                    : $this->documentTaxesByType($settled),
                'discount_minor' => $hasAllocation ? 0 : $this->discountTotal($settled),
                'total_minor' => $factor * $settlement->amount_minor,
            ];
        }

        return $rows;
    }

    /**
     * Split the frozen tax amount across the source's immutable tax types.
     * Cumulative rounding keeps the displayed columns equal to that amount.
     * Source discounts are already deducted from the frozen net allocation.
     *
     * @return array<string, int>
     */
    private function settlementTaxesByType(FiscalDocumentSettlement $settlement, int $factor): array
    {
        $source = $settlement->settledDocument;
        $columns = $this->emptyTaxColumns();

        if ($source->tax_payable_minor <= 0 || $settlement->tax_amount_minor === null) {
            return $columns;
        }

        $sourceTaxCumulative = 0;
        $allocatedBefore = 0;

        foreach ($this->documentTaxesByType($source) as $type => $amount) {
            $sourceTaxCumulative += $amount;
            $allocated = $this->calculator->apportionedAmount(
                $settlement->tax_amount_minor,
                $sourceTaxCumulative,
                $source->tax_payable_minor,
            );
            $columns[$type] = $factor * ($allocated - $allocatedBefore);
            $allocatedBefore = $allocated;
        }

        return $columns;
    }

    /**
     * The three columns the AGT sheet prints, whether or not a line uses them.
     *
     * @return array<string, int>
     */
    private function emptyTaxColumns(): array
    {
        return [
            FiscalTaxType::ExciseDuty->value => 0,
            FiscalTaxType::Vat->value => 0,
            FiscalTaxType::StampDuty->value => 0,
        ];
    }

    /**
     * @return array<string, int>
     */
    private function lineTaxesByType(FiscalDocumentLine $line): array
    {
        $columns = $this->emptyTaxColumns();

        foreach ($line->taxes as $tax) {
            $key = $tax->tax_type->value;

            if (array_key_exists($key, $columns)) {
                $columns[$key] += $tax->tax_contribution_minor;
            }
        }

        return $columns;
    }

    /**
     * @return array<string, int>
     */
    private function documentTaxesByType(FiscalDocument $document): array
    {
        $columns = $this->emptyTaxColumns();

        foreach ($document->lines as $line) {
            foreach ($this->lineTaxesByType($line) as $type => $amount) {
                $columns[$type] += $amount;
            }
        }

        return $columns;
    }

    /** The link a customer can open without an account. */
    public function signedUrl(FiscalDocument $document): string
    {
        return URL::temporarySignedRoute(
            'documents.print',
            now()->addDays(self::LINK_DAYS),
            ['fiscalDocument' => $document->public_id],
        );
    }

    /** Historical short document checksum, distinct from the taxpayer signature reference. */
    private function shortDigest(FiscalDocument $document): ?string
    {
        $digest = $document->document_payload_sha256;

        return $digest === null ? null : strtoupper(substr($digest, 0, 8));
    }

    private function agtVerificationUrl(FiscalDocument $document): ?string
    {
        if ($document->document_no === null) {
            return null;
        }

        return $this->agtQrCode->verificationUrl(
            (string) $document->legalEntity->tax_identification_number,
            $document->document_no,
        );
    }

    /**
     * Tax gathered by rate, which is what the document has to show.
     *
     * @return list<array{type?:string, rate: string, base_minor: int, tax_minor: int, exemption_code: string|null}>
     */
    private function taxSummary(FiscalDocument $document, bool $byType): array
    {
        $rows = [];

        foreach ($document->lines as $line) {
            foreach ($line->taxes as $tax) {
                $key = $tax->tax_rate_basis_points.':'.($tax->tax_exemption_code ?? '');
                if ($byType) {
                    $key = $tax->tax_type->value.':'.$key;
                }

                $rows[$key] ??= [
                    'rate' => $this->decimal($tax->tax_rate_basis_points, 2),
                    'base_minor' => 0,
                    'tax_minor' => 0,
                    'exemption_code' => $tax->tax_exemption_code,
                ];

                if ($byType) {
                    $rows[$key]['type'] = $tax->tax_type->value;
                }
                $rows[$key]['base_minor'] += $line->net_amount_minor;
                $rows[$key]['tax_minor'] += $tax->tax_contribution_minor;
            }
        }

        return array_values($rows);
    }

    /**
     * What the discounts took off, which the AGT summary shows on its own line.
     */
    private function discountTotal(FiscalDocument $document): int
    {
        return (int) $document->lines->sum('settlement_amount_minor');
    }

    /** Layouts v1–v10 froze the fiscal discount in the payment field. */
    private function paidAtIssue(FiscalDocument $document, ?FiscalDocumentPrint $print): int
    {
        if ($print !== null && in_array($print->layout_version, ['v1', 'v2', 'v3', 'v4', 'v5', 'v6', 'v7', 'v8', 'v9', 'v10'], true)) {
            return $document->settlement_total_minor;
        }

        return $document->document_type->isPaidOnIssue() ? $document->gross_total_minor : 0;
    }

    /** Scaled integers back to the decimal string a person reads. */
    private function decimal(int $units, int $scale): string
    {
        return number_format($units / (10 ** $scale), $scale, '.', '');
    }
}
