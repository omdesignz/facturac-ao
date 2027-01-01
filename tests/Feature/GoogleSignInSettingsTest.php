<?php

use App\Models\GoogleSignInSetting;
use App\Models\User;
use Database\Seeders\GoogleSignInSettingSeeder;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Fortify;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    config(['inertia.ssr.enabled' => false, 'services.google' => ['client_id' => null, 'client_secret' => null, 'redirect' => null]]);
    URL::forceRootUrl('https://facturac.test');
    URL::forceScheme('https');
    Http::preventStrayRequests();
    Notification::fake();
    $this->manager = User::factory()->supportStaff()->create([
        'can_manage_google_sign_in' => true,
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('dummy-for-tests'),
        'two_factor_confirmed_at' => now(),
    ]);
    $this->stage = [
        'revision' => 1, 'action' => 'stage',
        'client_id' => '10000000-demo-734209.apps.googleusercontent.com',
        'client_secret' => 'fixture-only-not-a-real-credential',
    ];
    $this->activation = ['action' => 'activate', 'revision' => 2, 'confirmed' => true];
    $this->editUrl = route('support.google.edit');
    $this->writeUrl = route('support.google.update');
    $token = str_repeat('g', 40);
    $this->actingAs($this->manager)->withHeader('X-CSRF-TOKEN', $token)
        ->withSession(['auth.password_confirmed_at' => time(), '_token' => $token]);
});

afterEach(function (): void {
    app()->instance('env', 'testing');
    Http::assertNothingSent();
});

test('the access command only grants Google management to an exact existing verified staff login and never grants payments', function (): void {
    $staff = User::factory()->supportStaff()->create();
    $customer = User::factory()->create();
    $unverified = User::factory()->supportStaff()->unverified()->create();
    $initial = User::count();
    foreach ([$customer->email, $unverified->email, 'missing@example.com', strtoupper($staff->email)] as $email) {
        $this->artisan('google-sign-in:access', compact('email'))->assertFailed();
    }
    foreach ([1, 2] as $try) {
        $this->artisan('google-sign-in:access', ['email' => $staff->email])->assertSuccessful();
    }
    expect($staff->refresh()->canManageGoogleSignIn())->toBeTrue()
        ->and($staff->can_manage_wipay)->toBeFalse()
        ->and($staff->toArray())->not->toHaveKey('can_manage_google_sign_in')
        ->and($staff->isFillable('can_manage_google_sign_in'))->toBeFalse()
        ->and(User::count())->toBe($initial)
        ->and(Activity::forEvent('google-sign-in-access-granted')->count())->toBe(1);

    $staff->forceFill(['can_manage_wipay' => true])->save();
    $this->artisan('google-sign-in:access', ['email' => $staff->email, '--revoke' => true])->assertSuccessful();
    expect($staff->refresh()->canManageGoogleSignIn())->toBeFalse()
        ->and($staff->canManageWiPay())->toBeTrue()
        ->and(Activity::forEvent('google-sign-in-access-revoked')->count())->toBe(1);
});

test('changing the approved login clears Google management', function (array $changes): void {
    $this->manager->forceFill($changes)->save();
    expect($this->manager->fresh()->can_manage_google_sign_in)->toBeFalse();
})->with([
    'new email' => [['email' => 'other@example.org']],
    'no longer verified' => [['email_verified_at' => null]],
    'staff removed' => [['is_support_staff' => false]],
]);

test('a guest, a customer, support and a WiPay manager have no Google settings access', function (): void {
    auth()->logout();
    $this->get($this->editUrl)->assertRedirect(route('login'));
    $this->putJson($this->writeUrl, $this->stage)->assertUnauthorized();
    app()->instance('env', 'production');
    foreach ([User::factory()->create(), User::factory()->supportStaff()->create(), User::factory()->supportStaff()->create(['can_manage_wipay' => true])] as $other) {
        $this->actingAs($other)->get($this->editUrl)->assertNotFound();
        $this->putJson($this->writeUrl, $this->stage)->assertNotFound();
    }

    $this->actingAs($this->manager)->withSession([(string) config('impersonation.session.impersonator') => $other->id]);
    $this->get($this->editUrl)->assertNotFound();
    $this->putJson($this->writeUrl, $this->stage)->assertNotFound();
    expect(GoogleSignInSetting::sole()->revision)->toBe(1);
});

