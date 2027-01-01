<?php

use App\Actions\IssueFiscalDocument;
use App\Actions\ManageWorkspaceAdministrators;
use App\Actions\SaveFiscalDocumentDraft;
use App\Actions\SignInMobileDevice;
use App\Actions\UpdateEstablishmentRepresentatives;
use App\AgtEnvironment;
use App\AgtSubmissionStatus;
use App\CompanyNifStatus;
use App\Exceptions\FiscalFinalizationBlocked;
use App\Fiscal\Agt\Contracts\AgtGateway;
use App\Fiscal\Agt\DeviceProducer;
use App\Fiscal\Agt\Exceptions\SigningKeyUnavailable;
use App\Fiscal\Agt\Signing\DeviceSignature;
use App\Fiscal\Agt\Signing\OpenSslJwsSigner;
use App\Fiscal\Agt\Support\CanonicalJson;
use App\Fiscal\Documents\FiscalDocumentPresenter;
use App\Fiscal\Documents\FiscalDocumentPrints;
use App\Fiscal\Documents\PrintRecordMismatch;
use App\Fiscal\Documents\V2_0\FiscalDocumentPayloadBuilder;
use App\Fiscal\Pos\PosSeriesResolver;
use App\FiscalDocumentType;
use App\FiscalSeriesStatus;
use App\Jobs\PollAgtSubmissionStatus;
use App\Jobs\SubmitAgtDocument;
use App\Models\AgtConnection;
use App\Models\AgtSubmission;
use App\Models\Customer;
use App\Models\Establishment;
use App\Models\FiscalDocument;
use App\Models\FiscalSeries;
use App\Models\LegalEntity;
use App\Models\MobileInvoice;
use App\Models\PosRegister;
use App\Models\PosSale;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\WorkspaceInvitation;
use App\Models\WorkspaceSubscription;
use App\WorkspaceRole;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Passkeys;
use Spatie\Activitylog\Models\Activity;

require_once __DIR__.'/../PosFixtures.php';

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
    config(['agt.pause_device_issuance' => false]);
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
            ->has('productionSigning', 7)->where('productionSigning.type', 'FT')->where('companySeries.0.status', 'future')
            ->where('companySeries.0.establishment', $this->office->public_id)->missing('guardrails')->where('deviceApproval.live', false));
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

test('the production rehearsal builds an in-memory FT and verifies only a simulation proof without writes', function (string $regime, int $gross): void {
    $this->company->update(['tax_regime' => $regime]);
    Queue::fake();
    Http::fake([$this->endpoint => Http::response($this->listing)]);
    $args = ($this->prepare)();
    expect(Artisan::call('agt:device-signing', $args))->toBe(0);
    $options = ['workspace' => $this->tenant->public_id, 'series' => 'FT27TEST'];
    $writes = [];
    DB::listen(function ($event) use (&$writes): void {
        if (preg_match('/^\s*(insert|delete|update|replace|alter)\b/i', $event->sql)) {
            $writes[] = $event->sql;
        }
    });
    expect(Artisan::call('agt:rehearse-ft', $options))->toBe(0);
    $out = Artisan::output();
    preg_match('/input=(facturac\.ao\/agt\/simulation\/v1:([a-f0-9]{64}):[a-f0-9]{64})/', $out, $matches);
    expect($out)->toContain('"gross_minor":'.$gross)->not->toContain('jwsDocumentSignature');
    expect(Artisan::call('agt:rehearse-ft', [...$options, '--nonce' => $matches[2], '--proof' => deviceTestSign($matches[1])]))->toBe(0);
    expect(json_decode(trim(Artisan::output()), true, flags: JSON_THROW_ON_ERROR))->toMatchArray(['simulation' => 'verified', 'next' => 1, 'issued' => null, 'documents' => 0, 'submissions' => 0, 'invoice_signed' => false]);
    expect($writes)->toBe([]);
    Http::assertSentCount(1);
    Queue::assertNothingPushed();
})->with([['general', 11400], ['simplified', 10000], ['exclusion', 10000]]);

function enableTestFt(): FiscalSeries
{
    $t = test();
    $args = ($t->prepare)();
    expect(Artisan::call('agt:device-signing', $args))->toBe(0);
    unset($args['--accept']);
    expect(Artisan::call('agt:device-rollout', [...$args, '--enable' => true]))->toBe(0);
    expect(json_decode(trim(Artisan::output()), true))->toMatchArray(['device_ft' => true, 'producer_ready' => true, 'general_issuance' => false]);
    $t->actingAs($t->manager)->withSession(['auth.password_confirmed_at' => time()]);
    $t->withCredentials()->withCookie(config('session.cookie'), session()->getId());

    return FiscalSeries::sole();
}

/** @param array<string,mixed> $context
 * @return array<string,mixed>
 */
function deviceIntent(string $purpose, array $context, string $key = 'company'): array
{
    $review = test()->postJson(route('agt.device.challenge', $purpose), $context)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json();
    expect($review['purpose'])->toBe($purpose);
    $approval = [...$context, 'nonce' => $review['nonce'], 'confirmed' => true, 'proof' => deviceTestSign($review['proof_input'], $key)];
    if ($purpose !== 'simulation') {
        $approval['signature'] = deviceTestSign($review['signing_input'], $key);
    } else {
        expect($review['signing_input'])->toBeNull();
    }
    if ($purpose === 'series') {
        $approval['listing_signature'] = deviceTestSign($review['listing_input'], $key);
    }

    return $approval;
}

function deviceDraft(string $date = '2027-01-01', ?Establishment $site = null): FiscalDocument
{
    $t = test();

    return app(SaveFiscalDocumentDraft::class)->execute($t->company, $t->manager, [
        'document_type' => 'FT', 'document_date' => $date, 'due_date' => '2027-01-03', 'currency_code' => 'AOA',
        'establishment_public_id' => ($site ?? $t->office)->public_id, 'customer_public_id' => null,
        'customer' => ['name' => 'Cliente', 'tax_identification_number' => '5411111111', 'country_code' => 'AO', 'address_line' => 'Luanda'],
        'notes' => 'Teste', 'lines' => [['operation_type' => 'TB', 'product_code' => 'SRV', 'product_description' => 'Serviço', 'quantity' => '1',
            'unit_of_measure' => 'un', 'unit_price' => '100.00', 'discount_percentage' => '0', 'tax_type' => 'IVA', 'tax_code' => 'NOR', 'tax_percentage' => '14', 'tax_exemption_code' => null]],
    ]);
}

test('one company can authorise the same year and type at two sites and cannot mix their numbers or approvals', function (bool $legacy): void {
    Queue::fake();
    $branchNumber = '007';
    $row = [...$this->row, 'seriesCode' => 'FT27LOJA', 'establishmentNumber' => $branchNumber];
    Http::fake([
        $this->endpoint => Http::sequence()->push($this->listing)->push(['resultCode' => 1, 'seriesResultCount' => 0])
            ->push([...$this->listing, 'seriesInfo' => [$row]]),
        '*/solicitarSerie' => Http::response(['resultCode' => 1, 'seriesFEResult' => [
            'seriesCode' => 'FT27LOJA', 'establishmentNumber' => $branchNumber, 'firstDocumentNo' => 1, 'lastDocumentNo' => 100, 'authorizedQuantity' => 100,
        ]]),
        '*/registarFactura' => Http::response(['requestID' => '123456789012345', 'errorList' => []]),
    ]);
    $hq = enableTestFt();
    $connection = $hq->agtConnection;
    if ($legacy) {
        $old = $connection->device_signing;
        unset($old['office'], $old['establishment']);
        $connection->device_signing = $old;
        $connection->save();
    }
    $original = $connection->deviceAuthorization(2027);
    $shop = Establishment::factory()->create(['workspace_id' => $this->tenant->id, 'legal_entity_id' => $this->company->id,
        'code' => 'LOJA2', 'name' => 'Loja do Sul', 'agt_number' => $branchNumber]);
    $second = Establishment::factory()->create(['workspace_id' => $this->tenant->id, 'legal_entity_id' => $this->company->id,
        'name' => 'Loja central', 'code' => 'LOJA1', 'agt_number' => '008']);
    $scope = ['company' => $this->company->public_id, 'establishment' => $shop->public_id, 'year' => 2027, 'document_type' => 'FT'];
    $url = route('agt.connection.show', ['estabelecimento' => $shop->public_id]);
    $this->get($url)->assertOk()->assertInertia(fn (Assert $p) => $p->where('deviceApproval.establishment', $shop->public_id)
        ->where('deviceApproval.offices.1.number', $branchNumber)->where('deviceApproval.years', [2026, 2027])->where('productionSigning', null));
    $challenge = route('agt.device.challenge', 'series');
    $approve = route('agt.device.approve', 'series');
    $this->postJson($challenge, $scope)->assertOk()->assertJson(['office' => '007', 'establishment' => $shop->public_id, 'office_name' => 'Loja do Sul']);
    $this->postJson($approve, [...deviceIntent('series', $scope), 'establishment' => $second->public_id])->assertUnprocessable();
    Http::assertSentCount(1);
    $intent = deviceIntent('series', $scope);
    $this->postJson($approve, $intent)->assertOk()->assertJson(['series' => 'FT27LOJA', 'establishment' => $shop->public_id, 'live' => false]);
    $this->postJson($approve, $intent)->assertUnprocessable();
    $this->postJson($challenge, $scope)->assertUnprocessable();
    Http::assertSentCount(4);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/solicitarSerie') && $request['establishmentNumber'] === '007');
    expect(Http::recorded(fn ($request) => str_ends_with($request->url(), '/listarSeries') && $request['establishmentNumber'] === '007'))->toHaveCount(2);
    $series = $shop->fiscalSeries()->sole();
    $wrongAgency = (clone $shop)->fill(['agt_number' => '008']);
    $this->office->update(['agt_number' => '0012']);
    $this->office->update(['agt_number' => '012']);
    $this->get(route('establishments.index'))->assertInertia(fn (Assert $p) => $p
        ->where('establishments.0.agt_number', '012')->where('establishments.0.agency_authorised', false)
        ->where('establishments.2.public_id', $shop->public_id)->where('establishments.2.agency_authorised', true)
        ->where('establishments.2.series_count', 1)
        ->where('establishments.2.series.0.code', 'FT27LOJA')->where('establishments.2.series.0.status', 'future')
        ->where('establishments.0.series.0.code', 'FT27TEST')->has('establishments.1.series', 0));
    expect(fn () => $shop->fresh()->update(['agt_number' => '009']))->toThrow(ValidationException::class);
    expect($shop->fresh()->agt_number)->toBe('007');
    expect($connection->fresh()->deviceAuthorization(2027, FiscalDocumentType::Invoice, $shop)['series'])->toBe('FT27LOJA')
        ->and($connection->fresh()->deviceAuthorization(2027, FiscalDocumentType::Invoice, $wrongAgency))->toBeNull()
        ->and($connection->fresh()->deviceAuthorization(2027, FiscalDocumentType::Invoice, $this->office))->toBe($original)
        ->and($connection->fresh()->deviceAuthorization(2027, FiscalDocumentType::Invoice, $second))->toBeNull();
    $this->get($url)->assertInertia(fn (Assert $p) => $p->where('deviceApproval.years', [2026])
        ->where('productionSigning.establishment', '007')->where('productionSigning.series', 'FT27LOJA')->where('deviceApproval.live', false)
        ->has('companySeries', 2)->where('companySeries.0.establishment', $this->office->public_id)->where('companySeries.1.establishment', $shop->public_id));
    $this->get(route('invoices.create'))->assertInertia(fn (Assert $p) => $p->has('eligibleSeries', 0));
    $simulation = deviceIntent('simulation', ['company' => $this->company->public_id, 'series' => $series->public_id]);
    $this->postJson(route('agt.device.approve', 'simulation'), $simulation)->assertOk()->assertJson(['issued' => false, 'next' => 1]);
    expect(FiscalDocument::count())->toBe(0)->and(AgtSubmission::count())->toBe(0);
    $draft = deviceDraft(site: $shop);
    $base = ['company' => $this->company->public_id, 'series' => $series->public_id, 'draft' => $draft->public_id, 'revision' => $draft->revision];
    $issue = route('agt.device.challenge', 'issue');
    $this->postJson($issue, $base)->assertUnprocessable();
    $this->travelTo(Carbon::parse('2027-01-01 00:01:00', 'Africa/Luanda'));
    $this->flushSession();
    $this->actingAs($this->manager)->withSession(['auth.password_confirmed_at' => time()]);
    $this->withCookie(config('session.cookie'), session()->getId());
    $this->get(route('invoices.create', ['estabelecimento' => $shop->public_id]))->assertInertia(fn (Assert $p) => $p
        ->has('eligibleSeries', 2)->where('document.establishment_public_id', $shop->public_id));
    $this->postJson($issue, [...$base, 'series' => $hq->public_id])->assertUnprocessable();
    $outdated = deviceIntent('issue', $base);
    $shop->update(['is_active' => false]);
    $this->postJson(route('agt.device.approve', 'issue'), $outdated)->assertUnprocessable();
    expect($series->fresh()->next_number)->toBe(1)->and($draft->fresh()->document_no)->toBeNull()->and(AgtSubmission::count())->toBe(0);
    $shop->update(['is_active' => true]);
    $this->postJson($issue, $base)->assertOk()->assertJson(['office' => '007', 'office_name' => 'Loja do Sul', 'number' => 'FT FT27LOJA/1']);
    $this->postJson(route('agt.device.approve', 'issue'), deviceIntent('issue', $base))->assertOk()->assertJson(['issued' => true]);
    expect($draft->fresh()->document_no)->toBe('FT FT27LOJA/1')->and($series->fresh()->next_number)->toBe(2)->and($hq->fresh()->next_number)->toBe(1);
    $submission = AgtSubmission::sole();
    $submission->update(['next_attempt_at' => null]);
    (new SubmitAgtDocument($submission->id))->handle(app(AgtGateway::class));
    expect($submission->fresh()->status)->toBe(AgtSubmissionStatus::Received);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/registarFactura') && $request['documents'][0]['documentNo'] === 'FT FT27LOJA/1');
    $hq->update(['status' => FiscalSeriesStatus::Closed]);
    $this->get(route('agt.connection.show'))->assertInertia(fn (Assert $p) => $p->where('productionSigning.series', 'FT27LOJA')
        ->where('deviceApproval.live', true)->where('setupProgress.ready_establishment', $shop->public_id));
    $this->get(route('company-setup.show', $this->tenant))->assertRedirect(route('invoices.create', ['estabelecimento' => $shop->public_id]));
    $shop->update(['is_active' => false]);
    $this->get($url)->assertNotFound();
    $this->get(route('invoices.create', ['estabelecimento' => $shop->public_id]))->assertNotFound();
    $this->get(route('agt.connection.show'))->assertInertia(fn (Assert $p) => $p->where('deviceApproval.live', false)->where('setupProgress.production_ready', false));
})->with(['legacy authorisation' => [true], 'new authorisation' => [false]]);

test('series require a registered active site and a response for that exact site', function (string $mode): void {
    $badRow = [...$this->row, 'seriesCode' => 'FT27LOJA', 'establishmentNumber' => '8'];
    Http::fake([
        $this->endpoint => Http::sequence()->push($this->listing)
            ->push(['resultCode' => 1, 'seriesResultCount' => 0])
            ->push([...$this->listing, 'seriesInfo' => [$badRow]]),
        '*/solicitarSerie' => Http::response(['resultCode' => 1, 'seriesFEResult' => [
            'seriesCode' => 'FT27LOJA', 'establishmentNumber' => $mode === 'receipt' ? '8' : 7,
            'firstDocumentNo' => 1, 'lastDocumentNo' => 100, 'authorizedQuantity' => 100,
        ]]),
    ]);
    $hq = enableTestFt();
    $shop = Establishment::factory()->create(['workspace_id' => $this->tenant->id, 'legal_entity_id' => $this->company->id,
        'agt_number' => $mode === 'missing' ? null : '7', 'is_active' => $mode !== 'inactive']);
    $context = ['company' => $this->company->public_id, 'year' => 2027];
    $challenge = route('agt.device.challenge', 'series');
    $this->postJson($challenge, $context)->assertUnprocessable();
    $this->postJson($challenge, [...$context, 'establishment' => $this->office->public_id, 'year' => 2026])->assertUnprocessable();
    $scope = [...$context, 'establishment' => $mode === 'foreign' ? Establishment::factory()->create()->public_id : $shop->public_id];
    $this->postJson($challenge, [...$scope, 'establishmentNumber' => 'SEDE'])->assertUnprocessable();
    if (in_array($mode, ['receipt', 'confirmation', 'changed'], true)) {
        $intent = deviceIntent('series', $scope);
        if ($mode === 'changed') {
            $shop->update(['agt_number' => '9']);
        }
        $this->postJson(route('agt.device.approve', 'series'), $intent)->assertUnprocessable();
        if ($mode !== 'changed') {
            expect($shop->hasPendingSeriesRequest())->toBeTrue();
            expect(fn () => $shop->update(['agt_number' => '9']))->toThrow(ValidationException::class);
        }
    } else {
        $this->postJson($challenge, $scope)->assertUnprocessable();
    }
    expect(FiscalSeries::sole()->is($hq))->toBeTrue()->and($hq->fresh()->next_number)->toBe(1);
    Http::assertSentCount(match ($mode) {
        'receipt' => 3,
        'confirmation' => 4,
        default => 1,
    });
})->with(['inactive', 'foreign', 'missing', 'changed', 'receipt', 'confirmation']);

test('the FT workflow rehearses safely before January then issues, submits and checks status with scoped device approvals against a fake AGT', function (bool $reconciliation): void {
    Queue::fake();
    Http::fake([$this->endpoint => Http::response($this->listing),
        '*/registarFactura' => Http::response(['requestID' => '123456789012345', 'errorList' => $reconciliation ? [['errorCode' => 'E99', 'errorDescription' => 'Pedido anterior']] : []]),
        '*/obterEstado' => Http::response(['resultCode' => '0', 'requestErrorList' => [], 'documentStatusList' => [[
            'documentNo' => 'FT FT27TEST/1', 'documentStatus' => 'V', 'errorList' => [''],
        ]]])]);
    $series = enableTestFt();
    $context = ['company' => $this->company->public_id, 'series' => $series->public_id];
    $this->get(route('onboarding'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('taxpayerKeyState', 'connected'));
    $this->get(route('agt.taxpayer-keys.show'))->assertForbidden();
    $sample = deviceIntent('simulation', $context);
    $this->postJson(route('agt.device.approve', 'simulation'), $sample)->assertOk()->assertJson(['simulation' => true, 'issued' => false, 'next' => 1]);
    expect(FiscalDocument::count())->toBe(0)->and(AgtSubmission::count())->toBe(0);
    $draft = deviceDraft();
    $context += ['draft' => $draft->public_id, 'revision' => $draft->revision];
    $this->postJson(route('agt.device.challenge', 'issue'), $context)->assertUnprocessable();
    $this->travelTo(Carbon::parse('2027-01-01 09:00:00', 'Africa/Luanda'));
    $this->flushSession();
    $this->actingAs($this->manager)->withSession(['auth.password_confirmed_at' => time()]);
    $this->withCookie(config('session.cookie'), session()->getId());
    $this->get(route('invoices.edit', $draft))->assertOk()->assertInertia(fn (Assert $page) => $page->where('eligibleSeries.0.device', true));
    $approval = deviceIntent('issue', $context);
    $approve = route('agt.device.approve', 'issue');
    $this->postJson($approve, [...$approval, 'proof' => $sample['proof'], 'nonce' => $sample['nonce']])->assertUnprocessable();
    $this->postJson($approve, [...$approval, 'private_key' => 'never-echo'])->assertUnprocessable()->assertDontSee('never-echo');
    expect($draft->fresh()->document_no)->toBeNull()->and($series->fresh()->next_number)->toBe(1);
    $this->postJson($approve, $approval)->assertOk()->assertJson(['issued' => true]);
    $submission = AgtSubmission::sole();
    expect($series->fresh()->next_number)->toBe(2)->and($draft->fresh()->document_no)->toBe('FT FT27TEST/1');
    $this->postJson($approve, $approval)->assertForbidden();
    // SQLite's wall clock is independent of the simulated January date.
    $submission->update(['next_attempt_at' => null]);
    $gateway = app(AgtGateway::class);
    (new SubmitAgtDocument($submission->id))->handle($gateway);
    expect($submission->fresh()->status)->toBe(AgtSubmissionStatus::Received)
        ->and($submission->fresh()->last_error_codes)->toBe($reconciliation ? ['E99'] : [])
        ->and($submission->fresh()->next_attempt_at)->toBeNull();
    (new PollAgtSubmissionStatus($submission->id))->handle($gateway);
    Http::assertSentCount(2);
    $status = deviceIntent('status', ['company' => $this->company->public_id, 'submission' => $submission->public_id]);
    $this->postJson(route('agt.device.approve', 'status'), $status)->assertOk()->assertJson(['status' => 'valid']);
    Http::assertSentCount(3);
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/registarFactura') && $r->body() === $submission->request_body
        && $r['documents'][0]['documentNo'] === 'FT FT27TEST/1'
        && str_ends_with($r['documents'][0]['jwsDocumentSignature'], rtrim(strtr($approval['signature'], '+/', '-_'), '=')));
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/obterEstado') && $r['requestID'] === '123456789012345'
        && str_ends_with($r['jwsSignature'], rtrim(strtr($status['signature'], '+/', '-_'), '=')));
    expect(AgtSubmission::count())->toBe(1);
})->with(['first submission' => false, 'existing request' => true]);

