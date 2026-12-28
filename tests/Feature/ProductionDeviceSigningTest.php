<?php

use App\Actions\IssueFiscalDocument;
use App\Actions\SaveFiscalDocumentDraft;
use App\AgtEnvironment;
use App\Exceptions\FiscalFinalizationBlocked;
use App\Fiscal\Agt\Exceptions\SigningKeyUnavailable;
use App\Fiscal\Agt\Signing\DeviceSignature;
use App\Fiscal\Agt\Signing\OpenSslJwsSigner;
use App\Fiscal\Agt\Support\CanonicalJson;
use App\Fiscal\Documents\V2_0\FiscalDocumentPayloadBuilder;
use App\Fiscal\Pos\PosSeriesResolver;
use App\FiscalDocumentType;
use App\Models\AgtConnection;
use App\Models\AgtSubmission;
use App\Models\Establishment;
use App\Models\FiscalDocument;
use App\Models\FiscalSeries;
use App\Models\LegalEntity;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Fortify;
use Spatie\Activitylog\Models\Activity;

function deviceTestKey(string $kind): OpenSSLAsymmetricKey
{
    static $keys = [];

    return $keys[$kind] ??= openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
}

function deviceTestSign(string $input, string $kind = 'company'): string
{
    openssl_sign($input, $bytes, deviceTestKey($kind), OPENSSL_ALGO_SHA256);

    return base64_encode($bytes);
}

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-12-28 19:00:00', 'Africa/Luanda'));
    config(['app.debug' => false, 'inertia.ssr.enabled' => false, 'agt.environments.production.enabled' => false]);
    Http::preventStrayRequests();
    $this->manager = User::factory()->withWorkspace('Empresa')->create([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('device-test'), 'two_factor_confirmed_at' => now(),
    ]);
    $this->tenant = $this->manager->currentWorkspace;
    $this->company = LegalEntity::factory()->configured()->create(['workspace_id' => $this->tenant->id, 'tax_identification_number' => '5000000001']);
    $this->office = Establishment::factory()->headOffice()->create(['legal_entity_id' => $this->company->id, 'workspace_id' => $this->tenant->id]);
    $signer = app(OpenSslJwsSigner::class);
    $jws = static function (array $fields, string $kind) use ($signer): string {
        $input = $signer->signingInput($fields);

        return $input.'.'.$signer->base64Url(base64_decode(deviceTestSign($input, $kind)));
    };
    $scope = ['documentType' => 'FT', 'establishmentNumber' => 'SEDE', 'seriesContingencyIndicator' => 'N', 'seriesYear' => 2027, 'taxRegistrationNumber' => '5000000001'];
    $software = ['productId' => 'facturac.ao', 'productVersion' => '1.1.0', 'softwareValidationNumber' => 'FE/TEST', 'signatureVersion' => 1];
    $this->packet = [
        'username' => 'sample-producer', 'password' => 'sample-password', 'taxpayer_public' => openssl_pkey_get_details(deviceTestKey('company'))['key'],
        'software_public' => openssl_pkey_get_details(deviceTestKey('producer'))['key'],
        'request' => app(CanonicalJson::class)->encode([...$scope, 'schemaVersion' => '2.0', 'submissionUUID' => (string) Str::uuid(),
            'submissionTimeStamp' => '2026-12-28T15:00:00Z', 'jwsSignature' => $jws($scope, 'company'),
            'softwareInfo' => ['softwareInfoDetail' => $software, 'jwsSoftwareSignature' => $jws($software, 'producer')]]),
        'response' => json_encode(['resultCode' => 1, 'errorList' => [''], 'seriesFEResult' => ['seriesCode' => 'FT27TEST', 'firstDocumentNo' => '1', 'lastDocumentNo' => '999999999999', 'authorizedQuantity' => '999999999999']], JSON_THROW_ON_ERROR),
        'listing_signature' => deviceTestSign($signer->signingInput(['taxRegistrationNumber' => '5000000001'])),
    ];
    $this->row = ['seriesCode' => 'FT27TEST', 'seriesStatus' => 'A', 'seriesYear' => '2027', 'invoicingMethod' => 'SOFTWARE',
        'documentType' => 'FT', 'seriesCreationDate' => '2026-12-28T19:33:53.225301', 'firstDocumentNumber' => '1', 'firstDocumentCreated' => '', 'lastDocumentCreated' => ''];
    $this->listing = ['resultCode' => '1', 'seriesResultCount' => '1', 'seriesInfo' => [$this->row]];
    $this->endpoint = 'https://sifp.minfin.gov.ao/sigt/fe/v1/listarSeries';
    $this->prepare = function (string $mutation = ''): array {
        $packet = $this->packet;
        if ($mutation === 'bad scope') {
            $packet['request'] = str_replace('SEDE', 'LOJA', $packet['request']);
        } elseif ($mutation === 'invalid signature') {
            $packet['taxpayer_public'] = openssl_pkey_get_details(deviceTestKey('other'))['key'];
        } elseif ($mutation === 'producer') {
            $packet['software_public'] = openssl_pkey_get_details(deviceTestKey('other'))['key'];
        } elseif ($mutation === 'range') {
            $packet['response'] = str_replace('"firstDocumentNo":"1"', '"firstDocumentNo":"3"', $packet['response']);
        } elseif ($mutation === 'duplicate') {
            $packet['response'] = '{"resultCode":2,'.substr($packet['response'], 1);
        }
        $binding = hash('sha256', implode(':', ['facturac.ao/agt/production/v1', $this->tenant->public_id, '5000000001', hash('sha256', $packet['request']), hash('sha256', $packet['response']), hash('sha256', $packet['taxpayer_public']), hash('sha256', $packet['software_public'])]));
        $args = ['workspace' => $this->tenant->public_id, 'binding' => $binding];
        expect(Artisan::call('agt:device-signing', $args))->toBe(0);
        preg_match('/recipient=([0-9a-f]{64})/', Artisan::output(), $matches);
        $challenge = $matches[1];
        $packet['proof'] = deviceTestSign('facturac.ao/agt/activate/v1:'.$this->tenant->public_id.':5000000001:'.$binding.':'.$challenge, $mutation === 'invalid signature' ? 'other' : 'company');
        if ($mutation === 'tamper') {
            $packet['response'] .= ' ';
        } elseif ($mutation === 'proof') {
            $packet['proof'] = $packet['listing_signature'];
        } elseif ($mutation === 'listing') {
            $packet['listing_signature'] = $packet['proof'];
        } elseif ($mutation === 'private') {
            $packet['private_key'] = 'forbidden';
        }
        $cipher = sodium_crypto_box_seal(json_encode($packet, JSON_THROW_ON_ERROR), hex2bin($challenge));

        return [...$args, '--accept' => $challenge.'.'.base64_encode($cipher)];
    };
});

