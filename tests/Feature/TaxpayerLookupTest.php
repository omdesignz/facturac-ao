<?php

use App\Actions\SignInMobileDevice;
use App\Fiscal\Agt\Signing\OpenSslJwsSigner;
use App\Jobs\CheckCompanyVatRegime;
use App\Models\Customer;
use App\Models\LegalEntity;
use App\Models\PushDevice;
use App\Models\User;
use App\Models\WorkspaceMembership;
use App\Notifications\PushChannel;
use App\Notifications\VatRegimeChanged;
use App\WorkspaceRole;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    config(['app.debug' => false, 'agt.nif_lookup_enabled' => true, 'inertia.ssr.enabled' => false]);
    Http::preventStrayRequests();
    $this->owner = User::factory()->withWorkspace()->create();
    $this->workspace = $this->owner->currentWorkspace;
    $this->intent = ['workspace' => $this->workspace->public_id, 'purpose' => 'company', 'nif' => '5000000001'];
    $this->endpoint = 'https://sifp.minfin.gov.ao/sigt/contribuinte/consultarNIF/v5/obter';
    $this->record = ['nome' => 'Oficina de teste', 'numeroNIF' => '5000000001', 'estadoContribuinte' => 'A', 'regimeIva' => 'SIMP',
        'indicadorNaoResidente' => 'F', 'tipoContribuinte' => 'COLLECTIVE'];
    $this->responseFor = static fn (array $row): array => ['ObterContribuinte' => ['mensagem' => 'Consulta realizada com sucesso.', 'contribuinte' => $row]];
    $this->actingAs($this->owner);

    static $key;
    $key ??= openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    $detail = ['productId' => 'facturac.ao', 'productVersion' => '1.1.0', 'softwareValidationNumber' => 'FE/TEST', 'signatureVersion' => 1];
    $signer = app(OpenSslJwsSigner::class);
    $input = $signer->signingInput($detail);
    openssl_sign($input, $bytes, $key, OPENSSL_ALGO_SHA256);
    $profile = ['username' => 'example-producer', 'password' => 'example-password',
        'software_public' => openssl_pkey_get_details($key)['key'],
        'software' => ['softwareInfoDetail' => $detail, 'jwsSoftwareSignature' => $input.'.'.$signer->base64Url($bytes)]];
    DB::table('agt_device_producers')->insert(['id' => 1, 'enabled_at' => now(), 'profile' => Crypt::encryptString(json_encode($profile, JSON_THROW_ON_ERROR))]);
});

test('the company lookup binds the response to the requested NIF and only maps current regimes', function (string $code, ?string $regime): void {
    Http::fake([$this->endpoint.'*' => Http::response(($this->responseFor)([...$this->record, 'regimeIva' => $code]))]);
    $this->postJson(route('agt.nif'), $this->intent)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertExactJson(['record' => ['name' => 'Oficina de teste', 'active' => true, 'regime' => $regime]]);
    $this->postJson(route('agt.nif'), $this->intent)->assertOk();
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $r): bool => $r->method() === 'GET' && $r->url() === $this->endpoint.'?tipoDocumento=NIF&numeroDocumento=5000000001'
        && $r->hasHeader('Authorization', 'Basic '.base64_encode('example-producer:example-password')));
    expect(LegalEntity::count())->toBe(0);
})->with([['GNAD', 'general'], ['SIMP', 'simplified'], ['EXCL', 'exclusion'], ['', null], ['TRAG', null], ['NBND', null], ['other', null]]);

test('the client lookup preserves BI letters and leading zeros without leaking buyer VAT or changing company settings', function (): void {
    $entity = LegalEntity::factory()->configured()->create(['workspace_id' => $this->workspace->id]);
    $nif = '000000001LA123';
    Http::fake([$this->endpoint.'*' => Http::response(($this->responseFor)([...$this->record, 'numeroNIF' => $nif, 'estadoContribuinte' => 'G']))]);
    $this->postJson(route('agt.nif'), [...$this->intent, 'purpose' => 'customer', 'nif' => $nif])
        ->assertExactJson(['record' => ['name' => 'Oficina de teste', 'active' => false, 'regime' => null]]);
    Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), 'numeroDocumento='.$nif));
    expect(Customer::count())->toBe(0);
    $this->post(route('customers.store'), ['name' => 'Oficina de teste', 'tax_identification_number' => $nif, 'country_code' => 'AO', 'is_active' => true])->assertSessionHasNoErrors();
    expect($entity->customers()->sole()->tax_identification_number)->toBe($nif)
        ->and($entity->refresh()->tax_regime->value)->toBe('general');
});