test('another company proves its own key and explicitly obtains exactly one chosen series without a staff console', function (string $outcome): void {
    Queue::fake();
    $type = $outcome === 'nonFT' ? 'FR' : 'FT';
    $taxpayer = $outcome === 'entrepreneur' ? '000000001LA123' : '5000000019';
    $sequence = Http::sequence()->push($this->listing)->push(['resultCode' => '1', 'seriesResultCount' => 0, 'errorList' => ['']])
        ->push(['resultCode' => 1, 'seriesResultCount' => '0']);
    if ($outcome === 'recheck') {
        $sequence->pushStatus(503);
    }
    $sequence->push(['resultCode' => '1', 'seriesResultCount' => 1,
        'seriesInfo' => [[...$this->row, 'documentType' => $type, 'seriesCode' => $type.'27NEW', 'taxRegistrationNumber' => $taxpayer]]]);
    Http::fake([$this->endpoint => $sequence, '*/solicitarSerie' => $outcome === 'uncertain' ? Http::response(null, 503) : Http::response(['resultCode' => '1', 'seriesFEResult' => ['seriesCode' => $type.'27NEW',
        'authorizedQuantity' => 500, 'firstDocumentNo' => '1', 'lastDocumentNo' => '500']])]);
    $original = enableTestFt();
    $manager = User::factory()->withWorkspace('Segunda empresa')->create([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('second-2fa'), 'two_factor_confirmed_at' => now(),
    ]);
    $company = LegalEntity::factory()->configured()->create(['workspace_id' => $manager->current_workspace_id, 'tax_identification_number' => $taxpayer]);
    $head = Establishment::factory()->headOffice()->create(['legal_entity_id' => $company->id, 'workspace_id' => $manager->current_workspace_id]);
    $shop = $outcome === 'branch' ? Establishment::factory()->create(['legal_entity_id' => $company->id,
        'workspace_id' => $manager->current_workspace_id, 'code' => 'LOJA2', 'agt_number' => '007', 'is_head_office' => false]) : null;
    $this->actingAs($manager)->withSession(['auth.password_confirmed_at' => time()]);
    $this->withCookie(config('session.cookie'), session()->getId());
    if ($shop) {
        $this->get(route('agt.connection.show', ['estabelecimento' => $shop->public_id]))
            ->assertInertia(fn (Assert $p) => $p->where('requestedOffice', $shop->public_id)->where('deviceApproval', null));
        $this->get(route('agt.connection.show', ['estabelecimento' => $original->establishment->public_id]))->assertNotFound();
        $this->get(route('agt.taxpayer-keys.show', ['estabelecimento' => $shop->public_id]))
            ->assertInertia(fn (Assert $p) => $p->where('initialOffice', $shop->public_id)
                ->where('seriesOffices.0.number', null)->where('seriesOffices.1.number', '007'));
    }
    $this->get(route('agt.taxpayer-keys.show'))->assertOk()->assertInertia(fn (Assert $p) => $p->where('canCheckAgt', true)->where('seriesYears', [2026, 2027])
        ->where('deviceStorage.account', $manager->id)->where('deviceStorage.company', $company->public_id)
        ->where('deviceStorage.credentials', [])->missing('deviceStorage.private_key'));
    $context = ['company' => $company->public_id, 'nif' => $taxpayer, 'previous' => null, 'check_agt' => true, 'confirmed' => true];
    $begin = $this->postJson(route('agt.taxpayer-keys.challenge'), $context)->assertOk()->json();
    $pem = openssl_pkey_get_details(deviceTestKey('second'))['key'];
    $pub = preg_replace('/-----[^\n]+-----|\s/', '', $pem);
    $this->postJson(route('agt.taxpayer-keys.store'), [...$context, 'nonce' => $begin['nonce'], 'public_key' => $pub,
        'proof' => deviceTestSign('facturac.ao/agt/taxpayer-key/v1:'.$company->public_id.':'.$taxpayer.':'.$begin['nonce'], 'second'),
        'agt_signature' => deviceTestSign($begin['signing_input'], 'second')])->assertOk();
    expect($company->fresh()->agt_taxpayer_public_key)->toBe($pem)->and($company->fresh()->agt_key_confirmed_at)->not->toBeNull();
    $scope = ['company' => $company->public_id, 'year' => 2027, 'document_type' => $type];
    if ($shop) {
        $scope['establishment'] = $shop->public_id;
    }
    $this->postJson(route('agt.device.challenge', 'simulation'), ['company' => $company->public_id, 'series' => $original->public_id])->assertNotFound();
    if ($outcome === 'restricted') {
        $signer = posMember(['legalEntity' => $company], WorkspaceRole::Administrator);
        app(UpdateEstablishmentRepresentatives::class)->execute($manager->currentWorkspace, $manager, $head, true,
            [$signer->workspaceMemberships()->sole()->teamReference()], 0);
        $this->get(route('agt.taxpayer-keys.show'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('seriesOffices.0.representative_required', true));
        $this->postJson(route('agt.device.challenge', 'series'), $scope)->assertForbidden();
        $this->postJson(route('agt.device.challenge', 'series'), [...$scope, 'establishment' => $head->public_id])->assertForbidden();
        $this->actingAs($signer);
    }
    if ($outcome === 'success') {
        [$credential] = invoicePasskey($manager);
        $this->postJson(route('agt.device.challenge', 'series'), [...$scope, 'passkey_id' => $credential->credential_id])
            ->assertJsonValidationErrors('passkey_id');
    }
    $intent = deviceIntent('series', $scope, 'second');
    Http::assertSentCount(2);
    if (! in_array($outcome, ['success', 'entrepreneur', 'nonFT', 'branch', 'restricted'], true)) {
        $this->postJson(route('agt.device.approve', 'series'), $intent)->assertUnprocessable();
        expect($company->fiscalSeries()->count())->toBe(0);
        if ($outcome === 'uncertain') {
            $this->postJson(route('agt.device.challenge', 'series'), $scope)->assertUnprocessable()->assertJsonValidationErrors('approval');
            Http::assertSentCount(4);

            return;
        }
        $intent = deviceIntent('series', $scope, 'second');
    }
    $this->postJson(route('agt.device.approve', 'series'), $intent)->assertOk()->assertJson(['series' => $type.'27NEW', 'next' => 1]);
    if ($shop) {
        $connection = $company->agtConnections()->sole();
        expect($company->fiscalSeries()->sole()->establishment_id)->toBe($shop->id)
            ->and($connection->deviceAuthorization(2027, FiscalDocumentType::Invoice, $head))->toBeNull()
            ->and($connection->deviceAuthorization(2027, FiscalDocumentType::Invoice, $shop)['office'])->toBe('007');
        Http::assertNotSent(fn (Request $r) => $r['taxRegistrationNumber'] === $taxpayer && $r['establishmentNumber'] !== '007');
    }
    if ($type === 'FR') {
        expect($company->agtConnections()->sole()->deviceAuthorization(2027))->toBeNull();
        $this->get(route('agt.connection.show'))->assertInertia(fn (Assert $p) => $p->where('productionSigning.type', 'FR')->where('deviceApproval.choices.0.years', [2026, 2027]));
    }
    expect($company->fiscalSeries()->sole()->next_number)->toBe(1)
        ->and($company->agtConnections()->sole()->taxpayer_key_fingerprint)->toBe(hash('sha256', $pem))
        ->and($company->agtConnections()->sole()->getRawOriginal('basic_auth_password'))->not->toContain('sample-password')
        ->and($original->fresh()->next_number)->toBe(1)->and(FiscalDocument::count())->toBe(0);
    $this->postJson(route('agt.device.approve', 'series'), $intent)->assertUnprocessable();
    Http::assertSentCount($outcome === 'recheck' ? 6 : 5);
    expect(Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/solicitarSerie'))->count())->toBe(1);
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/solicitarSerie') && $r['taxRegistrationNumber'] === $taxpayer
        && $r['seriesYear'] === 2027 && $r['documentType'] === $type && ! isset($r['documents']));
    Queue::assertNothingPushed();
})->with(['success', 'recheck', 'uncertain', 'entrepreneur', 'nonFT', 'branch', 'restricted']);

test('a stale, altered, expired or unapproved production intent cannot allocate or enqueue', function (string $change): void {
    Queue::fake();
    Http::fake([$this->endpoint => Http::response($this->listing)]);
    $series = enableTestFt();
    $this->travelTo(Carbon::parse('2027-01-02 01:00:00', 'Africa/Luanda'));
    $this->flushSession();
    $this->actingAs($this->manager)->withSession(['auth.password_confirmed_at' => time()]);
    $this->withCookie(config('session.cookie'), session()->getId());
    $draft = deviceDraft();
    $context = ['company' => $this->company->public_id, 'series' => $series->public_id, 'draft' => $draft->public_id, 'revision' => $draft->revision];
    $approval = deviceIntent('issue', $context);
    match ($change) {
        'invalidated before print' => FiscalDocument::saved(static function (FiscalDocument $document): void {
            if ($document->document_no !== null) {
                $document->signable_payload_sha256 = hash('sha256', 'inconsistent');
            }
        }),
        'different company key' => $approval['signature'] = deviceTestSign('wrong', 'other'),
        'wrong proof' => $approval['proof'] = $approval['signature'],
        'edited' => $draft->update(['notes' => 'edição']),
        'changed line' => DB::table('fiscal_document_lines')->where('fiscal_document_id', $draft->id)->update(['product_description' => 'Outro']),
        'expired' => $this->travel(181)->seconds(),
        'paused' => config(['agt.pause_device_issuance' => true]),
        'broad production' => config(['agt.environments.production.enabled' => true]),
        'race' => $series->forceFill(['next_number' => 2, 'last_issued_number' => 1])->save(),
        'revision' => $draft->update(['revision' => 2]),
        'not confirmed' => $approval['confirmed'] = false,
        'closed' => $series->update(['status' => FiscalSeriesStatus::Closed]),
        'other session' => $this->withCookie(config('session.cookie'), str()->random(40)),
    };
    $this->postJson(route('agt.device.approve', 'issue'), $approval)->assertUnprocessable();
    expect(AgtSubmission::count())->toBe(0)->and($draft->fresh()->isMutable())->toBeTrue()
        ->and($draft->printRecord()->exists())->toBeFalse()
        ->and($series->fresh()->next_number)->toBe($change === 'race' ? 2 : 1);
    Queue::assertNothingPushed();
    Http::assertSentCount(1);
})->with(['different company key', 'wrong proof', 'edited', 'changed line', 'invalidated before print', 'expired', 'paused', 'broad production', 'race', 'revision', 'not confirmed', 'closed', 'other session']);

/** @return array{Passkey,OpenSSLAsymmetricKey} */
function invoicePasskey(User $actor): array
{
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $ec = openssl_pkey_get_details($key)['ec'];
    // A standard ES256 COSE_Key containing the two public P-256 coordinates.
    $cose = hex2bin('a5010203262001215820').str_pad($ec['x'], 32, "\0", STR_PAD_LEFT).hex2bin('225820').str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
    $options = test()->getJson(route('passkey.registration-options'))->assertOk()->json('options');
    $encode = static fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    $client = json_encode(['type' => 'webauthn.create', 'challenge' => $options['challenge'],
        'origin' => config('app.url'), 'crossOrigin' => false], JSON_THROW_ON_ERROR);
    $id = random_bytes(32);
    $authData = hash('sha256', $options['rp']['id'], true).chr(0x45).pack('N', 0)
        .str_repeat("\0", 16).pack('n', strlen($id)).$id.$cose;
    $attestation = "\xA3\x63fmt\x64none\x67attStmt\xA0\x68authData\x58".chr(strlen($authData)).$authData;
    test()->postJson(route('passkey.store'), ['name' => 'Test device', 'credential' => [
        'id' => $encode($id), 'rawId' => $encode($id), 'type' => 'public-key', 'authenticatorAttachment' => 'platform',
        'clientExtensionResults' => ['prf' => ['enabled' => true]],
        'response' => ['clientDataJSON' => $encode($client), 'attestationObject' => $encode($attestation), 'transports' => ['internal']],
    ]])->assertOk()->assertJsonPath('status', 'passkey-registered');

    return [$actor->passkeys()->sole(), $key];
}

/** @return array<string,string|null> */
function invoiceAssertion(OpenSSLAsymmetricKey $key, string $message, string $mode, ?User $actor = null): array
{
    $encode = static fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    $client = json_encode(['type' => 'webauthn.get', 'challenge' => $encode(hash('sha256', $mode === 'unrelated' ? 'different' : $message, true)),
        'origin' => $mode === 'wrong origin' ? 'https://other.test' : config('app.url'), 'crossOrigin' => false], JSON_THROW_ON_ERROR);
    $data = hash('sha256', Passkeys::relyingPartyId(), true).chr($mode === 'presence only' ? 1 : 5).pack('N', 1);
    openssl_sign($data.hash('sha256', $client, true), $signature, $key, OPENSSL_ALGO_SHA256);

    return ['clientDataJSON' => $encode($client), 'authenticatorData' => $encode($data), 'signature' => $encode($signature), 'userHandle' => $mode === 'valid' ? $encode(($actor ?? test()->manager)->getPasskeyUserHandle()) : null];
}

test('saved device approval requires both a valid signed FT and a fresh verified account passkey for this exact review', function (string $mode): void {
    Http::fake([$this->endpoint => Http::response($this->listing)]);
    Queue::fake();
    $series = enableTestFt();
    [$passkey,$authenticator] = invoicePasskey($this->manager);
    if ($mode === 'valid') {
        $this->get(route('agt.connection.show'))->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('deviceStorage.credentials', [$passkey->credential_id])
            ->where('deviceStorage.account', $this->manager->id)
            ->where('deviceStorage.company', $this->company->public_id)
            ->where('deviceStorage.fingerprint', $series->agtConnection->taxpayer_key_fingerprint)
            ->missing('deviceStorage.private_key'));
    }
    $this->travelTo(Carbon::parse('2027-01-03 10:00:00', 'Africa/Luanda'));
    $this->flushSession();
    $this->actingAs($this->manager)->withSession(['auth.password_confirmed_at' => time() - 7200]);
    $this->withCookie(config('session.cookie'), session()->getId());
    $draft = deviceDraft();
    $context = ['company' => $this->company->public_id, 'draft' => $draft->public_id, 'revision' => $draft->revision, 'series' => $series->public_id];
    $begin = route('agt.device.challenge', 'issue');
    $end = route('agt.device.approve', 'issue');
    $this->postJson($begin, $context)->assertJsonValidationErrors('password');
    $this->postJson($begin, [...$context, 'passkey_id' => 'unregistered'])->assertJsonValidationErrors('passkey_id');
    $context['passkey_id'] = $passkey->credential_id;
    $review = $this->postJson($begin, $context)->assertOk()->assertJsonPath('passkey.credential', $passkey->credential_id)
        ->assertJsonPath('passkey.fingerprint', $series->agtConnection->taxpayer_key_fingerprint)->json();
    $data = [...$context, 'nonce' => $review['nonce'], 'confirmed' => true, 'proof' => deviceTestSign($review['proof_input']),
        'signature' => deviceTestSign($review['signing_input'], $mode === 'wrong taxpayer' ? 'other' : 'company'),
        'assertion' => invoiceAssertion($authenticator, $review['proof_input'], $mode)];
    if ($mode === 'revoked') {
        $passkey->delete();
    } elseif ($mode === 'extension') {
        $data['assertion']['prf'] = 'must-not-be-sent';
    } elseif ($mode === 'missing') {
        unset($data['assertion']);
    } elseif ($mode === 'downgrade') {
        $this->postJson($begin, [...array_diff_key($context, ['passkey_id' => true]), 'password' => 'password'])->assertOk();
        unset($data['assertion'],$data['passkey_id']);
    }
    $response = $this->postJson($end, $data);
    if ($mode === 'valid') {
        $response->assertOk()->assertJson(['issued' => true]);
        expect($passkey->refresh()->last_used_at)->not->toBeNull()->and($series->fresh()->next_number)->toBe(2)
            ->and(AgtSubmission::sole()->request_body)->not->toContain($data['assertion']['signature']);
        $this->postJson($end, $data)->assertForbidden();
        $this->postJson($begin, array_diff_key($context, ['passkey_id' => true]))->assertJsonValidationErrors('password');
    } else {
        $response->assertUnprocessable()->assertDontSee('must-not-be-sent');
        expect($series->fresh()->next_number)->toBe(1)->and(AgtSubmission::count())->toBe(0);
        Queue::assertNothingPushed();
    }
    Http::assertSentCount(1);
})->with(['valid', 'presence only', 'wrong origin', 'unrelated', 'wrong taxpayer', 'revoked', 'extension', 'missing', 'downgrade']);

