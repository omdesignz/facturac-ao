<?php

namespace App\Fiscal\Saft;

use App\AgtEnvironment;
use App\FiscalDocumentStatus;
use App\Models\CatalogueItem;
use App\Models\Customer;
use App\Models\Establishment;
use App\Models\FiscalDocument;
use App\Models\FiscalDocumentLine;
use App\Models\LegalEntity;
use App\Models\Quote;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/** The preview, XML and accountant's archive must select the same records. */
final readonly class SaftExportScope
{
    public function __construct(
        private LegalEntity $company,
        private CarbonImmutable $from,
        private CarbonImmutable $to,
        private ?Establishment $establishment,
        private AgtEnvironment $environment,
    ) {}

    /** @return Builder<FiscalDocument> */
    public function documents(): Builder
    {
        return $this->company->fiscalDocuments()->getQuery()
            ->where('workspace_id', $this->company->workspace_id)
            ->where('environment', $this->environment)
            ->where('status', '!=', FiscalDocumentStatus::Draft)
            ->whereNotNull('document_no')
            ->when($this->establishment, fn ($query, Establishment $site) => $query->where('establishment_id', $site->id))
            ->where('document_date', '>=', $this->from->toDateString())
            ->where('document_date', '<', $this->to->addDay()->toDateString());
    }

    /** @return Builder<Quote> */
    public function quotes(): Builder
    {
        $quotes = Quote::query()
            ->whereBelongsTo($this->company)
            ->where('workspace_id', $this->company->workspace_id)
            ->when($this->establishment, fn ($query, Establishment $site) => $query->where('establishment_id', $site->id))
            ->whereNotNull('sent_at')
            ->where('issue_date', '>=', $this->from->toDateString())
            ->where('issue_date', '<', $this->to->addDay()->toDateString());

        // Sent quotations are working documents and have no AGT test environment.
        return $this->environment === AgtEnvironment::Production ? $quotes : $quotes->whereKey([]);
    }

    /** @return Builder<Customer> */
    public function customers(): Builder
    {
        return $this->company->customers()->getQuery()
            ->where('workspace_id', $this->company->workspace_id)
            ->when($this->environment === AgtEnvironment::Homologation, fn ($query) => $query
                ->whereIn('id', $this->documents()->select('customer_id')));
    }

    /** @return Builder<CatalogueItem> */
    public function products(): Builder
    {
        return $this->company->catalogueItems()->getQuery()
            ->where('workspace_id', $this->company->workspace_id)
            ->when($this->environment === AgtEnvironment::Homologation, fn ($query) => $query
                ->whereIn('code', FiscalDocumentLine::query()
                    ->whereIn('fiscal_document_id', $this->documents()->select('id'))
                    ->select('product_code')));
    }

    public function software(?FiscalDocument $frozen): SaftSoftware
    {
        if ($frozen !== null) {
            return SaftSoftware::resolve($this->environment, $frozen->software_validation_number,
                $frozen->software_product_id, $frozen->software_product_version);
        }

        $connection = $this->company->agtConnections()
            ->where('workspace_id', $this->company->workspace_id)
            ->where('environment', $this->environment)
            ->whereNotNull('software_validation_number')
            ->latest('id')->first(['software_validation_number', 'product_id', 'product_version']);

        return SaftSoftware::resolve($this->environment, $connection?->software_validation_number,
            $connection?->product_id, $connection?->product_version);
    }
}
