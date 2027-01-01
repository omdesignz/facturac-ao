<?php

use App\Models\GoogleSignInSetting;
use App\Models\SocialIdentity;
use App\Models\User;
use App\Notifications\WelcomeToFacturac;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    config()->set([
        'services.google.client_id' => 'test-client-id',
        'services.google.client_secret' => 'test-client-secret',
        'services.google.redirect' => 'https://vap.test/auth/google/callback',
    ]);
});

test('Google login is unavailable until credentials are configured', function () {
    config()->set([
        'services.google.client_id' => null,
        'services.google.client_secret' => null,
        'services.google.redirect' => null,
    ]);

    $this->get(route('social.google.redirect'))->assertNotFound();
});

test('Google redirect uses the official Socialite driver', function () {
    Socialite::fake('google');

    $this->get(route('social.google.redirect'))
        ->assertRedirect('https://socialite.fake/google/authorize');
});

test('a verified Google identity creates a verified user without persisting OAuth tokens', function () {
    Notification::fake();
    Socialite::fake('google', SocialiteUser::fake([
        'id' => 'google-user-100',
        'name' => 'Joana Neto',
        'email' => 'JOANA@EXAMPLE.COM',
        'email_verified' => true, 'hd' => 'example.com',
        'token' => 'must-never-be-stored',
        'refreshToken' => 'also-must-never-be-stored',
    ]));

    $this->get(route('social.google.redirect'))->assertRedirect();
    $this->get(route('social.google.callback'))
        ->assertRedirect(route('workspace.setup'));

    $user = User::query()->where('email', 'joana@example.com')->firstOrFail();
    $identity = $user->socialIdentities()->firstOrFail();
    Notification::assertSentToTimes($user, WelcomeToFacturac::class, 1);

    $this->assertAuthenticatedAs($user);
    expect($user->hasVerifiedEmail())->toBeTrue()
        ->and($identity->provider)->toBe('google')
        ->and($identity->provider_user_id)->toBe('google-user-100')
        ->and(Schema::hasColumn('social_identities', 'token'))->toBeFalse()
        ->and(Schema::hasColumn('social_identities', 'refresh_token'))->toBeFalse()
        ->and(json_encode($identity->getAttributes()))->not->toContain('must-never-be-stored')
        ->and(Activity::query()->where('event', 'social-login')->exists())->toBeTrue();
});

test('a verified Google email links to the existing local account', function () {
    $user = User::factory()->withWorkspace()->create([
        'email' => 'existing@example.com',
    ]);
    Socialite::fake('google', SocialiteUser::fake([
        'id' => 'google-existing-100',
        'email' => 'existing@example.com',
        'email_verified' => true, 'hd' => 'example.com',
    ]));

    $this->get(route('social.google.redirect'))->assertRedirect();
    $this->get(route('social.google.callback'))
        ->assertRedirect(route('dashboard'));

    $this->assertAuthenticatedAs($user);
    expect(User::query()->where('email', 'existing@example.com')->count())->toBe(1)
        ->and($user->socialIdentities()->where('provider_user_id', 'google-existing-100')->exists())->toBeTrue();
});

test('an unverified provider email is rejected', function () {
    Socialite::fake('google', SocialiteUser::fake([
        'id' => 'google-unverified-100',
        'email' => 'unverified@example.com',
        'email_verified' => false,
    ]));

    $this->get(route('social.google.redirect'))->assertRedirect();
    $this->get(route('social.google.callback'))
        ->assertRedirect(route('login'))
        ->assertSessionHas('error');

    $this->assertGuest();
    expect(User::query()->where('email', 'unverified@example.com')->doesntExist())->toBeTrue();
});

test('Google cannot log in, link or record a successful login until Fortify accepts the second factor', function (bool $alreadyLinked): void {
    $user = User::factory()->withWorkspace()->create([
        'email' => 'guarded@example.com',
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('second-factor-fixture'),
        'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(['backup-code'])),
        'two_factor_confirmed_at' => now(),
    ]);
    if ($alreadyLinked) {
        $user->socialIdentities()->create(['provider' => 'google', 'provider_user_id' => 'one-subject', 'provider_email' => $user->email]);
    }
    Socialite::fake('google', SocialiteUser::fake([
        'id' => 'one-subject', 'email' => $user->email, 'email_verified' => true, 'hd' => 'example.com', 'token' => 'private-oauth-token',
    ]));
    $this->get(route('social.google.redirect'))->assertRedirect();
    $this->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('social.google.callback'))
        ->assertRedirect(route('two-factor.login'))
        ->assertSessionHas('login.id', $user->id)
        ->assertSessionHas('login.remember', false)
        ->assertSessionMissing('auth.password_confirmed_at');
    $this->assertGuest();
    expect(serialize(session()->all()))->not->toContain('private-oauth-token')
        ->and($user->socialIdentities()->count())->toBe((int) $alreadyLinked);
    $provider = $this->mock(TwoFactorAuthenticationProvider::class);
    $provider->shouldReceive('verify')->with('second-factor-fixture', '111111')->once()->andReturnFalse();
    $this->postJson(route('two-factor.login.store'), ['code' => '111111'])->assertUnprocessable();
    $this->assertGuest();
    expect(Activity::forEvent('social-login')->count())->toBe(0)
        ->and($user->socialIdentities()->count())->toBe((int) $alreadyLinked);
    if (! $alreadyLinked) {
        $provider->shouldReceive('verify')->with('second-factor-fixture', '222222')->once()->andReturnTrue();
    }
    $this->post(route('two-factor.login.store'), $alreadyLinked ? ['recovery_code' => 'backup-code'] : ['code' => '222222'])
        ->assertRedirect()->assertSessionMissing('login.google')->assertSessionMissing('login.id');
    $this->assertAuthenticatedAs($user);
    expect($user->socialIdentities()->sole()->provider_user_id)->toBe('one-subject')
        ->and(Activity::forEvent('social-login')->count())->toBe(1);
})->with([true, false]);

