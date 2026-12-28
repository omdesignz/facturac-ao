<?php

use App\Fiscal\Agt\Contracts\SigningKeyResolver;
use App\Fiscal\Agt\Data\ResolvedSigningKey;
use App\Models\AgtConnection;
use App\Models\Establishment;
use App\Models\FiscalSeries;
use App\Models\LegalEntity;
use App\Models\User;
use App\Models\WorkspaceMembership;
use App\WorkspaceRole;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Fortify;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    Http::preventStrayRequests();
    config([
        'inertia.ssr.enabled' => false,
        'agt.taxpayer_verification' => ['enabled' => false],
        'agt.environments.production.enabled' => false,
    ]);
    $this->admin = User::factory()->withWorkspace()->create([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('test'),
        'two_factor_confirmed_at' => now(),
    ]);
    $this->company = LegalEntity::factory()->configured()->create(['workspace_id' => $this->admin->current_workspace_id]);
    Establishment::factory()->headOffice()->create(['workspace_id' => $this->company->workspace_id, 'legal_entity_id' => $this->company->id]);
    $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => now()->timestamp]);
    $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
    $this->page = route('agt.taxpayer-keys.show');
    $this->challenge = route('agt.taxpayer-keys.challenge');
    $this->intent = [
        'company' => $this->company->public_id, 'nif' => $this->company->tax_identification_number,
        'confirmed' => true, 'check_agt' => false, 'previous' => null,
    ];
});

/** @param array<string, mixed> $intent
 * @return array<string, mixed>
 */
function taxpayerKeySubmission(array $intent, OpenSSLAsymmetricKey $key): array
{
    $challenge = test()->postJson(route('agt.taxpayer-keys.challenge'), $intent)->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')->json();
    $message = 'facturac.ao/agt/taxpayer-key/v1:'.$intent['company'].':'.$intent['nif'].':'.$challenge['nonce'];
    openssl_sign($message, $signature, $key, OPENSSL_ALGO_SHA256);
    $public = openssl_pkey_get_details($key)['key'];
    $input = $challenge['signing_input'];
    if ($intent['check_agt']) {
        openssl_sign($input, $agtSignature, $key, OPENSSL_ALGO_SHA256);
    } else {
        expect($input)->toBeNull();
    }

    return [
        ...$intent, 'nonce' => $challenge['nonce'],
        'public_key' => preg_replace('/-----[^-]+-----|\s/', '', $public),
        'proof' => base64_encode($signature),
        ...($intent['check_agt'] ? ['agt_signature' => base64_encode($agtSignature)] : []),
    ];
}

function configureTaxpayerProbe(): string
{
    $software = openssl_pkey_new(['private_key_bits' => 2048]);
    openssl_pkey_export($software, $pem);
    $public = openssl_pkey_get_details($software)['key'];
    $fingerprint = hash('sha256', $public);
    test()->mock(SigningKeyResolver::class)->shouldReceive('resolve')->with('software/test')
        ->andReturn(new ResolvedSigningKey($pem, $fingerprint, 2048));
    config(['agt.taxpayer_verification' => [
        'enabled' => true, 'basic_auth_username' => 'fake-producer', 'basic_auth_password' => 'synthetic-only',
        'product_id' => 'Test', 'product_version' => '1.1.0', 'software_validation_number' => 'TEST',
        'software_key_reference' => 'software/test', 'software_key_fingerprint' => $fingerprint,
    ]]);

    return $public;
}

test('the setup step records only encrypted public material after a one-time proof and leaves issuance alone', function (): void {
    $this->get(route('onboarding'))->assertInertia(fn (Assert $page) => $page->where('taxpayerKeyState', 'new'));
    $this->get($this->page)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertInertia(fn (Assert $page) => $page->component('Agt/TaxpayerKeys')->where('canCheckAgt', false)
            ->where('company.nif', $this->intent['nif'])->where('registration.fingerprint', null));
    $key = openssl_pkey_new(['private_key_bits' => 2048]);
    $public = openssl_pkey_get_details($key)['key'];
    $payload = taxpayerKeySubmission($this->intent, $key);
    $result = $this->postJson($this->page, $payload)->assertOk()->assertJsonPath('confirmed_at', null)
        ->assertJsonPath('fingerprint', hash('sha256', $public))->assertJsonMissingPath('public_key');
    $this->company->refresh();
    expect($result->json('proved_at'))->not->toBeNull()
        ->and($this->company->agt_taxpayer_public_key)->toBe($public)
        ->and($this->company->getRawOriginal('agt_taxpayer_public_key'))->not->toContain('PUBLIC KEY')
        ->and($this->company->toJson())->not->toContain('agt_taxpayer_public_key')
        ->and(Activity::all()->toJson())->not->toContain($payload['public_key'], $payload['proof'], 'PUBLIC KEY')
        ->and(Activity::where('event', 'taxpayer-key-proved')->count())->toBe(1)
        ->and(AgtConnection::count())->toBe(0);
    $this->postJson($this->page, $payload)->assertUnprocessable();
    $this->get(route('agt.connection.show'))->assertInertia(fn (Assert $page) => $page->where('taxpayerKeyState', 'proved')
        ->where('setupProgress.production_ready', false)->where('connection.public_id', null));
    $this->intent['previous'] = hash('sha256', $public);
    $again = [...taxpayerKeySubmission($this->intent, $key), 'public_key' => null];
    $this->postJson($this->page, $again)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('fingerprint', hash('sha256', $public));
    $this->postJson($this->page, $again)->assertJsonValidationErrors('nonce');
    $this->company->update(['tax_identification_number' => '5000123456']);
    expect($this->company->fresh()->agt_taxpayer_public_key)->toBeNull()->and($this->company->fresh()->agt_key_proved_at)->toBeNull();
    Http::assertNothingSent();
});

