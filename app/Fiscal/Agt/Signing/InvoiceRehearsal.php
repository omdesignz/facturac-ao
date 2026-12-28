<?php

namespace App\Fiscal\Agt\Signing;

use App\Actions\IssueFiscalDocument;
use App\AgtEnvironment;
use App\Fiscal\Agt\Support\CanonicalJson;
use App\Fiscal\Calculation\FiscalCalculator;
use App\Fiscal\SupportedTaxTreatment;
use App\FiscalDocumentStatus;
use App\FiscalDocumentType;
use App\Models\FiscalDocument;
use App\Models\FiscalDocumentLine;
use App\Models\FiscalDocumentLineTax;
use App\Models\FiscalSeries;
use Illuminate\Database\Eloquent\Collection;

final readonly class InvoiceRehearsal
{
    public function __construct(private FiscalCalculator $calculator, private CanonicalJson $json, private IssueFiscalDocument $issue) {}

    /** @return array<string,mixed> */
    public function review(FiscalSeries $series): array
    {
        $treatment = SupportedTaxTreatment::forCompany($series->legalEntity);
        $calculated = $this->calculator->calculate([[
            'operation_type' => 'TB', 'product_code' => 'SIMULACAO', 'product_description' => 'Serviço de demonstração sem valor fiscal',
            'quantity' => '1', 'unit_of_measure' => 'un', 'unit_price' => '100.00', 'discount_percentage' => '0',
            'tax_type' => $treatment->taxType()->value, 'tax_code' => $treatment->taxCode(), 'tax_percentage' => $treatment->percentage(), 'tax_exemption_code' => $treatment->exemptionCode(),
        ]], FiscalDocumentType::Invoice);
        $values = $calculated->fingerprintData();
        $line = $values['lines'][0];
        $tax = new FiscalDocumentLineTax($line['tax']);
        unset($line['tax'],$values['lines']);
        $item = (new FiscalDocumentLine($line))->setRelation('taxes', new Collection([$tax]))->setRelation('originTransportLine', null);
        $date = max($series->series_year.'-01-01', $series->last_document_date?->toDateString() ?? '');
        $fixture = new FiscalDocument([...$values, 'workspace_id' => $series->workspace_id, 'legal_entity_id' => $series->legal_entity_id,
            'establishment_id' => $series->establishment_id, 'environment' => AgtEnvironment::Production->value,
            'document_type' => FiscalDocumentType::Invoice, 'status' => FiscalDocumentStatus::Draft, 'revision' => 1,
            'document_date' => $date, 'due_date' => $date, 'currency_code' => 'AOA', 'exchange_rate_micro' => 1000000,
            'customer_name' => 'SIMULAÇÃO SEM VALOR FISCAL', 'customer_tax_identification_number' => '999999999',
            'customer_country_code' => 'AO', 'payload_schema_version' => '2.0',
            'calculation_sha256' => hash('sha256', $this->json->encode($calculated->fingerprintData()))]);
        $fixture->setRelation('legalEntity', $series->legalEntity)->setRelation('establishment', $series->establishment)
            ->setRelation('lines', new Collection([$item]))->setRelation('settlements', new Collection)->setRelation('withholdings', new Collection);

        return $this->issue->rehearse($fixture, $series);
    }
}
