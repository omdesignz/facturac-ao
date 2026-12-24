<?php

use App\Actions\ApproveRecurringInvoice;
use App\Actions\ConvertRecurringProfile;
use App\Actions\ImportAgtSeriesAuthorization;
use App\Actions\IssueFiscalDocument;
use App\Actions\SaveFiscalDocumentDraft;
use App\Actions\SyncAgtSeries;
use App\AgtConnectionCheckStatus;
use App\AgtConnectionStatus;
use App\AgtEnvironment;
use App\AgtOperation;
use App\AgtSubmissionStatus;
use App\Exceptions\FiscalFinalizationBlocked;
use App\Fiscal\Agt\Contracts\AgtGateway;
use App\Fiscal\Agt\Data\AgtSeriesData;
use App\Fiscal\Agt\Data\AgtSeriesRequestResult;
use App\Fiscal\Agt\Support\CanonicalJson;
use App\Fiscal\Agt\V2_0\AgtRequestPayloadBuilder;
use App\Fiscal\Documents\CurrentAgtState;
use App\Fiscal\Documents\FiscalDocumentNumber;
use App\FiscalDocumentEventType;
use App\FiscalDocumentStatus;
use App\FiscalDocumentType;
use App\FiscalSeriesContingency;
use App\FiscalSeriesStatus;
use App\Jobs\PollAgtSubmissionStatus;
use App\Jobs\SubmitAgtDocument;
use App\Models\AgtConnection;
use App\Models\AgtConnectionCheck;
use App\Models\AgtSubmission;
use App\Models\Customer;
use App\Models\Establishment;
use App\Models\FiscalDocument;
use App\Models\FiscalDocumentLine;
use App\Models\FiscalDocumentLineTax;
use App\Models\FiscalSeries;
use App\Models\LegalEntity;
use App\Models\RecurringInvoice;
use App\Models\User;
use App\Models\WorkspaceMembership;
use App\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Fortify;
use Spatie\Activitylog\Models\Activity;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * @return array{fingerprint: string}
 */
function provisionPhaseFourKey(string $directory, string $reference): array
{
    $path = $directory.'/'.$reference.'.pem';
    File::ensureDirectoryExists(dirname($path));
    $key = openssl_pkey_new([
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);

    if ($key === false || ! openssl_pkey_export($key, $privateKeyPem)) {
        throw new RuntimeException('Unable to create the synthetic phase four key.');
    }

    $details = openssl_pkey_get_details($key);

    if (! is_array($details) || ! is_string($details['key'] ?? null)) {
        throw new RuntimeException('Unable to inspect the synthetic phase four key.');
    }

    File::put($path, $privateKeyPem);

    return ['fingerprint' => hash('sha256', $details['key'])];
}

/**
 * @return array{
 *     user: User,
 *     legal_entity: LegalEntity,
 *     establishment: Establishment,
 *     connection: AgtConnection,
 *     series: FiscalSeries,
 *     draft: FiscalDocument,
 *     key_directory: string,
 *     software_fingerprint: string,
 *     taxpayer_fingerprint: string
 * }
 */
function phaseFourCompany(): array
{
    $keyDirectory = storage_path('framework/testing/agt-phase-four-'.Str::uuid());
    $softwareKey = provisionPhaseFourKey($keyDirectory, 'software/vap-hml');
    $taxpayerKey = provisionPhaseFourKey($keyDirectory, 'taxpayer/5000000001-hml');
    config()->set('agt.signing.key_directory', $keyDirectory);

    $user = User::factory()->withWorkspace('VAP Fase 4')->create([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('phase-four-secret'),
        'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(
            json_encode(['phase-four-recovery'], JSON_THROW_ON_ERROR),
        ),
        'two_factor_confirmed_at' => now(),
    ]);
    $workspace = $user->currentWorkspace()->firstOrFail();
    $legalEntity = LegalEntity::factory()->configured()->create([
        'workspace_id' => $workspace->id,
        'legal_name' => 'VAP Comércio, Lda.',
        'tax_identification_number' => '5000000001',
        'main_cae_code' => '62010',
    ]);
    $establishment = Establishment::factory()->headOffice()->create([
        'workspace_id' => $workspace->id,
        'legal_entity_id' => $legalEntity->id,
        'name' => 'Sede Luanda',
        'code' => 'LAD-001',
    ]);
    $connection = AgtConnection::factory()->create([
        'workspace_id' => $workspace->id,
        'legal_entity_id' => $legalEntity->id,
        'status' => AgtConnectionStatus::Verified,
        'basic_auth_username' => 'agt-hml-user',
        'basic_auth_password' => 'agt-hml-password',
        'product_id' => 'facturac.ao',
        'product_version' => '0.5.0',
        'software_validation_number' => 'AGT-SW-2026',
        'establishment_number' => 'AO-LAD-001',
        'software_key_reference' => 'software/vap-hml',
        'software_key_fingerprint' => $softwareKey['fingerprint'],
        'taxpayer_key_reference' => 'taxpayer/5000000001-hml',
        'taxpayer_key_fingerprint' => $taxpayerKey['fingerprint'],
        'verified_at' => now(),
    ]);
    $series = FiscalSeries::factory()->create([
        'workspace_id' => $workspace->id,
        'legal_entity_id' => $legalEntity->id,
        'establishment_id' => $establishment->id,
        'agt_connection_id' => $connection->id,
        'series_code' => 'FT26HML',
        'series_year' => (int) now('Africa/Luanda')->format('Y'),
        'document_type' => FiscalDocumentType::Invoice,
        'status' => FiscalSeriesStatus::Open,
        'contingency_indicator' => FiscalSeriesContingency::Normal,
        'invoicing_method' => 'FESF',
        'agt_first_document_no' => 'FT FT26HML/1',
        'agt_last_document_no' => 'FT FT26HML/500',
        'first_authorized_number' => 1,
        'last_authorized_number' => 500,
        'next_number' => 100,
    ]);
    $draft = app(SaveFiscalDocumentDraft::class)->execute(
        $legalEntity,
        $user,
        [
            'document_type' => FiscalDocumentType::Invoice->value,
            'document_date' => now('Africa/Luanda')->toDateString(),
            'due_date' => now('Africa/Luanda')->addDays(30)->toDateString(),
            'currency_code' => 'AOA',
            'establishment_public_id' => $establishment->public_id,
            'customer_public_id' => null,
            'customer' => [
                'name' => 'Cliente de Homologação, Lda.',
                'tax_identification_number' => '5411111111',
                'country_code' => 'AO',
                'address_line' => 'Talatona, Luanda',
            ],
            'notes' => 'Emissão fiscal de homologação.',
            'lines' => [[
                'operation_type' => 'TB',
                'product_code' => 'SERV-001',
                'product_description' => 'Serviço de consultoria',
                'quantity' => '2',
                'unit_of_measure' => 'un',
                'unit_price' => '1000.00',
                'discount_percentage' => '5',
                'tax_type' => 'IVA',
                'tax_code' => 'NOR',
                'tax_percentage' => '14',
                'tax_exemption_code' => null,
            ]],
        ],
    );

    return [
        'user' => $user,
        'legal_entity' => $legalEntity,
        'establishment' => $establishment,
        'connection' => $connection,
        'series' => $series,
        'draft' => $draft,
        'key_directory' => $keyDirectory,
        'software_fingerprint' => $softwareKey['fingerprint'],
        'taxpayer_fingerprint' => $taxpayerKey['fingerprint'],
    ];
}

/** @var array<string, mixed>|null */
$phaseFourState = null;

/** @return array<string, mixed> */
function phaseFourState(?array $state = null): array
{
    global $phaseFourState;

    if ($state !== null) {
        $phaseFourState = $state;
    }

    if ($phaseFourState === null) {
        throw new LogicException('The Phase 4 test company has not been prepared.');
    }

    return $phaseFourState;
}

/** @return array<string, int> */
function phaseFourPasswordSession(): array
{
    return ['auth.password_confirmed_at' => time()];
}