test('company admins can check keys but MFA, password freshness, active role and impersonation are enforced', function (): void {
    $membership = WorkspaceMembership::where('user_id', $this->admin->id)->sole();
    $membership->update(['role' => WorkspaceRole::Administrator]);
    $this->postJson($this->challenge, $this->intent)->assertOk();
    $this->travel(11)->minutes();
    $this->postJson($this->challenge, $this->intent)->assertStatus(423);
    $this->travelBack();
    $this->withSession(['impersonator_id' => 9]);
    session()->save();
    $this->get($this->page)->assertForbidden();
    session()->forget('impersonator_id');
    session()->save();
    $membership->update(['role' => WorkspaceRole::Accountant]);
    $this->get($this->page)->assertForbidden();
    $this->postJson($this->challenge, $this->intent)->assertForbidden();
    $this->postJson($this->page, $this->intent)->assertForbidden();
    $membership->update(['role' => WorkspaceRole::Owner, 'is_active' => false]);
    $this->postJson($this->challenge, $this->intent)->assertRedirect(route('workspace.setup'));
    $membership->update(['is_active' => true]);
    $this->admin->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();
    $this->get($this->page)->assertRedirect(route('settings.security'));
    Http::assertNothingSent();
});

test('rejects stale companies, environment and credential injection, unexpected data and missing consent', function (): void {
    foreach (['company' => 'another-company', 'nif' => 'wrong', 'confirmed' => false, 'check_agt' => true,
        'environment' => 'homologation', 'taxpayer_key_reference' => 'test', 'private_key' => 'never-echo'] as $field => $value) {
        $this->postJson($this->challenge, [...$this->intent, $field => $value])
            ->assertUnprocessable()->assertDontSee('never-echo')->assertSessionMissing('_old_input');
    }
    $this->post($this->page, ['private_key' => 'never-echo'])->assertForbidden()->assertSessionMissing('_old_input');
    Http::assertNothingSent();
});

test('a tampered, expired or weak proof never saves a key or contacts AGT', function (): void {
    $key = openssl_pkey_new(['private_key_bits' => 2048]);
    $data = taxpayerKeySubmission($this->intent, $key);
    $this->postJson($this->page, [...$data, 'proof' => base64_encode(random_bytes(256))])->assertJsonValidationErrors('proof');
    $this->postJson($this->page, $data)->assertJsonValidationErrors('nonce');
    $this->postJson($this->page, taxpayerKeySubmission($this->intent, openssl_pkey_new(['private_key_bits' => 1024])))
        ->assertJsonValidationErrors('public_key');
    $data = taxpayerKeySubmission($this->intent, $key);
    $this->travel(121)->seconds();
    $this->postJson($this->page, $data)->assertJsonValidationErrors('nonce');
    expect($this->company->fresh()->agt_key_proved_at)->toBeNull();
    Http::assertNothingSent();
});

test('a proof cannot be reused by an administrator of another company with the same NIF', function (): void {
    $data = taxpayerKeySubmission($this->intent, openssl_pkey_new(['private_key_bits' => 2048]));
    $another = User::factory()->withWorkspace()->create([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('second-test'),
        'two_factor_confirmed_at' => now(),
    ]);
    $other = LegalEntity::factory()->configured()->create([
        'workspace_id' => $another->current_workspace_id, 'tax_identification_number' => $this->intent['nif'],
    ]);
    $this->actingAs($another)->postJson($this->page, $data)->assertJsonValidationErrors('company');
    $this->postJson($this->page, [...$data, 'company' => $other->public_id])->assertJsonValidationErrors('nonce');
    expect($other->fresh()->agt_taxpayer_public_key)->toBeNull()->and($this->company->fresh()->agt_taxpayer_public_key)->toBeNull();
    Http::assertNothingSent();
});