test('unavailable, malformed, redirected and mismatched responses cannot populate a profile', function (): void {
    Http::fake([$this->endpoint.'*' => Http::sequence()
        ->push('Forbidden', 403)->push(['raw' => 'sensitive'])->push('bad JSON')
        ->push('', 302, ['Location' => 'https://invalid.example'])
        ->push(($this->responseFor)([...$this->record, 'numeroNIF' => '0000000000']))
        ->push(($this->responseFor)([...$this->record, 'estadoContribuinte' => 'Z']))
        ->pushFailedConnection()]);
    for ($i = 0; $i < 7; $i++) {
        $this->postJson(route('agt.nif'), $this->intent)->assertOk()->assertExactJson(['record' => null]);
    }
    Http::assertSentCount(7);
});

test('lookup requires write permission, a matching workspace and a valid non-generic NIF', function (): void {
    Http::fake();
    $this->postJson(route('agt.nif'), [...$this->intent, 'workspace' => 'other'])->assertForbidden();
    $this->postJson(route('agt.nif'), [...$this->intent, 'purpose' => 'customer'])->assertForbidden();
    foreach (['9999999999', '123', '123456789QZ123&foo', 'https://invalid.example'] as $value) {
        $this->postJson(route('agt.nif'), [...$this->intent, 'nif' => $value])->assertUnprocessable();
    }
    WorkspaceMembership::where('user_id', $this->owner->id)->update(['role' => WorkspaceRole::Viewer->value]);
    LegalEntity::factory()->create(['workspace_id' => $this->workspace->id]);
    foreach (['company', 'customer'] as $purpose) {
        $this->postJson(route('agt.nif'), [...$this->intent, 'purpose' => $purpose])->assertForbidden();
    }
    Http::assertNothingSent();
});

test('issuer save checks the server result and keeps the manual fallback for unavailable data', function (string $state, string $code, ?string $error): void {
    Http::fake([$this->endpoint.'*' => Http::response(($this->responseFor)([...$this->record, 'estadoContribuinte' => $state, 'regimeIva' => $code]))]);
    $this->postJson(route('agt.nif'), $this->intent)->assertOk();
    $form = ['legal_name' => 'Oficina de teste', 'tax_identification_number' => '500.000.000-1', 'tax_regime' => 'simplified', 'tax_regime_confirmed' => true,
        'main_cae_code' => '46900', 'establishment_code' => 'SEDE', 'establishment_name' => 'Sede', 'address_line' => 'Rua de teste', 'municipality' => 'Luanda', 'province_code' => 'LUA'];
    $result = $this->put(route('onboarding.update'), $form);
    if ($error) {
        $result->assertSessionHasErrors($error);
        expect(LegalEntity::count())->toBe(0);
    } else {
        $result->assertSessionHasNoErrors();
        expect($this->workspace->legalEntities()->sole()->tax_regime->value)->toBe('simplified');
    }
    Http::assertSentCount(1);
})->with([['G', 'SIMP', 'tax_identification_number'], ['F', 'SIMP', 'tax_identification_number'], ['A', 'GNAD', 'tax_regime'], ['A', 'SIMP', null], ['A', '', null]]);

test('disabled production access and excessive lookups send nothing to AGT', function (): void {
    Http::fake();
    DB::table('agt_device_producers')->update(['enabled_at' => null]);
    for ($i = 0; $i < 10; $i++) {
        $this->postJson(route('agt.nif'), $this->intent)->assertExactJson(['record' => null]);
    }
    $this->postJson(route('agt.nif'), $this->intent)->assertTooManyRequests();
    Http::assertNothingSent();
});

test('mobile directory scopes the lookup to the pinned workspace and hides customer VAT details', function (): void {
    Sanctum::actingAs($this->owner, [SignInMobileDevice::TOKEN_ABILITY]);
    Http::fake([$this->endpoint.'*' => Http::response(($this->responseFor)($this->record))]);
    $url = route('mobile.v1.agt.nif');
    $this->withHeader('X-Company', 'wrong')->postJson($url, $this->intent)->assertConflict();
    $this->withHeader('X-Company', $this->workspace->public_id)->postJson($url, [...$this->intent, 'workspace' => 'other'])->assertForbidden();
    Http::assertNothingSent();
    $this->postJson($url, $this->intent)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertExactJson(['data' => ['record' => ['name' => 'Oficina de teste', 'active' => true, 'regime' => 'simplified']]]);
    $version = $this->getJson(route('mobile.v1.company.settings'))->json('data.profile_version');
    $fields = ['password' => 'password', 'expected_version' => $version, 'legal_name' => 'Oficina de teste', 'tax_identification_number' => '5000000001',
        'tax_regime' => 'general', 'tax_regime_confirmed' => true, 'main_cae_code' => '46900', 'establishment_code' => 'SEDE', 'establishment_name' => 'Sede',
        'address_line' => 'Rua Rei Katyavala', 'municipality' => 'Luanda', 'province_code' => 'LUA'];
    $this->putJson(route('mobile.v1.company.profile'), $fields)->assertUnprocessable()->assertJsonValidationErrors('tax_regime');
    expect(LegalEntity::count())->toBe(0);
    $this->putJson(route('mobile.v1.company.profile'), [...$fields, 'tax_regime' => 'simplified'])->assertOk();
    $this->postJson($url, [...$this->intent, 'purpose' => 'customer'])->assertOk()
        ->assertExactJson(['data' => ['record' => ['name' => 'Oficina de teste', 'active' => true, 'regime' => null]]]);
    Http::assertSentCount(2);
});