test('a verified connection can add a current FT while preserving the original future authorization and both counters', function (string $mode): void {
    Queue::fake();
    $existing = [...$this->row, 'seriesCode' => 'OLD26', 'seriesYear' => 2026, 'firstDocumentCreated' => '1', 'lastDocumentCreated' => 'FT OLD26/42'];
    $rows = match ($mode) {
        'migration' => [$existing],
        'unknown' => [[...$existing, 'lastDocumentCreated' => '']],
        default => [],
    };
    $list = ['resultCode' => '1', 'seriesResultCount' => count($rows), 'seriesInfo' => $rows];
    $confirmation = ['resultCode' => '1', 'seriesResultCount' => count($rows) + 1, 'seriesInfo' => [...$rows, [...$this->row, 'seriesCode' => 'FT26NEW', 'seriesYear' => '2026']]];
    $sequence = Http::sequence()->push($this->listing)->push($list);
    if ($mode === 'migration') {
        $sequence->push($list);
    }
    $sequence->push($confirmation);
    Http::fake([$this->endpoint => $sequence, '*/solicitarSerie' => Http::response(['resultCode' => '1', 'seriesFEResult' => ['seriesCode' => 'FT26NEW', 'firstDocumentNo' => '1', 'lastDocumentNo' => '100', 'authorizedQuantity' => 100]])]);
    $future = enableTestFt();
    $original = $future->agtConnection->device_signing;
    $this->get(route('agt.connection.show'))->assertOk()->assertInertia(fn (Assert $p) => $p->where('deviceApproval.years', [2026])->where('deviceApproval.live', false)->where('setupProgress.next_step', 'series')->where('setupProgress.production_ready', false));
    $scope = ['company' => $this->company->public_id, 'year' => 2026];
    $begin = route('agt.device.challenge', 'series');
    $end = route('agt.device.approve', 'series');
    foreach ([2025, 2027, 2028] as $invalid) {
        $this->postJson($begin, [...$scope, 'year' => $invalid])->assertUnprocessable();
    }
    if ($mode === 'migration') {
        $this->postJson($end, deviceIntent('series', $scope))->assertUnprocessable();
        $altered = deviceIntent('series', $scope);
        $this->postJson($end, [...$altered, 'migration' => 1])->assertUnprocessable();
    }
    if ($mode !== 'clean') {
        $scope['migration'] = 1;
    }
    $intent = deviceIntent('series', $scope);
    if ($mode === 'unknown') {
        $this->postJson($end, $intent)->assertUnprocessable();
        Http::assertSentCount(2);
        expect(FiscalSeries::count())->toBe(1);

        return;
    }
    $this->postJson($end, $intent)->assertOk()->assertJson(['series' => 'FT26NEW', 'live' => true]);
    $current = FiscalSeries::where('series_year', 2026)->sole();
    expect($current->agt_connection_id)->toBe($future->agt_connection_id)
        ->and($current->agtConnection->deviceAuthorization(2027))->toBe($original)
        ->and($current->agtConnection->deviceAuthorization(2026)['series'])->toBe('FT26NEW')
        ->and(FiscalDocument::count())->toBe(0)->and(AgtSubmission::count())->toBe(0);
    $this->postJson($begin, $scope)->assertUnprocessable();
    $this->get(route('agt.connection.show'))->assertOk()->assertInertia(fn (Assert $p) => $p->where('deviceApproval.years', [])->where('deviceApproval.live', true)
        ->where('productionSigning.series', 'FT26NEW')->where('deviceApproval.otherSeries.0.code', 'FT27TEST')->where('setupProgress.production_ready', true)->where('setupProgress.next_step', 'draft')->missing('readiness')->missing('connection'));
    $draft = deviceDraft('2026-12-28');
    $issue = ['company' => $this->company->public_id, 'series' => $current->public_id, 'draft' => $draft->public_id, 'revision' => $draft->revision];
    $this->postJson(route('agt.device.approve', 'issue'), deviceIntent('issue', $issue))->assertOk();
    expect($draft->fresh()->document_no)->toBe('FT FT26NEW/1')->and($future->fresh()->next_number)->toBe(1);
    $next = deviceDraft();
    $newYear = ['company' => $this->company->public_id, 'series' => $future->public_id, 'draft' => $next->public_id, 'revision' => $next->revision];
    $this->travelTo(Carbon::parse('2026-12-31 22:59:59', 'UTC'));
    $this->flushSession();
    $this->actingAs($this->manager)->withSession(['auth.password_confirmed_at' => time()]);
    $this->withCookie(config('session.cookie'), session()->getId());
    $this->postJson(route('agt.device.challenge', 'issue'), $newYear)->assertUnprocessable();
    $this->travelTo(Carbon::parse('2026-12-31 23:00:00', 'UTC'));
    $this->get(route('agt.connection.show'))->assertOk()->assertInertia(fn (Assert $p) => $p->where('productionSigning.series', 'FT27TEST')->where('deviceApproval.live', true));
    $this->postJson(route('agt.device.approve', 'issue'), deviceIntent('issue', $newYear))->assertOk();
    expect($next->fresh()->document_no)->toBe('FT FT27TEST/1')->and($current->fresh()->next_number)->toBe(2);
    expect(Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/solicitarSerie'))->count())->toBe(1);
})->with(['clean', 'migration', 'unknown']);

test('additional FT series require a fresh passkey bound to the exact approved request or manual confirmation', function (string $mode): void {
    $empty = ['resultCode' => '1', 'seriesResultCount' => 0];
    $confirmation = [...$this->listing, 'seriesInfo' => [[...$this->row, 'seriesCode' => 'FT26NEW', 'seriesYear' => '2026']]];
    Http::fake([
        $this->endpoint => Http::sequence()->push($this->listing)->push($empty)->push($confirmation),
        '*/solicitarSerie' => Http::response(['resultCode' => '1', 'seriesFEResult' => ['seriesCode' => 'FT26NEW', 'firstDocumentNo' => '1', 'lastDocumentNo' => '100', 'authorizedQuantity' => 100]]),
    ]);
    $future = enableTestFt();
    [$credential, $authenticator] = invoicePasskey($this->manager);
    $this->travelTo(Carbon::parse('2026-12-29 10:00:00', 'Africa/Luanda'));
    session()->invalidate();
    $this->actingAs($this->manager)->withSession(['auth.password_confirmed_at' => time() - 7200]);
    $this->withCookie(config('session.cookie'), session()->getId());
    $begin = route('agt.device.challenge', 'series');
    $end = route('agt.device.approve', 'series');
    $scope = ['company' => $this->company->public_id, 'year' => 2026];
    $this->postJson($begin, $scope)->assertUnprocessable()->assertJsonValidationErrors('password');
    $scope['passkey_id'] = $credential->credential_id;
    $review = $this->postJson($begin, $scope)->assertOk()->assertJsonPath('year', 2026)
        ->assertJsonPath('passkey.fingerprint', $future->agtConnection->taxpayer_key_fingerprint)->json();
    $intent = [...$scope, 'confirmed' => true, 'nonce' => $review['nonce'], 'proof' => deviceTestSign($review['proof_input']),
        'signature' => deviceTestSign($review['signing_input']), 'listing_signature' => deviceTestSign($review['listing_input']),
        'assertion' => invoiceAssertion($authenticator, $review['proof_input'], $mode)];
    if ($mode === 'revoked') {
        $credential->delete();
    } elseif ($mode === 'migration') {
        $intent['migration'] = 1;
    } elseif ($mode === 'expired') {
        $this->tenant->forceFill(['created_at' => now()->subDays(30)])->save();
    } elseif ($mode === 'missing') {
        unset($intent['assertion']);
    }
    Http::assertSentCount(1);
    $response = $this->postJson($end, $intent);
    if ($mode === 'valid') {
        $response->assertOk()->assertJson(['year' => 2026, 'series' => 'FT26NEW']);
        expect($credential->refresh()->last_used_at)->not->toBeNull();
        $this->postJson($end, $intent)->assertUnprocessable();
        Http::assertSentCount(4);
        Http::assertNotSent(fn (Request $request) => str_contains($request->body(), $intent['assertion']['signature']));
    } else {
        if ($mode === 'expired') {
            $response->assertForbidden()->assertJsonPath('code', 'SUBSCRIPTION_REQUIRED');
            $this->postJson($begin, $scope)->assertForbidden()->assertJsonPath('code', 'SUBSCRIPTION_REQUIRED');
        } else {
            $response->assertUnprocessable();
        }
        Http::assertSentCount(1);
        expect(FiscalSeries::count())->toBe(1)->and(DB::table('agt_device_series_requests')->count())->toBe(0);
    }
    expect($future->fresh()->next_number)->toBe(1)->and(FiscalDocument::count())->toBe(0)->and(AgtSubmission::count())->toBe(0);
})->with(['valid', 'presence only', 'unrelated', 'migration', 'revoked', 'expired', 'missing']);

test('production readiness follows the usable current series and billing without changing the connection badge', function (): void {
    Http::fake([$this->endpoint => Http::response($this->listing)]);
    $series = enableTestFt();
    $this->travelTo(Carbon::parse('2027-01-03 10:00:00', 'Africa/Luanda'));
    $this->get(route('dashboard'))->assertInertia(fn (Assert $p) => $p->where('setupGuideUrl', null)->where('agtReadiness.verified', true)->where('currentWorkspace.legal_entity.agt.verified', true));
    $this->get(route('onboarding'))->assertInertia(fn (Assert $p) => $p->where('setupProgress.production_ready', true)->where('setupProgress.next_step', 'draft'));
    $this->get(route('company-setup.show', $this->tenant))->assertRedirect(route('invoices.create'));
    $series->forceFill(['status' => FiscalSeriesStatus::Closed])->save();
    $this->get(route('dashboard'))->assertInertia(fn (Assert $p) => $p->where('setupGuideUrl', config('user-guide.quick_start')));
    $this->get(route('agt.connection.show'))->assertInertia(fn (Assert $p) => $p->where('deviceApproval.live', false)->where('setupProgress.next_step', 'series'));
    $series->forceFill(['status' => FiscalSeriesStatus::Open])->save();
    $this->tenant->forceFill(['created_at' => now()->subDays(30)])->save();
    $this->get(route('dashboard'))->assertInertia(fn (Assert $p) => $p->where('setupGuideUrl', null));
    $this->get(route('agt.connection.show'))->assertInertia(fn (Assert $p) => $p->where('deviceApproval.live', false)
        ->where('setupProgress.next_step', 'billing')->where('currentWorkspace.legal_entity.agt.verified', true));
    Http::assertSentCount(1);
});

test('a production approval rechecks the allowance without using a number, while a saved draft can still rehearse at the limit', function (): void {
    Queue::fake();
    Http::fake([$this->endpoint => Http::response($this->listing)]);
    $series = enableTestFt();
    $this->travelTo(Carbon::parse('2027-01-01 09:00:00', 'Africa/Luanda'));
    $this->flushSession();
    $this->actingAs($this->manager)->withSession(['auth.password_confirmed_at' => time()]);
    $this->withCookie(config('session.cookie'), session()->getId());
    $plan = SubscriptionPlan::factory()->create(['limits' => ['entitlement_version' => 1, 'feature_invoicing' => true, 'monthly_document_limit' => 1]]);
    WorkspaceSubscription::factory()->create(['workspace_id' => $this->tenant->id, 'subscription_plan_id' => $plan->id]);
    $draft = deviceDraft();
    $context = ['company' => $this->company->public_id, 'series' => $series->public_id, 'draft' => $draft->public_id, 'revision' => $draft->revision];
    $review = deviceIntent('issue', $context);

    FiscalDocument::factory()->issued()->create([
        ...$draft->only(['workspace_id', 'legal_entity_id', 'establishment_id']), 'environment' => 'production',
    ]);

    $this->postJson(route('agt.device.approve', 'issue'), $review)->assertUnprocessable()->assertSee('limite mensal');
    $this->postJson(route('agt.device.challenge', 'issue'), $context)->assertUnprocessable()->assertSee('limite mensal')->assertDontSee('signing_input');
    $sample = deviceIntent('simulation', $context);
    $this->postJson(route('agt.device.approve', 'simulation'), $sample)->assertOk()->assertJson(['simulation' => true, 'issued' => false, 'next' => 1]);
    expect($draft->refresh()->isMutable())->toBeTrue()
        ->and($draft->document_no)->toBeNull()->and($draft->issued_at)->toBeNull()
        ->and($draft->document_jws)->toBeNull()->and($series->fresh()->next_number)->toBe(1)
        ->and(AgtSubmission::count())->toBe(0);
    Http::assertSentCount(1);
    Queue::assertNothingPushed();
});

test('a foreign draft cannot obtain an invoice or rehearsal signing input on a production device', function (): void {
    Queue::fake();
    Http::fake([$this->endpoint => Http::response($this->listing)]);
    $series = enableTestFt();
    $draft = deviceDraft();
    $draft->update(['currency_code' => 'USD', 'exchange_rate_micro' => 912_500_000]);
    $before = $draft->refresh()->getAttributes();
    $this->travelTo(Carbon::parse('2027-01-01 09:00:00', 'Africa/Luanda'));
    $this->flushSession();
    $this->actingAs($this->manager)->withSession(['auth.password_confirmed_at' => time()]);
    $this->withCookie(config('session.cookie'), session()->getId());
    $context = ['company' => $this->company->public_id, 'series' => $series->public_id,
        'draft' => $draft->public_id, 'revision' => $draft->revision];

    foreach (['issue', 'simulation'] as $intent) {
        $this->postJson(route('agt.device.challenge', $intent), $context)
            ->assertUnprocessable()->assertSee('apenas em AOA')->assertDontSee('signing_input');
    }

    expect($draft->fresh()->getAttributes())->toBe($before)
        ->and($series->fresh()->next_number)->toBe(1)
        ->and(AgtSubmission::count())->toBe(0);
    Http::assertSentCount(1);
    Queue::assertNothingPushed();
});

test('a saved draft with incompatible VAT cannot reach device signing or advance the series', function (): void {
    Queue::fake();
    Http::fake([$this->endpoint => Http::response($this->listing)]);
    $series = enableTestFt();
    $draft = deviceDraft();
    $this->travelTo(Carbon::parse('2027-01-01 09:00:00', 'Africa/Luanda'));
    $this->company->update(['tax_regime' => 'simplified']);
    $this->flushSession();
    $this->actingAs($this->manager)->withSession(['auth.password_confirmed_at' => time()]);
    $this->withCookie(config('session.cookie'), session()->getId());
    $this->postJson(route('agt.device.challenge', 'issue'), ['company' => $this->company->public_id, 'series' => $series->public_id,
        'draft' => $draft->public_id, 'revision' => $draft->revision])->assertUnprocessable()->assertDontSee('signing_input');
    expect($draft->fresh()->document_no)->toBeNull()->and($series->fresh()->next_number)->toBe(1)->and(AgtSubmission::count())->toBe(0);
    Http::assertSentCount(1);
    Queue::assertNothingPushed();
});

test('an offline directory permits the approval review for a pending issuer only with a verified connection and open authorised series', function (): void {
    Queue::fake();
    config(['agt.nif_lookup_enabled' => true]);
    Http::fake([
        $this->endpoint => Http::response($this->listing),
        '*/consultarNIF/v5/obter*' => Http::response([], 503),
    ]);
    $this->company->forceFill(['nif_lookup_status' => CompanyNifStatus::Pending])->save();
    $series = enableTestFt();
    $draft = deviceDraft();
    $this->travelTo(Carbon::parse('2027-01-01 09:00:00', 'Africa/Luanda'));
    $this->flushSession();
    $this->actingAs($this->manager)->withSession(['auth.password_confirmed_at' => time()]);
    $this->withCookie(config('session.cookie'), $this->app['session']->getId());
    $url = route('agt.device.challenge', 'issue');
    $context = ['company' => $this->company->public_id, 'series' => $series->public_id, 'draft' => $draft->public_id, 'revision' => $draft->revision];
    $this->get(route('onboarding'))->assertInertia(fn (Assert $p) => $p
        ->where('nifLookupStatus', 'pending')->where('setupProgress.production_ready', true));
    $this->postJson($url, $context)->assertOk()->assertJsonPath('purpose', 'issue')->assertJsonStructure(['signing_input']);
    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/consultarNIF/v5/obter'));

    $series->forceFill(['status' => FiscalSeriesStatus::Closed])->save();
    $this->postJson($url, $context)->assertUnprocessable()->assertDontSee('signing_input');
    $series->forceFill(['status' => FiscalSeriesStatus::Open])->save();
    AgtConnection::sole()->forceFill(['verified_at' => null])->save();
    $this->postJson($url, $context)->assertUnprocessable()->assertDontSee('signing_input');
    expect($series->refresh()->next_number)->toBe(1)
        ->and($draft->refresh()->document_no)->toBeNull()
        ->and(AgtSubmission::count())->toBe(0);
    Queue::assertNothingPushed();
});

test('AGT issuer status and regime conflicts stop device approval before a number is consumed', function (string $status, string $regime): void {
    config(['agt.nif_lookup_enabled' => true]);
    Queue::fake();
    Http::fake([$this->endpoint => Http::response($this->listing),
        '*/consultarNIF/v5/obter*' => Http::response(['ObterContribuinte' => ['mensagem' => 'Consulta realizada com sucesso.', 'contribuinte' => [
            'numeroNIF' => '5000000001', 'nome' => 'Empresa', 'estadoContribuinte' => $status, 'regimeIva' => $regime,
        ]]])]);
    $series = enableTestFt();
    $draft = deviceDraft();
    $this->travelTo(Carbon::parse('2027-01-01 09:00:00', 'Africa/Luanda'));
    $this->flushSession();
    $this->actingAs($this->manager)->withSession(['auth.password_confirmed_at' => time()]);
    $this->withCookie(config('session.cookie'), $this->app['session']->getId());
    $this->postJson(route('agt.device.challenge', 'issue'), ['company' => $this->company->public_id, 'series' => $series->public_id,
        'draft' => $draft->public_id, 'revision' => $draft->revision])->assertUnprocessable()->assertJsonValidationErrors('approval')->assertDontSee('signing_input');
    expect($series->refresh()->next_number)->toBe(1)->and($draft->refresh()->document_no)->toBeNull()->and(AgtSubmission::count())->toBe(0);
    Http::assertSentCount(2);
    Queue::assertNothingPushed();
})->with([['G', 'GNAD'], ['F', 'GNAD'], ['A', 'SIMP']]);

test('changing a membership during the AGT lookup blocks a stale series request or activation', function (int $changeAt): void {
    $calls = 0;
    $admin = posMember(['legalEntity' => $this->company], WorkspaceRole::Administrator);
    $membership = $admin->workspaceMemberships()->sole();
    Http::fake([
        $this->endpoint => function () use (&$calls, $changeAt, $membership) {
            if (++$calls === $changeAt) {
                $membership->increment('access_version');
            }
            if ($calls < 3) {
                return Http::response($this->listing);
            }
            $rows = [$this->row, [...$this->row, 'documentType' => 'FR', 'seriesCode' => 'FR27NEW']];

            return Http::response(['resultCode' => '1', 'seriesResultCount' => count($rows), 'seriesInfo' => $rows]);
        },
        '*/solicitarSerie' => Http::response(['resultCode' => '1', 'seriesFEResult' => [
            'seriesCode' => 'FR27NEW', 'firstDocumentNo' => 'FR FR27NEW/1', 'lastDocumentNo' => '100', 'authorizedQuantity' => 100,
        ]]),
    ]);
    $first = enableTestFt();
    $this->actingAs($admin);
    $context = ['company' => $this->company->public_id, 'year' => 2027, 'document_type' => 'FR',
        'establishment' => $first->establishment->public_id];
    $this->postJson(route('agt.device.approve', 'series'), deviceIntent('series', $context))
        ->assertUnprocessable()->assertJsonValidationErrors('approval');
    expect(FiscalSeries::count())->toBe(1)->and(FiscalDocument::count())->toBe(0)
        ->and(DB::table('agt_device_series_requests')->whereNull('activated_at')->count())->toBe($changeAt === 2 ? 0 : 1);
    Http::assertSentCount($changeAt === 2 ? 2 : 4);
    if ($changeAt === 3) {
        $this->postJson(route('agt.device.approve', 'series'), deviceIntent('series', $context))->assertOk();
        expect(FiscalSeries::count())->toBe(2)->and(DB::table('agt_device_series_requests')->count())->toBe(1);
        Http::assertSentCount(5);
    }
})->with(['before the request' => 2, 'before local activation' => 3]);

test('a pending request without an office cannot be repeated under a new agency number', function (): void {
    fakeDeviceSeries(['FT']);
    $ft = enableTestFt();
    $other = Establishment::factory()->create(['workspace_id' => $this->tenant->id, 'legal_entity_id' => $this->company->id,
        'name' => 'Filial', 'code' => 'FIL', 'agt_number' => '007']);
    $context = ['company' => $this->company->public_id, 'establishment' => $other->public_id, 'year' => 2027];
    $query = DB::table('agt_device_series_requests');
    $query->insert(['workspace_id' => $this->tenant->id, 'legal_entity_id' => $this->company->id, 'user_id' => $this->manager->id,
        'scope' => str_repeat('c', 64), 'submission_uuid' => (string) Str::uuid(),
        'request' => Crypt::encryptString($ft->agtConnection->device_signing['request']), 'created_at' => now(), 'updated_at' => now()]);
    $begin = route('agt.device.challenge', 'series');
    $this->postJson($begin, [...$context, 'document_type' => 'FT'])->assertUnprocessable()->assertJsonValidationErrors('approval');
    $this->postJson($begin, [...$context, 'document_type' => 'FR'])->assertOk();
    $query->update(['request' => 'damaged']);
    $this->postJson($begin, [...$context, 'document_type' => 'FR'])->assertUnprocessable()->assertJsonValidationErrors('approval');
    expect($query->count())->toBe(1)->and(FiscalDocument::count())->toBe(0);
    Http::assertSentCount(1);
});

test('all seven series can coexist for the same year without issuing or replacing historic FT evidence', function (): void {
    Queue::fake();
    $types = ['FT', 'FR', 'TV', 'GF', 'RG', 'NC', 'ND'];
    expect(array_column(FiscalDocumentType::issuable(), 'value'))->toBe($types);
    fakeDeviceSeries($types);
    $future = enableTestFt();
    $connection = $future->agtConnection;
    $legacy = $connection->device_signing;
    unset($legacy['type']);
    $connection->forceFill(['device_signing' => $legacy])->save();
    $context = ['company' => $this->company->public_id, 'year' => 2027];
    $begin = route('agt.device.challenge', 'series');
    $end = route('agt.device.approve', 'series');
    $this->get(route('agt.connection.show'))->assertInertia(fn (Assert $p) => $p->has('deviceApproval.choices', 7)->where('deviceApproval.choices.0.years', [2026]));
    $this->postJson($begin, [...$context, 'document_type' => 'FA'])->assertUnprocessable();
    $tampered = deviceIntent('series', [...$context, 'document_type' => 'FR']);
    $this->postJson($end, [...$tampered, 'document_type' => 'NC'])->assertUnprocessable();
    Http::assertSentCount(1);
    foreach (array_slice($types, 1) as $code) {
        $scope = [...$context, 'document_type' => $code];
        $this->postJson($end, deviceIntent('series', $scope))->assertOk()->assertJson(['document_type' => $code, 'series' => $code.'27NEW', 'live' => false, 'next' => 1]);
        $this->postJson($begin, $scope)->assertUnprocessable();
        $connection->refresh();
        expect($connection->deviceAuthorization(2027, FiscalDocumentType::from($code))['series'])->toBe($code.'27NEW')
            ->and($connection->deviceAuthorization(2027))->toBe($legacy);
    }
    $this->get(route('agt.connection.show'))->assertInertia(fn (Assert $p) => $p->has('deviceApproval.otherSeries', 6)->where('productionSigning.type', 'FT')
        ->where('deviceApproval.choices.1.years', [2026])->where('setupProgress.production_ready', false));
    expect(FiscalSeries::count())->toBe(7)->and(FiscalSeries::where('next_number', 1)->count())->toBe(7)
        ->and(FiscalDocument::count())->toBe(0)->and(AgtSubmission::count())->toBe(0);
    Http::assertSentCount(19);
    Queue::assertNothingPushed();
});

test('wrong type returned by the directory never authorizes or reorders a series', function (): void {
    $sequence = Http::sequence()->push($this->listing)->push($this->listing);
    $wrong = [...$this->listing, 'seriesInfo' => [[...$this->row, 'seriesCode' => 'NC27NEW', 'documentType' => 'ND']]];
    $sequence->push($wrong)->push($wrong);
    Http::fake([$this->endpoint => $sequence, '*/solicitarSerie' => Http::response(['resultCode' => '1', 'seriesFEResult' => ['seriesCode' => 'NC27NEW', 'firstDocumentNo' => 1, 'lastDocumentNo' => 50, 'authorizedQuantity' => 50]])]);
    enableTestFt();
    $context = ['company' => $this->company->public_id, 'year' => 2027, 'document_type' => 'NC'];
    foreach ([1, 2] as $attempt) {
        $this->postJson(route('agt.device.approve', 'series'), deviceIntent('series', $context))->assertUnprocessable();
    }
    Http::assertSentCount(5);
    expect(FiscalSeries::count())->toBe(1)->and(FiscalDocument::count())->toBe(0);
});

/** @param list<string> $types
 * @param  array<string,callable>  $responses
 */
function fakeDeviceSeries(array $types, array $responses = [], bool $branch = false): void
{
    $sequence = Http::sequence()->push(test()->listing);
    $rows = $branch ? [] : [test()->row];
    foreach (array_slice($types, $branch ? 0 : 1) as $code) {
        $sequence->push(['resultCode' => '1', 'seriesResultCount' => count($rows), 'seriesInfo' => $rows]);
        $rows[] = [...test()->row, 'documentType' => $code, 'seriesCode' => $code.'27NEW', 'establishmentNumber' => $branch ? 10 : 'SEDE'];
        $sequence->push(['resultCode' => '1', 'seriesResultCount' => count($rows), 'seriesInfo' => $rows]);
    }
    Http::fake([test()->endpoint => $sequence, '*/solicitarSerie' => function (Request $request) {
        $code = $request['documentType'];

        return Http::response(['resultCode' => '1', 'seriesFEResult' => ['seriesCode' => $code.'27NEW', 'firstDocumentNo' => $code.' '.$code.'27NEW/1', 'lastDocumentNo' => '100', 'authorizedQuantity' => 100]]);
    }, ...$responses]);
}

test('all seven saved drafts rehearse without side effects then sign, submit and verify against simulated AGT', function (bool $branch, bool $restricted): void {
    Queue::fake();
    $types = ['FT', 'FR', 'TV', 'GF', 'RG', 'NC', 'ND'];
    $numbers = [];
    fakeDeviceSeries($types, [
        '*/registarFactura' => function (Request $request) use (&$numbers) {
            $id = (string) (123456789012345 + count($numbers));
            $numbers[$id] = $request['documents'][0]['documentNo'];

            return Http::response(['requestID' => $id, 'errorList' => []]);
        },
        '*/obterEstado' => function (Request $request) use (&$numbers) {
            return Http::response(['resultCode' => '0', 'requestErrorList' => [], 'documentStatusList' => [[
                'documentNo' => $numbers[$request['requestID']], 'documentStatus' => 'V', 'errorList' => [''],
            ]]]);
        },
    ], $branch);
    $hq = enableTestFt();
    $site = $this->office;
    $selection = [];
    if ($branch) {
        $site = Establishment::factory()->create(['legal_entity_id' => $this->company->id, 'workspace_id' => $this->tenant->id,
            'code' => 'FILIAL', 'name' => 'Loja do Kilamba', 'agt_number' => '10', 'address_line' => 'Rua das Acácias, 24']);
        $selection = ['estabelecimento' => $site->public_id];
        $hq->forceFill(['status' => FiscalSeriesStatus::Closed])->save();
    }
    $signer = $this->manager;
    if ($restricted) {
        $signer = posMember(['legalEntity' => $this->company], WorkspaceRole::Administrator);
        app(UpdateEstablishmentRepresentatives::class)->execute($this->tenant, $this->manager, $site, true,
            [$signer->workspaceMemberships()->sole()->teamReference()], 0);
        foreach ($types as $code) {
            $this->postJson(route('agt.device.challenge', 'series'), ['company' => $this->company->public_id,
                'year' => 2027, 'document_type' => $code, 'establishment' => $site->public_id])->assertForbidden();
        }
        Http::assertSentCount(1);
        $this->actingAs($signer);
    }
    [$passkey,$authenticator] = invoicePasskey($signer);
    foreach (array_slice($types, $branch ? 0 : 1) as $code) {
        $this->postJson(route('agt.device.approve', 'series'), deviceIntent('series', ['company' => $this->company->public_id,
            'year' => 2027, 'document_type' => $code, 'establishment' => $site->public_id]))->assertOk();
    }
    $ft = $site->fiscalSeries()->where('document_type', FiscalDocumentType::Invoice)->sole();
    $requestCount = $branch ? 22 : 19;
    $this->travelTo(Carbon::parse('2027-01-01 09:00:00', 'Africa/Luanda'));
    $this->flushSession();
    $this->actingAs($signer)->withSession(['auth.password_confirmed_at' => time()]);
    $this->withCookie(config('session.cookie'), session()->getId());
    $ft->forceFill(['status' => FiscalSeriesStatus::Closed])->save();
    $this->get(route('agt.connection.show'))->assertInertia(fn (Assert $p) => $p->where('setupProgress.ready_type', 'FR')->has('setupProgress.ready_types', 6)->where('productionSigning.type', 'FR')->where('deviceApproval.live', true));
    $this->get(route('company-setup.show', $this->tenant))->assertRedirect(route('invoices.create', ['type' => 'FR', ...$selection]));
    $ft->forceFill(['status' => FiscalSeriesStatus::Open])->save();
    $original = null;
    foreach ($types as $index => $code) {
        $this->travel(2)->minutes();
        $payload = ['document_type' => $code, 'document_date' => '2027-01-01', 'due_date' => null, 'currency_code' => 'AOA', 'establishment_public_id' => $site->public_id, 'customer_public_id' => null,
            'customer' => ['name' => 'Cliente', 'tax_identification_number' => '5411111111', 'country_code' => 'AO', 'address_line' => 'Luanda'], 'notes' => null,
            'lines' => [['operation_type' => 'TB', 'product_code' => 'SRV', 'product_description' => 'Serviço', 'quantity' => $code === 'FT' ? '10' : '1', 'unit_of_measure' => 'un', 'unit_price' => '100.00', 'discount_percentage' => '0', 'tax' => ['type' => 'IVA', 'code' => 'NOR', 'percentage' => '14', 'exemption_code' => null]]]];
        if (in_array($code, ['FR', 'TV', 'RG'], true)) {
            $payload += ['payment_method' => 'TB', 'payment_date' => '2027-01-01'];
        }
        if ($code === 'RG') {
            $payload['lines'] = [];
            $payload['settlements'] = [['document_public_id' => $original->public_id, 'amount' => '114.00']];
        }
        if ($code === 'GF') {
            $payload['lines'][0]['operation_date'] = '2027-01-01';
        }
        if (in_array($code, ['NC', 'ND'], true)) {
            $payload += ['references_document_public_id' => $original->public_id, 'adjustment_reason' => 'Rectificação do preço'];
            $payload['lines'][0]['reference_line_number'] = 1;
        }
        $this->post(route('invoices.store'), $payload)->assertSessionHasNoErrors()->assertRedirect();
        $draft = FiscalDocument::where('document_type', $code)->sole();
        $series = $site->fiscalSeries()->where('document_type', $code)->sole();
        if (in_array($code, ['FT', 'NC', 'RG'], true)) {
            expect(PosSeriesResolver::approvalGuidance($this->company, $series->document_type, $site))->toContain($code);
        }
        $this->get(route('invoices.edit', $draft))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('eligibleSeries.0.device', true)->where('eligibleSeries.0.establishment_public_id', $site->public_id));
        $context = ['company' => $this->company->public_id, 'draft' => $draft->public_id, 'revision' => $draft->revision, 'series' => $series->public_id];
        $begin = route('agt.device.challenge', 'issue');
        $end = route('agt.device.approve', 'issue');
        if ($restricted) {
            $this->actingAs($this->manager)->get(route('invoices.edit', $draft))->assertOk()
                ->assertInertia(fn (Assert $p) => $p->has('eligibleSeries', 0));
            $this->postJson($begin, $context)->assertForbidden();
            $this->postJson(route('agt.device.challenge', 'simulation'), $context)->assertForbidden();
            expect($draft->fresh()->document_no)->toBeNull()->and($series->fresh()->next_number)->toBe(1);
            $this->actingAs($signer);
        }
        if ($code !== 'FT') {
            $this->postJson($begin, [...$context, 'series' => $ft->public_id])->assertUnprocessable();
        }
        if ($code === 'TV') {
            $changed = deviceIntent('issue', $context);
            $draft->update(['payment_date' => '2026-12-31']);
            $this->postJson($end, $changed)->assertUnprocessable();
            $draft->update(['payment_date' => '2027-01-01']);
        }
        $proof = deviceIntent('simulation', $context);
        $this->postJson(route('agt.device.approve', 'simulation'), $proof)->assertOk()->assertJson(['simulation' => true, 'issued' => false, 'next' => 1]);
        $this->postJson($end, [...$proof, 'signature' => $proof['proof']])->assertUnprocessable();
        expect($draft->fresh()->document_no)->toBeNull()->and($series->fresh()->next_number)->toBe(1)->and(AgtSubmission::count())->toBe($index);
        Http::assertSentCount($requestCount + 2 * $index);
        if ($code === 'FR') {
            $context['passkey_id'] = $passkey->credential_id;
            $review = $this->postJson($begin, $context)->assertOk()->assertJsonPath('document_type', 'FR')->assertJsonPath('payment.date', '2027-01-01')->json();
            if ($restricted) {
                $this->postJson($end, [...$context, 'nonce' => $review['nonce'], 'confirmed' => true,
                    'proof' => deviceTestSign($review['proof_input']), 'signature' => deviceTestSign($review['signing_input']),
                    'assertion' => invoiceAssertion($authenticator, $review['proof_input'], 'valid', $this->manager)])
                    ->assertUnprocessable()->assertJsonValidationErrors('passkey_id');
                expect($draft->fresh()->document_no)->toBeNull()->and($series->fresh()->next_number)->toBe(1);
                $review = $this->postJson($begin, $context)->assertOk()->json();
            }
            $approval = [...$context, 'nonce' => $review['nonce'], 'confirmed' => true, 'proof' => deviceTestSign($review['proof_input']),
                'signature' => deviceTestSign($review['signing_input']), 'assertion' => invoiceAssertion($authenticator, $review['proof_input'], 'valid', $signer)];
        } else {
            $approval = deviceIntent('issue', $context);
        }
        $this->postJson($end, $approval)->assertOk()->assertJson(['issued' => true]);
        $submission = AgtSubmission::where('fiscal_document_id', $draft->id)->sole();
        $wire = json_decode($submission->request_body, true, flags: JSON_THROW_ON_ERROR)['documents'][0];
        expect($wire['documentType'])->toBe($code)->and($wire['documentNo'])->toBe($code.' '.$series->series_code.'/1')
            ->and($series->fresh()->next_number)->toBe(2);
        $document = $draft->fresh();
        $prints = app(FiscalDocumentPrints::class);
        $print = $prints->verified($document);
        $issuer = $print->issuer;
        expect($issuer['establishment'])->toBe($site->name)->and($issuer['address_line'])->toBe($site->address_line);
        [$header,$body,$signature] = explode('.', $wire['jwsDocumentSignature']);
        expect(openssl_verify($header.'.'.$body, base64_decode(strtr($signature, '-_', '+/')), openssl_pkey_get_details(deviceTestKey('company'))['key'], OPENSSL_ALGO_SHA256))->toBe(1);
        $signed = json_decode(base64_decode(strtr($body, '-_', '+/')), true);
        expect($signed['documentType'])->toBe($code)->and($signed['documentNo'])->toBe($wire['documentNo'])->and($signed['documentTotals'])->toBe($wire['documentTotals']);
        $reference = 'FE-'.implode('-', str_split(strtoupper(substr(hash('sha256', $wire['jwsDocumentSignature']), 0, 16)), 4));
        $canonical = app(CanonicalJson::class);
        $documentBody = app(FiscalDocumentPayloadBuilder::class)->document($document);
        expect($submission->request_body)->toContain($canonical->encode([...$documentBody, 'jwsDocumentSignature' => $wire['jwsDocumentSignature']]));
        $url = 'https://quiosqueagt.minfin.gov.ao/facturacao-eletronica/consultar-fe?emissor=5000000001&document='.rawurlencode($wire['documentNo']);
        $presenter = app(FiscalDocumentPresenter::class);
        $page = $presenter->forPrint($document, $print);
        expect($print->layout_version)->toBe('v11')
            ->and($issuer['signature_reference'])->toBe($reference)
            ->and($issuer['qr_version'])->toBe('8')
            ->and($page['authenticity'])->toMatchArray([
                'signature_reference' => $reference,
                'full_digest' => hash('sha256', $canonical->encode($documentBody)),
                'verification_url' => $url,
            ])
            ->and($page['authenticity']['qr_svg'])->toContain('viewBox="0 0 57 57"')
            ->and($page['footer_text'])->toStartWith($code === 'RG' ? 'Emitido por programa validado' : 'Processado por programa validado')
            ->and($page['company'])->not->toHaveKeys(['verification_url', 'signature_reference', 'qr_version'])
            ->and(json_encode($page, JSON_THROW_ON_ERROR))->not->toContain($wire['jwsDocumentSignature'], 'BEGIN PUBLIC KEY', 'BEGIN PRIVATE KEY');
        $pdf = $prints->pdf($document);
        expect($pdf)->toStartWith('%PDF-')->not->toContain($wire['jwsDocumentSignature']);
        if ($code === 'GF') {
            expect($wire['lines'][0]['operationDate'])->toBe('2027-01-01');
        }
        if ($code === 'RG') {
            expect($wire)->not->toHaveKey('lines');
            expect($wire['paymentReceipt']['sourceDocuments'][0]['sourceDocumentID']['OriginatingON'])->toBe($original->document_no);
        }
        if (in_array($code, ['NC', 'ND'], true)) {
            expect($wire['lines'][0]['referenceInfo'])->toMatchArray(['reference' => $original->document_no, 'referenceItemLineNo' => 1, 'reason' => $payload['adjustment_reason']])
                ->and($wire['lines'][0])->toHaveKey($code === 'NC' ? 'debitAmount' : 'creditAmount');
        }
        $submission->update(['next_attempt_at' => null]);
        (new SubmitAgtDocument($submission->id))->handle(app(AgtGateway::class));
        expect($submission->fresh()->status)->toBe(AgtSubmissionStatus::Received);
        $status = deviceIntent('status', ['company' => $this->company->public_id, 'submission' => $submission->public_id]);
        $this->postJson(route('agt.device.approve', 'status'), $status)->assertOk()->assertJson(['status' => 'valid']);
        $copy = $draft->fresh();
        expect($presenter->forPrint($copy, $prints->verified($copy))['authenticity'])->toBe($page['authenticity']);
        $original ??= $draft->fresh();
    }
    Http::assertSentCount($requestCount + 14);
    expect(AgtSubmission::count())->toBe(7)->and(count(array_unique($numbers)))->toBe(7);
    DB::table('fiscal_documents')->where('id', $original->id)->update(['document_jws' => $copy->getRawOriginal('document_jws')]);
    expect(fn () => $prints->pdf($original->fresh()))->toThrow(PrintRecordMismatch::class);
    if ($branch) {
        expect($hq->refresh()->next_number)->toBe(1);
        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/solicitarSerie') && $request['establishmentNumber'] !== '10');
    }
})->with(['head office' => [false, false], 'registered branch' => [true, false], 'selected branch administrator' => [true, true]]);

