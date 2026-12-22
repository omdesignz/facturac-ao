<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Analytics\AnalyticsOverview;
use App\Analytics\TransactionReport;
use App\FiscalDocumentStatus;
use App\FiscalDocumentType;
use App\Http\Requests\ExportTransactionsRequest;
use App\Http\Requests\MobileAnalyticsRequest;
use App\Models\FiscalDocument;
use App\Models\LegalEntity;
use App\PaymentMethod;
use Illuminate\Http\JsonResponse;

final class MobileAnalyticsController
{
    public function show(MobileAnalyticsRequest $request, AnalyticsOverview $overview): JsonResponse
    {
        $entity = $request->attributes->get('currentLegalEntity');
        abort_unless($entity instanceof LegalEntity, 404);
        $period = $request->period();
        $values = $overview->for($entity, $period);
        $values['period'] += ['previous_start' => $period->previousStart->toIso8601String(), 'previous_end' => $period->previousEnd->toIso8601String()];

        return response()->json(['data' => $values + ['company_name' => $entity->legal_name, 'as_of' => now('Africa/Luanda')->toIso8601String(), 'balance_basis' => 'current']]);
    }

    public function setup(ExportTransactionsRequest $request): JsonResponse
    {
        $company = $request->currentLegalEntity();
        abort_unless($company instanceof LegalEntity, 404);
        $currencies = FiscalDocument::query()->where('workspace_id', $company->workspace_id)
            ->where('legal_entity_id', $company->id)->where('status', '!=', FiscalDocumentStatus::Draft)
            ->distinct()->orderBy('currency_code')->pluck('currency_code');

        return response()->json(['data' => [
            'company_name' => $company->legal_name,
            'filters' => $request->validated(),
            'columns' => TransactionReport::columns(),
            'types' => array_map(fn (FiscalDocumentType $type): array => ['value' => $type->value, 'label' => $type->label()], FiscalDocumentType::issuable()),
            'statuses' => array_values(array_map(fn (FiscalDocumentStatus $status): array => ['value' => $status->value, 'label' => $status->label()], array_filter(FiscalDocumentStatus::cases(), fn (FiscalDocumentStatus $status): bool => $status !== FiscalDocumentStatus::Draft))),
            'establishments' => $company->establishments()->orderBy('name')->get(['public_id', 'name'])->map(fn ($establishment): array => ['value' => $establishment->public_id, 'label' => $establishment->name]),
            'currencies' => array_values(array_unique([$company->currency_code, ...$currencies->all()])),
            'payment_methods' => PaymentMethod::options(),
            'max_documents' => TransactionReport::MAX_DOCUMENTS,
        ]]);
    }

    public function preview(ExportTransactionsRequest $request, TransactionReport $report): JsonResponse
    {
        $company = $request->currentLegalEntity();
        abort_unless($company instanceof LegalEntity, 404);

        return response()->json(['data' => $report->preview($company, $request->validated(), minorUnits: true) + ['money_format' => 'minor_units']]);
    }
}
