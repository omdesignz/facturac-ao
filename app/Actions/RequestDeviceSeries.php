<?php

namespace App\Actions;

use App\Billing\SubscriptionAccess;
use App\Fiscal\Agt\DeviceProducer;
use App\Fiscal\Agt\Signing\DeviceChallenge;
use App\Fiscal\Agt\Signing\DeviceSignature;
use App\Fiscal\Agt\Signing\OpenSslJwsSigner;
use App\Fiscal\Agt\Support\CanonicalJson;
use App\Fiscal\Documents\FiscalSeriesYearWindow;
use App\Models\FiscalSeries;
use App\Models\LegalEntity;
use App\Models\User;
use App\SubscriptionFeature;
use DomainException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class RequestDeviceSeries
{
    public function __construct(private DeviceProducer $producer, private DeviceChallenge $challenge,
        private DeviceSignature $device, private OpenSslJwsSigner $signer, private CanonicalJson $json,
        private ActivateProductionSigning $activation, private FiscalSeriesYearWindow $years, private SubscriptionAccess $access) {}

    /** @return array<string,mixed> */
    public function review(LegalEntity $company, User $actor, int $year): array
    {
        $this->access->require($company->workspace_id, SubscriptionFeature::Invoicing);
        [$entity,$office] = $this->activation->target($company->workspace->public_id, false, $actor);
        if (! $entity->is($company) || ! in_array($year, $this->years->allowedYears(now()), true)
            || $company->agt_taxpayer_public_key !== $entity->agt_taxpayer_public_key) {
            throw new DomainException;
        }
        $fields = ['documentType' => 'FT', 'establishmentNumber' => $office->code, 'seriesContingencyIndicator' => 'N',
            'seriesYear' => $year, 'taxRegistrationNumber' => $company->tax_identification_number];
        $scope = hash('sha256', $this->json->encode($fields));
        $previous = DB::table('agt_device_series_requests')->where('scope', $scope)->first();
        if ($previous && ($previous->legal_entity_id !== $company->id || ! $previous->response)) {
            throw ValidationException::withMessages(['approval' => 'Já existe um pedido em análise. Não repita o pedido. Contacte o apoio para confirmar a série.']);
        }

        return ['purpose' => 'series', 'company' => $company->legal_name, 'nif' => $company->tax_identification_number,
            'office' => $office->code, 'year' => $year, 'scope' => $scope, 'fingerprint' => hash('sha256', $company->agt_taxpayer_public_key),
            'resume' => $previous?->submission_uuid, 'signing_input' => $this->signer->signingInput($fields),
            'listing_input' => $this->signer->signingInput(['taxRegistrationNumber' => $company->tax_identification_number])];
    }

    /** @param array<string,string> $data */
    public function execute(LegalEntity $company, User $actor, int $year, #[\SensitiveParameter] array $data): FiscalSeries
    {
        $review = $this->review($company, $actor, $year);
        $key = $company->agt_taxpayer_public_key;
        $this->challenge->consume($review, $company, $actor, $key, $data);
        $fields = ['documentType' => 'FT', 'establishmentNumber' => $review['office'], 'seriesContingencyIndicator' => 'N',
            'seriesYear' => $year, 'taxRegistrationNumber' => $review['nif']];
        $signature = $this->device->complete($fields, $key, $data['signature']);
        $listing = $this->device->complete(['taxRegistrationNumber' => $review['nif']], $key, $data['listing_signature']);
        if ($review['resume'] !== null) {
            return $this->activation->activateRequest($actor, $company, $review['resume'], $data, $this->producer);
        }
        $profile = $this->producer->profile() ?? throw new DomainException;
        $rows = $this->producer->listing($company, $review['office'], $year, $listing);
        if (array_any($rows, static fn (array $row): bool => $row['documentType'] === 'FT' && ($row['seriesStatus'] ?? null) !== 'F')) {
            throw ValidationException::withMessages(['approval' => 'Já existe uma série FT na AGT. Contacte o apoio para a importar sem duplicar a numeração.']);
        }
        $uuid = (string) Str::uuid();
        $body = $this->json->encode([...$fields, 'jwsSignature' => $signature, 'schemaVersion' => '2.0', 'softwareInfo' => $profile['software'],
            'submissionTimeStamp' => now('UTC')->format('Y-m-d\TH:i:s\Z'), 'submissionUUID' => $uuid]);

        // Commit the unique intent before the external call. A lost response must never trigger another request.
        DB::transaction(function () use ($company, $actor, $uuid, $review, $body): void {
            [$entity,$office] = $this->activation->target($company->workspace->public_id, true, $actor);
            if ($company->agt_taxpayer_public_key !== $entity->agt_taxpayer_public_key || $review['office'] !== $office->code
                || $entity->tax_identification_number !== $review['nif']) {
                throw new DomainException;
            }
            if (! DB::table('agt_device_series_requests')->insertOrIgnore(['workspace_id' => $company->workspace_id, 'legal_entity_id' => $company->id,
                'user_id' => $actor->id, 'scope' => $review['scope'], 'submission_uuid' => $uuid, 'request' => Crypt::encryptString($body), 'created_at' => now(), 'updated_at' => now()])) {
                throw new DomainException;
            }
        });
        $response = Http::withBasicAuth($profile['username'], $profile['password'])->withoutRedirecting()->connectTimeout(6)->timeout(20)
            ->acceptJson()->withBody($body, 'application/json')->post(DeviceProducer::BASE.'/solicitarSerie');
        if (! $response->ok() || strlen($response->body()) > 65536) {
            throw new DomainException;
        }
        DB::table('agt_device_series_requests')->where('submission_uuid', $uuid)->update(['response' => Crypt::encryptString($response->body()), 'updated_at' => now()]);

        return $this->activation->activateRequest($actor,$company,$uuid,$data,$this->producer);
    }
}
