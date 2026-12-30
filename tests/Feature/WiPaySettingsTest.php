<?php

use App\Actions\StartWiPaySubscriptionCheckout;
use App\Billing\Exceptions\PaymentGatewayException;
use App\Billing\WiPay\WiPayConfiguration;
use App\Models\Payment;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\WiPaySetting;
use App\Models\WiPayToken;
use App\PaymentEnvironment;
use App\PaymentStatus;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Fortify;
use Spatie\Activitylog\Models\Activity;

require_once __DIR__.'/../HostedBillingFixtures.php';

beforeEach(function (): void {
    configureHostedBilling();
    config(['inertia.ssr.enabled' => false]);
    $this->manager = User::factory()->supportStaff()->create([
        'can_manage_wipay' => true,
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('fixture-only'),
        'two_factor_confirmed_at' => now(),
    ]);
    $this->stage = [
        'revision' => 1, 'action' => 'stage',
        'client_id' => 'wp_example_merchant_1024', 'client_secret' => 'WPS_private_fixture_55',
    ];
    $this->activation = ['action' => 'activate', 'revision' => 2, 'confirmed' => true];
    $this->editUrl = route('support.wipay.edit');
    $this->writeUrl = route('support.wipay.update');
    $this->verifyUrl = route('support.wipay.verify');
    $this->sandboxUrl = route('support.wipay.verify-sandbox');
    $this->credentials = ['client_id' => $this->stage['client_id'], 'client_secret' => $this->stage['client_secret']];
    $token = str_repeat('f', 40);
    $this->actingAs($this->manager)->withHeader('X-CSRF-TOKEN', $token)
        ->withSession(['auth.password_confirmed_at' => time(), '_token' => $token]);
});

afterEach(function (): void {
    app()->instance('env', 'testing');
});

test('the access command only grants a named existing verified staff login and revokes idempotently', function (): void {
    $staff = User::factory()->supportStaff()->create();
    $customer = User::factory()->create();
    $unverified = User::factory()->supportStaff()->unverified()->create();
    $users = User::count();
    foreach ([$customer->email, $unverified->email, 'missing@example.com'] as $email) {
        $this->artisan('wipay:access', compact('email'))->assertFailed();
    }
    foreach ([1, 2] as $try) {
        $this->artisan('wipay:access', ['email' => $staff->email])->assertSuccessful();
        expect($staff->refresh()->canManageWiPay())->toBeTrue();
    }
    expect(User::count())->toBe($users)
        ->and($customer->fresh()->can_manage_wipay)->toBeFalse()
        ->and($unverified->fresh()->can_manage_wipay)->toBeFalse()
        ->and(Activity::forEvent('wipay-access-granted')->count())->toBe(1)
        ->and($staff->toArray())->not->toHaveKey('can_manage_wipay');
    $this->artisan('wipay:access', ['email' => $staff->email, '--revoke' => true])->assertSuccessful();
    expect($staff->fresh()->canManageWiPay())->toBeFalse()
        ->and(Activity::forEvent('wipay-access-revoked')->count())->toBe(1);
    Http::assertNothingSent();
});

test('changes to the approved login automatically withdraw its payment permission', function (array $changes): void {
    $this->manager->forceFill($changes)->save();
    expect($this->manager->fresh()->can_manage_wipay)->toBeFalse();
})->with([
    'new login' => [['email' => 'changed@example.com']],
    'no longer staff' => [['is_support_staff' => false]],
    'no longer verified' => [['email_verified_at' => null]],
]);