/** @return array<string,mixed> */
function inboxEntry(string $supplier): array
{
    return ['documentInfo' => ['documentNo' => 'FT SAMPLE/1', 'documentType' => 'FT', 'documentStatus' => 'N', 'supplierTaxRegistrationNumber' => $supplier,
        'documentDate' => '2026-12-15', 'documentTotals' => ['netTotal' => 100, 'taxPayable' => 14, 'grossTotal' => 114.05], 'unexpected' => 'private-raw'],
        'paymentList' => [['documentNo' => 'RG SAMPLE/1']], 'referenceList' => ['NC SAMPLE/1'], 'customerAcceptance' => 'N'];
}

test('an inbox passkey approval signs only the requested read and returns safe production comparisons', function (): void {
    Queue::fake();
    Http::fake([$this->endpoint => Http::response($this->listing), '*/listarFacturas' => function (Request $request) {
        $nif = $request['tipoListagem'] === 'EMITIDAS' ? '5000000001' : '5000000018';

        return Http::response(['documentListResult' => ['documentResultCount' => 1, 'documentResultList' => [inboxEntry($nif)]]]);
    }]);
    $series = enableTestFt();
    [$passkey,$authenticator] = invoicePasskey($this->manager);
    $this->get(route('agt.inbox'))->assertOk()->assertInertia(fn (Assert $p) => $p->component('Agt/Inbox')->where('connected', true)->where('start', '2026-12-01')->missing('lists'));
    $company = ['workspace_id' => $this->tenant->id, 'legal_entity_id' => $this->company->id, 'establishment_id' => $this->office->id, 'document_date' => '2026-12-15'];
    FiscalDocument::factory()->issued()->create([...$company, 'environment' => 'production', 'document_no' => 'FT SAMPLE/1', 'gross_total_minor' => 11405]);
    FiscalDocument::factory()->issued()->create([...$company, 'environment' => 'homologation', 'document_no' => 'FT TESTONLY/1']);
    FiscalDocument::factory()->issued()->create([...$company, 'environment' => 'production', 'document_no' => 'FT OUTSIDE/1', 'document_date' => '2026-11-15']);
    FiscalDocument::factory()->issued()->create(['environment' => 'production', 'document_no' => 'FT FOREIGN/1', 'document_date' => '2026-12-15']);
    $context = ['company' => $this->company->public_id, 'direction' => 'BOTH', 'start' => '2026-12-01', 'end' => '2026-12-28', 'page' => 0, 'passkey_id' => $passkey->credential_id];
    $review = $this->postJson(route('agt.device.challenge', 'inbox'), $context)->assertOk()->json();
    $intent = [...$context, 'nonce' => $review['nonce'], 'confirmed' => true, 'proof' => deviceTestSign($review['proof_input']),
        'signature' => deviceTestSign($review['signing_input']), 'assertion' => invoiceAssertion($authenticator, $review['proof_input'], 'valid')];
    $url = route('agt.device.approve', 'inbox');
    $this->postJson($url, $intent)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('inbox.lists.EMITIDAS.rows.0.gross', 11405)->assertJsonPath('inbox.lists.RECEBIDAS.rows.0.supplier', '5000000018')
        ->assertJsonPath('inbox.lists.RECEBIDAS.rows.0.payments.0', 'RG SAMPLE/1')->assertJsonPath('inbox.lists.EMITIDAS.rows.0.references.0', 'NC SAMPLE/1')
        ->assertJsonCount(1, 'inbox.local')->assertJsonPath('inbox.local.0.number', 'FT SAMPLE/1')
        ->assertDontSee('private-raw')->assertDontSee('sample-password')->assertDontSee('jwsSignature');
    $this->postJson($url, $intent)->assertUnprocessable();
    Http::assertSentCount(3);
    foreach (['EMITIDAS', 'RECEBIDAS'] as $direction) {
        Http::assertSent(fn (Request $r) => $r->url() === DeviceProducer::BASE.'/listarFacturas' && $r['tipoListagem'] === $direction
            && $r['taxRegistrationNumber'] === '5000000001' && $r['queryStartDate'] === '2026-12-01' && $r['queryEndDate'] === '2026-12-28'
            && $r['page'] === 0 && $r['size'] === 10 && ! isset($r['documents']) && str_starts_with($r['jwsSignature'], $review['signing_input'].'.'));
    }
    expect($series->fresh()->next_number)->toBe(1)->and(FiscalDocument::count())->toBe(4)->and(AgtSubmission::count())->toBe(0);
    Queue::assertNothingPushed();
});

test('inbox approval rejects changes in scope, company, page, period and credentials before contacting AGT', function (): void {
    Http::fake([$this->endpoint => Http::response($this->listing)]);
    enableTestFt();
    $context = ['company' => $this->company->public_id, 'direction' => 'EMITIDAS', 'start' => '2026-12-01', 'end' => '2026-12-28', 'page' => 0];
    $begin = route('agt.device.challenge', 'inbox');
    foreach ([['company' => 'wrong'], ['direction' => 'write'], ['page' => -1], ['start' => '2026-01-01'], ['end' => '2027-01-01'], ['start' => '2026-12-29'], ['nif' => 'other']] as $invalid) {
        $this->postJson($begin, [...$context, ...$invalid])->assertUnprocessable();
    }
    foreach ([['page' => 1], ['direction' => 'RECEBIDAS'], ['start' => '2026-12-02'], ['signature' => deviceTestSign('unrelated')]] as $changed) {
        $this->postJson(route('agt.device.approve', 'inbox'), [...deviceIntent('inbox', $context), ...$changed])->assertUnprocessable();
    }
    Http::assertSentCount(1);
});