test('a public-key-only registration can be confirmed later without copying or returning the public key', function (): void {
    $key = openssl_pkey_new(['private_key_bits' => 2048]);
    $stored = $this->postJson($this->page, taxpayerKeySubmission($this->intent, $key))->assertOk()->json();
    $this->intent['previous'] = $stored['fingerprint'];
    $this->intent['check_agt'] = true;
    configureTaxpayerProbe();
    $wrongKey = openssl_pkey_new(['private_key_bits' => 2048]);
    $this->postJson($this->page, [...taxpayerKeySubmission($this->intent, $wrongKey), 'public_key' => null])
        ->assertJsonValidationErrors('proof');
    Http::assertNothingSent();
    Http::fake(['*' => Http::response(['resultCode' => '1', 'seriesResultCount' => '0'])]);
    $this->postJson($this->page, [...taxpayerKeySubmission($this->intent, $key), 'public_key' => null])
        ->assertOk()->assertJsonMissingPath('public_key')->assertJsonPath('fingerprint', $stored['fingerprint']);
    Http::assertSentCount(1);
    expect($this->company->fresh()->agt_key_confirmed_at)->not->toBeNull();
});

test('a signed, explicitly enabled production query checks both signatures and never creates a series or a connection', function (): void {
    $software = configureTaxpayerProbe();
    $key = openssl_pkey_new(['private_key_bits' => 2048]);
    $public = openssl_pkey_get_details($key)['key'];
    $this->intent['check_agt'] = true;
    $this->get($this->page)->assertDontSee('synthetic-only')->assertDontSee('software/test')
        ->assertInertia(fn (Assert $page) => $page->where('canCheckAgt', true));
    Http::fake(['https://sifp.minfin.gov.ao/sigt/fe/v1/listarSeries' => Http::response(['resultCode' => '1', 'seriesResultCount' => '0'])]);
    $data = taxpayerKeySubmission($this->intent, $key);
    $this->postJson($this->page, [...$data, 'agt_signature' => $data['proof']])->assertJsonValidationErrors('proof');
    Http::assertNothingSent();
    $data = taxpayerKeySubmission($this->intent, $key);
    $result = $this->postJson($this->page, $data)->assertOk();
    expect($result->json('confirmed_at'))->not->toBeNull()->and(AgtConnection::count())->toBe(0)->and(FiscalSeries::count())->toBe(0);
    Http::assertSentCount(1);
    Http::assertSent(function (Request $request) use ($software, $public): bool {
        $body = $request->data();
        expect($body['taxRegistrationNumber'])->toBe($this->company->tax_identification_number)
            ->and($body['establishmentNumber'])->toBe('SEDE')
            ->and($body['softwareInfo']['softwareInfoDetail']['productId'])->toBe('Test');
        foreach ([[$body['jwsSignature'], $public], [$body['softwareInfo']['jwsSoftwareSignature'], $software]] as [$jws, $pem]) {
            [$header, $payload, $signature] = explode('.', $jws);
            expect(openssl_verify($header.'.'.$payload, base64_decode(strtr($signature, '-_', '+/')), $pem, OPENSSL_ALGO_SHA256))->toBe(1);
        }

        return $request->method() === 'POST' && str_ends_with($request->url(), '/listarSeries');
    });
    $this->get(route('onboarding'))->assertInertia(fn (Assert $page) => $page
        ->where('taxpayerKeyState', 'confirmed')->where('setupProgress.production_ready', false));
    $this->intent['previous'] = hash('sha256', $public);
    $other = taxpayerKeySubmission($this->intent, openssl_pkey_new(['private_key_bits' => 2048]));
    $this->postJson($this->page, $other)->assertJsonValidationErrors('public_key');
    Http::assertSentCount(1);
    expect($this->company->fresh()->agt_taxpayer_public_key)->toBe($public);
});

test('producer misconfiguration and AGT rejections never become successful checks', function (): void {
    configureTaxpayerProbe();
    $this->intent['check_agt'] = true;
    $key = openssl_pkey_new(['private_key_bits' => 2048]);
    Http::fake(['*' => Http::sequence()
        ->push(['resultCode' => '1', 'errorList' => [['idError' => 'E40', 'descriptionError' => 'private-server-message']]])
        ->push(['resultCode' => '1', 'seriesResultCount' => '0', 'errorList' => [['descriptionError' => 'private-server-message']]])
        ->push(['seriesInfo' => []])
        ->push(['resultCode' => '1', 'seriesResultCount' => '0'], 401),
    ]);
    for ($i = 0; $i < 4; $i++) {
        $this->postJson($this->page, taxpayerKeySubmission($this->intent, $key))
            ->assertJsonValidationErrors('check_agt')->assertDontSee('private-server-message');
    }
    config(['agt.taxpayer_verification.software_key_fingerprint' => str_repeat('0', 64)]);
    $this->postJson($this->challenge, $this->intent)->assertJsonValidationErrors('check_agt');
    Http::assertSentCount(4);
    expect($this->company->fresh()->agt_key_proved_at)->toBeNull()->and($this->company->fresh()->agt_key_confirmed_at)->toBeNull();
});