test('customers, general support and impersonated sessions cannot manage the merchant', function (): void {
    app()->instance('env', 'production');
    foreach ([User::factory()->create(), User::factory()->supportStaff()->create()] as $other) {
        $this->actingAs($other)->get($this->editUrl)->assertNotFound();
        $this->putJson($this->writeUrl, $this->stage)->assertNotFound();
        $this->postJson($this->verifyUrl, $this->credentials)->assertNotFound();
        $this->postJson($this->sandboxUrl, ['revision' => 1])->assertNotFound();
    }
    $this->actingAs($this->manager)->withSession([(string) config('impersonation.session.impersonator') => $other->id]);
    $this->get($this->editUrl)->assertNotFound();
    $this->putJson($this->writeUrl, $this->stage)->assertNotFound();
    $this->postJson($this->verifyUrl, $this->credentials)->assertNotFound();
    $this->postJson($this->sandboxUrl, ['revision' => 1])->assertNotFound();
    Http::assertNothingSent();
    expect(WiPaySetting::sole()->revision)->toBe(1);
});

test('both viewing and replacing credentials require MFA and a password confirmed in the last five minutes', function (): void {
    app()->instance('env', 'production');
    $this->withSession(['auth.password_confirmed_at' => time() - 301])->get($this->editUrl)
        ->assertRedirect(route('password.confirm'));
    $this->putJson($this->writeUrl, $this->stage)->assertStatus(423);
    $this->postJson($this->verifyUrl, $this->credentials)->assertStatus(423);
    $this->postJson($this->sandboxUrl, ['revision' => 1])->assertStatus(423);
    $this->manager->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();
    $this->withSession(['auth.password_confirmed_at' => time()])->get($this->editUrl)
        ->assertRedirect(route('settings.security'));
    $this->putJson($this->writeUrl, $this->stage)->assertRedirect(route('settings.security'));
    $this->postJson($this->verifyUrl, $this->credentials)->assertRedirect(route('settings.security'));
    $this->postJson($this->sandboxUrl, ['revision' => 1])->assertRedirect(route('settings.security'));
    Http::assertNothingSent();
    expect(WiPaySetting::sole()->revision)->toBe(1);
});

test('nonproduction deployments are read-only and production refuses insecure or non-JSON writes', function (): void {
    $this->get($this->editUrl)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Support/WiPay')
        ->where('canChange', false)->where('gateway.environment', 'sandbox')->where('gateway.available', true));
    $this->putJson($this->writeUrl, $this->stage)->assertForbidden();
    $this->postJson($this->verifyUrl, $this->credentials)->assertForbidden();
    app()->instance('env', 'production');
    $this->postJson(str_replace('https:', 'http:', $this->verifyUrl), $this->credentials)->assertForbidden();
    $this->post($this->verifyUrl, $this->credentials)->assertForbidden();
    $this->postJson($this->verifyUrl.'?foo=1', $this->credentials)->assertForbidden();
    $this->putJson(str_replace('https:', 'http:', $this->writeUrl), $this->stage)->assertForbidden();
    $this->put($this->writeUrl, $this->stage)->assertForbidden();
    $this->putJson($this->writeUrl.'?action=stage', $this->stage)->assertForbidden();
    Http::assertNothingSent();
    expect(WiPaySetting::sole()->revision)->toBe(1);
});

test('only the secure production console may check the configured sandbox', function (): void {
    $this->postJson($this->sandboxUrl, ['revision' => 1])->assertForbidden();
    app()->instance('env', 'production');
    $this->postJson(str_replace('https:', 'http:', $this->sandboxUrl), ['revision' => 1])->assertForbidden();
    $this->post($this->sandboxUrl, ['revision' => 1])->assertForbidden();
    $this->postJson($this->sandboxUrl.'?source=sandbox', ['revision' => 1])->assertForbidden();
    Http::assertNothingSent();
});