test('inbox distinguishes empty, incomplete, refused and out-of-scope responses without leaking data', function (): void {
    $good = inboxEntry('5000000001');
    $sequence = Http::sequence()->push(['documentResultCount' => 0, 'documentResultList' => []])
        ->push(['documentResultCount' => 1, 'documentResultList' => [inboxEntry('5000000002')]])
        ->push(['documentResultCount' => 1, 'documentResultList' => []])
        ->push(['errorList' => [['errorCode' => 'E39', 'errorDescription' => 'raw-error']]], 422)
        ->push(['documentResultCount' => 1, 'documentResultList' => [array_replace_recursive($good, ['documentInfo' => ['documentDate' => '2025-01-01']])]])
        ->push(['documentResultCount' => 1, 'documentResultList' => [array_replace_recursive($good, ['documentInfo' => ['documentTotals' => ['grossTotal' => '9.999']]])]])
        ->push(['documentResultCount' => 12, 'documentResultList' => [$good]]);
    Http::fake([$this->endpoint => Http::response($this->listing), '*/listarFacturas' => $sequence]);
    enableTestFt();
    $context = ['company' => $this->company->public_id, 'direction' => 'EMITIDAS', 'start' => '2026-12-01', 'end' => '2026-12-28', 'page' => 0];
    foreach (range(0, 6) as $index) {
        $answer = $this->postJson(route('agt.device.approve', 'inbox'), deviceIntent('inbox', $context))->assertOk()->assertDontSee('raw-error');
        if ($index === 0) {
            $answer->assertJsonPath('inbox.lists.EMITIDAS.total', 0);
        } elseif ($index === 6) {
            $answer->assertJsonPath('inbox.lists.EMITIDAS.more', true);
        } else {
            $answer->assertJsonStructure(['inbox' => ['lists' => ['EMITIDAS' => ['error']]]])->assertJsonMissingPath('inbox.local');
        }
    }
    Http::assertSentCount(8);
});

test('loss of workspace authority stops the inbox even after reviewing a valid request', function (): void {
    Http::fake([$this->endpoint => Http::response($this->listing)]);
    enableTestFt();
    $context = ['company' => $this->company->public_id, 'direction' => 'RECEBIDAS', 'start' => '2026-12-01', 'end' => '2026-12-28', 'page' => 1];
    $intent = deviceIntent('inbox', $context);
    $this->manager->workspaceMemberships()->where('workspace_id', $this->tenant->id)->update(['role' => 'viewer']);
    $this->get(route('agt.inbox'))->assertForbidden();
    $this->postJson(route('agt.device.approve', 'inbox'), $intent)->assertForbidden();
    Http::assertSentCount(1);
});

test('inbox accepts explicit zero counts and rejects ambiguous success bodies with safe diagnostic labels', function (): void {
    $item = inboxEntry('5000000001');
    $sequence = Http::sequence()->push(['documentResultCount' => 0])
        ->push(['documentListResult' => ['documentResultCount' => '0', 'documentResultList' => null]])
        ->push(['documentListResult' => [$item], 'documentResultCount' => 1])
        ->push(['documentResultList' => [$item['documentInfo']], 'documentResultCount' => 1])
        ->push(['unexpected-secret-field' => 'private-body', 'page' => 0])
        ->push(['documentResultCount' => 0, 'documentResultList' => [$item]])
        ->push(['documentResultCount' => 1, 'documentResultList' => [['documentInfo' => ['documentNo' => 'private-body']]]])
        ->push('<html>private-body</html>');
    Http::fake([$this->endpoint => Http::response($this->listing), '*/listarFacturas' => $sequence]);
    enableTestFt();
    $context = ['company' => $this->company->public_id, 'direction' => 'EMITIDAS', 'start' => '2026-12-01', 'end' => '2026-12-28', 'page' => 0];
    foreach ([0, 0, 1, 1, 'L04', 'L05', 'L07', 'L01'] as $expected) {
        $answer = $this->postJson(route('agt.device.approve', 'inbox'), deviceIntent('inbox', $context))->assertOk()->assertDontSee('private-body')->assertDontSee('unexpected-secret-field');
        if (is_int($expected)) {
            $answer->assertJsonPath('inbox.lists.EMITIDAS.total', $expected);
        } else {
            expect($answer->json('inbox.lists.EMITIDAS.error'))->toContain($expected);
            $answer->assertJsonMissingPath('inbox.local');
        }
    }
});

test('inbox reads wrapped list results and distinguishes upstream faults from explicit zeroes', function (): void {
    $item = inboxEntry('5000000002');
    $sequence = Http::sequence()->push(['listarFacturasResponse' => ['return' => ['documentListResult' => ['documentResultCount' => '0']]]])
        ->push(['DocumentListResult' => ['DocumentResultCount' => 1, 'DocumentResultList' => [$item]]])
        ->push(['fault' => ['code' => 'E08', 'message' => 'private-body']])
        ->push(['data' => ['errorList' => [['errorCode' => 'E39']], 'documentResultCount' => 0]])
        ->push(['result' => ['documentResultCount' => 0, 'documentResultList' => [$item]]])
        ->push(['response' => ['unexpected-secret-field' => 'private-body']]);
    Http::fake([$this->endpoint => Http::response($this->listing), '*/listarFacturas' => $sequence]);
    enableTestFt();
    $context = ['company' => $this->company->public_id, 'direction' => 'RECEBIDAS', 'start' => '2026-12-01', 'end' => '2026-12-28', 'page' => 0];
    foreach ([0, 1, 'E08', 'E39', 'L05', 'L04'] as $expected) {
        $answer = $this->postJson(route('agt.device.approve', 'inbox'), deviceIntent('inbox', $context))->assertOk()->assertDontSee('private-body')->assertDontSee('unexpected-secret-field');
        if (is_int($expected)) {
            $answer->assertJsonPath('inbox.lists.RECEBIDAS.total', $expected);
        } else {
            expect($answer->json('inbox.lists.RECEBIDAS.error'))->toContain($expected);
        }
    }
});

test('inbox interprets production status results, paged totals and partial records without inventing values', function (): void {
    $record = inboxEntry('5000000002');
    $document = $record['documentInfo'];
    $summary = array_diff_key($document, array_flip(['supplierTaxRegistrationNumber', 'documentTotals'])) + ['netTotal' => '100.00'];
    $page = static fn (int $count, array $list, string $total): array => ['statusResult' => [
        'documentResultCount' => $count, 'requestErrorList' => [''],
        'resultEntryList' => array_map(static fn (array $entry): array => ['documentEntryResult' => $entry], $list),
        'paginator' => ['numeroPaginas' => '0', 'totalElementos' => $total, 'totalPaginas' => '1'],
    ]];
    $sequence = Http::sequence()->push(['statusResult' => ['documentResultCount' => 0, 'requestErrorList' => ['']], 'paginator' => ['totalElementos' => '0']])
        ->push($page(1, [$record], '1'))->push($page(1, [$document], '1'))->push($page(1, [[$summary]], '1'))
        ->push($page(10, array_fill(0, 10, $document), '12'))
        ->push($page(1, [$document], '2'))->push($page(1, [$document], '0'))
        ->push(['statusResult' => ['documentResultCount' => 0, 'requestErrorList' => ['private-error']]])
        ->push($page(1, [['customerTaxID' => '5000000099'] + $document], '1'));
    Http::fake([$this->endpoint => Http::response($this->listing), '*/listarFacturas' => $sequence]);
    enableTestFt();
    $context = ['company' => $this->company->public_id, 'direction' => 'RECEBIDAS', 'start' => '2026-12-01', 'end' => '2026-12-28', 'page' => 0];
    $read = fn () => $this->postJson(route('agt.device.approve', 'inbox'), deviceIntent('inbox', $context))->assertOk()->assertDontSee('private-error')->assertDontSee('private-raw');
    $key = 'inbox.lists.RECEBIDAS.';
    $read()->assertJsonPath($key.'total', 0);
    $read()->assertJsonPath($key.'rows.0.gross', 11405)->assertJsonPath($key.'rows.0.acceptance', 'N');
    $read()->assertJsonPath($key.'rows.0.supplier', '5000000002')->assertJsonPath($key.'rows.0.summary', false);
    $read()->assertJsonPath($key.'rows.0.summary', true)->assertJsonPath($key.'rows.0.net', 10000)->assertJsonPath($key.'rows.0.gross', null)->assertJsonPath($key.'rows.0.supplier', '');
    $read()->assertJsonPath($key.'total', 12)->assertJsonPath($key.'more', true);
    for ($i = 0; $i < 4; $i++) {
        $read()->assertJsonStructure(['inbox' => ['lists' => ['RECEBIDAS' => ['error']]]])->assertJsonMissingPath($key.'rows');
    }
});

/** @return array{documentEntryResult: array<string, string>} */
function inboxProductionEntry(string $supplier, string $buyer, int $sequence = 1): array
{
    return ['documentEntryResult' => [
        'documentNo' => 'FT DEMO/'.$sequence, 'documentType' => 'FT', 'documentStatus' => 'N',
        'documentDate' => '2026-09-30', 'taxRegistrationNumber' => $supplier, 'customerTaxId' => $buyer,
        'netTotal' => '100.00', 'taxPayable' => '14.00', 'grossTotal' => '114.00', 'emitterName' => 'unverified-name',
    ]];
}

test('the inbox binds production buyers and suppliers and retrieves only distinct received supplier names after approval', function (): void {
    config(['agt.nif_lookup_enabled' => true]);
    Queue::fake();
    $nif = '5000000001';
    $bank = '5000000018';
    $trader = '000000001LA123';
    $directory = 'https://sifp.minfin.gov.ao/sigt/contribuinte/consultarNIF/v5/obter';
    Http::fake([
        $this->endpoint => Http::response($this->listing),
        '*/listarFacturas' => function (Request $request) use ($nif, $bank, $trader) {
            $entries = $request['tipoListagem'] === 'EMITIDAS'
                ? [inboxProductionEntry($nif, '5000000088')]
                : [inboxProductionEntry($bank, $nif), inboxProductionEntry($bank, $nif, 2), inboxProductionEntry($trader, $nif, 3)];
            $count = count($entries);

            return Http::response(['statusResult' => ['documentResultCount' => $count, 'requestErrorList' => [''], 'resultEntryList' => $entries],
                'paginator' => ['totalElementos' => (string) $count]]);
        },
        $directory.'*' => function (Request $request) use ($bank, $trader, $directory) {
            $supplier = $request['numeroDocumento'];
            expect($supplier)->toBeIn([$bank, $trader])
                ->and($request->method())->toBe('GET')
                ->and($request->url())->toBe($directory.'?tipoDocumento=NIF&numeroDocumento='.$supplier)
                ->and($request->body())->toBe('')
                ->and($request->hasHeader('Authorization', 'Basic '.base64_encode('sample-producer:sample-password')))->toBeTrue();

            return Http::response(['ObterContribuinte' => ['mensagem' => 'Consulta realizada com sucesso.', 'contribuinte' => [
                'nome' => $supplier === $bank ? ' Banco de Exemplo ' : 'Oficina de teste',
                'numeroNIF' => $supplier, 'regimeIva' => 'SIMP', 'estadoContribuinte' => 'A', 'private' => 'directory-private',
            ]]]);
        },
    ]);
    $series = enableTestFt();
    $context = ['company' => $this->company->public_id, 'direction' => 'BOTH', 'start' => '2026-09-01', 'end' => '2026-09-30', 'page' => 0];
    $intent = deviceIntent('inbox', $context);
    Http::assertSentCount(1);
    $approved = $this->postJson(route('agt.device.approve', 'inbox'), $intent)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('inbox.lists.EMITIDAS.rows.0.supplier', $nif)->assertJsonMissingPath('inbox.lists.EMITIDAS.rows.0.supplierName')
        ->assertJsonMissingPath('inbox.lists.EMITIDAS.rows.0.expense')
        ->assertJsonPath('inbox.lists.RECEBIDAS.rows.0.expense.state', 'ready')
        ->assertJsonPath('inbox.lists.RECEBIDAS.rows.0.supplier', $bank)->assertJsonPath('inbox.lists.RECEBIDAS.rows.0.summary', false)
        ->assertJsonPath('inbox.lists.RECEBIDAS.rows.0.supplierName', 'Banco de Exemplo')
        ->assertJsonPath('inbox.lists.RECEBIDAS.rows.1.supplierName', 'Banco de Exemplo')
        ->assertJsonPath('inbox.lists.RECEBIDAS.rows.2.supplier', $trader)
        ->assertJsonPath('inbox.lists.RECEBIDAS.rows.2.supplierName', 'Oficina de teste')
        ->assertDontSee('directory-private')->assertDontSee('SIMP')->assertDontSee('unverified-name')->assertDontSee('sample-password');
    $this->assertDatabaseCount('expenses', 0)->assertDatabaseCount('suppliers', 0);
    $this->postJson(route('expenses.store'), [
        'confirmed' => true, 'items' => array_map(static fn (array $row): array => ['token' => $row['expense']['token'], 'category' => 'services'], $approved->json('inbox.lists.RECEBIDAS.rows')),
    ])->assertOk()->assertJsonCount(3, 'expenses');
    $this->assertDatabaseCount('expenses', 3)->assertDatabaseCount('suppliers', 2)
        ->assertDatabaseHas('suppliers', ['tax_identification_number' => $bank, 'name' => 'Banco de Exemplo']);
    Http::assertSentCount(5);
    expect($series->refresh()->next_number)->toBe(1)->and(FiscalDocument::count())->toBe(0)->and(AgtSubmission::count())->toBe(0);
    $this->assertDatabaseCount('customers', 0);
    Queue::assertNothingPushed();
});

test('the inbox rejects mismatched or conflicting identities before a supplier lookup', function (): void {
    config(['agt.nif_lookup_enabled' => true]);
    $valid = inboxProductionEntry('5000000018', '5000000001');
    $invalid = inboxProductionEntry('5000000018', '5000000088');
    $inputs = [
        [$valid, $invalid],
        [array_replace_recursive($valid, ['documentEntryResult' => ['customerTaxID' => '5000000021']])],
        [array_replace_recursive($valid, ['documentEntryResult' => ['supplierTaxRegistrationNumber' => '5000000021']])],
        [array_replace_recursive($valid, ['documentEntryResult' => ['issuerTaxRegistrationNumber' => '5000000021']])],
    ];
    $sequence = Http::sequence();
    foreach ($inputs as $entries) {
        $sequence->push(['statusResult' => ['documentResultCount' => count($entries), 'resultEntryList' => $entries]]);
    }
    Http::fake([$this->endpoint => Http::response($this->listing), '*/listarFacturas' => $sequence]);
    enableTestFt();
    $context = ['company' => $this->company->public_id, 'direction' => 'RECEBIDAS', 'start' => '2026-09-01', 'end' => '2026-09-30', 'page' => 0];
    foreach ($inputs as $entries) {
        $this->postJson(route('agt.device.approve', 'inbox'), deviceIntent('inbox', $context))->assertOk()
            ->assertJsonMissingPath('inbox.lists.RECEBIDAS.rows')->assertJsonStructure(['inbox' => ['lists' => ['RECEBIDAS' => ['error']]]])
            ->assertDontSee('5000000018')->assertDontSee('5000000088');
    }
    Http::assertSentCount(1 + count($inputs));
});

test('the inbox keeps receipts when names are unavailable and never looks up an unbound taxpayer', function (): void {
    config(['agt.nif_lookup_enabled' => true]);
    $buyer = '5000000001';
    $entries = [];
    foreach (['5000000021', '5000000022', '5000000023', '5000000024', '5000000025', '5000000026', '9999999999', 'FOREIGN', '5000000027'] as $index => $supplier) {
        $entries[] = inboxProductionEntry($supplier, $buyer, $index + 1);
    }
    $entries[1]['documentEntryResult']['documentConfirmStatus'] = 'R';
    $entries[2]['customerAcceptance'] = 'R';
    $entries[2]['documentEntryResult']['customerAcceptance'] = 'V';
    $entries[3]['documentConfirmStatus'] = 'R';
    $entries[3]['documentEntryResult']['documentConfirmStatus'] = '';
    unset($entries[8]['documentEntryResult']['customerTaxId']);
    $entries[] = inboxProductionEntry('', $buyer, 10);
    $response = ['taxRegistrationNumber' => $buyer, 'statusResult' => ['documentResultCount' => 10, 'resultEntryList' => $entries]];
    $lookedUp = [];
    Http::fake([
        $this->endpoint => Http::response($this->listing),
        '*/listarFacturas' => Http::response($response),
        '*/consultarNIF/v5/obter*' => function (Request $request) use (&$lookedUp) {
            $supplier = $request['numeroDocumento'];
            $lookedUp[] = $supplier;

            return match ($supplier) {
                '5000000021' => Http::failedConnection()($request),
                '5000000022' => Http::response('not JSON'),
                '5000000023' => Http::response('', 302, ['Location' => 'https://example.test/other']),
                '5000000024' => Http::response('rate limited', 429),
                '5000000025', '5000000026' => Http::response(['ObterContribuinte' => ['mensagem' => 'Consulta realizada com sucesso.', 'contribuinte' => [
                    'nome' => $supplier === '5000000026' ? 'Nome confirmado' : 'mismatched-name',
                    'numeroNIF' => '5000000026', 'estadoContribuinte' => 'A',
                ]]]),
            };
        },
    ]);
    enableTestFt();
    $context = ['company' => $this->company->public_id, 'direction' => 'RECEBIDAS', 'start' => '2026-09-01', 'end' => '2026-09-30', 'page' => 0];
    $response = $this->postJson(route('agt.device.approve', 'inbox'), deviceIntent('inbox', $context))->assertOk()
        ->assertJsonCount(10, 'inbox.lists.RECEBIDAS.rows')
        ->assertJsonPath('inbox.lists.RECEBIDAS.rows.1.acceptance', 'R')
        ->assertJsonPath('inbox.lists.RECEBIDAS.rows.1.expense.state', 'unavailable')
        ->assertJsonMissingPath('inbox.lists.RECEBIDAS.rows.1.expense.token')
        ->assertJsonPath('inbox.lists.RECEBIDAS.rows.2.acceptance', 'R')
        ->assertJsonMissingPath('inbox.lists.RECEBIDAS.rows.2.expense.token')
        ->assertJsonPath('inbox.lists.RECEBIDAS.rows.3.acceptance', 'R')
        ->assertJsonMissingPath('inbox.lists.RECEBIDAS.rows.3.expense.token')
        ->assertJsonPath('inbox.lists.RECEBIDAS.rows.5.supplierName', 'Nome confirmado')
        ->assertJsonPath('inbox.lists.RECEBIDAS.rows.8.supplier', '')
        ->assertJsonPath('inbox.lists.RECEBIDAS.rows.9.summary', true)
        ->assertDontSee('mismatched-name')->assertDontSee('unverified-name')->assertDontSee('5000000027');
    foreach ([0, 1, 2, 3, 4, 6, 7, 8, 9] as $index) {
        $response->assertJsonMissingPath('inbox.lists.RECEBIDAS.rows.'.$index.'.supplierName');
    }
    config(['agt.nif_lookup_enabled' => false]);
    $this->postJson(route('agt.device.approve', 'inbox'), deviceIntent('inbox', $context))->assertOk()
        ->assertJsonPath('inbox.lists.RECEBIDAS.rows.5.supplier', '5000000026')->assertDontSee('supplierName');
    expect($lookedUp)->toEqualCanonicalizing(['5000000021', '5000000022', '5000000023', '5000000024', '5000000025', '5000000026']);
});

/** @return array<string,mixed> */
function detailResponse(): array
{
    return ['taxRegistrationNumber' => '5000000001', 'statusFEResult' => [
        'documentNo' => 'FT DEMO/1', 'validationStatus' => 'V', 'customerAcceptance' => 'N',
        'documents' => [[...inboxProductionEntry('5000000018', '5000000001')['documentEntryResult'],
            'companyName' => 'Empresa', 'jwsDocumentSignature' => 'private-raw',
            'lines' => [['productCode' => 'S01', 'productDescription' => 'Serviço de manutenção', 'quantity' => '2.5', 'unitPrice' => 40,
                'unitOfMeasure' => 'un', 'creditAmount' => 100, 'taxes' => [['taxType' => 'IVA', 'taxCode' => 'NOR', 'taxPercentage' => 14, 'taxContribution' => '14.00']]]],
        ]], 'referenceList' => [['documentNo' => 'NC TESTE/4']], 'paymentList' => ['RG REC/3'],
    ]];
}