test('Google settings require MFA and a password confirmed in the last five minutes on reads and writes', function (): void {
    app()->instance('env', 'production');
    $this->withSession(['auth.password_confirmed_at' => time() - 301])->get($this->editUrl)->assertRedirect(route('password.confirm'));
    $this->putJson($this->writeUrl, $this->stage)->assertStatus(423);
    $this->manager->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();
    $this->withSession(['auth.password_confirmed_at' => time()])->get($this->editUrl)->assertRedirect(route('settings.security'));
    $this->putJson($this->writeUrl, $this->stage)->assertRedirect(route('settings.security'));
    expect(GoogleSignInSetting::sole()->revision)->toBe(1);
});

test('only HTTPS JSON updates without query parameters are accepted on production', function (): void {
    $this->get($this->editUrl)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Support/GoogleSignIn')->where('canChange', false));
    $this->putJson($this->writeUrl, $this->stage)->assertForbidden();
    app()->instance('env', 'production');
    $this->putJson(str_replace('https:', 'http:', $this->writeUrl), $this->stage)->assertForbidden();
    $this->put($this->writeUrl, $this->stage)->assertForbidden();
    $this->putJson($this->writeUrl.'?action=stage', $this->stage)->assertForbidden();
    expect(GoogleSignInSetting::sole()->revision)->toBe(1);
});

test('the production callback is fixed, irrespective of the incoming host, and the staff page is private', function (): void {
    app()->instance('env', 'production');
    $this->get('https://another.example/support/google')
        ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertInertia(fn (Assert $page) => $page->component('Support/GoogleSignIn')
            ->where('auth.user.can_manage_google_sign_in', true)
            ->where('auth.user.can_manage_wipay', false)
            ->where('settings.enabled', false)->where('canChange', true)
            ->where('callbackUrl', 'https://facturac.ao/auth/google/callback')
            ->missing('settings.client_id')->missing('settings.client_secret'));

    if ($path = getenv('GOOGLE_SETTINGS_PREVIEW')) {
        file_put_contents($path, $this->withVite()->get($this->editUrl)->assertOk()->getContent());
    }
});

test('a missing settings row hides Google without disabling the password forms', function (): void {
    GoogleSignInSetting::query()->delete();
    auth()->logout();
    foreach (['login', 'register'] as $name) {
        $this->get(route($name))->assertOk()->assertInertia(fn (Assert $page) => $page->where('googleEnabled', false));
    }
    $this->get(route('social.google.redirect'))->assertNotFound();
});

