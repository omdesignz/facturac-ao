<?php

namespace App\Actions;

use App\Billing\SubscriptionAccess;
use App\Fiscal\Agt\DeviceProducer;
use App\Fiscal\Agt\EstablishmentRepresentatives;
use App\Fiscal\Agt\Signing\DeviceChallenge;
use App\Fiscal\Agt\Signing\DeviceSignature;
use App\Fiscal\Agt\Signing\OpenSslJwsSigner;
use App\Fiscal\Agt\Support\CanonicalJson;
use App\Fiscal\Documents\FiscalSeriesYearWindow;
use App\FiscalDocumentType;
use App\Models\FiscalSeries;
use App\Models\LegalEntity;
use App\Models\User;
use App\SubscriptionFeature;
use DomainException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use JsonException;

final readonly class RequestDeviceSeries
{
    public function __construct(private DeviceProducer $producer, private DeviceChallenge $challenge,
        private DeviceSignature $device, private OpenSslJwsSigner $signer, private CanonicalJson $json,
        private ActivateProductionSigning $activation, private FiscalSeriesYearWindow $years, private SubscriptionAccess $access) {}

    /** @return array<string,mixed> */
    public function review(LegalEntity $company, User $actor, int $year, bool $migration = false, FiscalDocumentType $type = FiscalDocumentType::Invoice, ?string $establishment = null): array
    {
        if (! in_array($type, FiscalDocumentType::issuable(), true)) {
            throw new DomainException;
        }
        $this->access->require($company->workspace_id, SubscriptionFeature::Invoicing);
        [$entity,$office,$key,,$number] = $this->activation->target($company->workspace->public_id, false, $actor, $year, $type, $establishment);
        if (! $entity->is($company) || ! in_array($year, $this->years->allowedYears(now()), true)
            || $company->agt_taxpayer_public_key !== $entity->agt_taxpayer_public_key) {
            throw new DomainException;
        }
        $fields = ['documentType' => $type->value, 'establishmentNumber' => $number, 'seriesContingencyIndicator' => 'N',
            'seriesYear' => $year, 'taxRegistrationNumber' => $company->tax_identification_number];
        $scope = hash('sha256', $this->json->encode($fields));
        $this->guardPendingRequests($company, $type, $year, $scope);
        $previous = DB::table('agt_device_series_requests')->where('scope', $scope)->first();
        if ($previous && ($previous->workspace_id !== $company->workspace_id || $previous->legal_entity_id !== $company->id
            || ($previous->establishment_id === null ? ! $office->is_head_office || $office->code !== $number : $previous->establishment_id !== $office->id)
            || $previous->activated_at || ! $previous->response)) {
            throw ValidationException::withMessages(['approval' => 'Já existe um pedido em análise. Não repita o pedido. Contacte o apoio para confirmar a série.']);
        }

        return ['purpose' => 'series', 'document_type' => $type->value, 'document_label' => $type->label(), 'migration' => $migration, 'company' => $company->legal_name, 'nif' => $company->tax_identification_number,
            'establishment' => $office->public_id, 'office_name' => $office->name, 'office' => $number,
            'representatives_version' => $office->representatives_version,
            'year' => $year, 'scope' => $scope, 'fingerprint' => hash('sha256', $key),
            'resume' => $previous?->submission_uuid, 'signing_input' => $this->signer->signingInput($fields),
            'listing_input' => $this->signer->signingInput(['taxRegistrationNumber' => $company->tax_identification_number])];
    }

    /** @param array<string,string> $data */
    public function execute(LegalEntity $company, User $actor, int $year, #[\SensitiveParameter] array $data): FiscalSeries
    {
        $type = FiscalDocumentType::from($data['document_type'] ?? 'FT');
        $review = $this->review($company, $actor, $year, isset($data['migration']), $type, $data['establishment'] ?? null);
        $data['establishment'] = $review['establishment'];
        [,,$key] = $this->activation->target($company->workspace->public_id, false, $actor, $year, $type, $data['establishment']);
        if (! hash_equals($review['fingerprint'], hash('sha256', $key))) {
            throw new DomainException;
        }
        $access = ['authority' => EstablishmentRepresentatives::authority($actor, $company), 'version' => $review['representatives_version']];
        $this->challenge->consume($review, $company, $actor, $key, $data);
        $fields = ['documentType' => $type->value, 'establishmentNumber' => $review['office'], 'seriesContingencyIndicator' => 'N',
            'seriesYear' => $year, 'taxRegistrationNumber' => $review['nif']];
        $signature = $this->device->complete($fields, $key, $data['signature']);
        $listing = $this->device->complete(['taxRegistrationNumber' => $review['nif']], $key, $data['listing_signature']);
        if ($review['resume'] !== null) {
            return $this->activation->activateRequest($actor, $company, $review['resume'], $data, $access);
        }
        $profile = $this->producer->profile() ?? throw new DomainException;
        $rows = $this->producer->listing($company, $review['office'], $year, $listing);
        foreach ($rows as $row) {
            if ($row['documentType'] !== $type->value || ($row['seriesStatus'] ?? null) === 'F') {
                continue;
            }

            $last = $row['lastDocumentCreated'] ?? null;
            $code = preg_quote((string) $row['seriesCode'], '/');
            if (($row['seriesStatus'] ?? null) !== 'A'
                || (! is_string($last) && ! is_int($last)) || ! preg_match('/\A(?:'.$type->value.' '.$code.'\/)?[1-9][0-9]{0,17}\z/', (string) $last)) {
                throw ValidationException::withMessages(['approval' => 'A AGT já tem uma série '.$type->value.' sem utilização confirmada. Contacte o apoio antes de pedir outra série.']);
            }
            if (! $review['migration']) {
                throw ValidationException::withMessages(['approval' => 'A AGT encontrou documentos numa série '.$type->value.'. Se mudou de programa, cancele e assinale a opção de mudança de programa antes de continuar.']);
            }
        }
        $uuid = (string) Str::uuid();
        $body = $this->json->encode([...$fields, 'jwsSignature' => $signature, 'schemaVersion' => '2.0', 'softwareInfo' => $profile['software'],
            'submissionTimeStamp' => now('UTC')->format('Y-m-d\TH:i:s\Z'), 'submissionUUID' => $uuid]);

        // Commit the unique intent before the external call. A lost response must never trigger another request.
        DB::transaction(function () use ($company, $actor, $uuid, $review, $body, $type, $access): void {
            [$entity,$office,$currentKey,,$number] = $this->activation->target($company->workspace->public_id, true, $actor, $review['year'], $type, $review['establishment']);
            EstablishmentRepresentatives::assertCurrent($actor, $entity, $office, $access);
            $this->guardPendingRequests($entity, $type, $review['year'], $review['scope'], true);
            if (! hash_equals($review['fingerprint'], hash('sha256', $currentKey))) {
                throw new DomainException;
            }
            if ($company->agt_taxpayer_public_key !== $entity->agt_taxpayer_public_key || $review['office'] !== $number || $review['office_name'] !== $office->name
                || $entity->tax_identification_number !== $review['nif']) {
                throw new DomainException;
            }
            if (! DB::table('agt_device_series_requests')->insertOrIgnore(['workspace_id' => $company->workspace_id, 'legal_entity_id' => $company->id,
                'establishment_id' => $office->id, 'user_id' => $actor->id, 'scope' => $review['scope'], 'submission_uuid' => $uuid, 'request' => Crypt::encryptString($body), 'created_at' => now(), 'updated_at' => now()])) {
                throw new DomainException;
            }
        });
        $response = Http::withBasicAuth($profile['username'], $profile['password'])->withoutRedirecting()->connectTimeout(6)->timeout(20)
            ->acceptJson()->withBody($body, 'application/json')->post(DeviceProducer::BASE.'/solicitarSerie');
        if (! $response->ok() || strlen($response->body()) > 65536) {
            throw new DomainException;
        }
        DB::table('agt_device_series_requests')->where('submission_uuid', $uuid)->update(['response' => Crypt::encryptString($response->body()), 'updated_at' => now()]);

        return $this->activation->activateRequest($actor, $company, $uuid, $data, $access);
    }

    /** A later agency number must never turn a pending legacy request into a second authorisation. */
    private function guardPendingRequests(LegalEntity $company, FiscalDocumentType $type, int $year, string $scope, bool $lock = false): void
    {
        $pending = DB::table('agt_device_series_requests')
            ->where('workspace_id', $company->workspace_id)->where('legal_entity_id', $company->id)
            ->whereNull('establishment_id')->whereNull('activated_at')->where('scope', '!=', $scope)
            ->when($lock, fn ($query) => $query->lockForUpdate())->get(['request']);
        foreach ($pending as $record) {
            try {
                $fields = json_decode(Crypt::decryptString($record->request), true, 8, JSON_THROW_ON_ERROR);
                if (isset($fields['documentType'], $fields['seriesYear'], $fields['taxRegistrationNumber'])
                    && $fields['taxRegistrationNumber'] === $company->tax_identification_number
                    && is_int($fields['seriesYear']) && is_string($fields['documentType'])
                    && FiscalDocumentType::tryFrom($fields['documentType']) !== null
                    && ($fields['documentType'] !== $type->value || $fields['seriesYear'] !== $year)) {
                    continue;
                }
            } catch (DecryptException|JsonException) {
                // Without the original scope we cannot rule out a duplicate.
            }
            throw ValidationException::withMessages(['approval' => 'Existe um pedido anterior sem estabelecimento confirmado. Contacte o apoio antes de pedir outra série.']);
        }
    }
}