test('device approved detail uses only consultarFactura and never reserves, imports, accepts or issues', function (): void {
    Queue::fake();
    Http::fake([$this->endpoint => Http::response($this->listing), '*/consultarFactura' => Http::response(detailResponse())]);
    $series = enableTestFt();
    [$passkey,$authenticator] = invoicePasskey($this->manager);
    $context = ['company' => $this->company->public_id, 'issuer' => '5000000018', 'number' => 'FT DEMO/1', 'passkey_id' => $passkey->credential_id];
    $review = $this->postJson(route('agt.device.challenge', 'detail'), $context)->assertOk()->assertJsonPath('direction', 'RECEBIDAS')
        ->assertJsonPath('issuer', '5000000018')->assertJsonPath('nif', '5000000001')->json();
    expect($review['signing_input'])->toEqual(app(OpenSslJwsSigner::class)->signingInput(['documentNo' => 'FT DEMO/1', 'taxRegistrationNumber' => '5000000001']));
    Http::assertSentCount(1);
    $intent = [...$context, 'nonce' => $review['nonce'], 'confirmed' => true, 'proof' => deviceTestSign($review['proof_input']),
        'signature' => deviceTestSign($review['signing_input']), 'assertion' => invoiceAssertion($authenticator, $review['proof_input'], 'valid')];
    $url = route('agt.device.approve', 'detail');
    $response = $this->postJson($url, $intent)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('detail.direction', 'RECEBIDAS')->assertJsonPath('detail.row.lines.0.net', 10000)
        ->assertJsonPath('detail.row.lines.0.taxes.0.amount', 1400)->assertJsonPath('detail.row.lines.0.quantity', '2.5')
        ->assertJsonPath('detail.row.gross', 11400)->assertJsonPath('detail.row.supplier', '5000000018')
        ->assertJsonPath('detail.row.references.0', 'NC TESTE/4')->assertJsonPath('detail.row.payments.0', 'RG REC/3')
        ->assertJsonPath('detail.row.expense.state', 'ready')->assertJsonPath('detail.row.history.revision', 0)
        ->assertDontSee('private-raw')->assertDontSee('sample-password')->assertDontSee('jwsSignature');
    $this->postJson($url, $intent)->assertJsonValidationErrors('approval');
    Http::assertSent(function (Request $request) use ($review): bool {
        if ($request->url() !== DeviceProducer::BASE.'/consultarFactura') {
            return false;
        }
        expect($request->method())->toBe('POST')->and($request['documentNo'])->toBe('FT DEMO/1')
            ->and($request['taxRegistrationNumber'])->toBe('5000000001')
            ->and($request['jwsSignature'])->toStartWith($review['signing_input'].'.')
            ->and($request->data())->not->toHaveKeys(['action', 'deductAllVAT', 'documents', 'taxpayer_public', 'issuer', 'invoiceNo'])
            ->and(array_keys($request->data()))->toEqualCanonicalizing(['documentNo', 'taxRegistrationNumber', 'schemaVersion', 'softwareInfo', 'submissionUUID', 'submissionTimeStamp', 'jwsSignature']);

        return true;
    });
    Http::assertSentCount(2);
    $this->assertDatabaseCount('agt_inbox_records', 0);
    $this->assertDatabaseCount('expenses', 0);
    $this->assertDatabaseCount('suppliers', 0);
    expect(FiscalDocument::count())->toBe(0)->and(AgtSubmission::count())->toBe(0)->and($series->fresh()->next_number)->toBe(1);
    Queue::assertNothingPushed();
});

test('the detail approval cannot be repurposed or have its issuer or number edited', function (): void {
    Http::fake([$this->endpoint => Http::response($this->listing)]);
    enableTestFt();
    $context = ['company' => $this->company->public_id, 'issuer' => '5000000018', 'number' => 'FT DEMO/1'];
    foreach ([['issuer' => '5000000045'], ['number' => 'FT DEMO/2'], ['signature' => deviceTestSign('other')], ['confirmed' => false]] as $mutation) {
        $intent = deviceIntent('detail', $context);
        $this->postJson(route('agt.device.approve', 'detail'), [...$intent, ...$mutation])->assertUnprocessable();
    }
    foreach ([['number' => 'FT DEMO/000'], ['number' => 'FT http://elsewhere.test/1'], ['issuer' => '9999999999'], ['action' => 'C'], ['draft' => 'no'], ['issuer' => ['invalid']]] as $mutation) {
        $this->postJson(route('agt.device.challenge', 'detail'), [...$context, ...$mutation])->assertUnprocessable();
    }
    $this->postJson(route('agt.device.approve', 'issue'), deviceIntent('detail', $context))->assertUnprocessable();
    Http::assertSentCount(1);
});

test('invoice detail never reveals unrelated, ambiguous or incomplete identities', function (): void {
    $payload = detailResponse();
    $conflict = $payload['statusFEResult']['documents'][0];
    $sequence = Http::sequence();
    foreach ([['taxRegistrationNumber' => '5000000020'], ['customerTaxId' => '5000000099'], ['customerTaxID' => '5000000099'],
        ['documentNo' => 'FT FORA/4'], ['customerTaxId' => null], ['documentType' => 'RG'], ['supplierTaxRegistrationNumber' => '5000000020']] as $mutation) {
        $sequence->push(array_replace_recursive($payload, ['statusFEResult' => ['documents' => [$mutation]]]));
    }
    $sequence->push(array_replace_recursive($payload, ['statusFEResult' => ['documents' => [$conflict, $conflict]]]));
    $sequence->push(['errorList' => [['idError' => 'E93', 'descriptionError' => 'private-raw']]], 400);
    $sequence->push('{"statusFEResult":{},"statusFEResult":{}}');
    Http::fake([$this->endpoint => Http::response($this->listing), '*/consultarFactura' => $sequence]);
    enableTestFt();
    $context = ['company' => $this->company->public_id, 'issuer' => '5000000018', 'number' => 'FT DEMO/1'];
    foreach (range(1, 10) as $i) {
        $response = $this->postJson(route('agt.device.approve', 'detail'), deviceIntent('detail', $context))->assertJsonValidationErrors('approval')
            ->assertJsonMissingPath('detail')->assertDontSee('private-raw')->assertDontSee('5000000020')->assertDontSee('5000000099');
        if ($i === 9) {
            $response->assertSee('E93');
        }
    }
    Http::assertSentCount(11);
});

test('a later cancellation, correction or rejection is kept read-only and an external sale cannot become a purchase', function (): void {
    $payload = detailResponse();
    $cancellation = $payload;
    $cancellation['statusFEResult']['documents'][] = [...$payload['statusFEResult']['documents'][0], 'documentStatus' => 'A'];
    $correction = array_replace_recursive($payload, ['statusFEResult' => ['documents' => [['documentStatus' => 'C', 'rejectedDocumentNo' => 'FT DEMO/0']]]]);
    $rejected = array_replace_recursive($payload, ['statusFEResult' => ['customerAcceptance' => 'R']]);
    $sale = array_replace_recursive($payload, ['statusFEResult' => ['documents' => [['taxRegistrationNumber' => '5000000001', 'customerTaxId' => '5000000018']]]]);
    Http::fake([$this->endpoint => Http::response($this->listing), '*/consultarFactura' => Http::sequence()->push($cancellation)->push($correction)->push($rejected)->push($sale)]);
    enableTestFt();
    foreach (['A', 'C', 'N', 'N'] as $i => $status) {
        $context = ['company' => $this->company->public_id, 'issuer' => $i === 3 ? '5000000001' : '5000000018', 'number' => 'FT DEMO/1'];
        $response = $this->postJson(route('agt.device.approve', 'detail'), deviceIntent('detail', $context))->assertOk()
            ->assertJsonPath('detail.row.status', $status)->assertJsonMissingPath('detail.row.expense.token');
        if ($i === 3) {
            $response->assertJsonPath('detail.direction', 'EMITIDAS')->assertJsonMissingPath('detail.row.expense');
        } else {
            $response->assertJsonPath('detail.row.expense.state', 'unavailable');
        }
    }
    $this->assertDatabaseCount('expenses', 0);
    Http::assertSentCount(5);
});

test('detail respects outer cancellation and treats absent links as unknown while rejecting ambiguous details', function (): void {
    $payload = detailResponse();
    $entry = $payload['statusFEResult']['documents'][0];
    $valid = ['statusResult' => ['document' => ['documentInfo' => $entry]]];
    $sequence = Http::sequence()
        ->push(['cancelled' => true, ...$payload])
        ->push($valid)
        ->push(['documentStatus' => 'A', ...$payload]);
    $invalid = [
        ['statusResult' => ['documentInfo' => ['privateSupplierName' => 'private-raw', ...$entry, 'taxRegistrationNumber' => null]], 'taxRegistrationNumber' => '5000000001'],
        ['cancelled' => 'false', ...$valid],
        ['validationStatus' => 'R', ...$valid],
        ['documentStatus' => 'C', ...$valid],
        ['statusResult' => ['documents' => [$entry], 'document' => $entry]],
        ['errorList' => [['idError' => 'E94', 'descriptionError' => 'private-error']], ...$payload],
        ['statusResult' => ['documentInfo' => [...$entry, 'referenceList' => [['documentNo' => 'private-note']]], 'referenceList' => ['NC DEMO/2']]],
        ['statusResult' => ['document' => [...$entry, 'lines' => [['productCode' => 'private-code', 'quantity' => []]]]]],
        ['statusResult' => ['document' => [...$entry, 'grossTotal' => '11.005']]],
    ];
    foreach ($invalid as $bad) {
        $sequence->push($bad);
    }
    Http::fake([$this->endpoint => Http::response($this->listing), '*/consultarFactura' => $sequence]);
    enableTestFt();
    $context = ['company' => $this->company->public_id, 'issuer' => '5000000018', 'number' => 'FT DEMO/1'];
    $fetch = fn () => $this->postJson(route('agt.device.approve', 'detail'), deviceIntent('detail', $context));
    $fetch()->assertOk()->assertJsonPath('detail.row.status', 'A')->assertJsonMissingPath('detail.row.expense.token');
    $fetch()->assertOk()->assertJsonPath('detail.row.status', 'N')->assertJsonMissingPath('detail.row.references')->assertJsonMissingPath('detail.row.payments');
    $fetch()->assertOk()->assertJsonPath('detail.row.status', 'A')->assertJsonMissingPath('detail.row.expense.token');
    $this->travel(61)->seconds();
    foreach ($invalid as $i => $bad) {
        $error = $fetch()->assertJsonValidationErrors('approval')->assertJsonMissingPath('detail')
            ->assertDontSee('private-')->assertDontSee('privateSupplierName')->assertDontSee('5000000018')->assertDontSee('5000000001');
        if ($i === 0) {
            $error->assertSee('D03')->assertSee('documentInfo');
        }
    }
    Http::assertSentCount(count($invalid) + 4);
    foreach (['fiscal_documents', 'expenses', 'suppliers', 'agt_submissions', 'agt_inbox_records'] as $table) {
        $this->assertDatabaseCount($table, 0);
    }
});

test('encoded AGT details retain separate validation, correction and annulment states and exact private content boundaries', function (): void {
    Queue::fake();
    $entry = detailResponse()['statusFEResult']['documents'][0];
    $envelope = ['documentNo' => 'FT DEMO/1', 'documentStatus' => 'V', 'documentStatusList' => ['']];
    $batch = ['taxRegistrationNumber' => '5000000018', 'documents' => [[...$entry, 'taxRegistrationNumber' => null, 'documentStatus' => 'C']]];
    $sequence = Http::sequence()
        ->push([...$envelope, 'document' => json_encode($entry)])
        ->push([...$envelope, 'documentStatus' => 'P', 'document' => base64_encode(json_encode($batch))])
        ->push([...$envelope, 'documentStatus' => 'A', 'document' => json_encode([$entry])])
        ->push([...$envelope, 'document' => json_encode(json_encode($entry)), 'documentStatusList' => [['documentNo' => 'FT DEMO/1', 'documentStatus' => 'V']]])
        ->push([...$envelope, 'document' => "\xEF\xBB\xBF".json_encode([...$entry, 'documentNo' => 'DEMO/1']), 'documentStatusList' => []]);
    Http::fake([$this->endpoint => Http::response($this->listing), '*/consultarFactura' => $sequence]);
    $series = enableTestFt();
    $context = ['company' => $this->company->public_id, 'issuer' => '5000000018', 'number' => 'FT DEMO/1'];
    foreach ([['V', 'N'], ['P', 'C'], [null, 'A'], ['V', 'N'], ['V', 'N']] as [$valid, $status]) {
        $response = $this->postJson(route('agt.device.approve', 'detail'), deviceIntent('detail', $context))->assertOk()
            ->assertJsonPath('detail.row.status', $status)->assertJsonPath('detail.row.validation', $valid)
            ->assertJsonPath('detail.row.buyer', '5000000001')->assertJsonPath('detail.row.supplier', '5000000018')
            ->assertJsonPath('detail.row.lines.0.taxes.0.amount', 1400)->assertJsonMissingPath('detail.row.listingToken')
            ->assertDontSee('private-raw')->assertDontSee('jwsDocumentSignature');
        if ($status !== 'N') {
            $response->assertJsonMissingPath('detail.row.expense.token');
        }
    }
    Http::assertSentCount(6);
    expect($series->fresh()->next_number)->toBe(1);
    Queue::assertNothingPushed();
});

test('a received GF with no embedded seller requires exact fresh evidence from the approved period and a separate approval', function (): void {
    Queue::fake();
    $entry = [...detailResponse()['statusFEResult']['documents'][0], 'documentType' => 'GF', 'documentNo' => 'GF EXEMPLO/7'];
    $listing = ['statusResult' => ['documentResultCount' => 1, 'resultEntryList' => [['documentEntryResult' => $entry]]]];
    unset($entry['taxRegistrationNumber']);
    $envelope = ['documentNo' => 'GF EXEMPLO/7', 'documentStatus' => 'V', 'documentStatusList' => []];
    $sequence = Http::sequence();
    foreach ([[], [], ['customerTaxId' => '5000000077'], ['taxRegistrationNumber' => '5000000099'], ['documentNo' => 'GF EXEMPLO/8'],
        ['grossTotal' => 115], ['currencyCode' => 'USD'], ['documentDate' => '2026-09-29'], ['customerTaxId' => null], ['documentType' => null]] as $change) {
        $sequence->push([...$envelope, 'document' => json_encode([...$entry, ...$change])]);
    }
    Http::fake([$this->endpoint => Http::response($this->listing), '*/listarFacturas' => Http::response($listing), '*/consultarFactura' => $sequence]);
    $series = enableTestFt();
    $context = ['company' => $this->company->public_id, 'issuer' => '5000000018', 'number' => 'GF EXEMPLO/7'];
    $query = ['company' => $this->company->public_id, 'direction' => 'RECEBIDAS', 'start' => '2026-09-01', 'end' => '2026-09-30', 'page' => 0];
    $row = $this->postJson(route('agt.device.approve', 'inbox'), deviceIntent('inbox', $query))->assertOk()->json('inbox.lists.RECEBIDAS.rows.0');
    $token = $row['listingToken'];
    $linked = [...$context, 'listing_token' => $token];
    $challenge = route('agt.device.challenge', 'detail');
    $url = route('agt.device.approve', 'detail');
    $this->postJson($url, deviceIntent('detail', $context))->assertJsonValidationErrors('approval')->assertSee('D10')->assertJsonMissingPath('detail');
    foreach ([['listing_token' => $row['history']['token']], ['listing_token' => $token.'A'], ['issuer' => '5000000077'], ['number' => 'GF EXEMPLO/8']] as $change) {
        $this->postJson($challenge, [...$linked, ...$change])->assertJsonValidationErrors('approval');
    }
    $this->postJson(route('agt.history.store'), ['confirmed' => true, 'token' => $token, 'company' => $this->company->public_id])->assertJsonValidationErrors('token');
    $this->postJson($url, [...deviceIntent('detail', $context), 'listing_token' => $token])->assertJsonValidationErrors('approval');
    $this->postJson($url, deviceIntent('detail', $linked))->assertOk()
        ->assertJsonPath('detail.row.lines.0.net', 10000)->assertJsonPath('detail.row.type', 'GF')->assertJsonPath('detail.row.supplier', '5000000018')
        ->assertJsonMissingPath('detail.row.listingToken')->assertDontSee('private-raw');
    $this->travel(61)->seconds();
    for ($i = 0; $i < 8; $i++) {
        $this->postJson($url, deviceIntent('detail', $linked))->assertJsonValidationErrors('approval')
            ->assertJsonMissingPath('detail')->assertDontSee('private-raw')->assertDontSee('5000000077')->assertDontSee('5000000099');
    }
    $this->travel(20)->minutes();
    $this->postJson($challenge, $linked)->assertJsonValidationErrors('approval');
    Http::assertSentCount(12);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->body(), $token) || isset($request['listing']) || isset($request['listing_token']));
    foreach (['fiscal_documents', 'expenses', 'suppliers', 'agt_submissions', 'agt_inbox_records'] as $table) {
        $this->assertDatabaseCount($table, 0);
    }
    expect($series->fresh()->next_number)->toBe(1);
    Queue::assertNothingPushed();
});

test('unreadable encoded AGT documents fail privately without trusting wrappers or following embedded URLs', function (): void {
    $entry = detailResponse()['statusFEResult']['documents'][0];
    $text = json_encode($entry);
    $envelope = ['documentNo' => 'FT DEMO/1', 'documentStatus' => 'V', 'document' => $text, 'documentStatusList' => []];
    $sequence = Http::sequence();
    $invalid = [
        ['document' => ''], ['document' => 'https://private-url.example/'], ['document' => '<xml>private-xml</xml>'],
        ['document' => '{"taxRegistrationNumber":"5000000018","taxRegistration\u004eumber":"5000000018",'.substr($text, 1)],
        ['document' => base64_encode('{"x":"private-error"')], ['document' => $text.', "private-leak":true'],
        ['document' => json_encode([...$entry, 'documentNo' => null])], ['documentStatus' => 'I'],
        ['documentStatusList' => [['documentNo' => 'FT WRONG/1', 'documentStatus' => 'V']]],
        ['documentStatusList' => ['I']], ['documentStatusList' => ['V', 'R']], ['documentStatusList' => [['documentStatus' => 'V', 'errorList' => [['idError' => 'E94']]]]],
        ['documentNo' => 'FT WRONG/1'], ['document' => json_encode(['documents' => [$entry], 'taxRegistrationNumber' => '5000000099'])],
        ['document' => json_encode([...$entry, 'errorList' => [['idError' => 'E93', 'descriptionError' => 'private-error']]])],
    ];
    foreach ($invalid as $change) {
        $sequence->push([...$envelope, ...$change]);
    }
    Http::fake([$this->endpoint => Http::response($this->listing), '*/consultarFactura' => $sequence]);
    enableTestFt();
    $context = ['company' => $this->company->public_id, 'issuer' => '5000000018', 'number' => 'FT DEMO/1'];
    foreach ($invalid as $index => $change) {
        if ($index === 8) {
            $this->travel(61)->seconds();
        }
        $this->postJson(route('agt.device.approve', 'detail'), deviceIntent('detail', $context))->assertJsonValidationErrors('approval')
            ->assertJsonMissingPath('detail')->assertDontSee('private-')->assertDontSee('5000000099')->assertDontSee('5000000018');
    }
    Http::assertSentCount(count($invalid) + 1);
});

test('a blank document slot can carry a verified invoice inside the AGT status list', function (): void {
    Queue::fake();
    $entry = detailResponse()['statusFEResult']['documents'][0];
    $envelope = ['documentNo' => '', 'documentStatus' => '', 'document' => ''];
    $variants = [
        [$entry],
        [json_encode($entry)],
        [['documentNo' => 'FT DEMO/1', 'documentStatus' => 'V', 'document' => $entry]],
        [['documentStatusEntryResult' => ['documentNo' => 'FT DEMO/1', 'documentStatus' => 'V', 'document' => json_encode($entry)]]],
        [['documentStatusResult' => ['documentNo' => 'FT DEMO/1', 'validationStatus' => 'P', 'documents' => [$entry]]]],
        [['documentEntryResult' => $entry]],
        [$entry, [...$entry, 'documentStatus' => 'A']],
    ];
    $sequence = Http::sequence();
    foreach ($variants as $list) {
        $sequence->push([...$envelope, 'documentStatusList' => $list]);
    }
    Http::fake([$this->endpoint => Http::response($this->listing), '*/consultarFactura' => $sequence]);
    enableTestFt();
    $context = ['company' => $this->company->public_id, 'issuer' => '5000000018', 'number' => 'FT DEMO/1'];
    foreach ($variants as $i => $list) {
        $response = $this->postJson(route('agt.device.approve', 'detail'), deviceIntent('detail', $context))->assertOk()
            ->assertJsonPath('detail.row.lines.0.net', 10000)->assertJsonPath('detail.row.status', $i === 6 ? 'A' : 'N')
            ->assertJsonPath('detail.row.supplier', '5000000018')->assertJsonPath('detail.row.buyer', '5000000001')->assertDontSee('private-raw');
        if ($i === 6) {
            $response->assertJsonMissingPath('detail.row.expense.token');
        }
    }
    Http::assertSentCount(count($variants) + 1);
    Queue::assertNothingPushed();
});