test('sandbox testing uses only the configured pair and checks both scopes without writing or reusing tokens', function (bool $pending): void {
    app()->instance('env', 'production');
    fakeHostedProvider();
    if ($pending) {
        WiPaySetting::sole()->forceFill(['revision' => 2, 'pending_credentials' => $this->credentials, 'pending_checked_at' => now()])->save();
    }

    $this->get($this->editUrl)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('gateway.sandboxConfigured', true)->where('gateway.environment', 'sandbox')
        ->where('gateway.available', false)->where('canChange', true))
        ->assertDontSee('wp_hosted_test')->assertDontSee('WPS_hosted_test');

    foreach (['payment', 'signature'] as $scope) {
        WiPayToken::factory()->create(['client_fingerprint' => WiPayConfiguration::server()->fingerprint(), 'scope' => $scope]);
    }
    $before = WiPaySetting::sole()->getRawOriginal();
    $writes = [];
    DB::listen(static function (QueryExecuted $query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete|replace|truncate)\b/i', $query->sql, $match)) {
            $writes[] = $match[1];
        }
    });

    $response = $this->postJson($this->sandboxUrl, ['revision' => $before['revision']])
        ->assertOk()->assertExactJson(['verified' => true, 'environment' => 'sandbox']);

    expect($response->headers->get('Cache-Control'))->toContain('private', 'no-store')
        ->and($writes)->toBe([])
        ->and(WiPaySetting::sole()->getRawOriginal())->toBe($before)
        ->and(WiPayToken::count())->toBe(2)->and(Payment::count())->toBe(0)
        ->and(serialize(session()->all()).Activity::all()->toJson())
        ->not->toContain('wp_hosted_test', 'WPS_hosted_test', 'hosted-payment-token', 'hosted-signature-token');
    Http::assertSentCount(2);
    foreach (['payment', 'signature'] as $index => $scope) {
        $request = Http::recorded()[$index][0];
        expect($request->method())->toBe('POST')
            ->and($request->url())->toBe('https://api.wipay.ao/v1/credentials/token')
            ->and($request->data())->toBe(['grant_type' => 'client_credentials', 'client_id' => 'wp_hosted_test', 'client_secret' => 'WPS_hosted_test', 'scope' => $scope]);
    }
})->with(['sandbox' => false, 'a pending production pair exists' => true]);

test('the sandbox check rejects browser credentials, account changes and stale requests before contacting WiPay', function (): void {
    app()->instance('env', 'production');
    $this->postJson($this->sandboxUrl, ['revision' => 1, ...$this->credentials])->assertUnprocessable();
    $this->postJson($this->sandboxUrl, $this->activation)->assertUnprocessable();
    $this->postJson($this->sandboxUrl, ['revision' => 1, 'environment' => 'production'])->assertUnprocessable();
    $this->postJson($this->sandboxUrl, [])->assertUnprocessable()->assertJsonValidationErrors('revision');
    $this->postJson($this->sandboxUrl, ['revision' => 2])->assertUnprocessable()->assertJsonValidationErrors('revision');
    $this->postJson($this->sandboxUrl, ['revision' => 1])->assertTooManyRequests();
    Http::assertNothingSent();
    expect(WiPaySetting::sole()->revision)->toBe(1)->and(Payment::count())->toBe(0)->and(WiPayToken::count())->toBe(0);
});

test('the sandbox check fails closed if server credentials are missing or production is selected', function (string $state): void {
    app()->instance('env', 'production');
    match ($state) {
        'missing' => config(['billing.wipay.client_secret' => '']),
        'invalid' => config(['billing.wipay.environment' => 'invalid']),
        'server production' => config(['billing.wipay.environment' => 'production', 'billing.wipay.production_enabled' => true]),
        'active', 'paused' => WiPaySetting::sole()->forceFill([
            'active_credentials' => $this->credentials, 'activated_at' => now(), 'paused_at' => $state === 'paused' ? now() : null,
        ])->save(),
    };
    $this->get($this->editUrl)->assertOk()->assertInertia(fn (Assert $page) => $page->where('gateway.sandboxConfigured', false));
    $this->postJson($this->sandboxUrl, ['revision' => 1])->assertUnprocessable()->assertJsonValidationErrors('revision');
    Http::assertNothingSent();
    expect(WiPaySetting::sole()->revision)->toBe(1)->and(WiPayToken::count())->toBe(0);
})->with(['missing', 'invalid', 'server production', 'active', 'paused']);