test('only a linked login sees instructions for setting a Facturac password on sensitive screens', function (): void {
    $this->get(route('password.confirm'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('googleLinked', false));
    $this->manager->socialIdentities()->create(['provider' => 'google', 'provider_user_id' => 'an-example', 'provider_email' => $this->manager->email]);
    $this->get(route('password.confirm'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('googleLinked', true));
});

test('invalid input cannot change the callback, disclose submitted values or bypass confirmation', function (array $fields, string $error): void {
    app()->instance('env', 'production');
    $data = array_replace($this->stage, $fields);
    $this->putJson($this->writeUrl, $data)->assertUnprocessable()
        ->assertJsonValidationErrors($error)->assertHeader('Cache-Control', 'no-store, private')
        ->assertDontSee($data['client_secret'], false)->assertDontSee($data['client_id'], false);
    expect(GoogleSignInSetting::sole()->revision)->toBe(1)
        ->and(session()->getOldInput())->toBeEmpty();
})->with([
    'id' => [['client_id' => 'sample.example.invalid'], 'client_id'],
    'whitespace' => [['client_secret' => ' paste me carefully '], 'client_secret'],
    'not a URL' => [['client_id' => 'https://client.apps.googleusercontent.com'], 'client_id'],
    'alternate callback' => [['redirect' => 'https://another.example/auth'], 'redirect'],
    'no combined save' => [['confirmed' => true], 'confirmed'],
    'no activation in stage' => [['action' => 'activate'], 'confirmed'],
]);

test('only masked values leave the server and the encrypted pending pair needs explicit activation', function (): void {
    app()->instance('env', 'production');
    $inputs = [$this->stage['client_id'], $this->stage['client_secret']];
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->bindings;
    });
    $this->putJson($this->writeUrl, $this->stage)->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('enabled', false)->assertJsonPath('activeId', null)->assertJsonPath('pendingId', '••••734209')
        ->assertDontSee($inputs[0], false)->assertDontSee($inputs[1], false);
    $model = GoogleSignInSetting::sole();
    expect($model->getRawOriginal('pending_credentials'))->not->toContain(...$inputs)
        ->and($model->toArray())->not->toHaveKeys(['active_credentials', 'pending_credentials']);
    $this->seed(GoogleSignInSettingSeeder::class);
    $this->putJson($this->writeUrl, $this->activation + ['client_secret' => $inputs[1]])->assertUnprocessable();
    $this->putJson($this->writeUrl, array_replace($this->activation, ['confirmed' => false]))->assertUnprocessable();
    $this->putJson($this->writeUrl, $this->activation)->assertOk()
        ->assertJsonPath('enabled', true)->assertJsonPath('pendingId', null)->assertJsonPath('activeId', '••••734209')
        ->assertDontSee($inputs[0], false)->assertDontSee($inputs[1], false);
    $this->get($this->editUrl)->assertOk()->assertDontSee($inputs[0], false)->assertDontSee($inputs[1], false);
    expect($model->refresh()->getRawOriginal('active_credentials'))->not->toContain(...$inputs)
        ->and($model->pending_credentials)->toBeNull()
        ->and(serialize($queries))->not->toContain(...$inputs)
        ->and(serialize(session()->all()))->not->toContain(...$inputs)
        ->and(Activity::forEvent('google-sign-in-activate')->count())->toBe(1)
        ->and(Activity::all()->toJson())->not->toContain(...$inputs);
});

test('stale approvals fail and a replacement cannot overwrite the active login until separately authorised', function (): void {
    app()->instance('env', 'production');
    $this->putJson($this->writeUrl, $this->stage)->assertOk();
    $this->putJson($this->writeUrl, $this->activation)->assertOk();
    $version = GoogleSignInSetting::sole()->login_version;
    $new = array_replace($this->stage, ['revision' => 3, 'client_id' => '20000000-new-555555.apps.googleusercontent.com']);
    $this->putJson($this->writeUrl, $new)->assertOk()->assertJsonPath('enabled', true)
        ->assertJsonPath('activeId', '••••734209')->assertJsonPath('pendingId', '••••555555');
    $this->putJson($this->writeUrl, $this->activation)->assertUnprocessable()->assertJsonValidationErrors('revision');
    $this->putJson($this->writeUrl, array_replace($new, ['revision' => 4]))->assertUnprocessable();
    $this->putJson($this->writeUrl, ['action' => 'discard', 'confirmed' => true, 'revision' => 4])->assertOk()->assertJsonPath('pendingId', null);
    expect(GoogleSignInSetting::sole()->login_version)->toBe($version);
    $this->putJson($this->writeUrl, ['action' => 'pause', 'confirmed' => true, 'revision' => 5])->assertOk()
        ->assertJsonPath('paused', true)->assertJsonPath('enabled', false);
    $this->putJson($this->writeUrl, ['action' => 'resume', 'confirmed' => true, 'revision' => 6])->assertOk()
        ->assertJsonPath('enabled', true)->assertJsonPath('activeId', '••••734209');
    $this->putJson($this->writeUrl, array_replace($new, ['revision' => 7]))->assertOk();
    $this->putJson($this->writeUrl, array_replace($this->activation, ['revision' => 8]))->assertOk()->assertJsonPath('activeId', '••••555555');
    expect(GoogleSignInSetting::sole()->activePair()['client_id'])->toBe($new['client_id']);
});