test('empty AGT replies keep period data separate and cannot fabricate a fresh detail, approval or import', function (): void {
    Queue::fake();
    $entry = detailResponse()['statusFEResult']['documents'][0];
    $envelope = ['documentNo' => '', 'documentStatus' => '', 'document' => '', 'documentStatusList' => []];
    $sequence = Http::sequence();
    $missing = [[], ['documentStatusList' => ['']], ['documentStatusList' => [['documentStatus' => 'V', 'documentNo' => 'FT DEMO/1', 'document' => '']]],
        ['documentStatusList' => [['secret-private-field' => 'private-body', 'documentNo' => 'FT DEMO/1']]]];
    $invalid = [
        ['documentNo' => 'FT WRONG/1'],
        ['documentStatusList' => [['documentStatusEntryResult' => ['documentNo' => 'FT WRONG/1', 'document' => json_encode($entry)]]]],
        ['documentStatusList' => [[...$entry, 'taxRegistrationNumber' => '5000000088']]],
        ['documentStatusList' => [[...$entry, 'customerTaxId' => '5000000099']]],
        ['documentStatusList' => [['errorList' => [['idError' => 'E94', 'descriptionError' => 'private-error']], 'document' => $entry]]],
        ['documentStatusList' => [$entry, $entry]],
        ['documentStatusList' => [['document' => $entry, 'documentInfo' => $entry]]],
        ['documentStatusList' => [$entry], 'documents' => [$entry]],
    ];
    foreach ([...$missing, ...$invalid] as $variant) {
        $sequence->push([...$envelope, ...$variant]);
    }
    Http::fake([$this->endpoint => Http::response($this->listing), '*/consultarFactura' => $sequence]);
    $series = enableTestFt();
    $context = ['company' => $this->company->public_id, 'issuer' => '5000000018', 'number' => 'FT DEMO/1'];
    foreach ([...$missing, ...$invalid] as $i => $variant) {
        if ($i === 7) {
            $this->travel(61)->seconds();
        }
        $response = $this->postJson(route('agt.device.approve', 'detail'), deviceIntent('detail', $context))
            ->assertJsonValidationErrors('approval')->assertJsonMissingPath('detail')->assertDontSee('private-')
            ->assertDontSee('5000000088')->assertDontSee('5000000099')->assertDontSee('5000000018');
        if ($i < count($missing)) {
            $response->assertSee('D05')->assertJsonPath('errors.detail.0', 'unavailable')->assertSee('documentStatusList');
        } else {
            $response->assertJsonMissingPath('errors.detail');
        }
    }
    Http::assertSentCount(count($invalid) + count($missing) + 1);
    foreach (['fiscal_documents', 'expenses', 'suppliers', 'agt_submissions', 'agt_inbox_records'] as $table) {
        $this->assertDatabaseCount($table, 0);
    }
    expect($series->fresh()->next_number)->toBe(1);
    Queue::assertNothingPushed();
});

test('only an authenticated AGT listing may supply an unprefixed consultation number and E93 never causes retries or imports', function (): void {
    Queue::fake();
    $entry = [...detailResponse()['statusFEResult']['documents'][0], 'documentType' => 'GF', 'documentNo' => 'GFTEST/008'];
    $listing = ['statusResult' => ['documentResultCount' => 1, 'resultEntryList' => [['documentEntryResult' => $entry]]]];
    $error = ['errorList' => [['idError' => 'E93', 'descriptionError' => 'private-error']]];
    $sequence = Http::sequence()->push($error, 400)->push($error)
        ->push(['document' => $entry])->push(['document' => [...$entry, 'documentType' => null]])->push(['document' => [...$entry, 'documentType' => 'FT']]);
    Http::fake([$this->endpoint => Http::response($this->listing), '*/listarFacturas' => Http::response($listing), '*/consultarFactura' => $sequence]);
    $series = enableTestFt();
    $query = ['company' => $this->company->public_id, 'direction' => 'RECEBIDAS', 'start' => '2026-09-01', 'end' => '2026-09-30', 'page' => 0];
    $row = $this->postJson(route('agt.device.approve', 'inbox'), deviceIntent('inbox', $query))->assertOk()->json('inbox.lists.RECEBIDAS.rows.0');
    $context = ['company' => $this->company->public_id, 'issuer' => '5000000018', 'number' => 'GF GFTEST/008', 'listing_token' => $row['listingToken']];
    $challenge = route('agt.device.challenge', 'detail');
    $review = $this->postJson($challenge, $context)->assertOk()->assertJsonPath('number', 'GF GFTEST/008')->assertJsonPath('listing.documentNo', 'GFTEST/008')->json();
    expect($review['signing_input'])->toEqual(app(OpenSslJwsSigner::class)->signingInput(['documentNo' => 'GFTEST/008', 'taxRegistrationNumber' => '5000000001']));
    $this->postJson($challenge, [...$context, 'number' => 'FT GFTEST/008'])->assertJsonValidationErrors('approval');
    $this->postJson($challenge, [...$context, 'number' => 'GF GFTEST/8'])->assertJsonValidationErrors('approval');
    $this->postJson($challenge, [...$context, 'documentNo' => 'GFTEST/999'])->assertUnprocessable();
    $this->postJson($challenge, [...$context, 'number' => 'GFTEST/008'])->assertUnprocessable();
    $fetch = fn () => $this->postJson(route('agt.device.approve', 'detail'), deviceIntent('detail', $context));
    for ($i = 0; $i < 2; $i++) {
        $fetch()->assertJsonValidationErrors('approval')->assertSee('E93')->assertJsonPath('errors.detail.0', 'not_found')
            ->assertJsonMissingPath('detail')->assertDontSee('private-error');
        Http::assertSentCount(3 + $i);
    }
    $fetch()->assertOk()->assertJsonPath('detail.row.number', 'GFTEST/008')->assertJsonPath('detail.row.type', 'GF')->assertJsonPath('detail.row.gross', 11400);
    $fetch()->assertJsonValidationErrors('approval')->assertJsonMissingPath('detail');
    $fetch()->assertJsonValidationErrors('approval')->assertJsonMissingPath('detail');
    Http::assertSentCount(7);
    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/consultarFactura')
        && ($request['documentNo'] !== 'GFTEST/008' || array_key_exists('invoiceNo', $request->data()) || $request['taxRegistrationNumber'] !== '5000000001' || ! str_starts_with($request['jwsSignature'], $review['signing_input'].'.')));
    foreach (['fiscal_documents', 'expenses', 'suppliers', 'agt_submissions', 'agt_inbox_records'] as $table) {
        $this->assertDatabaseCount($table, 0);
    }
    expect($series->fresh()->next_number)->toBe(1);
    Queue::assertNothingPushed();
});

test('approved listings expose only complete consistent line breakdowns inline without a second AGT request or persistence', function (): void {
    Queue::fake();
    $doc = detailResponse()['statusFEResult']['documents'][0];
    $doc['lines'][0]['private'] = 'private-raw';
    $issued = [...$doc, 'taxRegistrationNumber' => '5000000001', 'customerTaxId' => '5000000088'];
    $bad = [
        ['creditAmount' => '999'],
        ['creditAmount' => 'malformed'],
        ['taxes' => [['taxContribution' => '15']]],
        ['description' => 'ignored', 'productDescription' => ['private-raw']],
        ['debitAmount' => '99'],
        ['taxes' => 'private-raw'],
    ];
    $entries = [['documentEntryResult' => $doc]];
    foreach ($bad as $i => $changes) {
        $entries[] = ['documentEntryResult' => [...$doc, 'documentNo' => 'FT DEMO/'.($i + 2), 'lines' => [[...$doc['lines'][0], ...$changes]]]];
    }
    $unknown = [...$doc, 'supplierTaxRegistrationNumber' => '5000000018', 'documentNo' => 'FT DEMO/8'];
    unset($unknown['customerTaxId']);
    $entries[] = ['documentEntryResult' => $unknown];
    $entries[] = ['documentEntryResult' => [...$doc, 'documentNo' => 'FT DEMO/9'], 'customerTaxID' => '5000000077'];
    $entries[] = ['documentEntryResult' => [...$doc, 'documentNo' => 'FT DEMO/10', 'lines' => []]];
    Http::fake([
        $this->endpoint => Http::response($this->listing),
        '*/listarFacturas' => function (Request $request) use ($entries, $issued) {
            $rows = $request['tipoListagem'] === 'EMITIDAS' ? [['documentEntryResult' => [$issued]]] : $entries;

            return Http::response(['statusResult' => ['documentResultCount' => count($rows), 'resultEntryList' => $rows]]);
        },
    ]);
    $series = enableTestFt();
    $context = ['company' => $this->company->public_id, 'direction' => 'BOTH', 'start' => '2026-09-01', 'end' => '2026-09-30', 'page' => 0];
    $result = $this->postJson(route('agt.device.approve', 'inbox'), deviceIntent('inbox', $context))->assertOk()
        ->assertJsonPath('inbox.lists.RECEBIDAS.rows.0.lines.0.net', 10000)
        ->assertJsonPath('inbox.lists.RECEBIDAS.rows.0.lines.0.description', 'Serviço de manutenção')
        ->assertJsonPath('inbox.lists.EMITIDAS.rows.0.lines.0.taxes.0.amount', 1400)
        ->assertDontSee('private-raw')->assertDontSee('5000000077');
    foreach (range(1, 9) as $index) {
        $result->assertJsonMissingPath("inbox.lists.RECEBIDAS.rows.$index.lines")->assertJsonPath("inbox.lists.RECEBIDAS.rows.$index.gross", 11400);
    }
    Http::assertSentCount(3);
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'consultarFactura'));
    expect($series->fresh()->next_number)->toBe(1);
    foreach (['fiscal_documents', 'expenses', 'agt_inbox_records', 'agt_submissions'] as $table) {
        $this->assertDatabaseCount($table, 0);
    }
    Queue::assertNothingPushed();
});

describe('archived series requests', function (): void {
    beforeEach(function (): void {
        Http::fake([$this->endpoint => Http::response($this->listing)]);
        expect(Artisan::call('agt:device-signing', ($this->prepare)()))->toBe(0);
        $this->series = FiscalSeries::sole();
        $connection = $this->series->agtConnection;
        $binding = $connection->device_signing;
        unset($binding['establishment'], $binding['office'], $binding['type']);
        $connection->device_signing = $binding;
        $connection->save();
        $fields = json_decode($binding['request'], true, flags: JSON_THROW_ON_ERROR);
        $scope = array_intersect_key($fields, array_flip(['documentType', 'establishmentNumber', 'seriesContingencyIndicator', 'seriesYear', 'taxRegistrationNumber']));
        DB::table('agt_device_series_requests')->insert([
            'submission_uuid' => $fields['submissionUUID'], 'scope' => hash('sha256', app(CanonicalJson::class)->encode($scope)),
            'workspace_id' => $this->tenant->id, 'legal_entity_id' => $this->company->id, 'user_id' => $this->manager->id,
            'request' => Crypt::encryptString($binding['request']), 'response' => Crypt::encryptString($binding['response']),
            'created_at' => now(), 'activated_at' => now(), 'updated_at' => now(),
        ]);
        $this->staff = User::factory()->supportStaff()->create([
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt('device-test'), 'two_factor_confirmed_at' => now(),
        ]);
        $this->overview = route('support.companies.series', [$this->tenant, $this->company->public_id]);
        $this->repair = route('support.companies.repair-series', [$this->tenant, $this->company->public_id, $this->series->public_id]);
        $this->actingAs($this->staff)->withSession(['auth.password_confirmed_at' => now()->timestamp]);
    });

    test('only restores a proven original site once and never moves a series or its counters', function (): void {
        Queue::fake();
        $this->travelTo(Carbon::parse('2028-01-02 12:00', 'Africa/Luanda'));
        $this->series->update(['next_number' => 24, 'last_issued_number' => 23]);
        $before = $this->series->fresh()->getAttributes();
        $original = (array) DB::table('agt_device_series_requests')->sole();
        Establishment::factory()->create(['workspace_id' => $this->tenant->id, 'legal_entity_id' => $this->company->id,
            'code' => 'NORTE', 'agt_number' => '007'])->makeHeadOffice();
        $this->withSession(['auth.password_confirmed_at' => now()->timestamp]);
        $page = $this->get($this->overview)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertInertia(fn (Assert $p) => $p->component('Support/CompanySeries')
                ->where('rows.0.state', 'repairable')->where('rows.0.office', 'SEDE')->where('rows.0.establishment', $this->office->public_id)
                ->where('unmatched', 0)->where('pending', 0)->missing('rows.0.request')->missing('rows.0.response'));
        foreach (['sample-password', 'sample-producer', 'BEGIN PUBLIC KEY', 'jwsSignature', 'submissionUUID'] as $sensitive) {
            $page->assertDontSee($sensitive);
        }
        $input = ['establishment' => $this->office->public_id, 'revision' => $page->inertiaProps('rows.0.revision')];
        $this->patch($this->repair, $input)->assertRedirect($this->overview)->assertSessionHasNoErrors();
        $saved = (array) DB::table('agt_device_series_requests')->sole();
        expect($saved)->toBe([...$original, 'updated_at' => $saved['updated_at'], 'establishment_id' => $this->office->id])
            ->and($this->series->fresh()->getAttributes())->toBe($before);
        $this->get($this->overview)->assertInertia(fn (Assert $p) => $p->where('rows.0.state', 'linked')->where('rows.0.revision', null));
        $this->patchJson($this->repair, $input)->assertUnprocessable();
        $log = Activity::where('event', 'series-request-establishment-restored')->sole();
        expect($log->causer_id)->toBe($this->staff->id)->and($log->subject_id)->toBe($this->series->id)
            ->and($log->properties->all())->not->toHaveKeys(['request', 'response', 'binding', 'taxpayer_public', 'software_public'])
            ->and($log->properties->all())->toMatchArray(['workspace_id' => $this->tenant->id, 'legal_entity_id' => $this->company->id,
                'request_id' => $saved['id'], 'previous_establishment_id' => null, 'establishment_id' => $this->office->id, 'environment' => 'production'])
            ->and(FiscalDocument::count())->toBe(0)->and(AgtSubmission::count())->toBe(0);
        Http::assertSentCount(1);
        Queue::assertNothingPushed();
    });

    test('fails closed on missing conflicting or stale evidence', function (string $mutation): void {
        $revision = $this->get($this->overview)->assertOk()->inertiaProps('rows.0.revision');
        $requests = DB::table('agt_device_series_requests');
        $expected = 'blocked';
        switch ($mutation) {
            case 'response':
                $requests->update(['response' => Crypt::encryptString($this->packet['response'].' ')]);
                break;
            case 'request':
                $requests->update(['request' => 'unreadable']);
                break;
            case 'scope':
                $requests->update(['scope' => str_repeat('a', 64)]);
                break;
            case 'pending':
                $requests->update(['activated_at' => null]);
                break;
            case 'different site':
                $other = Establishment::factory()->create(['workspace_id' => $this->tenant->id, 'legal_entity_id' => $this->company->id, 'code' => 'LOJA']);
                $requests->update(['establishment_id' => $other->id]);
                break;
            case 'range':
                $this->series->update(['last_authorized_number' => 300]);
                break;
            case 'agency range':
                $this->series->update(['agt_last_document_no' => '999']);
                break;
            case 'conflicting grants':
                $connection = $this->series->agtConnection;
                $binding = $connection->device_signing;
                $binding['additional']['FT:2027:other'] = [...$binding, 'establishment' => (string) Str::ulid()];
                $connection->forceFill(['device_signing' => $binding])->save();
                break;
            case 'unreadable grant':
                DB::table('agt_connections')->where('id', $this->series->agt_connection_id)->update(['device_signing' => 'unreadable']);
                break;
            case 'moved':
                $this->office->update(['name' => 'Nome diferente']);
                $expected = 'repairable';
                break;
            case 'missing':
                $requests->update(['submission_uuid' => (string) Str::uuid()]);
                $expected = 'no_request';
                break;
            case 'audit':
                activity()->disableLogging();
                $expected = 'repairable';
                break;
        }
        $original = $requests->sole()->establishment_id;
        $this->get($this->overview)->assertInertia(fn (Assert $p) => $p->where('rows.0.state', $expected));
        $this->patchJson($this->repair, ['establishment' => $this->office->public_id, 'revision' => $revision])->assertUnprocessable();
        expect($requests->sole()->establishment_id)->toBe($original)
            ->and(Activity::where('event', 'series-request-establishment-restored')->count())->toBe(0);
        Http::assertSentCount(1);
    })->with(['response', 'request', 'scope', 'pending', 'different site', 'range', 'agency range', 'conflicting grants', 'unreadable grant', 'moved', 'missing', 'audit']);

    test('rejects cross company requests, customer roles and missing security checks', function (): void {
        $revision = $this->get($this->overview)->assertOk()->inertiaProps('rows.0.revision');
        $input = ['establishment' => $this->office->public_id, 'revision' => $revision];
        $other = User::factory()->withWorkspace('Outra')->create()->currentWorkspace;
        $this->get(route('support.companies.series', [$other, $this->company->public_id]))->assertNotFound();
        $this->patchJson(route('support.companies.repair-series', [$other, $this->company->public_id, $this->series->public_id]), $input)->assertNotFound();
        $this->patchJson($this->repair, [...$input, 'establishment' => (string) Str::ulid()])->assertNotFound();
        $this->actingAs($this->manager)->get($this->overview)->assertNotFound();
        $this->patchJson($this->repair, $input)->assertNotFound();
        $this->actingAs(User::factory()->supportStaff()->create())->get($this->overview)->assertRedirect(route('settings.security'));
        $this->actingAs($this->staff)->withSession(['auth.password_confirmed_at' => now()->timestamp - 301])->get($this->overview)->assertRedirect(route('password.confirm'));
        $this->patchJson($this->repair, $input)->assertStatus(423);
        $this->withSession(['auth.password_confirmed_at' => time(), config('impersonation.session.impersonator') => $this->staff->id])
            ->patchJson($this->repair, $input)->assertForbidden();
        expect(DB::table('agt_device_series_requests')->sole()->establishment_id)->toBeNull();
    });
});