test('a failed sandbox check keeps provider details and partial tokens private', function (string $failure): void {
    app()->instance('env', 'production');
    $sequence = Http::sequence();
    if ($failure !== 'denied') {
        $sequence->push(['access_token' => 'private-token', 'scope' => 'payment', 'token_type' => 'Bearer', 'expires_in' => 3600]);
    }
    match ($failure) {
        'denied' => $sequence->push(['message' => 'wp_hosted_test WPS_hosted_test'], 401),
        'wrong scope' => $sequence->push(['access_token' => 'private-token', 'scope' => 'payment', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        'timeout' => $sequence->pushFailedConnection(),
    };
    Http::fake(['api.wipay.ao/v1/credentials/token' => $sequence]);
    $before = WiPaySetting::sole()->getRawOriginal();
    $response = $this->postJson($this->sandboxUrl, ['revision' => 1])->assertUnprocessable()->assertJsonValidationErrors('action');
    Http::assertSentCount($failure === 'denied' ? 1 : 2);
    expect($response->json('errors.action.0'))->toStartWith($failure === 'timeout' ? 'Não foi possível contactar' : 'A WiPay não confirmou')
        ->and($response->headers->get('Cache-Control'))->toContain('private', 'no-store')
        ->and(WiPaySetting::sole()->getRawOriginal())->toBe($before)
        ->and(Payment::count())->toBe(0)->and(WiPayToken::count())->toBe(0)
        ->and($response->getContent().serialize(session()->all()).Activity::all()->toJson())
        ->not->toContain('wp_hosted_test', 'WPS_hosted_test', 'private-token');
})->with(['denied', 'wrong scope', 'timeout']);

test('a verification-only request checks both scopes fresh without persisting anything or creating a payment', function (bool $alreadyConfigured): void {
    app()->instance('env', 'production');
    fakeHostedProvider();
    if ($alreadyConfigured) {
        WiPaySetting::sole()->forceFill([
            'revision' => 7,
            'active_credentials' => ['client_id' => 'wp_example_active', 'client_secret' => 'WPS_example_active'],
            'pending_credentials' => ['client_id' => 'wp_example_pending', 'client_secret' => 'WPS_example_pending'],
            'activated_at' => now()->subDay(), 'pending_checked_at' => now()->subHour(),
        ])->save();
    }
    $fingerprint = WiPayConfiguration::production($this->credentials, true)->fingerprint();
    foreach (['payment', 'signature'] as $scope) {
        WiPayToken::factory()->create(['client_fingerprint' => $fingerprint, 'scope' => $scope]);
    }
    $before = WiPaySetting::sole()->getRawOriginal();
    $original = app(WiPayConfiguration::class)->fingerprint();
    $writes = [];
    DB::listen(static function (QueryExecuted $query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete|replace|truncate)\b/i', $query->sql, $match)) {
            $writes[] = $match[1];
        }
    });

    $response = $this->postJson($this->verifyUrl, $this->credentials)
        ->assertOk()->assertExactJson(['verified' => true]);
    expect($response->headers->get('Cache-Control'))->toContain('private', 'no-store')
        ->and($writes)->toBe([])
        ->and(WiPaySetting::sole()->getRawOriginal())->toBe($before)
        ->and(app(WiPayConfiguration::class)->fingerprint())->toBe($original)
        ->and(Payment::count())->toBe(0)->and(WiPayToken::count())->toBe(2)
        ->and(serialize(session()->all()).Activity::all()->toJson())
        ->not->toContain($this->credentials['client_id'], $this->credentials['client_secret'], 'hosted-payment-token', 'hosted-signature-token');
    Http::assertSentCount(2);
    foreach (['payment', 'signature'] as $index => $scope) {
        $request = Http::recorded()[$index][0];
        expect($request->method())->toBe('POST')
            ->and($request->url())->toBe('https://api.wipay.ao/v1/credentials/token')
            ->and($request->data())->toBe(['grant_type' => 'client_credentials', ...$this->credentials, 'scope' => $scope]);
    }
})->with(['test mode' => false, 'existing live and pending credentials' => true]);