test('one approved production activation binds an unused series, protects secrets, and never enables issuing', function (): void {
    Queue::fake();
    Http::fake([$this->endpoint => Http::response($this->listing)]);
    $args = ($this->prepare)();
    expect(Artisan::call('agt:device-signing', $args))->toBe(0);
    $summary = json_decode(trim(Artisan::output()), true, flags: JSON_THROW_ON_ERROR);
    expect($summary)->toMatchArray(['series' => 'FT27TEST', 'next' => 1, 'last' => 999999999999, 'documents' => 0, 'submissions' => 0, 'issuance_enabled' => false]);
    $connection = AgtConnection::sole();
    $series = FiscalSeries::sole();
    expect($connection->environment)->toBe(AgtEnvironment::Production)
        ->and($connection->basic_auth_password)->toBe('sample-password')
        ->and($connection->getRawOriginal('basic_auth_password'))->not->toContain('sample-password')
        ->and($connection->getRawOriginal('device_signing'))->not->toContain('PUBLIC KEY')
        ->and($connection->toArray())->not->toHaveKeys(['device_signing', 'basic_auth_username', 'basic_auth_password'])
        ->and($connection->device_signing)->not->toHaveKeys(['password', 'private_key', 'listing_signature'])
        ->and($connection->checks()->count())->toBe(1)
        ->and($series->agt_connection_id)->toBe($connection->id)
        ->and($series->remainingNumbers())->toBe(999999999999)
        ->and($series->last_issued_number)->toBeNull()
        ->and(Activity::where('event', 'production-device-signing-activated')->count())->toBe(1)
        ->and(FiscalDocument::count())->toBe(0)->and(AgtSubmission::count())->toBe(0);
    expect(Artisan::call('agt:device-signing', $args))->toBe(1);
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $r): bool => $r->url() === $this->endpoint && $r->method() === 'POST'
        && $r['seriesYear'] === 2027 && $r['establishmentNumber'] === 'SEDE' && $r['taxRegistrationNumber'] === '5000000001' && ! isset($r['documents']));
    Queue::assertNothingPushed();
    $this->actingAs($this->manager)->get(route('agt.connection.show'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('productionSigning.series', 'FT27TEST')->where('productionSigning.next', 1)
            ->has('productionSigning', 5)->where('guardrails.production_enabled', false));
    $this->travelTo(Carbon::parse('2027-01-01 09:00:00', 'Africa/Luanda'));
    config(['agt.environments.production.enabled' => true]);
    expect(app(PosSeriesResolver::class)->exists($this->company, $this->office, FiscalDocumentType::Invoice))->toBeFalse();
    $draft = app(SaveFiscalDocumentDraft::class)->execute($this->company, $this->manager, [
        'document_type' => 'FT', 'document_date' => '2027-01-01', 'due_date' => '2027-01-03', 'currency_code' => 'AOA',
        'establishment_public_id' => $this->office->public_id, 'customer_public_id' => null,
        'customer' => ['name' => 'Cliente', 'tax_identification_number' => '5411111111', 'country_code' => 'AO', 'address_line' => 'Luanda'],
        'notes' => 'Teste', 'lines' => [['operation_type' => 'TB', 'product_code' => 'SRV', 'product_description' => 'Serviço', 'quantity' => '1',
            'unit_of_measure' => 'un', 'unit_price' => '100.00', 'discount_percentage' => '0', 'tax_type' => 'IVA', 'tax_code' => 'NOR', 'tax_percentage' => '14', 'tax_exemption_code' => null]],
    ]);
    expect(fn () => app(IssueFiscalDocument::class)->execute($draft, $this->manager, $series->public_id, $draft->revision))
        ->toThrow(FiscalFinalizationBlocked::class, 'A ligação está reservada à assinatura no dispositivo.');
    expect($series->fresh()->next_number)->toBe(1)->and($draft->fresh()->document_no)->toBeNull()->and(AgtSubmission::count())->toBe(0);
    $example = FiscalDocument::factory()->issued()->make(['legal_entity_id' => $this->company->id, 'workspace_id' => $this->tenant->id,
        'document_type' => 'FT', 'document_date' => '2027-01-01', 'document_no' => 'FT FT27TEST/1', 'issue_sequence' => 1, 'environment' => 'production', 'agt_connection_id' => $connection->id,
        'fiscal_series_id' => $series->id, 'establishment_id' => $this->office->id, 'payload_schema_version' => '2.0', 'currency_code' => 'AOA', 'exchange_rate_micro' => 1000000]);
    $payload = app(FiscalDocumentPayloadBuilder::class)->signableObject($example);
    $input = app(OpenSslJwsSigner::class)->signingInput($payload);
    $signature = deviceTestSign($input);
    $device = app(DeviceSignature::class);
    expect($device->document($connection, $example, $signature))->toStartWith($input.'.');
    $example->gross_total_minor += 1;
    expect(fn () => $device->document($connection, $example, $signature))->toThrow(SigningKeyUnavailable::class);
    Http::assertSentCount(1);
    Queue::assertNothingPushed();
});

