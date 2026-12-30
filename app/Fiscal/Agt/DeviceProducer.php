<?php

namespace App\Fiscal\Agt;

use App\AgtConnectionStatus;
use App\AgtEnvironment;
use App\Fiscal\Agt\Exceptions\SigningKeyUnavailable;
use App\Fiscal\Agt\Signing\DeviceSignature;
use App\Fiscal\Agt\Support\CanonicalJson;
use App\Fiscal\StrictCommandJson;
use App\Models\AgtConnection;
use App\Models\LegalEntity;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

final readonly class DeviceProducer
{
    public const string BASE = 'https://sifp.minfin.gov.ao/sigt/fe/v1';

    public function __construct(private DeviceSignature $device, private CanonicalJson $json) {}

    public static function permitted(): bool
    {
        return app()->environment(['production', 'testing']) && ! config('app.debug')
            && ! AgtEnvironment::Production->isEnabled() && config('agt.default_environment') === AgtEnvironment::Homologation->value
            && ! config('agt.pause_device_issuance') && AgtEnvironment::Production->baseUrl() === self::BASE
            && config('agt.operations.register_invoice.path') === '/registarFactura'
            && config('agt.operations.invoice_status.path') === '/obterEstado'
            && config('agt.operations.request_series.path') === '/solicitarSerie'
            && config('agt.operations.list_series.path') === '/listarSeries';
    }

    public static function enabled(): bool
    {
        return self::permitted() && DB::table('agt_device_producers')->where('id', 1)->whereNotNull('enabled_at')->exists();
    }

    /** @return array<string,mixed>|null */
    public function profile(): ?array
    {
        if (! self::permitted()) {
            return null;
        }
        $encrypted = DB::table('agt_device_producers')->where('id', 1)->whereNotNull('enabled_at')->value('profile');
        if (! is_string($encrypted)) {
            return null;
        }
        $profile = json_decode(Crypt::decryptString($encrypted), true, 8, JSON_THROW_ON_ERROR);
        $this->attestation($profile['software'], $profile['software_public']);

        return $profile;
    }

    /** @return array<string,mixed> */
    public function software(AgtConnection $connection): array
    {
        $binding = $connection->device_signing;
        if ($connection->environment !== AgtEnvironment::Production || ! $connection->hasBasicCredentials()
            || ! $binding || ! hash_equals((string) $connection->software_key_fingerprint, hash('sha256', $binding['software_public']))) {
            throw new SigningKeyUnavailable('Credenciais do produtor indisponíveis.');
        }
        $software = json_decode($binding['request'], true, 8, JSON_THROW_ON_ERROR)['softwareInfo'];
        $this->attestation($software, $binding['software_public']);
        $detail = $software['softwareInfoDetail'];
        if ($detail['productId'] !== $connection->product_id || $detail['productVersion'] !== $connection->product_version
            || $detail['softwareValidationNumber'] !== $connection->software_validation_number) {
            throw new SigningKeyUnavailable('Os dados do software foram alterados.');
        }

        return $software;
    }

    /** @param array<string,mixed> $software */
    private function attestation(array $software, string $key): void
    {
        $detail = $software['softwareInfoDetail'];
        if (count($software) !== 2 || count($detail) !== 4 || $detail['productId'] !== 'facturac.ao' || $detail['signatureVersion'] !== 1
            || ! $detail['productVersion'] || ! $detail['softwareValidationNumber']) {
            throw new SigningKeyUnavailable('Atestado do produtor inválido.');
        }
        $this->device->verifyJws($detail, $software['jwsSoftwareSignature'], $key);
    }

    /** @return list<array<string,mixed>> */
    public function listing(LegalEntity $company, string $office, int $year, string $jws): array
    {
        $profile = $this->profile() ?? throw new \DomainException;
        $nif = $company->tax_identification_number;
        $body = $this->json->encode(['schemaVersion' => '2.0', 'taxRegistrationNumber' => $nif,
            'submissionTimeStamp' => now('UTC')->format('Y-m-d\TH:i:s\Z'), 'seriesYear' => $year, 'establishmentNumber' => $office,
            'softwareInfo' => $profile['software'], 'jwsSignature' => $jws]);
        $response = Http::withBasicAuth($profile['username'], $profile['password'])->withoutRedirecting()->connectTimeout(6)->timeout(20)
            ->acceptJson()->withBody($body, 'application/json')->post(self::BASE.'/listarSeries');
        if (! $response->ok() || strlen($response->body()) > 262144) {
            throw new \DomainException;
        }
        StrictCommandJson::object($response->body(), 8);
        $reply = json_decode($response->body(), true, 8, JSON_THROW_ON_ERROR);
        $list = $reply['seriesListResult'] ?? $reply;
        $count = $reply['seriesResultCount'] ?? $list['seriesResultCount'] ?? null;
        $rows = $list['seriesInfo'] ?? $list['seriresInfo'] ?? [];
        if (! is_array($list) || ! in_array($reply['resultCode'] ?? null, [0, 1, '0', '1'], true)
            || isset($list['seriesInfo'],$list['seriresInfo']) || ! is_array($rows) || ! array_is_list($rows)
            || ! in_array($count, [count($rows), (string) count($rows)], true)
            || ! in_array($list['seriesResultCount'] ?? $count, [count($rows), (string) count($rows)], true)) {
            throw new \DomainException;
        }
        foreach ([$reply, $list, ...$rows] as $entry) {
            if (! is_array($entry) || ! SeriesOffices::matches($entry, $office) || array_key_exists('errorCode', $entry)
                || ! in_array($entry['errorList'] ?? [], [[], ['']], true) || ($entry['errorEntry'] ?? []) !== []
                || ($entry['taxRegistrationNumber'] ?? $nif) !== $nif) {
                throw new \DomainException;
            }
        }
        foreach ($rows as $row) {
            if (blank($row['seriesCode'] ?? null) || blank($row['documentType'] ?? null) || ! in_array($row['seriesYear'] ?? null, [$year, (string) $year], true)) {
                throw new \DomainException;
            }
        }

        return $rows;
    }

    public function assertBound(AgtConnection $connection, LegalEntity $company): void
    {
        $binding = $connection->device_signing;
        if (! $binding || ! TaxpayerLookup::eligible($company->tax_identification_number)
            || $connection->workspace_id !== $company->workspace_id || $connection->legal_entity_id !== $company->id
            || $connection->status !== AgtConnectionStatus::Verified || ! $connection->verified_at
            || $binding['workspace'] !== $company->workspace->public_id || $binding['nif'] !== $company->tax_identification_number
            || $connection->taxpayer_key_reference !== 'device:'.$company->public_id
            || ! hash_equals((string) $connection->taxpayer_key_fingerprint, hash('sha256', $binding['taxpayer_public']))
            || ($company->agt_taxpayer_public_key !== null && $company->agt_taxpayer_public_key !== $binding['taxpayer_public'])) {
            throw new SigningKeyUnavailable('A chave não corresponde à empresa verificada.');
        }
        $this->software($connection);
    }
}