test('verification and storage cannot be interchanged even by an authorised manager', function (): void {
    app()->instance('env', 'production');
    $this->postJson($this->verifyUrl, $this->stage)->assertUnprocessable()->assertJsonValidationErrors(['action', 'revision']);
    $this->postJson($this->verifyUrl, [...$this->credentials, ...$this->activation])
        ->assertUnprocessable()->assertJsonValidationErrors(['action', 'confirmed', 'revision']);
    $this->putJson($this->writeUrl, $this->credentials)->assertUnprocessable()->assertJsonValidationErrors('action');
    $this->postJson($this->verifyUrl, [...$this->credentials, 'client_secret' => ' WPS_bad_input'])
        ->assertUnprocessable()->assertJsonValidationErrors('client_secret');
    $this->postJson($this->verifyUrl, [...$this->credentials, 'client_id' => 'wp_hosted_test'])
        ->assertUnprocessable()->assertJsonValidationErrors('action');
    $this->postJson($this->verifyUrl, [])->assertUnprocessable()->assertJsonValidationErrors(['client_id', 'client_secret']);
    $limited = $this->postJson($this->verifyUrl, $this->credentials)->assertTooManyRequests();
    expect($limited->headers->get('Cache-Control'))->toContain('private', 'no-store');
    expect(WiPaySetting::sole()->revision)->toBe(1)
        ->and(WiPayToken::count())->toBe(0)->and(Payment::count())->toBe(0);
    Http::assertNothingSent();
});

test('failed verification is redacted and leaves neither credentials nor a partial token', function (string $failure): void {
    app()->instance('env', 'production');
    $sequence = Http::sequence()->push([
        'access_token' => 'discard-payment-token', 'scope' => 'payment', 'token_type' => 'Bearer', 'expires_in' => 300,
    ]);
    match ($failure) {
        'denied' => $sequence->push($this->credentials, 401),
        'redirect' => $sequence->push('', 302, ['Location' => 'https://other.invalid']),
        'timeout' => $sequence->pushFailedConnection(),
    };
    Http::fake(['api.wipay.ao/v1/credentials/token' => $sequence]);
    $before = WiPaySetting::sole()->getRawOriginal();
    $response = $this->postJson($this->verifyUrl, $this->credentials)->assertUnprocessable()->assertJsonValidationErrors('action');
    Http::assertSentCount(2);
    expect($response->headers->get('Cache-Control'))->toContain('private', 'no-store')
        ->and(WiPaySetting::sole()->getRawOriginal())->toBe($before)
        ->and(Payment::count())->toBe(0)->and(WiPayToken::count())->toBe(0)
        ->and($response->getContent().serialize(session()->all()).Activity::all()->toJson())
        ->not->toContain($this->credentials['client_id'], $this->credentials['client_secret'], 'discard-payment-token');
})->with(['denied', 'redirect', 'timeout']);

test('a rejected credential cannot be flashed, activated or mistaken for a sandbox account', function (): void {
    app()->instance('env', 'production');
    foreach ([
        ['client_id' => 'broken'], ['client_secret' => ' WPS_hidden'], ['client_secret' => "WPS_invalid\n"],
        ['client_id' => 'wp_hosted_test'], ['client_secret' => 'WPS_hosted_test'], ['action' => 'other'],
        ['action' => 'activate', 'confirmed' => true], ['revision' => 0],
    ] as $invalid) {
        $this->putJson($this->writeUrl, [...$this->stage, ...$invalid])->assertUnprocessable()
            ->assertDontSee($this->stage['client_id'])->assertDontSee($this->stage['client_secret']);
    }
    expect(serialize(session()->all()))->not->toContain('WPS_', 'wp_example')
        ->and(WiPaySetting::sole()->pending_credentials)->toBeNull();
    Http::assertNothingSent();
});