test('activation refuses malformed or cross-bound evidence before calling AGT', function (string $mutation): void {
    $args = ($this->prepare)($mutation);
    match ($mutation) {
        'endpoint' => config(['agt.environments.production.base_url' => 'https://example.test/']),
        'enabled' => config(['agt.environments.production.enabled' => true]),
        'expired' => $this->travel(16)->minutes(),
        'manager' => $this->manager->forceFill(['two_factor_confirmed_at' => null])->save(),
        'nif' => $this->company->update(['tax_identification_number' => '5000000019']),
        'workspace' => $args['workspace'] = strtolower((string) Str::ulid()),
        default => null,
    };
    expect(Artisan::call('agt:device-signing', $args))->toBe(1)
        ->and(AgtConnection::count())->toBe(0)->and(FiscalSeries::count())->toBe(0);
    Http::assertNothingSent();
})->with(['bad scope', 'proof', 'tamper', 'invalid signature', 'producer', 'range', 'duplicate', 'listing', 'private', 'endpoint', 'enabled', 'expired', 'manager', 'nif', 'workspace']);

test('an ambiguous or used live listing never activates the connection and consumes the challenge', function (string $fault): void {
    $data = $this->listing;
    match ($fault) {
        'year' => $data['seriesInfo'][0]['seriesYear'] = '2026',
        'code' => $data['seriesInfo'][0]['seriesCode'] = 'FTANOTHER',
        'used' => $data['seriesInfo'][0]['lastDocumentCreated'] = '1',
        'closed' => $data['seriesInfo'][0]['seriesStatus'] = 'F',
        'quantity' => $data['seriesResultCount'] = '2',
        'error' => $data['errorList'] = ['E99'],
        'type' => $data['seriesInfo'][0]['documentType'] = 'FR',
        'range' => $data['seriesInfo'][0]['lastDocumentApproved'] = '5',
        'regime' => $data['seriesInfo'][0]['seriesContingencyIndicator'] = 'C',
        default => null,
    };
    Http::fake([$this->endpoint => Http::response($data, $fault === 'redirect' ? 302 : 200)]);
    $args = ($this->prepare)();
    expect(Artisan::call('agt:device-signing', $args))->toBe(1)
        ->and(Artisan::call('agt:device-signing', $args))->toBe(1)
        ->and(AgtConnection::count())->toBe(0)->and(FiscalSeries::count())->toBe(0);
    Http::assertSentCount(1);
})->with(['year', 'code', 'used', 'closed', 'quantity', 'error', 'type', 'range', 'regime', 'redirect']);
