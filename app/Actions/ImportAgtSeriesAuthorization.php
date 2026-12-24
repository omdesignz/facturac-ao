<?php

namespace App\Actions;

use App\AgtConnectionStatus;
use App\AgtEnvironment;
use App\Fiscal\Agt\Contracts\JwsSigner;
use App\Fiscal\Agt\Data\AgtSeriesData;
use App\Fiscal\Agt\Data\AgtSeriesRequestResult;
use App\Fiscal\Documents\FiscalSeriesRange;
use App\FiscalDocumentType;
use App\FiscalSeriesContingency;
use App\FiscalSeriesStatus;
use App\Models\AgtConnection;
use App\Models\Establishment;
use App\Models\FiscalSeries;
use App\Models\LegalEntity;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class ImportAgtSeriesAuthorization
{
    public function __construct(private JwsSigner $signer, private FiscalSeriesRange $range) {}

    public function execute(
        AgtConnection $connection,
        LegalEntity $entity,
        Establishment $establishment,
        User $user,
        string $creationRequestBody,
        AgtSeriesRequestResult $authorization,
        AgtSeriesData $listedSeries,
    ): FiscalSeries {
        return DB::transaction(function () use ($connection, $entity, $establishment, $user, $creationRequestBody, $authorization, $listedSeries): FiscalSeries {
            $entity = LegalEntity::query()->lockForUpdate()->findOrFail($entity->id);
            $connection = AgtConnection::query()->lockForUpdate()->findOrFail($connection->id);
            $establishment = Establishment::query()->findOrFail($establishment->id);

            abort_unless($connection->workspace_id === $entity->workspace_id
                && $connection->legal_entity_id === $entity->id
                && $establishment->workspace_id === $entity->workspace_id
                && $establishment->legal_entity_id === $entity->id, 404);
            abort_unless($user->can('testAgtConnection', $entity), 403);

            if ($connection->environment !== AgtEnvironment::Homologation
                || $connection->status !== AgtConnectionStatus::Verified
                || ! $connection->environment->isEnabled()
                || ! $establishment->is_active) {
                throw new DomainException('A importação exige uma ligação verificada de homologação e um estabelecimento activo.');
            }

            $request = json_decode($creationRequestBody, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($request) || ! $authorization->successful
                || $authorization->httpStatus !== 200 || $authorization->endpoint !== '/solicitarSerie'
                || ! in_array($authorization->resultCode, ['0', '1'], true)
                || $authorization->errorCodes !== [] || $authorization->seriesCode === null
                || $authorization->firstDocumentNumber === null || $authorization->lastDocumentNumber === null
                || $authorization->authorizedQuantity === null
                || ! hash_equals(hash('sha256', $creationRequestBody), (string) $authorization->requestBodySha256)
                || preg_match('/\A[a-f0-9]{64}\z/', (string) $authorization->responseBodySha256) !== 1) {
                throw new DomainException('A autorização AGT não corresponde ao pedido de criação registado.');
            }

            $type = FiscalDocumentType::tryFrom((string) ($request['documentType'] ?? ''));
            $contingency = FiscalSeriesContingency::tryFrom((string) ($request['seriesContingencyIndicator'] ?? ''));
            $year = $request['seriesYear'] ?? null;
            $software = data_get($request, 'softwareInfo.softwareInfoDetail');
            if (($request['schemaVersion'] ?? null) !== '2.0' || $connection->schema_version !== '2.0'
                || ($request['taxRegistrationNumber'] ?? null) !== $entity->tax_identification_number
                || ($request['establishmentNumber'] ?? null) !== $connection->establishment_number
                || $connection->establishment_number !== $establishment->code
                || ! is_string($request['submissionUUID'] ?? null) || ! Str::isUuid($request['submissionUUID'])
                || ! is_array($software)
                || ($software['productId'] ?? null) !== $connection->product_id
                || ($software['productVersion'] ?? null) !== $connection->product_version
                || ($software['softwareValidationNumber'] ?? null) !== $connection->software_validation_number
                || ! in_array($type, FiscalDocumentType::issuable(), true) || $contingency === null || ! is_int($year)
                || $listedSeries->seriesCode !== $authorization->seriesCode
                || $listedSeries->documentType !== $type || $listedSeries->seriesYear !== $year
                || $listedSeries->status === FiscalSeriesStatus::Closed
                || ! in_array($listedSeries->invoicingMethod, ['SOFTWARE', 'FESF'], true)
                || ($listedSeries->contingency !== null && $listedSeries->contingency !== $contingency)) {
                throw new DomainException('O pedido, a ligação e a série listada pertencem a contextos fiscais diferentes.');
            }

            $signaturePayload = array_intersect_key($request, array_flip([
                'taxRegistrationNumber', 'seriesYear', 'documentType', 'establishmentNumber', 'seriesContingencyIndicator',
            ]));
            if (! hash_equals((string) $connection->software_key_fingerprint, $this->signer->fingerprint((string) $connection->software_key_reference))
                || ! hash_equals((string) $connection->taxpayer_key_fingerprint, $this->signer->fingerprint((string) $connection->taxpayer_key_reference))
                || ! hash_equals($this->signer->sign($signaturePayload, (string) $connection->taxpayer_key_reference), (string) ($request['jwsSignature'] ?? ''))
                || ! hash_equals($this->signer->sign($software, (string) $connection->software_key_reference), (string) data_get($request, 'softwareInfo.jwsSoftwareSignature'))) {
                throw new DomainException('As assinaturas ou as chaves do pedido de criação não correspondem à ligação verificada.');
            }

            $first = $this->range->sequence($authorization->firstDocumentNumber);
            $last = $this->range->sequence($authorization->lastDocumentNumber);
            $lastCreated = $this->range->optionalSequence($listedSeries->lastDocumentCreated);
            if ($last < $first || $last - $first + 1 !== $authorization->authorizedQuantity
                || ($listedSeries->firstDocumentApproved !== null && $this->range->sequence($listedSeries->firstDocumentApproved) !== $first)
                || ($listedSeries->lastDocumentApproved !== null && $this->range->sequence($listedSeries->lastDocumentApproved) !== $last)
                || ($lastCreated !== null && ($lastCreated < $first || $lastCreated > $last))
                || ($listedSeries->status === FiscalSeriesStatus::InUse && $lastCreated === null)) {
                throw new DomainException('Os limites ou a utilização da série não correspondem à autorização AGT.');
            }

            $series = FiscalSeries::query()->where('workspace_id', $entity->workspace_id)
                ->where('legal_entity_id', $entity->id)->where('environment', $connection->environment->value)
                ->where('series_code', $authorization->seriesCode)->lockForUpdate()->first();
            if ($series !== null && ($series->agt_connection_id !== $connection->id
                || $series->establishment_id !== $establishment->id || $series->document_type !== $type
                || $series->series_year !== $year || $series->first_authorized_number !== $first
                || $series->last_authorized_number !== $last || $series->contingency_indicator !== $contingency)) {
                throw new DomainException('A série local existente não corresponde a esta autorização.');
            }

            $next = max($series->next_number ?? $first, ($lastCreated ?? ($first - 1)) + 1);
            $status = match (true) {
                $series?->status === FiscalSeriesStatus::Closed || $next > $last => FiscalSeriesStatus::Closed,
                $listedSeries->status === FiscalSeriesStatus::InUse || $series?->last_issued_number !== null => FiscalSeriesStatus::InUse,
                default => FiscalSeriesStatus::Open,
            };
            $series ??= new FiscalSeries([
                'workspace_id' => $entity->workspace_id, 'legal_entity_id' => $entity->id,
                'environment' => $connection->environment->value, 'establishment_id' => $establishment->id,
                'agt_connection_id' => $connection->id, 'series_code' => $authorization->seriesCode,
            ]);
            $series->fill([
                'series_year' => $year, 'document_type' => $type, 'status' => $status,
                'contingency_indicator' => $contingency, 'invoicing_method' => 'FESF',
                'agt_creation_date' => $listedSeries->creationDate,
                'agt_first_document_no' => $authorization->firstDocumentNumber,
                'agt_last_document_no' => $authorization->lastDocumentNumber,
                'agt_first_document_created' => $listedSeries->firstDocumentCreated,
                'agt_last_document_created' => $listedSeries->lastDocumentCreated,
                'first_authorized_number' => $first, 'last_authorized_number' => $last,
                'next_number' => $next, 'synchronized_at' => now(),
            ])->save();
            activity('agt-connection')->causedBy($user)->performedOn($series)->event('agt-series-authorization-imported')
                ->withProperties([
                    'workspace_id' => $entity->workspace_id, 'legal_entity_id' => $entity->id,
                    'environment' => $connection->environment->value, 'connection_id' => $connection->id,
                    'submission_uuid' => $request['submissionUUID'], 'series_code' => $series->series_code,
                    'creation_request_body_sha256' => $authorization->requestBodySha256,
                    'creation_response_body_sha256' => $authorization->responseBodySha256,
                    'first_authorized_number' => $first, 'last_authorized_number' => $last,
                ])->log('Autorização de criação de série AGT importada em homologação.');

            return $series;
        }, 3);
    }
}