test('checking both scopes saves only encrypted pending values until a separate confirmed production activation', function (): void {
    fakeHostedProvider();
    app()->instance('env', 'production');
    $initial = app(WiPayConfiguration::class);
    $this->get($this->editUrl)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Support/WiPay')->where('auth.user.can_manage_wipay', true)
        ->where('canChange', true)->where('gateway.revision', 1)
        ->where('gateway.available', false)->where('gateway.environment', 'sandbox')
        ->where('gateway.pendingId', null)->where('gateway.activeId', null))
        ->assertDontSee('wp_hosted_test')->assertDontSee('WPS_hosted_test');
    $stage = $this->putJson($this->writeUrl, $this->stage)->assertOk()
        ->assertJsonPath('pendingId', 'wp_••••1024')->assertJsonPath('revision', 2)
        ->assertJsonPath('environment', 'sandbox')->assertJsonPath('available', false);
    Http::assertSentCount(2);
    expect(app(WiPayConfiguration::class)->fingerprint())->toBe($initial->fingerprint())
        ->and(DB::table('wi_pay_settings')->value('pending_credentials'))->not->toContain('wp_example', 'WPS_')
        ->and(WiPaySetting::sole()->pending_credentials['client_secret'])->toBe($this->stage['client_secret']);
    $this->putJson($this->writeUrl, ['action' => 'activate', 'revision' => 2])
        ->assertUnprocessable()->assertJsonValidationErrors('confirmed');
    $this->putJson($this->writeUrl, $this->stage)->assertUnprocessable()->assertJsonValidationErrors('revision');
    Http::assertSentCount(2);
    $active = $this->putJson($this->writeUrl, $this->activation)->assertOk()
        ->assertJsonPath('activeId', 'wp_••••1024')->assertJsonPath('revision', 3)
        ->assertJsonPath('pendingId', null)->assertJsonPath('environment', 'production')->assertJsonPath('available', true);
    $view = $this->get($this->editUrl)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('gateway.activeId', 'wp_••••1024')->where('gateway.pendingId', null)->where('gateway.revision', 3));
    foreach ([$stage, $active, $view] as $response) {
        $response->assertDontSee($this->stage['client_id'])->assertDontSee($this->stage['client_secret'])
            ->assertDontSee('hosted-payment-token')->assertDontSee('hosted-signature-token');
        expect($response->headers->get('Cache-Control'))->toContain('private', 'no-store');
    }
    $setting = WiPaySetting::sole();
    expect(app(WiPayConfiguration::class)->clientId)->toBe($this->stage['client_id'])
        ->and($setting->getRawOriginal('active_credentials'))->not->toContain('wp_example', 'WPS_')
        ->and($setting->toArray())->not->toHaveKeys(['pending_credentials', 'active_credentials'])
        ->and(serialize(session()->all()).Activity::all()->toJson())->not->toContain('wp_example', 'WPS_', 'hosted-payment-token', 'hosted-signature-token')
        ->and(Activity::forSubject($setting)->count())->toBe(2)
        ->and(Payment::count())->toBe(0)->and(WiPayToken::count())->toBe(0);
    Http::assertSentCount(4);
    foreach (Http::recorded() as [$request]) {
        expect($request->url())->toBe('https://api.wipay.ao/v1/credentials/token')
            ->and($request['client_id'])->toBe($this->stage['client_id'])
            ->and($request['client_secret'])->toBe($this->stage['client_secret']);
    }
    app()->instance('env', 'testing');
    expect(app(WiPayConfiguration::class)->isAvailable())->toBeFalse();
});