test('daily VAT check selects only configured companies and honours the lookup switch', function (): void {
    Queue::fake();
    $company = LegalEntity::factory()->configured()->create();
    LegalEntity::factory()->create();
    LegalEntity::factory()->configured()->create(['status' => 'suspended']);
    $this->artisan('agt:monitor-vat')->assertSuccessful();
    Queue::assertPushed(CheckCompanyVatRegime::class, fn ($job) => $job->companyId === $company->id);
    config(['agt.nif_lookup_enabled' => false]);
    $this->artisan('agt:monitor-vat')->assertSuccessful();
    Queue::assertPushed(CheckCompanyVatRegime::class, 1);
    Http::assertNothingSent();
});

test('VAT observations alert managers once per change and leave saved settings untouched', function (): void {
    Notification::fake();
    config(['services.apns.key_id' => 'KEY1234567', 'services.apns.team_id' => 'TEAM123456',
        'services.apns.private_key' => 'fake', 'services.apns.bundle_id' => 'ao.facturac.app']);
    PushDevice::factory()->for($this->owner)->create();
    $company = LegalEntity::factory()->configured()->create(['workspace_id' => $this->workspace->id, 'tax_identification_number' => $this->intent['nif']]);
    $add = fn ($role, $active = true) => WorkspaceMembership::factory()->create(['workspace_id' => $company->workspace_id, 'role' => $role, 'is_active' => $active])->user;
    $admin = $add('administrator');
    $viewer = $add('viewer');
    $inactive = $add('owner', false);
    $data = fn ($regime, $status = 'A') => ($this->responseFor)([...$this->record, 'regimeIva' => $regime, 'estadoContribuinte' => $status]);
    Http::fake([$this->endpoint.'*' => Http::sequence()->push($data('SIMP'))->push($data('SIMP'))->push($data('EXCL', 'G'))->push($data('OLD'))->push($data('GNAD'))]);
    $check = fn () => app()->call([new CheckCompanyVatRegime($company->id), 'handle']);
    $check();
    $check();
    Http::assertSentCount(1);
    Notification::assertSentTo($this->owner, VatRegimeChanged::class, function ($notice, $channels) {
        expect($channels)->toContain('mail', PushChannel::class, 'database')
            ->and($notice->afterCommit)->toBeTrue()
            ->and($notice->url())->toBe(route('company-setup.show', ['workspace' => $this->workspace, 'section' => 'profile']))
            ->and($notice->shouldSend($this->owner, 'mail'))->toBeTrue()
            ->and($notice->toMail($this->owner)->render()->toHtml())->toContain('Regime simplificado', 'Regime geral')
            ->and(json_encode($notice->toPush($this->owner)))->not->toContain('5000000001', 'simplificado');
        $this->owner->notification_preferences = ['vat_regime_changed' => ['mail' => false]];
        expect($notice->shouldSend($this->owner, 'mail'))->toBeFalse();

        return true;
    });
    Notification::assertSentTo($admin, VatRegimeChanged::class);
    Notification::assertNotSentTo([$viewer, $inactive], VatRegimeChanged::class);
    $this->workspace->memberships()->where('user_id', $admin->id)->update(['is_active' => false]);
    expect(Notification::sent($admin, VatRegimeChanged::class)->first()->shouldSend($admin, 'mail'))->toBeFalse();
    for ($i = 0; $i < 3; $i++) {
        $this->travel(1)->days();
        $check();
    }
    Notification::assertSentToTimes($this->owner, VatRegimeChanged::class, 1);
    $this->travel(1)->days();
    $check();
    Notification::assertSentToTimes($this->owner, VatRegimeChanged::class, 2);
    Notification::assertSentToTimes($admin, VatRegimeChanged::class, 1);
    expect($company->refresh()->tax_regime->value)->toBe('general');
    Http::assertSentCount(5);
    $company->update(['tax_identification_number' => '5000000002']);
    expect(Notification::sent($this->owner, VatRegimeChanged::class)->first()->shouldSend($this->owner, 'database'))->toBeFalse();
});
