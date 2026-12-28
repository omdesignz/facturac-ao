<?php

namespace App\Analytics;

use App\AgtEnvironment;
use App\Fiscal\Documents\CurrentAgtState;
use App\FiscalDocumentStatus;
use App\FiscalDocumentType;
use App\FiscalOperationType;
use App\Models\FiscalDocument;
use App\Models\LegalEntity;
use App\TaxRegime;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class SimplifiedVatReport
{
    /** @return array{month:string, next:?string, previous:string, received:int, review:int, count:int, estimate:int}|null */
    public function forMonth(LegalEntity $entity, ?string $month): ?array
    {
        if ($entity->tax_regime !== TaxRegime::Simplified) {
            return null;
        }
        $today = CarbonImmutable::today('Africa/Luanda');
        $start = $month ? CarbonImmutable::parse($month.'-01', 'Africa/Luanda')->min($today->startOfMonth()) : $today->startOfMonth();
        $end = $start->endOfMonth()->min($today);
        $payments = FiscalDocument::query()
            ->where('workspace_id', $entity->workspace_id)->where('legal_entity_id', $entity->id)
            ->where('environment', AgtEnvironment::Production)->where('currency_code', 'AOA')
            ->whereNotIn('status', [FiscalDocumentStatus::Draft, FiscalDocumentStatus::Invalid])
            ->whereIn('agt_document_status', ['N', 'V'])
            ->whereIn('document_type', [FiscalDocumentType::InvoiceReceipt, FiscalDocumentType::SalesTicket, FiscalDocumentType::Receipt])
            ->where('payment_date', '>=', $start->toDateString())->where('payment_date', '<', $end->addDay()->toDateString())
            ->whereNot(fn (Builder $query) => CurrentAgtState::matching($query, ['cancelled', 'invalid', 'rejected', 'failed']));

        $rent = fn (Builder $lines) => $lines->where('operation_type', FiscalOperationType::Rental);
        // POS and mobile store FR/TV as fully paid with a null payment amount. RG carries its own settlement amount.
        $payments->select('tax_payable_minor')
            ->selectRaw('case when document_type = ? then payment_amount_minor else coalesce(payment_amount_minor, gross_total_minor) end as amount', [FiscalDocumentType::Receipt->value])
            ->withExists(['lines as has_rent' => $rent, 'settlements as settles_rent' => fn (Builder $query) => $query->whereHas('settledDocument.lines', $rent)]);
        $summary = DB::query()->fromSub($payments, 'payments')->where('amount', '>', 0)
            ->selectRaw('count(*) as total, sum(amount) as received, sum(case when has_rent or settles_rent or tax_payable_minor > 0 then amount else 0 end) as review_amount')
            ->first();
        $review = (int) $summary->review_amount;
        $received = (int) $summary->received;
        $base = $received - $review;

        return [
            'month' => $start->format('Y-m'), 'previous' => $start->subMonth()->format('Y-m'),
            'next' => $start->isSameMonth($today) ? null : $start->addMonth()->format('Y-m'),
            'received' => $received, 'review' => $review, 'count' => (int) $summary->total,
            'estimate' => intdiv($base, 100) * 7 + intdiv(($base % 100) * 7 + 50, 100),
        ];
    }
}
