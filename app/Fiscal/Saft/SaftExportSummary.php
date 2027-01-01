<?php

namespace App\Fiscal\Saft;

use App\AgtEnvironment;
use App\Models\Establishment;
use App\Models\FiscalDocumentLine;
use App\Models\LegalEntity;
use App\Models\QuoteLine;
use Carbon\CarbonImmutable;

final class SaftExportSummary
{
    /** @return array<string, mixed> */
    public function for(
        LegalEntity $legalEntity,
        CarbonImmutable $from,
        CarbonImmutable $to,
        ?Establishment $establishment = null,
        AgtEnvironment $environment = AgtEnvironment::Production,
    ): array {
        $scope = new SaftExportScope($legalEntity, $from, $to, $establishment, $environment);
        $fiscal = $scope->documents();
        $quotes = $scope->quotes();

        $paymentTypes = ['RC', 'RG', 'AR'];
        $payments = (clone $fiscal)->whereIn('document_type', $paymentTypes)->count();
        $invoices = (clone $fiscal)->whereNotIn('document_type', $paymentTypes)->count();
        $incompleteDocuments = (clone $fiscal)
            ->whereNotIn('document_type', $paymentTypes)
            ->whereDoesntHave('lines')
            ->pluck('document_no')
            ->merge((clone $fiscal)
                ->whereIn('document_type', $paymentTypes)
                ->whereDoesntHave('settlements')
                ->pluck('document_no'))
            ->merge((clone $quotes)->whereDoesntHave('lines')->pluck('reference'))
            ->filter()
            ->values();
        $incompleteDocumentCount = $incompleteDocuments->count();
        $incompleteDocumentSample = $incompleteDocuments->take(5)->implode(', ')
            .($incompleteDocumentCount > 5 ? ' e mais' : '');
        $customerCount = collect($scope->customers()->pluck('public_id'))
            ->merge((clone $fiscal)->whereNull('customer_id')->pluck('public_id')->map(
                fn (string $publicId): string => "F{$publicId}",
            ))
            ->merge((clone $quotes)->whereNull('customer_id')->pluck('public_id')->map(
                fn (string $publicId): string => "Q{$publicId}",
            ))
            ->unique()
            ->count();
        $productCodes = collect($scope->products()->pluck('code'))
            ->merge(FiscalDocumentLine::query()
                ->whereIn(
                    'fiscal_document_id',
                    (clone $fiscal)->whereNotIn('document_type', $paymentTypes)->select('id'),
                )
                ->pluck('product_code'))
            ->merge(QuoteLine::query()
                ->whereIn('quote_id', (clone $quotes)->select('id'))
                ->get(['quote_id', 'line_number', 'product_code'])
                ->map(fn (QuoteLine $line): string => filled($line->product_code)
                    ? (string) $line->product_code
                    : "Q{$line->quote_id}-{$line->line_number}"))
            ->unique()
            ->count();
        $frozen = (clone $fiscal)->whereRaw("TRIM(software_validation_number) <> ''")
            ->orderBy('document_date')->orderBy('id')->value('software_validation_number');
        $producerTaxId = trim((string) config('agt.software.company_tax_id'));
        $validationNumber = $scope->validationNumber($frozen);
        $hasValidValidationNumber = $validationNumber !== '0';
        $readiness = [
            [
                'key' => 'records',
                'label' => 'Integridade dos documentos',
                'ready' => $incompleteDocumentCount === 0,
                'blocking' => true,
                'detail' => $incompleteDocumentCount === 0
                    ? 'Todos os documentos numerados têm os dados necessários.'
                    : "Faltam linhas ou liquidações em {$incompleteDocumentCount} documento(s), incluindo {$incompleteDocumentSample}. Peça ao apoio Facturac para rever estes registos.",
            ],
            [
                'key' => 'company',
                'label' => 'Identidade fiscal da empresa',
                'ready' => filled($legalEntity->tax_identification_number),
                'blocking' => false,
                'detail' => filled($legalEntity->tax_identification_number)
                    ? 'NIF e razão social disponíveis no cabeçalho.'
                    : 'Conclua a identidade fiscal antes de entregar o ficheiro.',
            ],
            [
                'key' => 'producer',
                'label' => 'NIF do produtor do software',
                'ready' => $producerTaxId !== '',
                'blocking' => false,
                'detail' => $producerTaxId !== ''
                    ? 'Produtor do software identificado.'
                    : 'O NIF do produtor está por confirmar. Contacte o apoio Facturac antes da entrega.',
            ],
            [
                'key' => 'validation',
                'label' => 'Número de validação do software',
                'ready' => $hasValidValidationNumber,
                'blocking' => false,
                'detail' => $hasValidValidationNumber
                    ? "Validação {$validationNumber}."
                    : 'Falta a confirmação do número de validação. O apoio Facturac pode verificar a ligação.',
            ],
            [
                'key' => 'addresses',
                'label' => 'Morada do estabelecimento',
                'ready' => filled(($establishment
                    ?? $legalEntity->establishments()->where('is_head_office', true)->first())?->address_line),
                'blocking' => false,
                'detail' => 'A morada identifica o estabelecimento no cabeçalho.',
            ],
        ];

        return [
            'period' => [
                'environment' => $environment->value,
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'establishment' => $establishment?->public_id,
                'scope_label' => $establishment->name ?? 'Todos os estabelecimentos',
            ],
            'counts' => [
                'sales_invoices' => $invoices,
                'working_documents' => $quotes->count(),
                'payments' => $payments,
                'customers' => $customerCount,
                'products' => $productCodes,
            ],
            'readiness' => $readiness,
            'ready' => collect($readiness)->every(fn (array $check): bool => $check['ready']),
            'exportable' => $incompleteDocumentCount === 0,
        ];
    }
}
