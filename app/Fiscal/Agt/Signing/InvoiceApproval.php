<?php

namespace App\Fiscal\Agt\Signing;

use App\AgtEnvironment;
use App\Exceptions\FiscalFinalizationBlocked;
use App\Fiscal\Agt\DeviceProducer;
use App\Fiscal\Agt\Support\CanonicalJson;
use App\Fiscal\Documents\V2_0\FiscalDocumentPayloadBuilder;
use App\FiscalDocumentType;
use App\Models\AgtConnection;
use App\Models\FiscalDocument;
use App\Models\FiscalSeries;
use App\Models\User;

final readonly class InvoiceApproval
{
    public function __construct(private DeviceProducer $producer, private DeviceSignature $device, private DeviceChallenge $challenge,
        private OpenSslJwsSigner $signer, private FiscalDocumentPayloadBuilder $documents, private CanonicalJson $json) {}

    public function assertEligible(FiscalDocument $document, FiscalSeries $series, AgtConnection $connection, bool $simulation): void
    {
        $binding = $connection->deviceAuthorization($series->series_year);
        $today = now('Africa/Luanda');
        if (! $binding || $series->environment !== AgtEnvironment::Production->value || $document->document_type !== FiscalDocumentType::Invoice
            || $document->workspace_id !== $series->workspace_id || $document->legal_entity_id !== $series->legal_entity_id
            || $series->agt_connection_id !== $connection->id || $series->establishment_id !== $document->establishment_id
            || ! $document->establishment->is_active || $document->establishment->code !== $connection->establishment_number
            || $series->series_code !== $binding['series'] || (string) $series->series_year !== $binding['year']
            || $document->currency_code !== 'AOA' || $document->exchange_rate_micro !== 1000000
            || (! $simulation && (! DeviceProducer::enabled() || $today->year !== $series->series_year
                || $document->document_date->toDateString() > $today->toDateString()))) {
            throw FiscalFinalizationBlocked::because('Confirme a empresa, o ano da série e a autorização de produção antes de emitir.');
        }
        $this->producer->assertBound($connection, $document->legalEntity);
        $authorization = json_decode($binding['response'], true, 8, JSON_THROW_ON_ERROR)['seriesFEResult'];
        if ($authorization['seriesCode'] !== $series->series_code || $series->first_authorized_number !== 1
            || (int) $authorization['authorizedQuantity'] !== $series->last_authorized_number
            || $series->next_number !== ($series->last_issued_number ?? 0) + 1) {
            throw FiscalFinalizationBlocked::because('A numeração não corresponde à autorização da AGT.');
        }
    }

    /** @return array<string,mixed> */
    public function review(FiscalDocument $document, FiscalSeries $series, bool $simulation): array
    {
        $payload = $this->documents->document($document);
        unset($payload['systemEntryDate']);
        $company = $document->legalEntity;

        return [
            'purpose' => $simulation ? 'simulation' : 'issue', 'company' => $company->legal_name, 'nif' => $company->tax_identification_number,
            'series' => $series->series_code, 'year' => $series->series_year, 'number' => $document->document_no, 'date' => $document->document_date->toDateString(),
            'customer' => $document->customer_name, 'customer_nif' => $document->customer_tax_identification_number,
            'gross' => $document->gross_total_minor, 'tax' => $document->tax_payable_minor, 'draft' => $document->public_id, 'revision' => $document->revision,
            'digest' => hash('sha256', $this->json->encode([$payload, $document->due_date?->toDateString(), $document->notes,
                $series->public_id, $series->agtConnection->deviceAuthorization($series->series_year)['binding'], $company->workspace->public_id,
                $document->software_key_fingerprint, $document->taxpayer_key_fingerprint])),
            'signing_input' => $simulation ? null : $this->signer->signingInput($this->documents->signableObject($document)),
        ];
    }

    /** @param array<string,string> $data */
    public function approve(FiscalDocument $document, FiscalSeries $series, User $actor, #[\SensitiveParameter] array $data): string
    {
        $connection = $series->agtConnection;
        $this->challenge->consume($this->review($document, $series, false), $document->legalEntity, $actor,
            $connection->device_signing['taxpayer_public'], $data);

        return $this->device->document($connection, $document, $data['signature']);
    }
}
