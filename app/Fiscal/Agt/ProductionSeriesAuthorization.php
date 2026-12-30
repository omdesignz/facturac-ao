<?php

namespace App\Fiscal\Agt;

use App\AgtEnvironment;
use App\AgtOperation;
use App\Fiscal\Agt\Signing\DeviceSignature;
use App\Fiscal\Agt\Support\CanonicalJson;
use App\Fiscal\Documents\FiscalSeriesRange;
use App\Fiscal\Documents\FiscalSeriesYearWindow;
use App\Fiscal\StrictCommandJson;
use App\FiscalDocumentType;
use App\Models\AgtConnection;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final readonly class ProductionSeriesAuthorization
{
    private const string BASE = 'https://sifp.minfin.gov.ao/sigt/fe/v1';

    public function __construct(
        private CanonicalJson $json,
        private DeviceSignature $device,
        private FiscalSeriesRange $range,
        private FiscalSeriesYearWindow $years,
    ) {}

    /** @param array<string,mixed> $packet
     * @return array{type:FiscalDocumentType, series:string, year:int, first:int, last:int, uuid:string, software:array<string,mixed>}
     */
    public function validate(#[\SensitiveParameter] array $packet, string $workspace, string $nif, string $binding, string $challenge): array
    {
        $fields = ['request', 'response', 'taxpayer_public', 'software_public', 'username', 'password', 'proof', 'listing_signature'];
        if (count($packet) !== count($fields) || array_diff($fields, array_keys($packet))
            || ! array_all($packet, static fn (mixed $value): bool => is_string($value) && filled($value) && strlen($value) <= 8192)) {
            throw new DomainException('Pacote inválido.');
        }

        /** @var array<string,string> $packet */
        $expected = hash('sha256', implode(':', [
            'facturac.ao/agt/production/v1', $workspace, $nif, hash('sha256', $packet['request']), hash('sha256', $packet['response']),
            hash('sha256', $packet['taxpayer_public']), hash('sha256', $packet['software_public']),
        ]));
        if (! hash_equals($binding, $expected) || hash_equals($packet['taxpayer_public'], $packet['software_public'])) {
            throw new DomainException('O recibo ou as chaves não correspondem à autorização independente.');
        }
        $this->device->verify('facturac.ao/agt/activate/v1:'.$workspace.':'.$nif.':'.$binding.':'.$challenge,
            base64_decode($packet['proof'], true) ?: '', $packet['taxpayer_public']);

        return $this->receipt($packet, $nif, 'SEDE');
    }

    /** @param array<string,string> $packet
     * @return array{type:FiscalDocumentType, series:string, year:int, first:int, last:int, uuid:string, software:array<string,mixed>}
     */
    public function receipt(#[\SensitiveParameter] array $packet, string $nif, string $office, FiscalDocumentType $type = FiscalDocumentType::Invoice): array
    {
        return $this->archivedReceipt($packet, $nif, $office, $type, now());
    }

    /**
     * Recheck an archived grant against the window when the request was submitted.
     * This only verifies local evidence and cannot activate a series.
     *
     * @param  array<string,string>  $packet
     * @return array{type:FiscalDocumentType, series:string, year:int, first:int, last:int, uuid:string, software:array<string,mixed>}
     */
    public function archivedReceipt(#[\SensitiveParameter] array $packet, string $nif, string $office, FiscalDocumentType $type, CarbonInterface $submitted): array
    {
        $request = json_decode($packet['request'], true, 8, JSON_THROW_ON_ERROR);
        $year = $request['seriesYear'] ?? null;
        $detail = $request['softwareInfo']['softwareInfoDetail'] ?? [];
        $scope = ['documentType' => $type->value, 'establishmentNumber' => $office, 'seriesContingencyIndicator' => 'N',
            'seriesYear' => $year, 'taxRegistrationNumber' => $nif];
        if (! in_array($type, FiscalDocumentType::issuable(), true) || ! is_array($request) || $this->json->encode($request) !== $packet['request']
            || array_keys($request) !== ['documentType', 'establishmentNumber', 'jwsSignature', 'schemaVersion', 'seriesContingencyIndicator', 'seriesYear', 'softwareInfo', 'submissionTimeStamp', 'submissionUUID', 'taxRegistrationNumber']
            || $request['schemaVersion'] !== '2.0' || ! Str::isUuid($request['submissionUUID'])
            || array_intersect_key($request, $scope) !== $scope || ! in_array($year, $this->years->allowedYears($submitted), true)
            || ! is_array($detail) || count($request['softwareInfo']) !== 2
            || array_keys($detail) !== ['productId', 'productVersion', 'signatureVersion', 'softwareValidationNumber']
            || $detail['productId'] !== 'facturac.ao' || $detail['signatureVersion'] !== 1
            || ! is_string($detail['productVersion']) || blank($detail['productVersion'])
            || ! is_string($detail['softwareValidationNumber']) || blank($detail['softwareValidationNumber'])) {
            throw new DomainException('O pedido não corresponde à empresa, software ou série normal do estabelecimento.');
        }
        $this->device->verifyJws($scope, $request['jwsSignature'], $packet['taxpayer_public']);
        $this->device->verifyJws($detail, $request['softwareInfo']['jwsSoftwareSignature'], $packet['software_public']);

        $response = $this->response($packet['response']);
        $authorization = $response['seriesFEResult'] ?? null;
        $series = $authorization['seriesCode'] ?? null;
        if (! is_array($authorization) || ! SeriesOffices::matches($authorization, $office) || ! SeriesOffices::matches($response, $office)
            || ! in_array($authorization['seriesYear'] ?? $year, [$year, (string) $year], true)
            || ($authorization['taxRegistrationNumber'] ?? $nif) !== $nif || ($response['taxRegistrationNumber'] ?? $nif) !== $nif
            || ($authorization['documentType'] ?? $type->value) !== $type->value || ! is_string($series) || ! preg_match('/\A[A-Z0-9][A-Z0-9._-]{1,31}\z/', $series)) {
            throw new DomainException('Código de série inválido.');
        }
        $first = $this->number($authorization['firstDocumentNo'], $series, $type);
        $last = $this->number($authorization['lastDocumentNo'], $series, $type);
        $quantity = $authorization['authorizedQuantity'] ?? null;
        if ($first !== 1 || (! is_string($quantity) && ! is_int($quantity)) || (string) $quantity !== (string) ($last - $first + 1)) {
            throw new DomainException('Intervalo de numeração inválido.');
        }

        return ['type' => $type, 'series' => $series, 'year' => $year, 'first' => $first, 'last' => $last,
            'uuid' => $request['submissionUUID'], 'software' => $request['softwareInfo']];
    }

    /**
     * The producer attestation is valid only for the exact certified software fields verified above.
     *
     * @param  array{type:FiscalDocumentType, series:string, year:int, first:int, last:int, uuid:string, software:array<string,mixed>}  $receipt
     * @return array{request:string, response:string, result:string, date:string}
     */
    public function confirm(AgtConnection $connection, array $receipt, string $signature): array
    {
        if (AgtEnvironment::Production->baseUrl() !== self::BASE || AgtOperation::ListSeriesProbe->endpointPath() !== '/listarSeries'
            || $connection->environment !== AgtEnvironment::Production || AgtEnvironment::Production->isEnabled()) {
            throw new DomainException('Ambiente AGT incorrecto.');
        }
        $binding = $connection->device_signing;
        $scope = ['taxRegistrationNumber' => $binding['nif']];
        $body = $this->json->encode([
            ...$scope, 'schemaVersion' => '2.0', 'submissionTimeStamp' => now('UTC')->format('Y-m-d\TH:i:s\Z'),
            'establishmentNumber' => $connection->establishment_number, 'seriesYear' => $receipt['year'], 'softwareInfo' => $receipt['software'],
            'jwsSignature' => $this->device->complete($scope, $binding['taxpayer_public'], $signature),
        ]);
        $http = Http::withBasicAuth($connection->basic_auth_username, $connection->basic_auth_password)
            ->withoutRedirecting()->connectTimeout(6)->timeout(20)->acceptJson()->withBody($body, 'application/json')
            ->post(self::BASE.'/listarSeries');
        if (! $http->ok() || strlen($http->body()) > 262144) {
            throw new DomainException('A AGT não confirmou a série.');
        }
        $reply = $this->response($http->body());
        $list = $reply['seriesListResult'] ?? $reply;
        $rows = $list['seriesInfo'] ?? $list['seriresInfo'] ?? null;
        $count = $reply['seriesResultCount'] ?? $list['seriesResultCount'] ?? null;
        if (! is_array($rows) || ! array_is_list($rows) || ! in_array($count, [count($rows), (string) count($rows)], true)
            || isset($list['seriesInfo'], $list['seriresInfo']) || ! in_array($list['seriesResultCount'] ?? $count, [count($rows), (string) count($rows)], true)
            || ! array_all($rows, static fn (mixed $row): bool => is_array($row))) {
            throw new DomainException('Lista inválida.');
        }
        $rows = array_values(array_filter($rows, static fn (array $item): bool => ($item['seriesCode'] ?? null) === $receipt['series']));
        if (count($rows) !== 1) {
            throw new DomainException('A lista de séries não é inequívoca.');
        }
        $row = $rows[0];
        $this->checkErrors($row);
        $date = substr((string) ($row['seriesCreationDate'] ?? ''), 0, 10);
        if (($row['seriesCode'] ?? null) !== $receipt['series'] || ($row['documentType'] ?? null) !== $receipt['type']->value
            || ! in_array($row['seriesYear'] ?? null, [$receipt['year'], (string) $receipt['year']], true)
            || ($row['seriesStatus'] ?? null) !== 'A' || ! in_array($row['invoicingMethod'] ?? null, ['SOFTWARE', 'FESF'], true)
            || ! SeriesOffices::matches($row, (string) $connection->establishment_number)
            || ! SeriesOffices::matches($reply, (string) $connection->establishment_number) || ! SeriesOffices::matches($list, (string) $connection->establishment_number)
            || ($row['seriesContingencyIndicator'] ?? 'N') !== 'N'
            || ($row['taxRegistrationNumber'] ?? $binding['nif']) !== $binding['nif']
            || ($row['firstDocumentCreated'] ?? '') !== '' || ($row['lastDocumentCreated'] ?? '') !== ''
            || ! preg_match('/\A\d{4}-\d\d-\d\d\z/', $date) || date('Y-m-d', strtotime($date) ?: 0) !== $date) {
            throw new DomainException('A série não está aberta e sem uso na AGT.');
        }
        foreach (['firstDocumentNumber' => 'first', 'firstDocumentApproved' => 'first', 'lastDocumentApproved' => 'last'] as $name => $key) {
            if (isset($row[$name]) && $this->number($row[$name], $receipt['series'], $receipt['type']) !== $receipt[$key]) {
                throw new DomainException('A numeração difere da autorização.');
            }
        }

        return ['request' => hash('sha256', $body), 'response' => hash('sha256', $http->body()), 'result' => (string) $reply['resultCode'], 'date' => $date];
    }

    private function number(int|string $number, string $series, FiscalDocumentType $type): int
    {
        $sequence = $this->range->sequence((string) $number);
        if (! in_array((string) $number, [(string) $sequence, $type->value.' '.$series.'/'.$sequence], true)) {
            throw new DomainException('Número fora da série.');
        }

        return $sequence;
    }

    /** @return array<string,mixed> */
    private function response(string $raw): array
    {
        StrictCommandJson::object($raw, 8);
        $body = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        if (! in_array($body['resultCode'] ?? null, [0, 1, '0', '1'], true)) {
            throw new DomainException('Resposta AGT sem êxito.');
        }
        foreach ([$body, $body['seriesListResult'] ?? [], $body['seriesFEResult'] ?? []] as $entry) {
            $this->checkErrors($entry);
        }

        return $body;
    }

    /** @param array<string,mixed> $entry */
    private function checkErrors(array $entry): void
    {
        if (array_key_exists('errorCode', $entry)
            || (array_key_exists('errorList', $entry) && ! in_array($entry['errorList'], [[], ['']], true))
            || (array_key_exists('errorEntry', $entry) && $entry['errorEntry'] !== [])) {
            throw new DomainException('Erro na resposta AGT.');
        }
    }
}
