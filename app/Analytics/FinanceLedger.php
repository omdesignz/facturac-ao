<?php

namespace App\Analytics;

use App\AgtEnvironment;
use App\Fiscal\Documents\CurrentAgtState;
use App\FiscalDocumentStatus;
use App\FiscalDocumentType;
use App\Models\Expense;
use App\Models\FiscalDocument;
use App\Models\LegalEntity;
use Illuminate\Database\Eloquent\Builder;

final class FinanceLedger
{
    /** @return Builder<FiscalDocument> */
    public function documents(LegalEntity $company): Builder
    {
        return FiscalDocument::query()->where('workspace_id', $company->workspace_id)
            ->where('legal_entity_id', $company->id)->where('environment', AgtEnvironment::Production)
            ->whereNotNull('document_no')->where('status', '!=', FiscalDocumentStatus::Draft);
    }

    /** @param Builder<FiscalDocument> $query
     * @return Builder<FiscalDocument>
     */
    public function effective(Builder $query): Builder
    {
        return $query->where('status', '!=', FiscalDocumentStatus::Invalid)
            ->whereNotIn('agt_document_status', ['A', 'R'])
            ->whereNot(fn (Builder $states) => CurrentAgtState::matching($states, ['invalid', 'rejected', 'cancelled', 'failed']));
    }

    /** @return Builder<FiscalDocument> */
    public function sales(LegalEntity $company): Builder
    {
        return $this->effective($this->documents($company));
    }

    /** Payments and credit notes after the cut-off cannot settle an earlier month.
     * @return Builder<FiscalDocument>
     */
    public function customers(LegalEntity $company, string $through): Builder
    {
        $included = $this->sales($company)->whereDate('document_date', '<=', $through);
        $credits = (clone $included)->where('document_type', FiscalDocumentType::CreditNote)->select('id');
        $receipts = (clone $included)->where('document_type', FiscalDocumentType::Receipt)
            ->where(fn ($query) => $query->whereNull('payment_date')->orWhereDate('payment_date', '<=', $through))->select('id');

        return $included->whereIn('document_type', ReceivablesQuery::owableTypes())
            ->withSum(['settledBy as settled_minor' => fn ($q) => $q->whereIn('fiscal_document_id', $receipts)], 'amount_minor')
            ->withSum(['adjustments as credited_minor' => fn ($q) => $q->whereIn('id', $credits)], 'gross_total_minor');
    }

    /** @return Builder<Expense> */
    public function expenses(LegalEntity $company): Builder
    {
        return Expense::query()->where('workspace_id', $company->workspace_id)->where('legal_entity_id', $company->id);
    }

    /** @return Builder<Expense> */
    public function suppliers(LegalEntity $company, string $through): Builder
    {
        return $this->expenses($company)->whereDate('document_date', '<=', $through)
            ->withSum(['payments as settled_minor' => fn ($q) => $q->whereNull('voided_at')->whereDate('paid_on', '<=', $through)], 'amount_minor');
    }

    public function payment(FiscalDocument $doc): int
    {
        return match (true) {
            $doc->document_type->isPaidOnIssue() => $doc->payment_amount_minor ?? $doc->gross_total_minor,
            $doc->document_type === FiscalDocumentType::Receipt => $doc->payment_amount_minor ?? $doc->gross_total_minor,
            default => 0,
        };
    }
}
