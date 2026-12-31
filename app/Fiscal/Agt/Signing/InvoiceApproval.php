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
        $binding = $connection->deviceAuthorization($series->series_year, $document->document_type, $document->establishment);
        $today = now('Africa/Luanda');
        if (! $binding || $series->environment !== AgtEnvironment::Production->value || ! in_array($document->document_type, FiscalDocumentType::issuable(), true)
            || $series->document_type !== $document->document_type
            || $document->workspace_id !== $series->workspace_id || $document->legal_entity_id !== $series->legal_entity_id
            || $series->agt_connection_id !== $connection->id || $series->establishment_id !== $document->establishment_id
            || ! $document->establishment->is_active || $document->establishment->id !== $document->establishment_id
            || $series->series_code !== $binding['series'] || (string) $series->series_year !== $binding['year']
            || $document->currency_code !== 'AOA' || $document->exchange_rate_micro !== 1000000
            || (! $simulation && (! DeviceProducer::enabled() || $today->year !== $series->series_year
                || $document->document_date->toDateString() > $today->toDateString()))) {
            throw FiscalFinalizationBlocked::because('Confirme a empresa, o ano da série e a autorização de produção antes de emitir.');
        }
        $this->producer->assertBound($connection, $document->legalEntity);
        $request = json_decode($binding['request'], true, 8, JSON_THROW_ON_ERROR);
        if (($request['documentType'] ?? null) !== $document->document_type->value
            || ($request['seriesYear'] ?? null) !== $series->series_year
            || ($request['establishmentNumber'] ?? null) !== ($binding['office'] ?? $connection->establishment_number)
            || ($request['taxRegistrationNumber'] ?? null) !== $document->legalEntity->tax_identification_number) {
            throw FiscalFinalizationBlocked::because('A autorização da AGT não corresponde ao documento e ao estabelecimento.');
        }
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
        $binding = $series->agtConnection->deviceAuthorization($series->series_year, $document->document_type, $document->establishment)
            ?? throw FiscalFinalizationBlocked::because('Confirme a autorização deste estabelecimento.');

        return [
            'purpose' => $simulation ? 'simulation' : 'issue', 'company' => $company->legal_name, 'nif' => $company->tax_identification_number,
            'document_type' => $document->document_type->value, 'document_label' => $document->document_type->label(),
            'office' => $binding['office'] ?? $series->agtConnection->establishment_number, 'office_name' => $document->establishment->name,
            'establishment' => $document->establishment->public_id, 'country' => $document->customer_country_code,
            'representatives_version' => $document->establishment->representatives_version,
            'net' => $document->net_total_minor,
            'payment' => $document->document_type->isReceipt() ? ['method' => $document->payment_method->label(), 'date' => $document->payment_date->toDateString()] : null,
            'reference' => $document->references_document_no, 'reason' => $document->adjustment_reason,
            'settlements' => $document->settlements->map(fn ($row): array => ['number' => $row->settled_document_no, 'amount' => $row->amount_minor])->values()->all(),
            'series' => $series->series_code, 'year' => $series->series_year, 'number' => $document->document_no, 'date' => $document->document_date->toDateString(),
            'customer' => $document->customer_name, 'customer_nif' => $document->customer_tax_identification_number,
            'gross' => $document->gross_total_minor, 'tax' => $document->tax_payable_minor, 'draft' => $document->public_id, 'revision' => $document->revision,
            'digest' => hash('sha256', $this->json->encode([$payload, $document->due_date?->toDateString(), $document->notes,
                $document->payment_method?->value, $document->payment_date?->toDateString(), $document->payment_amount_minor,
                $document->settlements->map(fn ($row): array => [$row->settled_document_id, $row->amount_minor])->values()->all(),
                $series->public_id, $binding['binding'], $company->workspace->public_id,
                $document->software_key_fingerprint, $document->taxpayer_key_fingerprint])),
            'signing_input' => $simulation ? null : $this->signer->signingInput($this->documents->signableObject($document)),
        ];
    }

    /** @param array<string,mixed> $data */
    public function approve(FiscalDocument $document, FiscalSeries $series, User $actor, #[\SensitiveParameter] array $data): string
    {
        $connection = $series->agtConnection;
        $review = $this->review($document, $series, false);
        if (isset($data['checkout_summary'])) {
            $review = CheckoutApproval::bind($review, $data['checkout_summary']);
        }
        $this->challenge->consume($review, $document->legalEntity, $actor,
            $connection->device_signing['taxpayer_public'], $data);

        return $this->device->document($connection, $document, $data['signature']);
    }
}