test('a provider response without a stable identity is rejected', function () {
    Socialite::fake('google', SocialiteUser::fake([
        'id' => '',
        'email' => 'missing-id@example.com',
        'email_verified' => true, 'hd' => 'example.com',
    ]));

    $this->get(route('social.google.redirect'))->assertRedirect();
    $this->get(route('social.google.callback'))
        ->assertRedirect(route('login'))
        ->assertSessionHas('error');

    $this->assertGuest();
    expect(User::query()->where('email', 'missing-id@example.com')->doesntExist())->toBeTrue();
});

test('an existing Google connection cannot be silently replaced by another identity', function () {
    $user = User::factory()->withWorkspace()->create([
        'email' => 'protected@example.com',
    ]);
    SocialIdentity::query()->create([
        'user_id' => $user->id,
        'provider' => 'google',
        'provider_user_id' => 'original-google-id',
        'provider_email' => $user->email,
    ]);
    Socialite::fake('google', SocialiteUser::fake([
        'id' => 'different-google-id',
        'email' => $user->email,
        'email_verified' => true, 'hd' => 'example.com',
    ]));

    $this->get(route('social.google.redirect'))->assertRedirect();
    $this->get(route('social.google.callback'))
        ->assertRedirect(route('login'))
        ->assertSessionHas('error');

    $this->assertGuest();
    expect($user->socialIdentities()->count())->toBe(1);
});

test('a provider email alone cannot claim an account with an external mailbox or an unverified local owner', function (bool $external): void {
    Notification::fake();
    $account = User::factory()->create(['email' => 'external@example.com', 'email_verified_at' => $external ? now() : null]);
    Socialite::fake('google', SocialiteUser::fake([
        'id' => 'unknown-subject', 'email' => $account->email, 'email_verified' => true, 'hd' => $external ? null : 'example.com',
    ]));
    $this->get(route('social.google.redirect'))->assertRedirect();
    $this->get(route('social.google.callback'))->assertRedirect(route('login'))->assertSessionHas('error');
    $this->assertGuest();
    expect($account->refresh()->hasVerifiedEmail())->toBe($external)
        ->and($account->socialIdentities()->exists())->toBeFalse();
    Notification::assertNothingSent();
})->with([true, false]);

test('MFA cannot finish an expired, paused or reassigned Google sign-in', function (string $change): void {
    $user = User::factory()->withWorkspace()->create([
        'email' => 'mfa@example.org', 'two_factor_secret' => Fortify::currentEncrypter()->encrypt('second-factor-fixture'),
        'two_factor_confirmed_at' => now(),
    ]);
    Socialite::fake('google', SocialiteUser::fake([
        'id' => 'new-subject', 'email' => $user->email, 'email_verified' => true, 'hd' => 'example.org',
    ]));
    $this->get(route('social.google.redirect'))->assertRedirect();
    $this->get(route('social.google.callback'))->assertRedirect(route('two-factor.login'));
    match ($change) {
        'paused' => GoogleSignInSetting::query()->update(['paused_at' => now()]),
        'rotated' => GoogleSignInSetting::query()->increment('login_version'),
        'expired' => $this->travel(6)->minutes(),
        'email' => $user->update(['email' => 'changed@example.org']),
        'collision' => $user->socialIdentities()->create(['provider' => 'google', 'provider_user_id' => 'different-subject', 'provider_email' => $user->email]),
    };
    $this->mock(TwoFactorAuthenticationProvider::class)->shouldReceive('verify')->once()->andReturnTrue();
    $this->post(route('two-factor.login.store'), ['code' => '123456'])
        ->assertRedirect(route('login'))->assertSessionMissing('login.google')->assertSessionMissing('login.id');
    $this->assertGuest();
    expect($user->socialIdentities()->where('provider_user_id', 'new-subject')->exists())->toBeFalse()
        ->and(Activity::forEvent('social-login')->count())->toBe(0);
})->with(['paused', 'rotated', 'expired', 'email', 'collision']);

test('a later password challenge cannot accidentally approve a previous Google link', function (): void {
    $user = User::factory()->withWorkspace()->create([
        'email' => 'regular@example.com', 'two_factor_secret' => Fortify::currentEncrypter()->encrypt('second-factor-fixture'),
        'two_factor_confirmed_at' => now(),
    ]);
    Socialite::fake('google', SocialiteUser::fake([
        'id' => 'not-authorised', 'email' => $user->email, 'email_verified' => true, 'hd' => 'example.com',
    ]));
    $this->get(route('social.google.redirect'))->assertRedirect();
    $this->get(route('social.google.callback'))->assertRedirect(route('two-factor.login'))->assertSessionHas('login.google');
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('two-factor.login'))->assertSessionMissing('login.google');
    $this->mock(TwoFactorAuthenticationProvider::class)->shouldReceive('verify')->once()->andReturnTrue();
    $this->post(route('two-factor.login.store'), ['code' => '123456'])->assertRedirect();
    $this->assertAuthenticatedAs($user);
    expect($user->socialIdentities()->exists())->toBeFalse()->and(Activity::forEvent('social-login')->count())->toBe(0);
});