test('a missing scope, redirection or unreachable provider never replaces the existing account', function (string $failure): void {
    app()->instance('env', 'production');
    $sequence = Http::sequence()->push([
        'access_token' => 'payment-only', 'scope' => 'payment', 'token_type' => 'Bearer', 'expires_in' => 300,
    ]);
    match ($failure) {
        'scope' => $sequence->push(['access_token' => 'wrong', 'token_type' => 'Bearer', 'expires_in' => 300, 'scope' => 'payment']),
        'redirect' => $sequence->push('', 302, ['Location' => 'https://other.invalid']),
        'timeout' => $sequence->pushFailedConnection(),
    };
    Http::fake(['api.wipay.ao/v1/credentials/token' => $sequence]);
    $this->putJson($this->writeUrl, $this->stage)->assertUnprocessable()->assertJsonValidationErrors('action')
        ->assertDontSee($this->stage['client_secret']);
    expect(WiPaySetting::sole()->revision)->toBe(1)->and(WiPaySetting::sole()->pending_credentials)->toBeNull()
        ->and(app(WiPayConfiguration::class)->environment)->toBe(PaymentEnvironment::Sandbox);
    Http::assertSentCount(2);
})->with(['scope', 'redirect', 'timeout']);

test('a revoked credential cannot be activated with old cached access tokens', function (): void {
    app()->instance('env', 'production');
    $credentials = ['client_id' => $this->stage['client_id'], 'client_secret' => $this->stage['client_secret']];
    $candidate = WiPayConfiguration::production($credentials, true);
    $sequence = Http::sequence();
    foreach (['payment', 'signature'] as $scope) {
        WiPayToken::factory()->create(['client_fingerprint' => $candidate->fingerprint(), 'scope' => $scope]);
        $sequence->push(['access_token' => 'fresh-'.$scope, 'token_type' => 'Bearer', 'scope' => $scope, 'expires_in' => 3600]);
    }
    $sequence->push(['error' => 'invalid_client', 'description' => $this->stage['client_secret']], 401);
    Http::fake(['api.wipay.ao/v1/credentials/token' => $sequence]);

    $this->putJson($this->writeUrl, $this->stage)->assertOk();
    $this->putJson($this->writeUrl, $this->activation)->assertUnprocessable()
        ->assertJsonValidationErrors('action')->assertDontSee($this->stage['client_secret']);
    Http::assertSentCount(3);
    expect(WiPaySetting::sole()->revision)->toBe(2)
        ->and(WiPaySetting::sole()->active_credentials)->toBeNull()
        ->and(WiPayToken::count())->toBe(2)
        ->and(Payment::count())->toBe(0)
        ->and(Activity::forEvent('wipay-activate')->count())->toBe(0)
        ->and(app(WiPayConfiguration::class)->environment)->toBe(PaymentEnvironment::Sandbox);
});

test('the initial database state preserves an existing production configuration and its switch', function (bool $enabled): void {
    app()->instance('env', 'production');
    config(['billing.wipay.environment' => 'production', 'billing.wipay.production_enabled' => $enabled]);
    $this->get($this->editUrl)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('gateway.available', $enabled)->where('gateway.environment', 'production')
        ->where('gateway.activeId', null)->where('gateway.pendingId', null));
    expect(app(WiPayConfiguration::class)->fingerprint())->toBe(WiPayConfiguration::server()->fingerprint())
        ->and(WiPaySetting::sole()->active_credentials)->toBeNull()
        ->and(WiPaySetting::sole()->pending_credentials)->toBeNull();
    Http::assertNothingSent();
})->with([true, false]);

test('a concurrent revision or role change while checking credentials cancels the write', function (bool $revoke): void {
    app()->instance('env', 'production');
    Http::fake(['api.wipay.ao/v1/credentials/token' => function (Request $request) use ($revoke) {
        if ($request['scope'] === 'signature') {
            if ($revoke) {
                User::whereKey($this->manager)->update(['can_manage_wipay' => false]);
            } else {
                WiPaySetting::query()->increment('revision');
            }
        }

        return Http::response(['access_token' => 'fixture', 'scope' => $request['scope'], 'token_type' => 'Bearer', 'expires_in' => 300]);
    }]);
    $response = $this->putJson($this->writeUrl, $this->stage);
    if ($revoke) {
        $response->assertForbidden();
    } else {
        $response->assertUnprocessable()->assertJsonValidationErrors('revision');
    }
    expect(WiPaySetting::sole()->pending_credentials)->toBeNull();
})->with(['identity revoked' => true, 'stale form' => false]);