function decodePhaseFourJwsPayload(string $jws): array
{
    $segment = explode('.', $jws)[1] ?? '';
    $segment .= str_repeat('=', (4 - strlen($segment) % 4) % 4);
    $decoded = base64_decode(strtr($segment, '-_', '+/'), true);

    if (! is_string($decoded)) {
        throw new RuntimeException('Unable to decode the fiscal JWS payload.');
    }

    return json_decode($decoded, true, flags: JSON_THROW_ON_ERROR);
}

beforeEach(function () {
    phaseFourState(phaseFourCompany());
});

test('unsupported or unavailable series cannot allocate a number or enqueue fiscal delivery', function (array $changes) {
    $company = phaseFourState();
    Queue::fake();
    Http::preventStrayRequests();
    $company['series']->update($changes);
    $nextNumber = $company['series']->fresh()->next_number;
    $revision = $company['draft']->revision;

    expect(fn () => app(IssueFiscalDocument::class)->execute(
        $company['draft'],
        $company['user'],
        $company['series']->public_id,
        $revision,
    ))->toThrow(FiscalFinalizationBlocked::class);

    expect($company['series']->fresh()->next_number)->toBe($nextNumber)
        ->and($company['draft']->fresh()->document_no)->toBeNull()
        ->and($company['draft']->fresh()->revision)->toBe($revision)
        ->and(AgtSubmission::query()->count())->toBe(0);
    Queue::assertNothingPushed();
    Http::assertNothingSent();
})->with([
    'contingency requires its own authorized flow' => [['contingency_indicator' => FiscalSeriesContingency::Contingency]],
    'closed range' => [['status' => FiscalSeriesStatus::Closed]],
    'exhausted range' => [['next_number' => 501]],
    'different fiscal year' => [fn (): array => ['series_year' => (int) now('Africa/Luanda')->format('Y') + 1]],
    'different invoicing method' => [['invoicing_method' => 'FEPC']],
]);

afterEach(function () {
    File::deleteDirectory((string) phaseFourState()['key_directory']);
});

test('AOA-only issuance refuses foreign currencies and non-unit kwanza rates before any fiscal side effect', function (string $currency, int $rate) {
    $company = phaseFourState();
    Queue::fake();
    Http::preventStrayRequests();
    $company['draft']->update(['currency_code' => $currency, 'exchange_rate_micro' => $rate]);
    $before = $company['series']->fresh()->only(['next_number', 'last_issued_number', 'last_document_date', 'status']);
    $revision = $company['draft']->revision;

    expect(fn () => app(IssueFiscalDocument::class)->execute(
        $company['draft'], $company['user'], $company['series']->public_id, $revision,
    ))->toThrow(FiscalFinalizationBlocked::class, 'apenas em AOA');

    $draft = $company['draft']->fresh();
    expect($company['series']->fresh()->only(array_keys($before)))->toBe($before)
        ->and($draft->document_no)->toBeNull()
        ->and($draft->document_jws)->toBeNull()
        ->and($draft->issued_at)->toBeNull()
        ->and($draft->revision)->toBe($revision)
        ->and($draft->isMutable())->toBeTrue()
        ->and($draft->currency_code)->toBe($currency)
        ->and($draft->exchange_rate_micro)->toBe($rate)
        ->and($draft->printRecord()->exists())->toBeFalse()
        ->and($draft->events()->exists())->toBeFalse()
        ->and(AgtSubmission::query()->count())->toBe(0);
    Queue::assertNothingPushed();
    Http::assertNothingSent();
})->with([
    'USD' => ['USD', 1_000_000_000],
    'EUR' => ['EUR', 1_000_000_000],
    'ZAR' => ['ZAR', 1_000_000_000],
    'GBP' => ['GBP', 1_000_000_000],
    'BRL' => ['BRL', 1_000_000_000],
    'CNY' => ['CNY', 1_000_000_000],
    'NAD' => ['NAD', 1_000_000_000],
    'foreign currency at unit rate' => ['USD', 1_000_000],
    'AOA with inflated rate' => ['AOA', 2_000_000],
    'AOA with fractional rate' => ['AOA', 999_999],
    'AOA with zero rate' => ['AOA', 0],
]);

test('the AOA-only boundary applies to every issuable document type', function (FiscalDocumentType $type) {
    $company = phaseFourState();
    Queue::fake();
    Http::preventStrayRequests();
    $company['draft']->update(['document_type' => $type, 'currency_code' => 'USD']);

    expect(fn () => app(IssueFiscalDocument::class)->execute(
        $company['draft'], $company['user'], $company['series']->public_id, $company['draft']->revision,
    ))->toThrow(FiscalFinalizationBlocked::class, 'apenas em AOA');
    expect($company['series']->fresh()->next_number)->toBe(100)
        ->and($company['draft']->fresh()->document_no)->toBeNull()
        ->and(AgtSubmission::query()->count())->toBe(0);
    Queue::assertNothingPushed();
    Http::assertNothingSent();
})->with(FiscalDocumentType::issuable());

test('the composer offers only AOA and preserves an existing foreign draft for explicit correction', function () {
    $company = phaseFourState();
    $this->actingAs($company['user'])->get(route('invoices.create'))
        ->assertInertia(fn (Assert $page) => $page->component('Invoices/Create')
            ->where('currencies', ['AOA'])->where('document.currency_code', 'AOA'));

    $company['draft']->update(['currency_code' => 'USD', 'exchange_rate_micro' => 912_500_000]);
    $this->get(route('invoices.edit', $company['draft']))
        ->assertInertia(fn (Assert $page) => $page->component('Invoices/Create')
            ->where('currencies', ['AOA'])->where('document.currency_code', 'USD')
            ->where('document.exchange_rate', '912.500000'));
});

