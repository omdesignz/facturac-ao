<?php

namespace App\Analytics;

use App\Fiscal\Documents\CustomerStatementPdf;
use App\Fiscal\Documents\PdfSheet;
use App\FiscalDocumentType;
use App\Http\Requests\PortalAccountRequest;
use App\Models\Customer;
use App\Models\FiscalDocument;
use App\Models\PortalGrant;
use App\Models\PortalSubmission;
use App\Models\Quote;
use App\QuoteStatus;
use Illuminate\Database\Eloquent\Builder;

final readonly class CustomerPortalAccount
{
    public function __construct(
        private FinanceLedger $ledger,
        private ReceivablesQuery $balances,
        private AgingQuery $aging,
        private PdfSheet $sheet,
    ) {}

    /** @return Builder<FiscalDocument> */
    public function visible(Customer $customer): Builder
    {
        return $this->ledger->sales($customer->legalEntity)->where('customer_id', $customer->id)
            ->where('customer_tax_identification_number', $customer->tax_identification_number)
            ->where('customer_country_code', $customer->country_code)
            ->whereNotNull('issued_at')->whereDate('document_date', '<=', now('Africa/Luanda')->toDateString());
    }

    /** @return Builder<FiscalDocument> */
    public function documents(Customer $customer, string $currency): Builder
    {
        $base = $this->visible($customer)->where('currency_code', $currency);
        $receipts = (clone $base)->where('document_type', FiscalDocumentType::Receipt)->select('id');
        $credits = (clone $base)->where('document_type', FiscalDocumentType::CreditNote)->select('id');

        return $base->withSum(['settledBy as settled_minor' => fn ($q) => $q->whereIn('fiscal_document_id', $receipts)], 'amount_minor')
            ->withSum(['adjustments as credited_minor' => fn ($q) => $q->whereIn('id', $credits)], 'gross_total_minor');
    }

    /** @return Builder<Quote> */
    public function quotes(Customer $customer): Builder
    {
        return Quote::query()->where('workspace_id', $customer->workspace_id)->where('legal_entity_id', $customer->legal_entity_id)
            ->where('customer_id', $customer->id)->where('customer_tax_identification_number', $customer->tax_identification_number)
            ->where('customer_country_code', $customer->country_code)
            ->whereNotNull('sent_at')->where('status', '!=', QuoteStatus::Draft);
    }

    /** @return Builder<PortalSubmission> */
    public function submissions(PortalGrant $grant): Builder
    {
        return PortalSubmission::query()->where('workspace_id', $grant->workspace_id)->where('legal_entity_id', $grant->legal_entity_id)
            ->where('customer_id', $grant->customer_id)->whereIn('portal_grant_id', PortalGrant::query()->select('id')
            ->where('customer_id', $grant->customer_id)->where('identity_hash', $grant->identity_hash));
    }

    /** @return array<string,mixed> */
    public function page(PortalGrant $grant, PortalAccountRequest $request): array
    {
        $customer = $grant->customer;
        $company = $customer->legalEntity;
        $currencies = $this->visible($customer)->distinct()->orderBy('currency_code')->pluck('currency_code')->all();
        if (! $currencies) {
            $currencies = [$company->currency_code];
        }
        $currency = in_array($company->currency_code, $currencies, true) ? $company->currency_code : $currencies[0];
        if ($request->filled('currency')) {
            $currency = $request->string('currency')->toString();
            abort_unless(collect($currencies)->containsStrict($currency), 404);
        }
        $tab = $request->validated('tab') ?? 'documents';
        $page = $request->integer('page', 1);
        $size = 12;
        $summary = $this->summary($customer, $currency);
        if ($tab === 'quotes') {
            $results = $this->quotes($customer)->with('lines')->orderByDesc('issue_date')->orderByDesc('id')->paginate($size, page: $page);
            $records = $results->getCollection()->map(fn (Quote $quote): array => [
                'id' => $quote->public_id, 'number' => $quote->reference, 'status' => $quote->effectiveStatus()->label(),
                'issued' => $quote->issue_date->toDateString(), 'valid' => $quote->valid_until->toDateString(),
                'total' => $quote->gross_total_minor, 'currency' => $quote->currency_code,
                'version' => $grant->allow_quotes && $this->answerable($quote) ? $this->version($quote) : null,
                'lines' => $quote->lines->map(fn ($line): array => [
                    'name' => $line->product_description, 'quantity' => $line->quantity_units, 'scale' => $line->quantity_scale,
                    'unit' => $line->unit_of_measure, 'gross' => $line->gross_amount_minor,
                ])->values()->all(),
            ]);
        } elseif ($tab === 'activity') {
            $results = $this->submissions($grant)->latest('id')->paginate($size, page: $page);
            $records = $results->getCollection()->map(fn (PortalSubmission $row): array => [
                'id' => $row->public_id, 'label' => PortalSubmission::LABELS[$row->kind], 'number' => $row->reference,
                'message' => $row->message, 'reviewed' => $row->reviewed_at !== null,
                'created' => $row->created_at->setTimezone('Africa/Luanda')->format('d/m/Y H:i'),
            ]);
        } else {
            $query = $this->documents($customer, $currency);
            if ($tab === 'receipts') {
                $query->whereIn('document_type', [FiscalDocumentType::Receipt, FiscalDocumentType::InvoiceReceipt, FiscalDocumentType::SalesTicket]);
            } else {
                $query->where('document_type', '!=', FiscalDocumentType::Receipt);
            }
            $results = $query->orderByDesc('document_date')->orderByDesc('id')->paginate($size, page: $page);
            $records = $results->getCollection()->map(fn (FiscalDocument $doc): array => [
                'id' => $doc->public_id, 'number' => $doc->document_no, 'type' => $doc->document_type->label(),
                'date' => $doc->document_date->toDateString(), 'due' => $doc->due_date?->toDateString(),
                'total' => $doc->gross_total_minor, 'open' => $this->balances->outstandingMinor($doc),
                'credit' => $doc->document_type->reducesReceivable(), 'receipt' => $doc->document_type->isReceipt(),
            ]);
        }
        $logo = $this->sheet->logo($company);

        return [
            'issuer' => ['name' => $company->legal_name, 'nif' => $company->tax_identification_number,
                'logo' => $logo && preg_match('~^data:image/(?:png|jpeg|webp);base64,~', $logo) ? $logo : null],
            'bank' => $grant->show_bank && ($company->bank_iban || $company->bank_account_number) ? [
                'name' => $company->bank_name, 'holder' => $company->bank_account_holder ?: $company->legal_name,
                'iban' => $company->bank_iban, 'number' => $company->bank_account_number,
            ] : null,
            'customer' => ['name' => $customer->name, 'nif' => $customer->tax_identification_number],
            'today' => now('Africa/Luanda')->toDateString(),
            'currency' => $currency, 'currencies' => $currencies, 'summary' => $summary,
            'tab' => $tab, 'rows' => $records->values(), 'current' => $results->currentPage(), 'last' => $results->lastPage(), 'count' => $results->total(),
        ];
    }

    public function answerable(Quote $quote): bool
    {
        return $quote->effectiveStatus() === QuoteStatus::Sent
            && $quote->issue_date->toDateString() <= now('Africa/Luanda')->toDateString()
            && $quote->converted_document_id === null && $quote->lines->isNotEmpty();
    }

    public function version(Quote $quote): string
    {
        return hash('sha256', json_encode([$quote->public_id, $quote->customer_id, $quote->status->value, $quote->sent_at?->timestamp,
            $quote->valid_until->toDateString(), $quote->gross_total_minor, $quote->currency_code, $quote->lines->sortBy('line_number')->values()->toArray()], JSON_THROW_ON_ERROR));
    }

    public function statement(Customer $customer, string $currency, CustomerStatementPdf $pdf): string
    {
        abort_unless($this->visible($customer)->where('currency_code', $currency)->exists() || $currency === $customer->legalEntity->currency_code, 404);
        $source = $this->visible($customer)->where('currency_code', $currency)->select('id');
        $documents = $this->documents($customer, $currency)
            ->with(['referencesDocument' => fn ($q) => $q->whereIn('id', $source)->select(['id', 'document_type'])])
            ->withSum(['settlements as receipt_total_minor' => fn ($q) => $q->whereIn('settled_document_id', $source)], 'amount_minor')
            ->orderBy('document_date')->orderBy('id')->get();

        return $pdf->renderEntries($customer, $currency, $this->summary($customer, $currency, $documents), $this->aging->statementEntries($documents));
    }

    /** @param iterable<FiscalDocument>|null $documents
     * @return array{outstanding_minor:int,overdue_minor:int,overdue_count:int,paid_minor:int}
     */
    private function summary(Customer $customer, string $currency, ?iterable $documents = null): array
    {
        $open = $paid = $overdue = $late = $credit = 0;
        $today = now('Africa/Luanda')->toDateString();
        $documents ??= $this->documents($customer, $currency)->lazyById(250);
        foreach ($documents as $doc) {
            $due = $this->balances->outstandingMinor($doc);
            $open += $due;
            if ($doc->document_type->reducesReceivable() && ! $doc->references_document_id) {
                $credit += $doc->gross_total_minor;
            }
            if ($due && $doc->due_date && $doc->due_date->toDateString() < $today) {
                $overdue += $due;
                $late++;
            }
            if ($this->balances->isBillable($doc->document_type)) {
                $paid += $doc->document_type->isPaidOnIssue() ? $doc->gross_total_minor : (int) $doc->getAttribute('settled_minor');
            }
        }

        return ['outstanding_minor' => max(0, $open - $credit), 'overdue_minor' => $overdue, 'overdue_count' => $late, 'paid_minor' => $paid];
    }
}