describe('representative checkout', function (): void {
    beforeEach(function (): void {
        Queue::fake();
        fakeDeviceSeries(['FT', 'FR', 'TV'], branch: true);
        $this->hq = enableTestFt();
        $this->shop = Establishment::factory()->create(['legal_entity_id' => $this->company->id, 'workspace_id' => $this->tenant->id,
            'code' => 'FILIAL', 'name' => 'Loja do Kilamba', 'agt_number' => '10', 'address_line' => 'Rua das Acácias, 24']);
        foreach (['FT', 'FR', 'TV'] as $type) {
            $this->postJson(route('agt.device.approve', 'series'), deviceIntent('series', ['company' => $this->company->public_id,
                'year' => 2027, 'document_type' => $type, 'establishment' => $this->shop->public_id]))->assertOk();
        }
        $this->grants = $this->shop->fiscalSeries()->get()->keyBy(fn ($s) => $s->document_type->value);
        $this->travelTo(Carbon::parse('2027-01-03 09:00:00', 'Africa/Luanda'));
        $this->flushSession();
        $this->web = function (): void {
            auth()->forgetGuards();
            $this->actingAs($this->manager, 'web')->withSession(['auth.password_confirmed_at' => time()]);
            $this->withCookie(config('session.cookie'), session()->getId());
        };
        ($this->web)();
        $this->phone = function (): void {
            auth()->forgetGuards();
            $this->withToken($this->manager->createToken('mobile', [SignInMobileDevice::TOKEN_ABILITY])->plainTextToken)
                ->withHeader('X-Company', $this->tenant->public_id);
        };
        $register = PosRegister::factory()->create(['workspace_id' => $this->tenant->id, 'legal_entity_id' => $this->company->id,
            'establishment_id' => $this->shop->id, 'name' => 'Caixa Sul']);
        $this->shift = posOpenSession(['legalEntity' => $this->company, 'owner' => $this->manager, 'register' => $register]);
        $this->product = posItem(['legalEntity' => $this->company]);
        $this->order = posSalePayload([[$this->product, '2']], 22800,
            ['series_public_id' => $this->grants['FR']->public_id, 'tendered_minor' => 25000]);
        $this->customer = Customer::factory()->create(['workspace_id' => $this->tenant->id, 'legal_entity_id' => $this->company->id,
            'name' => 'Cliente', 'tax_identification_number' => '5417000000', 'payment_terms_days' => 30]);
        $this->invoice = [
            'client_key' => (string) Str::uuid(), 'customer_public_id' => $this->customer->public_id,
            'lines' => $this->order['lines'], 'expected_total_minor' => 22800, 'establishment_public_id' => $this->shop->public_id,
            'series_public_id' => $this->grants['FT']->public_id,
        ];
    });

    test('an unselected owner still sees the branch but cannot request its series, simulate or start a checkout', function (): void {
        $colleague = posMember(['legalEntity' => $this->company], WorkspaceRole::Administrator);
        $this->withSession(['auth.password_confirmed_at' => now()->timestamp])->put(route('representatives.update', $this->shop), [
            'mode' => 'selected', 'members' => [$colleague->workspaceMemberships()->sole()->teamReference()], 'version' => 0,
        ])->assertSessionHas('success');
        $this->get(route('invoices.create'))->assertInertia(fn (Assert $p) => $p
            ->has('eligibleSeries', 1)->where('eligibleSeries.0.public_id', $this->hq->public_id)
            ->has('representativeSeries', 3)->where('representativeSeries.0.establishment', $this->shop->public_id));
        $this->get(route('agt.connection.show', ['estabelecimento' => $this->shop->public_id]))
            ->assertInertia(fn (Assert $p) => $p->has('companySeries', 4)->where('deviceApproval.live', false)
                ->where('deviceApproval.offices.1.representative_required', true)->where('deviceApproval.choices', [])
                ->where('setupProgress.next_step', 'permission'));
        $series = ['company' => $this->company->public_id, 'year' => 2027, 'document_type' => 'NC', 'establishment' => $this->shop->public_id];
        $context = ['company' => $this->company->public_id, 'series' => $this->grants['FT']->public_id];
        $this->postJson(route('agt.device.challenge', 'series'), $series)->assertForbidden();
        $this->postJson(route('agt.device.challenge', 'simulation'), $context)->assertForbidden();
        $this->get(route('pos.show'))->assertInertia(fn (Assert $p) => $p->where('session.series_available', false)
            ->where('registers.0.has_series', false)->has('registers.0.series_codes', 2));
        $this->postJson(route('pos.sales.approval', $this->shift), $this->order)->assertForbidden();
        ($this->phone)();
        $this->getJson(route('mobile.v1.invoices.setup'))->assertJsonPath('data.can_request_approval', true)
            ->assertJsonPath('data.approval_series.0.approval_allowed', true)
            ->assertJsonPath('data.approval_series.1.approval_allowed', false);
        $this->getJson(route('mobile.v1.company.production-series'))->assertJsonCount(4, 'data.series')
            ->assertJsonPath('data.series.0.approval_allowed', true)->assertJsonPath('data.series.1.approval_allowed', false);
        $this->getJson(route('mobile.v1.till.show'))->assertJsonPath('data.registers.0.representative_required', true)
            ->assertJsonPath('data.session.approval_series', null);
        $this->postJson(route('mobile.v1.till.sales.approval', $this->shift), $this->order)->assertForbidden();
        $this->postJson(route('mobile.v1.invoices.approval'), $this->invoice)->assertForbidden();
        ($this->web)();
        $this->actingAs($colleague)->postJson(route('agt.device.challenge', 'series'), $series)->assertOk()
            ->assertJsonPath('establishment', $this->shop->public_id);
        $this->postJson(route('agt.device.approve', 'simulation'), deviceIntent('simulation', $context))->assertOk()->assertJsonPath('issued', false);
        expect(FiscalDocument::count())->toBe(0)->and(AgtSubmission::count())->toBe(0)
            ->and(FiscalSeries::where('next_number', '!=', 1)->count())->toBe(0);
        Http::assertSentCount(10);
    });

    test('a change of representatives invalidates pending series, draft, mobile and till approvals even after reverting', function (): void {
        $admin = posMember(['legalEntity' => $this->company], WorkspaceRole::Administrator);
        $draft = deviceDraft('2027-01-03', $this->shop);
        $invoice = ['company' => $this->company->public_id, 'series' => $this->grants['FT']->public_id, 'draft' => $draft->public_id, 'revision' => $draft->revision];
        $ticket = $this->postJson(route('pos.sales.approval', $this->shift), $this->order)->assertOk()->json('data');
        $intent = deviceIntent('issue', $invoice);
        $order = deviceIntent('issue', array_intersect_key($ticket, array_flip(['company', 'series', 'checkout'])));
        $request = deviceIntent('series', ['company' => $this->company->public_id, 'year' => 2027,
            'document_type' => 'NC', 'establishment' => $this->shop->public_id]);
        ($this->phone)();
        $phone = $this->postJson(route('mobile.v1.invoices.approval'), $this->invoice)->assertOk()->json('data');
        ($this->web)();
        $change = app(UpdateEstablishmentRepresentatives::class);
        $change->execute($this->tenant, $admin, $this->shop, true, [$admin->workspaceMemberships()->sole()->teamReference()], 0);
        expect($this->shop->refresh()->representatives_restricted)->toBeTrue();
        $this->get($phone['approval_path'])->assertForbidden();
        $this->postJson(route('agt.device.challenge', 'issue'), $invoice)->assertForbidden();
        $this->postJson(route('agt.device.approve', 'issue'), $order)->assertForbidden();
        $this->postJson(route('agt.device.approve', 'issue'), $intent)->assertForbidden();
        $this->postJson(route('agt.device.approve', 'series'), $request)->assertForbidden();
        $change->execute($this->tenant, $admin, $this->shop, false, [], 1);
        $this->getJson($phone['approval_path'])->assertUnprocessable();
        $this->postJson(route('agt.device.approve', 'issue'), $intent)->assertUnprocessable();
        $this->postJson(route('agt.device.approve', 'issue'), $order)->assertUnprocessable();
        $this->postJson(route('agt.device.approve', 'series'), $request)->assertUnprocessable();
        expect(FiscalDocument::sole()->document_no)->toBeNull()->and(PosSale::count())->toBe(0)
            ->and(FiscalSeries::count())->toBe(4)->and(FiscalSeries::where('next_number', '!=', 1)->count())->toBe(0)
            ->and(AgtSubmission::count())->toBe(0);
        Queue::assertNothingPushed();
        Http::assertSentCount(10);
    });

    test('an invitation accepted after revocation cannot revive a previous company-wide approval', function (): void {
        Notification::fake();
        $admin = posMember(['legalEntity' => $this->company], WorkspaceRole::Administrator);
        $administrators = app(ManageWorkspaceAdministrators::class);
        $this->actingAs($admin);
        $context = ['company' => $this->company->public_id, 'year' => 2027, 'document_type' => 'NC',
            'establishment' => $this->shop->public_id];
        $old = deviceIntent('series', $context);
        $this->actingAs($this->manager);
        $administrators->revoke($this->tenant, $this->manager, $admin->workspaceMemberships()->sole()->teamReference(), request());
        $administrators->invite($this->tenant, $this->manager, strtolower($admin->email));
        $this->actingAs($admin->refresh());
        $administrators->accept(WorkspaceInvitation::query()->sole(), $admin);
        $this->postJson(route('agt.device.approve', 'series'), $old)->assertUnprocessable()->assertJsonValidationErrors('approval');
        $this->postJson(route('agt.device.challenge', 'series'), $context)->assertOk();
        expect($this->shop->refresh()->representatives_version)->toBe(0)
            ->and(FiscalSeries::count())->toBe(4)->and(FiscalDocument::count())->toBe(0);
        Http::assertSentCount(10);
    });

    test('a billing colleague can locate authorised series without gaining approval rights', function (): void {
        $this->manager->workspaceMemberships()->where('workspace_id', $this->tenant->id)->update(['role' => 'billing']);
        $this->get(route('invoices.create'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->has('eligibleSeries', 0)->has('representativeSeries', 4)
                ->where('representativeSeries.1.establishment', $this->shop->public_id)
                ->missing('representativeSeries.1.next_number')->missing('representativeSeries.1.request'));
        $this->get(route('pos.show'))->assertInertia(fn (Assert $p) => $p
            ->where('session.series_available', false)->where('registers.0.has_series', false)->has('registers.0.series_codes', 2));
        $this->postJson(route('pos.sales.approval', $this->shift), $this->order)->assertForbidden();
        ($this->phone)();
        $this->getJson(route('mobile.v1.company.production-series'))->assertOk()->assertJsonCount(4, 'data.series')
            ->assertJsonPath('data.approval_allowed', false);
        $this->getJson(route('mobile.v1.till.show'))->assertOk()->assertJsonPath('data.registers.0.representative_required', true)
            ->assertJsonPath('data.session.approval_series', null);
        $this->getJson(route('mobile.v1.invoices.setup'))->assertJsonPath('data.can_request_approval', false)
            ->assertJsonPath('data.can_issue', false)->assertJsonCount(2, 'data.approval_series');
        $this->postJson(route('mobile.v1.invoices.approval'), $this->invoice)->assertForbidden();
        expect(FiscalDocument::count())->toBe(0);
        Http::assertSentCount(10);
    });

    test('a sale requires an exact review and commits once after device approval', function (string $type, bool $mobile): void {
        $series = $this->grants[$type];
        $order = $type === 'TV' ? [...$this->order, 'document_type' => 'TV', 'tv_basis' => 'vending_machine', 'tv_conditions_confirmed' => true,
            'series_public_id' => $series->public_id] : $this->order;
        $this->get(route('pos.show'))->assertInertia(fn (Assert $p) => $p->where('session.series_available', true)
            ->where('session.sales_ticket_series_available', true)->where('session.approval_series.'.$type.'.id', $series->public_id)
            ->where('registers.0.has_series', true));
        $this->postJson(route('pos.sales.store', $this->shift), array_diff_key($order, ['series_public_id' => true]))->assertStatus(409);
        $name = $mobile ? 'mobile.v1.till.sales.' : 'pos.sales.';
        if ($mobile) {
            ($this->phone)();
            $this->getJson(route('mobile.v1.till.show'))->assertOk()
                ->assertJsonPath('data.session.company_public_id', $this->company->public_id)
                ->assertJsonPath('data.session.approval_series.'.$type.'.id', $series->public_id)
                ->assertJsonPath('data.registers.0.has_approval_series', true)
                ->assertJsonPath('data.sales_ticket_bases.0.value', 'vending_machine');
            $this->postJson(route('mobile.v1.till.sales.preview', $this->shift), ['document_type' => $type, 'lines' => [
                ['catalogue_item_public_id' => $this->product->public_id, 'quantity' => '2'],
            ]])->assertOk()->assertJsonPath('data.gross_total_minor', 22800);
        }
        $ticket = $this->postJson(route($name.'approval', $this->shift), $order)->assertOk()->assertJsonPath('data.series', $series->public_id)->json('data');
        $this->getJson(route($name.'recover', [$this->shift, $order['client_key']]))->assertOk()->assertJsonPath('data', null);
        if ($mobile) {
            ($this->web)();
            $this->get($ticket['approval_path'])->assertOk()->assertInertia(fn (Assert $p) => $p->where('order.site', $this->shop->name));
        } else {
            expect($ticket['approval_path'])->toBeNull();
            $this->get(route('device-checkout.show', $ticket['checkout']))->assertNotFound();
        }
        $context = array_intersect_key($ticket, array_flip(['company', 'series', 'checkout']));
        $this->postJson(route('agt.device.challenge', 'issue'), [...$context, 'draft' => (string) Str::ulid(), 'revision' => 1])->assertUnprocessable();
        $this->postJson(route('agt.device.challenge', 'issue'), [...$context, 'series' => $this->hq->public_id])->assertNotFound();
        $this->postJson(route('agt.device.challenge', 'issue'), $context)->assertOk()
            ->assertJsonPath('checkout.tendered', 25000)->assertJsonPath('checkout.register', 'Caixa Sul')->assertJsonPath('checkout.total', 22800)
            ->assertJsonPath('checkout.lines.0.gross', 22800)->assertJsonPath('office', '10')->assertJsonPath('document_type', $type);
        $proof = deviceIntent('issue', $context);
        expect(FiscalDocument::count())->toBe(0)->and(PosSale::count())->toBe(0)->and($series->fresh()->next_number)->toBe(1);
        $this->travel(15)->seconds();
        $result = $this->postJson(route('agt.device.approve', 'issue'), $proof)->assertOk()->assertJsonPath('issued', true)
            ->assertJsonPath('number', $type.' '.$type.'27NEW/1');
        if ($mobile) {
            $result->assertJsonPath('pos', null);
        } else {
            $result->assertJsonPath('pos.sale.change_minor', 2200);
        }
        $this->postJson(route('agt.device.approve', 'issue'), $proof)->assertStatus(410);
        if ($mobile) {
            ($this->phone)();
        }
        $this->getJson(route($name.'recover', [$this->shift, $order['client_key']]))->assertOk()
            ->assertJsonPath($mobile ? 'data.receipt.document_no' : 'data.sale.document_no', $type.' '.$type.'27NEW/1');
        expect(FiscalDocument::count())->toBe(1)->and(PosSale::count())->toBe(1)->and(FiscalDocument::sole()->establishment_id)->toBe($this->shop->id)
            ->and($series->fresh()->next_number)->toBe(2)->and($this->hq->fresh()->next_number)->toBe(1);
        Http::assertSentCount(10);
    })->with([['FR', false], ['TV', false], ['FR', true], ['TV', true]]);

    test('a cancelled changed or expired checkout can never allocate a number', function (string $mutation): void {
        $ticket = $this->postJson(route('pos.sales.approval', $this->shift), $this->order)->assertOk()->json('data');
        $context = array_intersect_key($ticket, array_flip(['company', 'series', 'checkout']));
        $proof = deviceIntent('issue', $context);
        $approve = route('agt.device.approve', 'issue');
        switch ($mutation) {
            case 'expired':
                $this->travel(11)->minutes();
                $this->postJson($approve, $proof)->assertStatus(410);
                break;
            case 'role':
                $this->tenant->memberships()->where('user_id', $this->manager->id)->update(['is_active' => false]);
                expect($this->postJson($approve, $proof)->isSuccessful())->toBeFalse();
                break;
            case 'changed':
                $this->product->update(['unit_price_minor' => 12000]);
                $this->postJson($approve, $proof)->assertUnprocessable();
                break;
            case 'switch':
                $new = $this->postJson(route('pos.sales.approval', $this->shift), [...$this->order, 'tendered_minor' => 30000])->assertOk()->json('data');
                $this->postJson($approve, [...$proof, 'checkout' => $new['checkout']])->assertUnprocessable();
                break;
            case 'forged':
                $this->postJson($approve, [...$proof, 'checkout_summary' => ['id' => $ticket['checkout']]])->assertUnprocessable();
                $this->postJson($approve, [...$proof, 'signature' => base64_encode('invalid')])->assertUnprocessable();
                break;
            case 'closed':
                $this->shift->update(['status' => 'closed', 'closed_at' => now()]);
                $this->postJson($approve, $proof)->assertConflict();
                break;
            case 'cancel':
                $this->deleteJson(route('pos.sales.cancel', [$ticket['checkout'], (string) Str::uuid()]))->assertNotFound();
                $lock = Cache::lock('device-checkout-lock:'.$ticket['checkout'], 120);
                $url = route('pos.sales.cancel', [$ticket['checkout'], $this->order['client_key']]);
                expect($lock->get())->toBeTrue();
                $this->deleteJson($url)->assertConflict();
                $lock->release();
                $this->deleteJson($url)->assertOk()->assertJsonPath('data.closed', true);
                $this->postJson($approve, $proof)->assertStatus(410);
                $this->getJson(route('pos.sales.recover', [$this->shift, $this->order['client_key']]))->assertJsonPath('data', null);
                break;
        }
        expect(FiscalDocument::count())->toBe(0)->and(PosSale::count())->toBe(0)->and(AgtSubmission::count())->toBe(0)
            ->and(FiscalSeries::where('next_number', '!=', 1)->count())->toBe(0);
        Queue::assertNothingPushed();
        Http::assertSentCount(10);
    })->with(['expired', 'role', 'changed', 'switch', 'forged', 'closed', 'cancel']);

    test('phone drafts stay at the selected branch and an approval link cannot cross accounts', function (): void {
        ($this->phone)();
        $this->getJson(route('mobile.v1.invoices.setup'))->assertOk()
            ->assertJsonPath('data.can_issue', false)->assertJsonPath('data.can_request_approval', true)
            ->assertJsonPath('data.company_public_id', $this->company->public_id)
            ->assertJsonCount(2, 'data.approval_series')->assertJsonPath('data.approval_series.1.code', 'FT27NEW');
        $ticket = $this->postJson(route('mobile.v1.invoices.approval'), $this->invoice)->assertOk()->json('data');
        $input = array_diff_key($this->invoice, ['series_public_id' => true]);
        $this->postJson(route('mobile.v1.invoices.store'), [...$input, 'issue' => true])->assertUnprocessable();
        $this->postJson(route('mobile.v1.invoices.store'), [...$input, 'issue' => false, 'client_key' => (string) Str::uuid()])->assertCreated();
        expect(FiscalDocument::sole()->establishment_id)->toBe($this->shop->id)->and(FiscalDocument::sole()->document_no)->toBeNull();
        ($this->web)();
        $other = posMember(['legalEntity' => $this->company, 'workspace' => $this->tenant], WorkspaceRole::Administrator);
        $this->actingAs($other, 'web')->get($ticket['approval_path'])->assertNotFound();
        expect(MobileInvoice::count())->toBe(1)->and(AgtSubmission::count())->toBe(0);
    });

    test('closing a mobile review invalidates any outstanding approval and cannot race a submission', function (): void {
        ($this->phone)();
        $ticket = $this->postJson(route('mobile.v1.invoices.approval'), $this->invoice)->assertOk()->json('data');
        ($this->web)();
        $context = array_intersect_key($ticket, array_flip(['company', 'series', 'checkout']));
        $proof = deviceIntent('issue', $context);
        $this->assertIsString($ticket['checkout']);
        ($this->phone)();
        $url = route('mobile.v1.approvals.cancel', $ticket['checkout']);
        $lock = Cache::lock('device-checkout-lock:'.$ticket['checkout'], 120);
        $lock->get();
        $this->deleteJson($url)->assertConflict();
        $lock->release();
        $this->deleteJson($url)->assertOk()->assertJsonPath('data.closed', true);
        $this->getJson(route('mobile.v1.invoices.recover', $this->invoice['client_key']))->assertJsonPath('data', null);
        ($this->web)();
        $this->postJson(route('agt.device.approve', 'issue'), $proof)->assertStatus(410);
        expect(FiscalDocument::count())->toBe(0)->and(AgtSubmission::count())->toBe(0);
        Http::assertSentCount(10);
    });

    test('mobile reads scoped series and prepares a branch FT with only an authenticated web continuation', function (): void {
        ($this->phone)();
        $this->getJson(route('mobile.v1.company.production-series'), ['X-Company' => (string) Str::ulid()])->assertConflict();
        $this->getJson(route('mobile.v1.company.production-series'))->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonCount(4, 'data.series')->assertJsonPath('data.approval_allowed', true)
            ->assertJsonPath('data.series.1.establishment', $this->shop->public_id)->assertJsonPath('data.series.1.status', 'available')
            ->assertJsonMissingPath('data.series.1.device_signing');
        $url = route('mobile.v1.invoices.approval');
        $this->postJson($url, [...$this->invoice, 'series_public_id' => $this->hq->public_id])->assertUnprocessable();
        $this->postJson($url, [...$this->invoice, 'issue' => true])->assertUnprocessable();
        $ticket = $this->postJson($url, $this->invoice)->assertOk()->json('data');
        expect($ticket['approval_path'])->toBe('/aprovar/'.$ticket['checkout']);
        ($this->web)();
        $selection = ['type' => 'FT', 'estabelecimento' => $this->shop->public_id, 'serie' => $this->grants['FT']->public_id];
        $this->get(route('invoices.create', $selection))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('document.establishment_public_id', $this->shop->public_id));
        $this->get(route('invoices.create', [...$selection, 'serie' => $this->hq->public_id]))->assertNotFound();
        $this->get(route('invoices.create', [...$selection, 'type' => 'FR']))->assertNotFound();
        $this->get(route('invoices.create', [...$selection, 'estabelecimento' => (string) Str::ulid()]))->assertNotFound();
        $this->get($ticket['approval_path'])->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertInertia(fn (Assert $p) => $p->component('Invoices/Checkout')->where('order.code', 'FT27NEW'));
        $context = array_intersect_key($ticket, array_flip(['company', 'series', 'checkout']));
        $proof = deviceIntent('issue', $context);
        expect(FiscalDocument::count())->toBe(0)->and(MobileInvoice::count())->toBe(0);
        $this->travel(30)->seconds();
        $this->postJson(route('agt.device.approve', 'issue'), $proof)->assertOk()->assertJsonPath('number', 'FT FT27NEW/1');
        ($this->phone)();
        $this->getJson(route('mobile.v1.invoices.recover', $this->invoice['client_key']))->assertOk()->assertJsonPath('data.document_no', 'FT FT27NEW/1');
        expect(MobileInvoice::count())->toBe(1)->and(FiscalDocument::count())->toBe(1)
            ->and(FiscalDocument::sole()->establishment_id)->toBe($this->shop->id)->and($this->hq->fresh()->next_number)->toBe(1);
        Http::assertSentCount(10);
    });
});
