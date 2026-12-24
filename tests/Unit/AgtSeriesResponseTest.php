<?php

use App\AgtEnvironment;
use App\Fiscal\Agt\Contracts\AgtGateway;
use App\Fiscal\Agt\Contracts\JwsSigner;
use App\FiscalDocumentType;
use App\FiscalSeriesContingency;
use App\Models\AgtConnection;
use App\Models\LegalEntity;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    app()->instance(JwsSigner::class, new class implements JwsSigner
    {
        public function sign(array $payload, string $keyReference): string
        {
            return 'synthetic.signature';
        }

        public function fingerprint(string $keyReference): string
        {
            return hash('sha256', $keyReference);
        }
    });
    $this->connection = new AgtConnection([
        'environment' => AgtEnvironment::Homologation,
        'schema_version' => '2.0', 'basic_auth_username' => 'synthetic-user',
        'basic_auth_password' => 'synthetic-password', 'product_id' => 'facturac.ao',
        'product_version' => '1.1.0', 'software_validation_number' => 'synthetic-validation',
        'establishment_number' => 'SEDE', 'software_key_reference' => 'software/test',
        'taxpayer_key_reference' => 'taxpayer/test',
    ]);
    $this->entity = new LegalEntity(['tax_identification_number' => '5000000001']);
});

/** @return array<string, mixed> */
function agtListedSeriesSummary(): array
{
    return [
        'seriesCode' => 'FT0126S1N', 'seriesYear' => '2026', 'seriesStatus' => 'A',
        'documentType' => 'FT', 'seriesCreationDate' => '2026-12-24T10:43:15.232823',
        'firstDocumentCreated' => '', 'lastDocumentCreated' => '',
        'firstDocumentNumber' => '1', 'invoicingMethod' => 'SOFTWARE',
    ];
}

test('series listing accepts an omitted empty array only with an explicit successful zero count', function (array $payload) {
    Http::fake(['*' => Http::response($payload)]);

    $result = app(AgtGateway::class)->listSeries($this->connection, $this->entity);

    expect($result->successful)->toBeTrue()
        ->and($result->series)->toBe([])
        ->and($result->errorCodes)->toBe([])
        ->and($result->safeMessage)->toBe('0 séries fiscais recebidas da AGT.');
})->with([
    'observed sandbox response' => [['resultCode' => '1', 'seriesResultCount' => '0']],
    'integer zero' => [['resultCode' => 0, 'seriesResultCount' => 0]],
    'nested zero' => [['resultCode' => '1', 'seriesListResult' => ['seriesResultCount' => '0']]],
    'documented typo' => [['resultCode' => '1', 'seriesResultCount' => 0, 'seriresInfo' => []]],
]);

test('series listing retains abbreviated sandbox metadata without inventing issuance authority', function () {
    Http::fake(['*' => Http::response([
        'resultCode' => '1', 'seriesResultCount' => '1', 'seriesInfo' => [agtListedSeriesSummary()],
    ])]);

    $result = app(AgtGateway::class)->listSeries($this->connection, $this->entity);

    expect($result->successful)->toBeTrue()->and($result->series)->toHaveCount(1);
    $series = $result->series[0];
    expect($series->seriesCode)->toBe('FT0126S1N')
        ->and($series->documentType)->toBe(FiscalDocumentType::Invoice)
        ->and($series->creationDate)->toBe('2026-12-24')
        ->and($series->invoicingMethod)->toBe('SOFTWARE')
        ->and($series->firstDocumentApproved)->toBeNull()
        ->and($series->lastDocumentApproved)->toBeNull()
        ->and($series->contingency)->toBeNull()
        ->and($series->firstDocumentCreated)->toBeNull()
        ->and($series->lastDocumentCreated)->toBeNull();
});

test('series listing preserves the full documented authorization response', function () {
    Http::fake(['*' => Http::response([
        'resultCode' => '0', 'seriesResultCount' => 1, 'seriesInfo' => [array_replace(agtListedSeriesSummary(), [
            'firstDocumentApproved' => '1', 'lastDocumentApproved' => '500',
            'invoicingMethod' => 'FESF', 'seriesContingencyIndicator' => 'N',
        ])],
    ])]);

    $result = app(AgtGateway::class)->listSeries($this->connection, $this->entity);

    expect($result->successful)->toBeTrue()
        ->and($result->series[0]->firstDocumentApproved)->toBe('1')
        ->and($result->series[0]->lastDocumentApproved)->toBe('500')
        ->and($result->series[0]->contingency)->toBe(FiscalSeriesContingency::Normal)
        ->and($result->series[0]->invoicingMethod)->toBe('FESF');
});

test('series listing rejects malformed or contradictory responses instead of reporting an empty success', function (array $payload) {
    Http::fake(['*' => Http::response($payload)]);

    $result = app(AgtGateway::class)->listSeries($this->connection, $this->entity);

    expect($result->successful)->toBeFalse()
        ->and($result->series)->toBe([])
        ->and($result->errorCodes)->toBe(['AGT_SERIES_CONTRACT_INVALID']);
})->with([
    'missing positive list' => [['resultCode' => '1', 'seriesResultCount' => 1]],
    'missing count and list' => [['resultCode' => '1']],
    'explicit null list' => [['resultCode' => '1', 'seriesResultCount' => 0, 'seriesInfo' => null]],
    'string list' => [['resultCode' => '1', 'seriesResultCount' => 0, 'seriesInfo' => '']],
    'associative list' => [['resultCode' => '1', 'seriesResultCount' => 1, 'seriesInfo' => ['seriesCode' => 'FT0126S1N']]],
    'nonzero count with empty list' => [['resultCode' => '1', 'seriesResultCount' => 1, 'seriesInfo' => []]],
    'invalid declared count' => [['resultCode' => '1', 'seriesResultCount' => 'invalid', 'seriesInfo' => []]],
    'failure result' => [['resultCode' => '2', 'seriesResultCount' => 0]],
    'malformed row' => [['resultCode' => '1', 'seriesResultCount' => 1, 'seriesInfo' => [[]]]],
]);

test('series listing rejects invalid supplied authorization fields', function (array $overrides) {
    Http::fake(['*' => Http::response([
        'resultCode' => '1', 'seriesResultCount' => 1,
        'seriesInfo' => [array_replace(agtListedSeriesSummary(), $overrides)],
    ])]);

    $result = app(AgtGateway::class)->listSeries($this->connection, $this->entity);

    expect($result->successful)->toBeFalse()
        ->and($result->errorCodes)->toBe(['AGT_SERIES_CONTRACT_INVALID']);
})->with([
    'invalid contingency' => [['seriesContingencyIndicator' => 'invalid']],
    'malformed lower bound' => [['firstDocumentApproved' => ['1']]],
    'malformed upper bound' => [['lastDocumentApproved' => ['500']]],
    'unknown invoicing method' => [['invoicingMethod' => 'UNKNOWN']],
]);