test('a positive document cannot issue a line that truncates to zero cents', function () {
    $company = phaseFourState();
    Queue::fake();
    Http::preventStrayRequests();
    $line = [
        'operation_type' => 'SG', 'operation_date' => null, 'product_code' => 'NORMAL',
        'product_description' => 'Serviço', 'quantity' => '1', 'unit_of_measure' => 'UN',
        'unit_price' => '100.00', 'discount_percentage' => '0', 'tax_type' => 'IVA',
        'tax_code' => 'NOR', 'tax_percentage' => '14', 'tax_exemption_code' => null,
    ];
    $draft = app(SaveFiscalDocumentDraft::class)->execute($company['legal_entity'], $company['user'], [
        'document_type' => 'FT', 'document_date' => now()->toDateString(), 'due_date' => null,
        'currency_code' => 'AOA', 'establishment_public_id' => $company['establishment']->public_id,
        'customer_public_id' => null,
        'customer' => ['name' => 'Consumidor final', 'tax_identification_number' => '999999999', 'country_code' => 'AO', 'address_line' => null],
        'notes' => null, 'references_document_public_id' => null, 'adjustment_reason' => null,
        'lines' => [$line, array_replace($line, ['product_code' => 'TINY', 'quantity' => '0.001', 'unit_price' => '0.01'])],
    ]);

    expect(fn () => app(IssueFiscalDocument::class)->execute(
        $draft, $company['user'], $company['series']->public_id, $draft->revision,
    ))->toThrow(FiscalFinalizationBlocked::class, 'Cada linha deve ter um valor sem imposto superior a zero');

    expect($company['series']->fresh()->next_number)->toBe(100)
        ->and($draft->fresh()->document_no)->toBeNull()
        ->and(AgtSubmission::query()->count())->toBe(0);
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

test('recurring issuance rechecks current authority without using browser workspace selection', function (string $condition, bool $allowed) {
    $company = phaseFourState();
    Queue::fake();
    Notification::fake();
    $issuer = $company['user'];
    $membership = WorkspaceMembership::query()->where('user_id', $issuer->id)->sole();

    $customer = Customer::factory()->create([
        'workspace_id' => $company['legal_entity']->workspace_id,
        'legal_entity_id' => $company['legal_entity']->id,
    ]);
    $profile = RecurringInvoice::factory()->autoIssuing()->create([
        'workspace_id' => $company['legal_entity']->workspace_id,
        'legal_entity_id' => $company['legal_entity']->id,
        'establishment_id' => $company['establishment']->id,
        'customer_id' => $customer->id,
        'created_by_user_id' => $issuer->id,
    ]);

    app(ApproveRecurringInvoice::class)->execute($profile, $issuer, AgtEnvironment::Homologation, CarbonImmutable::now()->addMonth());
    if ($condition === 'inactive') {
        $membership->update(['is_active' => false]);
    } elseif ($condition === 'viewer') {
        $membership->update(['role' => WorkspaceRole::Viewer]);
    } elseif ($condition === 'no-mfa') {
        $issuer->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();
    } elseif ($condition === 'unverified') {
        $issuer->forceFill(['email_verified_at' => null])->save();
    } elseif ($condition === 'other-browser-workspace') {
        $other = User::factory()->withWorkspace()->create();
        $issuer->update(['current_workspace_id' => $other->current_workspace_id]);
    }

    $document = app(ConvertRecurringProfile::class)->execute($profile, now('Africa/Luanda'));

    expect($document->status)->toBe($allowed ? FiscalDocumentStatus::Issued : FiscalDocumentStatus::Draft)
        ->and($company['series']->fresh()->next_number)->toBe($allowed ? 101 : 100)
        ->and($document->submissions()->count())->toBe($allowed ? 1 : 0);

    if (! $allowed) {
        Queue::assertNothingPushed();
        expect(Activity::query()
            ->where('event', 'automatic-issuance-refused')->count())->toBe(1);
    }
})->with([
    'active authority' => ['active', true],
    'revoked membership' => ['inactive', false],
    'downgraded role' => ['viewer', false],
    'removed MFA' => ['no-mfa', false],
    'unverified account' => ['unverified', false],
    'browser switched elsewhere' => ['other-browser-workspace', true],
]);

test('issuing is one atomic irreversible transaction with exact signed bytes and one sequence', function () {
    $company = phaseFourState();
    Queue::fake();

    $this->actingAs($company['user'])
        ->withSession(phaseFourPasswordSession())
        ->post(route('invoices.issue', $company['draft']), [
            'revision' => $company['draft']->revision,
            'series_public_id' => $company['series']->public_id,
        ])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success');

    $document = $company['draft']->fresh();
    $series = $company['series']->fresh();
    $submission = AgtSubmission::query()->firstOrFail();
    $request = json_decode($submission->request_body, true, flags: JSON_THROW_ON_ERROR);

    expect($document->status)->toBe(FiscalDocumentStatus::Issued)
        ->and($document->document_no)->toBe('FT FT26HML/100')
        ->and($document->issue_sequence)->toBe(100)
        ->and($document->frozen_at)->not->toBeNull()
        ->and($document->signable_payload_sha256)->toHaveLength(64)
        ->and($document->document_payload_sha256)->toHaveLength(64)
        ->and(substr_count((string) $document->document_jws, '.'))->toBe(2)
        ->and(array_keys(decodePhaseFourJwsPayload((string) $document->document_jws)))
        ->toBe([
            'companyName',
            'customerCountry',
            'customerTaxID',
            'documentDate',
            'documentNo',
            'documentTotals',
            'documentType',
            'taxRegistrationNumber',
        ])
        ->and($series->next_number)->toBe(101)
        ->and($series->last_issued_number)->toBe(100)
        ->and($series->status)->toBe(FiscalSeriesStatus::InUse)
        ->and($submission->status)->toBe(AgtSubmissionStatus::Pending)
        ->and($submission->request_body_sha256)->toBe(hash('sha256', $submission->request_body))
        ->and($request['numberOfEntries'])->toBe(1)
        ->and($request['documents'][0]['documentNo'])->toBe('FT FT26HML/100')
        ->and(substr_count((string) $request['documents'][0]['jwsDocumentSignature'], '.'))->toBe(2)
        ->and($document->events()->pluck('event_type')->all())
        ->toBe([
            FiscalDocumentEventType::Issued,
            FiscalDocumentEventType::SubmissionQueued,
        ]);

    Queue::assertPushed(
        SubmitAgtDocument::class,
        fn (SubmitAgtDocument $job): bool => $job->submissionId === $submission->id,
    );

    $this->actingAs($company['user'])
        ->withSession(phaseFourPasswordSession())
        ->post(route('invoices.issue', $document), [
            'revision' => $document->revision,
            'series_public_id' => $series->public_id,
        ])
        ->assertForbidden();

    expect($series->fresh()->next_number)->toBe(101)
        ->and(AgtSubmission::query()->count())->toBe(1);
});

test('a changed signing key rolls the whole issuance back without consuming a number', function () {
    $company = phaseFourState();
    Queue::fake();
    $company['connection']->forceFill([
        'taxpayer_key_fingerprint' => str_repeat('0', 64),
    ])->save();

    $this->actingAs($company['user'])
        ->withSession(phaseFourPasswordSession())
        ->from(route('invoices.edit', $company['draft']))
        ->post(route('invoices.issue', $company['draft']), [
            'revision' => $company['draft']->revision,
            'series_public_id' => $company['series']->public_id,
        ])
        ->assertRedirect(route('invoices.edit', $company['draft']))
        ->assertSessionHas('error');

    expect($company['draft']->fresh()->status)->toBe(FiscalDocumentStatus::Draft)
        ->and($company['draft']->fresh()->document_no)->toBeNull()
        ->and($company['series']->fresh()->next_number)->toBe(100)
        ->and(AgtSubmission::query()->doesntExist())->toBeTrue();

    Queue::assertNothingPushed();
});

test('MFA protects final issuance even when the password was recently confirmed', function () {
    $company = phaseFourState();
    $company['user']->forceFill([
        'two_factor_secret' => null,
        'two_factor_recovery_codes' => null,
        'two_factor_confirmed_at' => null,
    ])->save();

    $this->actingAs($company['user'])
        ->withSession(phaseFourPasswordSession())
        ->post(route('invoices.issue', $company['draft']), [
            'revision' => $company['draft']->revision,
            'series_public_id' => $company['series']->public_id,
        ])
        ->assertRedirect(route('settings.security'));

    expect($company['draft']->fresh()->status)->toBe(FiscalDocumentStatus::Draft)
        ->and($company['series']->fresh()->next_number)->toBe(100);
});

test('the issue dialog asks for the password itself instead of sending the person away', function () {
    $company = phaseFourState();
    Queue::fake();
    $payload = [
        'revision' => $company['draft']->revision,
        'series_public_id' => $company['series']->public_id,
    ];

    $this->actingAs($company['user'])
        ->from(route('invoices.edit', $company['draft']))
        ->post(route('invoices.issue', $company['draft']), $payload)
        ->assertRedirect(route('invoices.edit', $company['draft']))
        ->assertSessionHasErrors(['password' => 'Escreva a sua palavra-passe para emitir.']);

    $this->post(route('invoices.issue', $company['draft']), [...$payload, 'password' => 'not-the-password'])
        ->assertSessionHasErrors(['password' => 'A palavra-passe não está correcta.']);

    expect($company['draft']->fresh()->status)->toBe(FiscalDocumentStatus::Draft)
        ->and($company['series']->fresh()->next_number)->toBe(100)
        ->and(session('auth.password_confirmed_at'))->toBeNull();

    $this->post(route('invoices.issue', $company['draft']), [...$payload, 'password' => 'password'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('documents.index', ['documento' => $company['draft']->public_id]))
        ->assertSessionHas('success');

    expect($company['draft']->fresh()->status)->toBe(FiscalDocumentStatus::Issued)
        ->and(session('auth.password_confirmed_at'))->toBeInt();
});

test('a password confirmed in the last three hours is not asked again, and an older one is', function () {
    $company = phaseFourState();
    Queue::fake();

    $this->actingAs($company['user'])
        ->withSession(['auth.password_confirmed_at' => time() - 10_801])
        ->post(route('invoices.issue', $company['draft']), [
            'revision' => $company['draft']->revision,
            'series_public_id' => $company['series']->public_id,
        ])
        ->assertSessionHasErrors('password');

    $this->withSession(['auth.password_confirmed_at' => time() - 60])
        ->post(route('invoices.issue', $company['draft']), [
            'revision' => $company['draft']->revision,
            'series_public_id' => $company['series']->public_id,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('documents.index', ['documento' => $company['draft']->public_id]));
});

test('a new invoice can be issued from the composer before it is saved', function () {
    $company = phaseFourState();

    $this->actingAs($company['user'])
        ->get(route('invoices.create'))
        ->assertInertia(fn ($page) => $page
            ->component('Invoices/Create')
            ->where('permissions.issue', true)
            ->where('guardrails.mfa_enabled', true)
            ->where('guardrails.password_confirmed', false));

    $this->withSession(phaseFourPasswordSession())
        ->get(route('invoices.create'))
        ->assertInertia(fn ($page) => $page->where('guardrails.password_confirmed', true));
});

test('when the owner waives two-step verification for issuing, issuing needs only the password', function () {
    $company = phaseFourState();
    Queue::fake();
    $company['user']->forceFill([
        'two_factor_secret' => null,
        'two_factor_recovery_codes' => null,
        'two_factor_confirmed_at' => null,
    ])->save();
    $company['draft']->workspace->forceFill(['requires_mfa_to_issue' => false])->save();

    $this->actingAs($company['user'])
        ->get(route('invoices.edit', $company['draft']))
        ->assertInertia(fn ($page) => $page
            ->where('guardrails.mfa_enabled', false)
            ->where('guardrails.issuing_verified', true));

    $this->post(route('invoices.issue', $company['draft']), [
        'revision' => $company['draft']->revision,
        'series_public_id' => $company['series']->public_id,
        'password' => 'password',
    ])->assertSessionHasNoErrors()
        ->assertRedirect(route('documents.index', ['documento' => $company['draft']->public_id]));

    expect($company['draft']->fresh()->status)->toBe(FiscalDocumentStatus::Issued);

    // The waiver is for issuing only: other sensitive operations still ask.
    $this->withSession(phaseFourPasswordSession())
        ->put(route('agt.connection.update'), [])
        ->assertRedirect(route('settings.security'));
});

test('series synchronization applies the AGT contract without ever rewinding the local cursor', function () {
    $company = phaseFourState();
    Http::preventStrayRequests();
    Http::fake([
        'https://sifphml.minfin.gov.ao/sigt/fe/v1/listarSeries' => Http::response([
            'resultCode' => '0',
            'errorList' => [],
            'seriesResultCount' => 1,
            'seriesInfo' => [[
                'seriesCode' => 'FT26HML',
                'seriesYear' => (int) now('Africa/Luanda')->format('Y'),
                'documentType' => 'FT',
                'seriesStatus' => 'U',
                'seriesCreationDate' => now('Africa/Luanda')->toDateString(),
                'firstDocumentApproved' => 'FT FT26HML/1',
                'lastDocumentApproved' => 'FT FT26HML/750',
                'firstDocumentCreated' => 'FT FT26HML/1',
                'lastDocumentCreated' => 'FT FT26HML/75',
                'invoicingMethod' => 'FESF',
                'seriesContingencyIndicator' => 'N',
            ]],
        ]),
    ]);

    $this->actingAs($company['user'])
        ->withSession(phaseFourPasswordSession())
        ->from(route('agt.connection.show'))
        ->post(route('agt.series.sync'))
        ->assertRedirect(route('agt.connection.show'))
        ->assertSessionHas('success');

    $series = $company['series']->fresh();
    $check = AgtConnectionCheck::query()->latest('id')->firstOrFail();

    expect($series->next_number)->toBe(100)
        ->and($series->last_authorized_number)->toBe(750)
        ->and($series->status)->toBe(FiscalSeriesStatus::InUse)
        ->and($check->operation)->toBe(AgtOperation::SyncSeries)
        ->and($check->status)->toBe(AgtConnectionCheckStatus::Passed)
        ->and($check->request_body_sha256)->toHaveLength(64)
        ->and($check->response_body_sha256)->toHaveLength(64);

    Http::assertSent(function (Request $request): bool {
        $payload = json_decode($request->body(), true);

        return $request->url() === 'https://sifphml.minfin.gov.ao/sigt/fe/v1/listarSeries'
            && is_array($payload)
            && $payload['taxRegistrationNumber'] === '5000000001'
            && $payload['seriesYear'] === (int) now('Africa/Luanda')->format('Y')
            && substr_count((string) $payload['jwsSignature'], '.') === 2;
    });
});

test('a protected series request uses the AGT contract and imports the authorization', function () {
    $company = phaseFourState();
    $year = (int) now('Africa/Luanda')->format('Y');
    Http::preventStrayRequests();
    Http::fake([
        'https://sifphml.minfin.gov.ao/sigt/fe/v1/solicitarSerie' => Http::response([
            'resultCode' => 1,
            'errorList' => [],
            'seriesFEResult' => [
                'seriesCode' => 'FR26HML',
                'authorizedQuantity' => '750',
                'firstDocumentNo' => '1',
                'lastDocumentNo' => '750',
            ],
        ]),
        'https://sifphml.minfin.gov.ao/sigt/fe/v1/listarSeries' => Http::response([
            'resultCode' => '0',
            'errorList' => [],
            'seriesResultCount' => 1,
            'seriesInfo' => [[
                'seriesCode' => 'FR26HML',
                'seriesYear' => $year,
                'documentType' => 'FR',
                'seriesStatus' => 'A',
                'seriesCreationDate' => now('Africa/Luanda')->toDateString(),
                'firstDocumentApproved' => 'FR FR26HML/1',
                'lastDocumentApproved' => 'FR FR26HML/750',
                'firstDocumentCreated' => null,
                'lastDocumentCreated' => null,
                'invoicingMethod' => 'FESF',
                'seriesContingencyIndicator' => 'N',
            ]],
        ]),
    ]);

    $this->actingAs($company['user'])
        ->withSession(phaseFourPasswordSession())
        ->from(route('agt.connection.show'))
        ->post(route('agt.series.store'), [
            'document_type' => FiscalDocumentType::InvoiceReceipt->value,
            'series_year' => $year,
        ])
        ->assertRedirect(route('agt.connection.show'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success');

    $series = FiscalSeries::query()
        ->where('legal_entity_id', $company['legal_entity']->id)
        ->where('series_code', 'FR26HML')
        ->firstOrFail();
    $requestCheck = AgtConnectionCheck::query()
        ->where('operation', AgtOperation::RequestSeries)
        ->firstOrFail();

    expect($series->document_type)->toBe(FiscalDocumentType::InvoiceReceipt)
        ->and($series->series_year)->toBe($year)
        ->and($series->next_number)->toBe(1)
        ->and($series->last_authorized_number)->toBe(750)
        ->and($requestCheck->status)->toBe(AgtConnectionCheckStatus::Passed)
        ->and($requestCheck->request_body_sha256)->toHaveLength(64)
        ->and($requestCheck->response_body_sha256)->toHaveLength(64)
        ->and(AgtConnectionCheck::query()->where('operation', AgtOperation::SyncSeries)->exists())
        ->toBeTrue();

    Http::assertSent(function (Request $request) use ($year): bool {
        if ($request->url() !== 'https://sifphml.minfin.gov.ao/sigt/fe/v1/solicitarSerie') {
            return false;
        }

        $payload = json_decode($request->body(), true);

        return is_array($payload)
            && $payload['schemaVersion'] === '2.0'
            && $payload['taxRegistrationNumber'] === '5000000001'
            && $payload['seriesYear'] === $year
            && $payload['documentType'] === 'FR'
            && $payload['establishmentNumber'] === 'AO-LAD-001'
            && $payload['seriesContingencyIndicator'] === 'N'
            && decodePhaseFourJwsPayload((string) $payload['jwsSignature']) == [
                'taxRegistrationNumber' => '5000000001',
                'seriesYear' => $year,
                'documentType' => 'FR',
                'establishmentNumber' => 'AO-LAD-001',
                'seriesContingencyIndicator' => 'N',
            ];
    });
    Http::assertSentCount(2);
});

test('abbreviated AGT listings cannot replace authorized ranges or enable issuing', function () {
    $company = phaseFourState();
    $before = $company['series']->fresh()->getAttributes();
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response([
        'resultCode' => '1', 'seriesResultCount' => '1',
        'seriesInfo' => [[
            'seriesCode' => 'FT26HML', 'seriesYear' => (int) now('Africa/Luanda')->format('Y'),
            'documentType' => 'FT', 'seriesStatus' => 'A',
            'seriesCreationDate' => now()->toDateTimeLocalString(),
            'firstDocumentNumber' => '1', 'firstDocumentCreated' => '', 'lastDocumentCreated' => '',
            'invoicingMethod' => 'SOFTWARE',
        ]],
    ])]);

    $result = app(SyncAgtSeries::class)->execute(
        $company['connection'], $company['legal_entity'], $company['establishment'], $company['user'],
    );

    expect($result['successful'])->toBeFalse()
        ->and($result['synchronized'])->toBe(0)
        ->and($result['message'])->toContain('limites autorizados')
        ->and($company['series']->fresh()->getAttributes())->toBe($before)
        ->and(FiscalSeries::query()->where('legal_entity_id', $company['legal_entity']->id)->count())->toBe(1)
        ->and(AgtConnectionCheck::query()->latest('id')->firstOrFail()->status)->toBe(AgtConnectionCheckStatus::Failed);
});

test('a series cannot be requested outside the current AGT year window', function () {
    $company = phaseFourState();
    Http::preventStrayRequests();

    $this->actingAs($company['user'])
        ->withSession(phaseFourPasswordSession())
        ->post(route('agt.series.store'), [
            'document_type' => FiscalDocumentType::Invoice->value,
            'series_year' => (int) now('Africa/Luanda')->format('Y') + 2,
        ])
        ->assertSessionHasErrors('series_year');

    Http::assertNothingSent();
});

test('the status response keeps document errors using the current errorCode field', function () {
    $company = phaseFourState();
    Http::preventStrayRequests();
    Http::fake([
        'https://sifphml.minfin.gov.ao/sigt/fe/v1/obterEstado' => Http::response([
            'resultCode' => '2',
            'requestErrorList' => [],
            'documentStatusList' => [[
                'documentNo' => 'FT FT26HML/100',
                'documentStatus' => 'I',
                'errorList' => [[
                    'errorCode' => 'E21',
                    'errorDescription' => 'Valor da linha incompatível.',
                ]],
            ]],
        ]),
    ]);

    $result = app(AgtGateway::class)->queryInvoiceStatus(
        $company['connection'],
        $company['legal_entity'],
        '123456789012345',
    );

    expect($result->successful)->toBeTrue()
        ->and($result->documents)->toHaveCount(1)
        ->and($result->documents[0]->status)->toBe('I')
        ->and($result->documents[0]->errorCodes)->toBe(['E21']);
});

test('the durable outbox reuses frozen bytes and records receipt validation and append-only evidence', function () {
    $company = phaseFourState();
    Queue::fake();
    $submission = app(IssueFiscalDocument::class)->execute(
        $company['draft'],
        $company['user'],
        $company['series']->public_id,
        $company['draft']->revision,
    );
    $frozenRequestBody = $submission->request_body;
    Http::preventStrayRequests();
    Http::fake([
        'https://sifphml.minfin.gov.ao/sigt/fe/v1/registarFactura' => Http::response([
            'requestID' => '123456789012345',
        ]),
    ]);

    (new SubmitAgtDocument($submission->id))->handle(app(AgtGateway::class));

    $submission = $submission->fresh();

    expect($submission->status)->toBe(AgtSubmissionStatus::Received)
        ->and($submission->request_id)->toBe('123456789012345')
        ->and($submission->attempt_count)->toBe(1)
        ->and($submission->attempts()->count())->toBe(1)
        ->and($submission->attempts()->firstOrFail()->request_body)->toBe($frozenRequestBody);

    Http::assertSent(
        fn (Request $request): bool => $request->url()
            === 'https://sifphml.minfin.gov.ao/sigt/fe/v1/registarFactura'
            && $request->body() === $frozenRequestBody,
    );
    Queue::assertPushed(
        PollAgtSubmissionStatus::class,
        fn (PollAgtSubmissionStatus $job): bool => $job->submissionId === $submission->id,
    );

    (new SubmitAgtDocument($submission->id))->handle(app(AgtGateway::class));
    expect($submission->attempts()->count())->toBe(1);

    Http::fake([
        'https://sifphml.minfin.gov.ao/sigt/fe/v1/obterEstado' => Http::response([
            'resultCode' => '0',
            'requestErrorList' => [],
            'documentStatusList' => [[
                'documentNo' => $company['draft']->fresh()->document_no,
                'documentStatus' => 'V',
                'errorList' => [],
            ]],
        ]),
    ]);

    $submission->update(['next_attempt_at' => null]);
    (new PollAgtSubmissionStatus($submission->id))->handle(app(AgtGateway::class));
    $submission = $submission->fresh();

    expect(CurrentAgtState::validated($company['draft']->fresh()))->toBeTrue()
        ->and($company['draft']->fresh()->status)->toBe(FiscalDocumentStatus::Issued);

    expect($submission->status)->toBe(AgtSubmissionStatus::Valid)
        ->and($submission->attempt_count)->toBe(2)
        ->and($submission->attempts()->count())->toBe(2)
        ->and($submission->documentEvents()->latest('id')->firstOrFail()->event_type)
        ->toBe(FiscalDocumentEventType::Validated)
        ->and((string) DB::table('agt_submission_attempts')
            ->where('agt_submission_id', $submission->id)
            ->value('request_body'))
        ->not->toContain('FT FT26HML/100');

    $this->actingAs($company['user'])
        ->get(route('agt.submissions.index', ['submission' => $submission->public_id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Agt/Submissions/Index')
            ->where('summary.valid', 1)
            ->where('selected.public_id', $submission->public_id)
            ->where('selected.status', 'valid')
            ->has('selected.attempts', 2)
            ->has('selected.events', 4)
            ->where('guardrails.raw_payloads_exposed', false)
            ->missing('selected.request_body')
            ->missing('selected.attempts.0.request_body')
            ->missing('selected.attempts.0.response_body'));

    expect(fn () => $submission->attempts()->firstOrFail()->update([
        'safe_message' => 'Evidence altered',
    ]))->toThrow(DomainException::class);
});

test('the issue dialog previews the number exactly as the series will compose it', function () {
    // The dialog shows the future number before the server assigns it. If the
    // two ever spelled it differently, the confirmation would promise one
    // number and the document would carry another.
    expect(app(FiscalDocumentNumber::class)->compose(FiscalDocumentType::Invoice, ' 2026 ', 149))
        ->toBe('FT 2026/149');

    $page = (string) file_get_contents(resource_path('js/pages/Invoices/Create.vue'));

    expect($page)
        ->toContain('`${form.document_type} ${series.series_code.trim().toUpperCase()}/${series.next_number}`')
        ->toContain('Depois · Emitido')
        ->toMatch('/Fica\s+no\s+histórico\s+com\s+o\s+seu\s+nome,\s+a\s+hora/u')
        ->toContain('Confirmar emissão');
});

test('issuing freezes how the document prints in the same transaction', function () {
    $company = phaseFourState();
    Queue::fake();

    app(IssueFiscalDocument::class)->execute(
        $company['draft'],
        $company['user'],
        $company['series']->public_id,
        $company['draft']->revision,
    );

    $record = $company['draft']->fresh()->printRecord;

    expect($record)->not->toBeNull()
        ->and($record->layout_version)->toBe(config('fiscal.print.layout'))
        ->and($record->issuer['tax_identification_number'])->toBe($company['draft']->legalEntity->tax_identification_number)
        ->and($record->source_sha256)->toHaveLength(64);
});

test('every document number starts with its own type code, not the invoice\'s', function (FiscalDocumentType $type, string $expected) {
    expect(app(FiscalDocumentNumber::class)->compose($type, '2026SEDE', 7))->toBe($expected);
})->with([
    'invoice' => [FiscalDocumentType::Invoice, 'FT 2026SEDE/7'],
    'invoice-receipt' => [FiscalDocumentType::InvoiceReceipt, 'FR 2026SEDE/7'],
    'receipt' => [FiscalDocumentType::Receipt, 'RG 2026SEDE/7'],
    'credit note' => [FiscalDocumentType::CreditNote, 'NC 2026SEDE/7'],
    'debit note' => [FiscalDocumentType::DebitNote, 'ND 2026SEDE/7'],
]);

test('series synchronization isolates identical series codes in different environments', function () {
    $company = phaseFourState();
    $production = $company['connection']->replicate();
    $production->environment = AgtEnvironment::Production;
    $production->save();
    $productionSeries = $company['series']->replicate();
    $productionSeries->agt_connection_id = $production->id;
    $productionSeries->environment = 'production';
    $productionSeries->save();
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response([
        'resultCode' => '0', 'errorList' => [], 'seriesResultCount' => 1,
        'seriesInfo' => [['seriesCode' => 'FT26HML', 'seriesYear' => (int) now()->format('Y'), 'documentType' => 'FT',
            'seriesStatus' => 'U', 'seriesCreationDate' => now()->toDateString(), 'firstDocumentApproved' => '1',
            'lastDocumentApproved' => '750', 'firstDocumentCreated' => '1', 'lastDocumentCreated' => '75',
            'invoicingMethod' => 'FESF', 'seriesContingencyIndicator' => 'N']],
    ])]);
    $before = $productionSeries->fresh()->getAttributes();
    $result = app(SyncAgtSeries::class)->execute($company['connection'], $company['legal_entity'], $company['establishment'], $company['user']);
    expect($result['successful'])->toBeTrue();
    expect($productionSeries->fresh()->getAttributes())->toBe($before);
    expect($company['series']->fresh()->agt_last_document_created)->toBe('75');
});

test('adjustment issuance freezes the original line reference or blocks without consuming a number', function (FiscalDocumentType $type, ?int $referenceLineNumber) {
    $company = phaseFourState();
    Queue::fake();
    Http::preventStrayRequests();
    $source = FiscalDocument::factory()->create([
        'workspace_id' => $company['legal_entity']->workspace_id,
        'legal_entity_id' => $company['legal_entity']->id,
        'establishment_id' => $company['establishment']->id,
        'created_by_user_id' => $company['user']->id,
        'updated_by_user_id' => $company['user']->id,
        'environment' => 'homologation',
    ]);
    foreach ([1, 2, 3] as $lineNumber) {
        $line = FiscalDocumentLine::factory()->create([
            'fiscal_document_id' => $source->id, 'line_number' => $lineNumber, 'quantity_units' => 20_000,
            'unit_price_base_minor' => 1000_00, 'unit_price_micros' => 950_000_000, 'discount_rate_basis_points' => 500,
        ]);
        FiscalDocumentLineTax::factory()->create(['fiscal_document_line_id' => $line->id]);
    }
    FiscalDocument::withoutEvents(fn () => $source->forceFill([
        'status' => FiscalDocumentStatus::Issued, 'document_no' => 'FT ORIGINAL/1', 'system_entry_at' => now(),
    ])->save());
    $company['draft']->update([
        'document_type' => $type,
        'references_document_id' => $source->id,
        'references_document_no' => $source->document_no,
        'adjustment_reason' => 'Correcção parcial',
    ]);
    $company['draft']->lines()->firstOrFail()->update(['reference_line_number' => $referenceLineNumber]);
    $company['series']->update(['document_type' => $type]);
    $response = $this->actingAs($company['user'])->withSession(phaseFourPasswordSession())
        ->post(route('invoices.issue', $company['draft']), [
            'revision' => $company['draft']->revision,
            'series_public_id' => $company['series']->public_id,
        ]);
    if ($referenceLineNumber !== 3) {
        $response->assertSessionHas('error', 'Seleccione uma linha válida do documento original emitido.');
        expect($company['draft']->fresh()->status)->toBe(FiscalDocumentStatus::Draft)
            ->and($company['draft']->fresh()->document_no)->toBeNull()
            ->and($company['series']->fresh()->next_number)->toBe(100)
            ->and(AgtSubmission::count())->toBe(0);
        Queue::assertNothingPushed();
    } else {
        $response->assertSessionHasNoErrors();
        $submission = AgtSubmission::firstOrFail();
        $request = json_decode($submission->request_body, true, flags: JSON_THROW_ON_ERROR);
        expect($request['documents'][0]['lines'][0]['referenceInfo']['referenceItemLineNo'])->toBe(3)
            ->and($request['documents'][0]['lines'][0]['lineNumber'])->toBe(1)
            ->and($company['series']->fresh()->next_number)->toBe(101);
        Queue::assertPushed(SubmitAgtDocument::class);
    }
    Http::assertNothingSent();
})->with([FiscalDocumentType::CreditNote, FiscalDocumentType::DebitNote])->with([3, null, 99]);

/** @return array{body: string, authorization: AgtSeriesRequestResult, listed: AgtSeriesData} */
function phaseFourSeriesCreationEvidence(array $company): array
{
    $connection = $company['connection'];
    $connection->update(['establishment_number' => $company['establishment']->code]);
    $payload = app(AgtRequestPayloadBuilder::class)->requestSeries(
        $connection, $company['legal_entity'], FiscalDocumentType::Invoice,
        (int) now('Africa/Luanda')->format('Y'), FiscalSeriesContingency::Normal, (string) Str::uuid(), now('UTC'),
    );
    $body = app(CanonicalJson::class)->encode($payload);

    return [
        'body' => $body,
        'authorization' => new AgtSeriesRequestResult(
            true, '/solicitarSerie', 200, hash('sha256', $body), hash('sha256', 'synthetic-creation-response'),
            '1', [], 'FT26IMPORTED', 750, '1', '750', 'Série autorizada.', 1,
        ),
        'listed' => new AgtSeriesData(
            'FT26IMPORTED', (int) now('Africa/Luanda')->format('Y'), FiscalDocumentType::Invoice,
            FiscalSeriesStatus::Open, now()->toDateString(), null, null, null, null, 'SOFTWARE', null,
        ),
    ];
}

test('a signed creation receipt imports its exact scoped authorization without rewinding numbers', function () {
    $company = phaseFourState();
    $evidence = phaseFourSeriesCreationEvidence($company);
    $importer = app(ImportAgtSeriesAuthorization::class);
    $series = $importer->execute(
        $company['connection'], $company['legal_entity'], $company['establishment'], $company['user'],
        $evidence['body'], $evidence['authorization'], $evidence['listed'],
    );

    expect($series->first_authorized_number)->toBe(1)
        ->and($series->last_authorized_number)->toBe(750)
        ->and($series->next_number)->toBe(1)
        ->and($series->environment)->toBe('homologation')
        ->and($series->invoicing_method)->toBe('FESF')
        ->and($series->contingency_indicator)->toBe(FiscalSeriesContingency::Normal);
    $series->update(['next_number' => 12, 'last_issued_number' => 11, 'status' => FiscalSeriesStatus::InUse]);
    $again = $importer->execute(
        $company['connection'], $company['legal_entity'], $company['establishment'], $company['user'],
        $evidence['body'], $evidence['authorization'], $evidence['listed'],
    );

    expect($again->id)->toBe($series->id)->and($again->next_number)->toBe(12)
        ->and($again->status)->toBe(FiscalSeriesStatus::InUse)
        ->and(Activity::query()->where('event', 'agt-series-authorization-imported')->latest('id')->firstOrFail()
            ->properties['creation_response_body_sha256'])->toBe($evidence['authorization']->responseBodySha256);
});

test('creation authorization import rejects altered signatures or mismatched context without storing a series', function (string $mutation) {
    $company = phaseFourState();
    $evidence = phaseFourSeriesCreationEvidence($company);
    $request = json_decode($evidence['body'], true, flags: JSON_THROW_ON_ERROR);
    $listed = $evidence['listed'];
    if ($mutation === 'signature') {
        $request['jwsSignature'] = 'altered.signature';
    } elseif ($mutation === 'taxpayer') {
        $request['taxRegistrationNumber'] = '5000000099';
    } elseif ($mutation === 'software') {
        $request['softwareInfo']['softwareInfoDetail']['productVersion'] = 'different';
    } elseif ($mutation === 'series') {
        $listed = new AgtSeriesData(
            'FT26OTHER', $listed->seriesYear, $listed->documentType, $listed->status,
            $listed->creationDate, null, null, null, null, 'SOFTWARE', null,
        );
    }
    $body = app(CanonicalJson::class)->encode($request);
    $authorization = new AgtSeriesRequestResult(
        true, '/solicitarSerie', 200, hash('sha256', $body), hash('sha256', 'synthetic-creation-response'),
        '1', [], 'FT26IMPORTED', $mutation === 'quantity' ? 749 : 750, '1', '750', 'Série autorizada.', 1,
    );
    expect(fn () => app(ImportAgtSeriesAuthorization::class)->execute(
        $company['connection'], $company['legal_entity'], $company['establishment'], $company['user'],
        $body, $authorization, $listed,
    ))->toThrow(DomainException::class);
    expect(FiscalSeries::query()->where('series_code', 'FT26IMPORTED')->exists())->toBeFalse();
})->with(['signature', 'taxpayer', 'software', 'series', 'quantity']);

test('creation authorization import enforces active management authority and homologation scope', function (string $condition) {
    $company = phaseFourState();
    $evidence = phaseFourSeriesCreationEvidence($company);
    if ($condition === 'viewer') {
        WorkspaceMembership::query()->where('user_id', $company['user']->id)
            ->where('workspace_id', $company['legal_entity']->workspace_id)->update(['role' => WorkspaceRole::Viewer->value]);
    } else {
        $connection = $company['connection']->replicate();
        $connection->environment = AgtEnvironment::Production;
        $connection->save();
        $company['connection'] = $connection;
        config()->set('agt.environments.production.enabled', true);
    }

    $attempt = fn () => app(ImportAgtSeriesAuthorization::class)->execute(
        $company['connection'], $company['legal_entity'], $company['establishment'], $company['user'],
        $evidence['body'], $evidence['authorization'], $evidence['listed'],
    );
    if ($condition === 'viewer') {
        expect($attempt)->toThrow(HttpException::class);
    } else {
        expect($attempt)->toThrow(DomainException::class);
    }
    expect(FiscalSeries::query()->where('series_code', 'FT26IMPORTED')->exists())->toBeFalse();
})->with(['viewer', 'production']);

/** @return array{company: array<string, mixed>, submission: AgtSubmission, body: string, uuid: string, cursor: int} */
function phaseFourFailureSubmission(): array
{
    $company = phaseFourState();
    Queue::fake();
    Notification::fake();
    Http::preventStrayRequests();
    $submission = app(IssueFiscalDocument::class)->execute($company['draft'], $company['user'], $company['series']->public_id, $company['draft']->revision);

    return ['company' => $company, 'submission' => $submission, 'body' => $submission->request_body,
        'uuid' => $submission->submission_uuid, 'cursor' => $company['series']->fresh()->next_number];
}

test('transient registration failures retry identical frozen bytes without allocating another fiscal number', function (int $status) {
    $case = phaseFourFailureSubmission();
    $submission = $case['submission'];
    Http::fake(['*' => Http::sequence()->push(['errorList' => [['idError' => 'E98']]], $status)->push(['requestID' => '123456789012345'], 200)]);
    (new SubmitAgtDocument($submission->id))->handle(app(AgtGateway::class));
    expect($submission->fresh()->status)->toBe(AgtSubmissionStatus::Retrying)
        ->and($submission->fresh()->next_attempt_at->isFuture())->toBeTrue();
    (new SubmitAgtDocument($submission->id))->handle(app(AgtGateway::class));
    Http::assertSentCount(1);
    $submission->refresh()->update(['next_attempt_at' => null]);
    (new SubmitAgtDocument($submission->id))->handle(app(AgtGateway::class));

    expect($submission->fresh()->status)->toBe(AgtSubmissionStatus::Received)
        ->and($submission->fresh()->submission_uuid)->toBe($case['uuid'])
        ->and($submission->fresh()->request_body)->toBe($case['body'])
        ->and($submission->attempts()->pluck('request_body')->unique()->all())->toBe([$case['body']])
        ->and($case['company']['series']->fresh()->next_number)->toBe($case['cursor']);
    Http::assertSentCount(2);
    (new SubmitAgtDocument($submission->id))->handle(app(AgtGateway::class));
    Http::assertSentCount(2);
})->with([408, 425, 429, 500, 502, 503, 504]);

test('a lost acknowledgement replays the same UUID and bytes against an idempotent receiver simulation', function () {
    $case = phaseFourFailureSubmission();
    $submission = $case['submission'];
    $remoteLedger = [];
    $calls = 0;
    Http::fake(function (Request $request) use (&$remoteLedger, &$calls) {
        $calls++;
        $payload = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
        $uuid = $payload['submissionUUID'];
        $hash = hash('sha256', $request->body());
        if (! isset($remoteLedger[$uuid])) {
            $remoteLedger[$uuid] = $hash;
            throw new ConnectionException('Injected acknowledgement loss after remote receipt');
        }
        expect($remoteLedger[$uuid])->toBe($hash);

        return Http::response(['requestID' => '123456789012345']);
    });
    (new SubmitAgtDocument($submission->id))->handle(app(AgtGateway::class));
    expect($submission->fresh()->status)->toBe(AgtSubmissionStatus::Retrying);
    $submission->refresh()->update(['next_attempt_at' => null]);
    (new SubmitAgtDocument($submission->id))->handle(app(AgtGateway::class));
    expect($calls)->toBe(2)->and($remoteLedger)->toHaveCount(1)
        ->and($submission->fresh()->request_id)->toBe('123456789012345')
        ->and($case['company']['series']->fresh()->next_number)->toBe($case['cursor']);
});

test('permanent registration failures remain unvalidated and do not loop or consume a second number', function (int $status, mixed $payload) {
    $case = phaseFourFailureSubmission();
    $submission = $case['submission'];
    Http::fake(['*' => Http::response($payload, $status)]);
    (new SubmitAgtDocument($submission->id))->handle(app(AgtGateway::class));
    expect($submission->fresh()->status)->toBe(is_string($payload) ? AgtSubmissionStatus::Failed : AgtSubmissionStatus::Rejected)
        ->and(CurrentAgtState::validated($submission->fiscalDocument))->toBeFalse()
        ->and($submission->fresh()->request_id)->toBeNull()
        ->and($submission->fresh()->next_attempt_at)->toBeNull();
    (new SubmitAgtDocument($submission->id))->handle(app(AgtGateway::class));
    Http::assertSentCount(1);
    expect($submission->fresh()->request_body)->toBe($case['body'])
        ->and($case['company']['series']->fresh()->next_number)->toBe($case['cursor']);
})->with([
    'unauthorized' => [401, ['errorList' => [['idError' => 'E_AUTH']]]],
    'forbidden' => [403, ['errorList' => [['idError' => 'E_AUTH']]]],
    'invalid structure' => [422, ['errorList' => [['idError' => 'E01']]]],
    'HTTP 200 rejection' => [200, ['requestID' => '', 'errorList' => [['idError' => 'E01']]]],
    'malformed acknowledgement' => [200, 'not-json'],
]);

test('retry exhaustion keeps immutable evidence and stops after the bounded attempt count', function () {
    $case = phaseFourFailureSubmission();
    $submission = $case['submission'];
    Http::fake(['*' => Http::response([], 503)]);
    foreach ([10, 30, 120, 300, null] as $index => $delay) {
        $submission->refresh()->update(['next_attempt_at' => null]);
        (new SubmitAgtDocument($submission->id))->handle(app(AgtGateway::class));
        $submission->refresh();
        expect($submission->attempt_count)->toBe($index + 1);
        if ($delay !== null) {
            expect($submission->status)->toBe(AgtSubmissionStatus::Retrying)
                ->and($submission->next_attempt_at->getTimestamp())->toBeGreaterThanOrEqual(now()->getTimestamp() + $delay - 2);
        }
    }
    expect($submission->status)->toBe(AgtSubmissionStatus::Failed)
        ->and($submission->next_attempt_at)->toBeNull()
        ->and($submission->attempts()->count())->toBe(5)
        ->and($submission->attempts()->pluck('request_body')->unique()->all())->toBe([$case['body']]);
    (new SubmitAgtDocument($submission->id))->handle(app(AgtGateway::class));
    Http::assertSentCount(5);
    expect($case['company']['series']->fresh()->next_number)->toBe($case['cursor']);
});

test('transient and processing status results defer polling and then retain authoritative validation', function (int $status, array $intermediate) {
    $case = phaseFourFailureSubmission();
    $submission = $case['submission'];
    Http::fake(['*' => Http::response(['requestID' => '123456789012345'])]);
    (new SubmitAgtDocument($submission->id))->handle(app(AgtGateway::class));
    $submission->refresh()->update(['next_attempt_at' => null]);
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(['*' => Http::sequence()->push($intermediate, $status)->push([
        'resultCode' => '0', 'requestErrorList' => [''], 'documentStatusList' => [[
            'documentNo' => $submission->fiscalDocument->document_no, 'documentStatus' => 'V', 'errorList' => [''],
        ]],
    ])]);
    (new PollAgtSubmissionStatus($submission->id))->handle(app(AgtGateway::class));
    expect($submission->fresh()->status->canPoll())->toBeTrue()
        ->and($submission->fresh()->next_attempt_at->isFuture())->toBeTrue()
        ->and(CurrentAgtState::validated($submission->fiscalDocument))->toBeFalse();
    (new PollAgtSubmissionStatus($submission->id))->handle(app(AgtGateway::class));
    Http::assertSentCount(1);
    $submission->refresh()->update(['next_attempt_at' => null]);
    (new PollAgtSubmissionStatus($submission->id))->handle(app(AgtGateway::class));
    expect($submission->fresh()->status)->toBe(AgtSubmissionStatus::Valid)
        ->and(CurrentAgtState::acceptanceEvidenceSatisfied($submission->fiscalDocument))->toBeTrue()
        ->and($submission->fresh()->request_body)->toBe($case['body'])
        ->and($case['company']['series']->fresh()->next_number)->toBe($case['cursor']);
})->with([
    'premature 7' => [200, ['resultCode' => '7', 'requestErrorList' => ['']]],
    'processing 8' => [200, ['resultCode' => '8', 'requestErrorList' => ['']]],
    'processing E96' => [422, ['requestErrorList' => [['idError' => 'E96']]]],
    'premature E97' => [422, ['requestErrorList' => [['idError' => 'E97']]]],
    'rate limit' => [429, ['requestErrorList' => [['idError' => 'E98']]]],
    'service unavailable' => [503, []],
]);

test('invalid cancelled and malformed final responses never become valid or trigger registration again', function (array|string $response, AgtSubmissionStatus $expected) {
    $case = phaseFourFailureSubmission();
    $submission = $case['submission'];
    Http::fake(['*' => Http::response(['requestID' => '123456789012345'])]);
    (new SubmitAgtDocument($submission->id))->handle(app(AgtGateway::class));
    $submission->refresh()->update(['next_attempt_at' => null]);
    if (is_array($response) && isset($response['documentStatusList'])) {
        $response['documentStatusList'][0]['documentNo'] = $submission->fiscalDocument->document_no;
    }
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response($response)]);
    (new PollAgtSubmissionStatus($submission->id))->handle(app(AgtGateway::class));
    expect($submission->fresh()->status)->toBe($expected)
        ->and(CurrentAgtState::validated($submission->fiscalDocument))->toBeFalse()
        ->and($submission->fresh()->next_attempt_at)->toBeNull();
    (new PollAgtSubmissionStatus($submission->id))->handle(app(AgtGateway::class));
    (new SubmitAgtDocument($submission->id))->handle(app(AgtGateway::class));
    Http::assertSentCount(1);
})->with([
    'invalid' => [['resultCode' => '2', 'requestErrorList' => [], 'documentStatusList' => [['documentNo' => '', 'documentStatus' => 'I', 'errorList' => [['idError' => 'E01']]]]], AgtSubmissionStatus::Invalid],
    'cancelled' => [['resultCode' => '9', 'requestErrorList' => []], AgtSubmissionStatus::Cancelled],
    'malformed JSON' => ['not-json', AgtSubmissionStatus::Failed],
    'malformed error list' => [['resultCode' => '0', 'requestErrorList' => false], AgtSubmissionStatus::Failed],
]);

test('lost acknowledgement with a duplicate request ID reconciles only after a bound final status', function (bool $matchingDocument) {
    $case = phaseFourFailureSubmission();
    $submission = $case['submission'];
    $calls = 0;
    $bodies = [];
    Http::fake(function (Request $request) use (&$calls, &$bodies) {
        $calls++;
        $bodies[] = $request->body();
        if ($calls === 1) {
            throw new ConnectionException('Injected lost acknowledgement');
        }

        return Http::response(['requestID' => '123456789012345', 'errorList' => [['idError' => 'E99']]]);
    });
    (new SubmitAgtDocument($submission->id))->handle(app(AgtGateway::class));
    $submission->refresh()->update(['next_attempt_at' => null]);
    (new SubmitAgtDocument($submission->id))->handle(app(AgtGateway::class));
    expect($submission->fresh()->status)->toBe(AgtSubmissionStatus::Received)
        ->and($submission->fresh()->last_error_codes)->toBe(['E99'])
        ->and(CurrentAgtState::validated($submission->fiscalDocument))->toBeFalse()
        ->and(array_unique($bodies))->toBe([$case['body']]);
    $submission->refresh()->update(['next_attempt_at' => null]);
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response([
        'resultCode' => '0', 'requestErrorList' => [''], 'documentStatusList' => [[
            'documentNo' => $matchingDocument ? $submission->fiscalDocument->document_no : 'FT DIFFERENT/1',
            'documentStatus' => 'V', 'errorList' => [''],
        ]],
    ])]);
    (new PollAgtSubmissionStatus($submission->id))->handle(app(AgtGateway::class));
    expect($submission->fresh()->status)->toBe($matchingDocument ? AgtSubmissionStatus::Valid : AgtSubmissionStatus::Failed)
        ->and(CurrentAgtState::acceptanceEvidenceSatisfied($submission->fiscalDocument))->toBe($matchingDocument)
        ->and($case['company']['series']->fresh()->next_number)->toBe($case['cursor'])
        ->and($submission->fresh()->submission_uuid)->toBe($case['uuid']);
})->with([true, false]);

test('duplicate errors without an unambiguous original request ID cannot schedule reconciliation', function (array $response) {
    $case = phaseFourFailureSubmission();
    Http::fake(['*' => Http::response($response)]);
    (new SubmitAgtDocument($case['submission']->id))->handle(app(AgtGateway::class));
    expect($case['submission']->fresh()->status)->toBe(AgtSubmissionStatus::Rejected)
        ->and($case['submission']->fresh()->request_id)->toBeNull()
        ->and($case['submission']->fresh()->next_attempt_at)->toBeNull();
})->with([
    'missing request ID' => [['errorList' => [['idError' => 'E99']]]],
    'additional error' => [['requestID' => '123456789012345', 'errorList' => [['idError' => 'E99'], ['idError' => 'E01']]]],
]);