test('server configuration is retained while pending and never revived by an unreadable or paused active pair', function (): void {
    app()->instance('env', 'production');
    config(['services.google' => [
        'client_id' => 'server-stays-private', 'client_secret' => 'test-only-server-secret', 'redirect' => GoogleSignInSetting::callbackUrl(),
    ]]);
    $this->putJson($this->writeUrl, $this->stage)->assertOk()->assertJsonPath('server', true)->assertJsonPath('enabled', true);
    $this->putJson($this->writeUrl, $this->activation)->assertOk()->assertJsonPath('server', false);
    $this->putJson($this->writeUrl, ['action' => 'pause', 'confirmed' => true, 'revision' => 3])->assertOk()->assertJsonPath('enabled', false);
    DB::table('google_sign_in_settings')->update(['active_credentials' => 'invalid', 'pending_credentials' => 'also-invalid', 'paused_at' => null]);
    $this->get($this->editUrl)->assertOk()->assertInertia(fn (Assert $page) => $page->where('settings.enabled', false)
        ->where('settings.activeError', true)->where('settings.pendingError', true)->where('settings.server', false));
    $this->putJson($this->writeUrl, ['action' => 'activate', 'confirmed' => true, 'revision' => 4])->assertUnprocessable();
    $this->putJson($this->writeUrl, ['action' => 'discard', 'confirmed' => true, 'revision' => 4])->assertOk();
    auth()->logout();
    $this->get(route('login'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('googleEnabled', false));
    $this->get(route('social.google.redirect'))->assertNotFound();
});

test('the two public buttons, fixed callback and sign-in state reflect a single approved configuration', function (): void {
    app()->instance('env', 'production');
    config(['notifications.profile_reminder' => true]);
    $this->putJson($this->writeUrl, $this->stage)->assertOk();
    auth()->logout();
    foreach (['login', 'register'] as $name) {
        $this->get(route($name))->assertOk()->assertInertia(fn (Assert $page) => $page->where('googleEnabled', false));
    }
    $this->get(route('social.google.redirect'))->assertNotFound();
    $this->actingAs($this->manager)->putJson($this->writeUrl, $this->activation)->assertOk();
    auth()->logout();
    foreach (['login', 'register'] as $name) {
        $this->get(route($name))->assertOk()->assertInertia(fn (Assert $page) => $page->where('googleEnabled', true))
            ->assertDontSee($this->stage['client_secret'], false)->assertDontSee($this->stage['client_id'], false);
        if ($path = getenv('GOOGLE_PUBLIC_PREVIEW')) {
            file_put_contents($path.'-'.$name.'.html', $this->withVite()->get(route($name))->assertOk()->getContent());
        }
    }
    $redirect = $this->get(route('social.google.redirect'))->assertRedirect()->assertHeader('Referrer-Policy', 'no-referrer');
    $url = $redirect->headers->get('Location');
    parse_str(parse_url($url, PHP_URL_QUERY), $params);
    expect(parse_url($url, PHP_URL_HOST))->toBe('accounts.google.com')
        ->and($params['redirect_uri'])->toBe('https://facturac.ao/auth/google/callback')
        ->and($params['client_id'])->toBe($this->stage['client_id'])
        ->and($params['state'])->toBe(session('state'))->not->toBeEmpty()
        ->and(explode(' ', $params['scope']))->toBe(['openid', 'profile', 'email'])
        ->and($url)->not->toContain($this->stage['client_secret']);

    $this->actingAs($this->manager)->putJson($this->writeUrl, ['action' => 'pause', 'confirmed' => true, 'revision' => 3])->assertOk();
    auth()->logout();
    $this->get(route('social.google.callback'))->assertNotFound();
    $this->get(route('social.google.redirect'))->assertNotFound();
    $this->get(route('login'))->assertInertia(fn (Assert $page) => $page->where('googleEnabled', false));
    $this->get(route('register'))->assertInertia(fn (Assert $page) => $page->where('googleEnabled', false));
});

test('the official Google driver checks state, exchanges a code only once and keeps tokens out of storage', function (string $outcome): void {
    app()->instance('env', 'production');
    $this->putJson($this->writeUrl, $this->stage)->assertOk();
    $this->putJson($this->writeUrl, $this->activation)->assertOk();
    auth()->logout();
    $history = [];
    $stack = HandlerStack::create(new MockHandler([
        new Response(200, [], json_encode(['access_token' => 'short-lived-test-token', 'refresh_token' => 'unused-refresh-fixture', 'expires_in' => 3600])),
        new Response(200, [], json_encode(['sub' => 'google-managed-login', 'email' => 'team@example.org', 'email_verified' => true, 'hd' => 'example.org', 'name' => 'Equipa de teste'])),
    ]));
    $stack->push(Middleware::history($history));
    $client = new Client(['handler' => $stack]);
    Socialite::shouldReceive('buildProvider')->andReturnUsing(function (string $provider, array $config) use ($client): GoogleProvider {
        expect($provider)->toBe(GoogleProvider::class);

        return (new GoogleProvider(request(), $config['client_id'], $config['client_secret'], $config['redirect']))->setHttpClient($client);
    });

    $this->get(route('social.google.redirect'))->assertRedirect();
    $params = ['code' => 'synthetic-code', 'state' => session('state')];
    if ($outcome === 'state') {
        $params['state'] = 'incorrect';
    } elseif ($outcome === 'cancel') {
        $params['error'] = 'access_denied';
    } elseif ($outcome === 'expire') {
        $this->travel(11)->minutes();
    } elseif ($outcome === 'rotate') {
        GoogleSignInSetting::query()->increment('login_version');
    }

    $response = $this->get(route('social.google.callback', $params))->assertSessionMissing('google.flow');
    if ($outcome === 'success') {
        $response->assertRedirect(route('workspace.setup'));
        $owner = User::where('email', 'team@example.org')->sole();
        $this->assertAuthenticatedAs($owner);
        expect($history)->toHaveCount(2)
            ->and($history[0]['request']->getMethod())->toBe('POST')
            ->and($history[0]['request']->getUri()->getHost())->toBe('www.googleapis.com')
            ->and($history[1]['request']->getUri()->getPath())->toBe('/oauth2/v3/userinfo')
            ->and($owner->socialIdentities()->sole()->provider_user_id)->toBe('google-managed-login');
        parse_str((string) $history[0]['request']->getBody(), $exchange);
        expect($exchange['redirect_uri'])->toBe('https://facturac.ao/auth/google/callback')
            ->and($exchange['client_id'])->toBe($this->stage['client_id'])
            ->and($exchange['client_secret'])->toBe($this->stage['client_secret'])
            ->and($exchange['code'])->toBe('synthetic-code')
            ->and(serialize([session()->all(), $owner->socialIdentities()->sole()->getAttributes(), Activity::all()->toArray()]))
            ->not->toContain('short-lived-test-token', 'unused-refresh-fixture', $this->stage['client_secret']);
        auth()->logout();
    } else {
        $response->assertRedirect(route('login'))->assertSessionHas('error');
        $this->assertGuest();
        expect($history)->toBeEmpty()->and(User::where('email', 'team@example.org')->exists())->toBeFalse();
    }
    $this->get(route('social.google.callback', $params))->assertRedirect(route('login'))->assertSessionHas('error');
    $this->assertGuest();
    expect($history)->toHaveCount($outcome === 'success' ? 2 : 0);
})->with(['success', 'state', 'cancel', 'expire', 'rotate']);