test('pending credentials may be discarded but a stale tab cannot activate a replacement', function (): void {
    app()->instance('env', 'production');
    fakeHostedProvider();
    $this->putJson($this->writeUrl, $this->stage)->assertOk();
    $this->putJson($this->writeUrl, ['action' => 'discard', 'revision' => 2, 'confirmed' => true])
        ->assertOk()->assertJsonPath('pendingId', null);
    $this->putJson($this->writeUrl, $this->activation)->assertUnprocessable()->assertJsonValidationErrors('revision');
    $this->putJson($this->writeUrl, [...$this->activation, 'revision' => 3])->assertUnprocessable()->assertJsonValidationErrors('action');
    expect(app(WiPayConfiguration::class)->environment)->toBe(PaymentEnvironment::Sandbox);
    Http::assertSentCount(2);
});

test('pausing blocks a stale checkout and resumption requires fresh permissions', function (): void {
    app()->instance('env', 'production');
    fakeHostedProvider();
    $this->putJson($this->writeUrl, $this->stage)->assertOk();
    $this->putJson($this->writeUrl, $this->activation)->assertOk();
    $oldCheckout = app(StartWiPaySubscriptionCheckout::class);
    $this->putJson($this->writeUrl, ['action' => 'pause', 'revision' => 3, 'confirmed' => true])
        ->assertOk()->assertJsonPath('available', false);
    $owner = User::factory()->withWorkspace()->create();
    $plan = SubscriptionPlan::factory()->create(['currency_code' => 'AOA', 'amount_minor' => 2500000]);
    expect(fn () => $oldCheckout->execute($owner->currentWorkspace, $plan, $owner, '900000000'))
        ->toThrow(PaymentGatewayException::class);
    expect(fn () => app(StartWiPaySubscriptionCheckout::class)->buyDocuments($owner->currentWorkspace, $owner, '900000000', 'missing', 1))
        ->toThrow(PaymentGatewayException::class);
    expect(Payment::count())->toBe(0);
    Http::assertSentCount(4);
    $this->putJson($this->writeUrl, ['action' => 'resume', 'revision' => 4, 'confirmed' => true])
        ->assertOk()->assertJsonPath('available', true);
    Http::assertSentCount(6);
});

test('rotation waits for payment creation and honours the callback under the original merchant', function (): void {
    app()->instance('env', 'production');
    fakeHostedProvider();
    $this->putJson($this->writeUrl, $this->stage)->assertOk();
    $this->putJson($this->writeUrl, $this->activation)->assertOk();
    $owner = User::factory()->withWorkspace()->create();
    $payment = startHostedTestPayment([
        'workspace' => $owner->currentWorkspace, 'user' => $owner,
        'plan' => SubscriptionPlan::factory()->create(['currency_code' => 'AOA', 'amount_minor' => 2500000]),
    ]);
    expect($payment->environment)->toBe(PaymentEnvironment::Production)
        ->and($payment->status)->toBe(PaymentStatus::Pending);
    $initial = $payment->client_fingerprint;
    $this->putJson($this->writeUrl, [...$this->stage, 'revision' => 3, 'client_id' => 'wp_example_replacement_2048',
        'client_secret' => 'WPS_different_example'])->assertOk();
    $rotate = [...$this->activation, 'revision' => 4];
    foreach ([PaymentStatus::Created, PaymentStatus::Creating] as $status) {
        $payment->forceFill(['status' => $status])->save();
        $this->putJson($this->writeUrl, $rotate)->assertUnprocessable()->assertJsonValidationErrors('action');
    }
    $payment->forceFill(['status' => PaymentStatus::Pending])->save();
    $this->putJson($this->writeUrl, $rotate)->assertOk()->assertJsonPath('activeId', 'wp_••••2048');
    expect(app(WiPayConfiguration::class)->fingerprint())->not->toBe($initial);
    sendHostedCallback(hostedCallback($payment))->assertAccepted();
    expect($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and($payment->fresh()->client_fingerprint)->toBe($initial);
});
