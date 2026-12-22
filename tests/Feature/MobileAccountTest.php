<?php

use App\Actions\SignInMobileDevice;
use App\Models\LegalEntity;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use PragmaRX\Google2FA\Google2FA;

beforeEach(function () {
    Http::preventStrayRequests();
    Notification::fake();
    $this->user = User::factory()->withWorkspace()->create();
    $this->device = $this->user->createToken('iPhone', [SignInMobileDevice::TOKEN_ABILITY]);
    $this->other = $this->user->createToken('Android', [SignInMobileDevice::TOKEN_ABILITY]);
    $this->withToken($this->device->plainTextToken);
});

test('account settings disclose no secrets and require recent owner proof to start authenticator setup', function () {
    $data = $this->getJson(route('mobile.v1.account.show'))->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')->assertJsonMissingPath('data.setup')
        ->assertJsonMissingPath('data.recovery_codes')->assertJsonMissingPath('data.password')
        ->assertJsonPath('data.two_factor.enabled', false)->assertJsonPath('data.two_factor.pending', false)
        ->assertJsonPath('data.two_factor.required_for_role', true)->json('data');
    $payload = ['expected_version' => $data['two_factor']['version']];
    $this->postJson(route('mobile.v1.account.two-factor.setup'), $payload)->assertUnprocessable();
    $this->postJson(route('mobile.v1.account.two-factor.setup'), $payload + ['password' => 'incorrect'])->assertUnprocessable();
    $this->postJson(route('mobile.v1.account.two-factor.codes'), $payload + ['password' => 'password'])->assertUnprocessable();
    expect($this->user->refresh()->two_factor_secret)->toBeNull();
});

test('a real authenticator enrolment verifies a code before revealing recovery codes or ending the other sessions', function () {
    $version = $this->getJson(route('mobile.v1.account.show'))->json('data.two_factor.version');
    $payload = ['expected_version' => $version, 'password' => 'password'];
    $start = $this->postJson(route('mobile.v1.account.two-factor.setup'), $payload)
        ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('data.two_factor.pending', true)->assertJsonMissingPath('data.recovery_codes')->json('data');
    expect($start['setup']['uri'])->toStartWith('otpauth://totp/')->toContain('secret='.$start['setup']['secret'])
        ->and($start['setup']['secret'])->toMatch('/^[A-Z2-7]{16,128}$/D')
        ->and($this->user->refresh()->two_factor_secret)->not->toBe($start['setup']['secret']);
    $this->postJson(route('mobile.v1.account.two-factor.setup'), $payload)->assertUnprocessable();
    $this->getJson(route('mobile.v1.account.show'))->assertJsonMissingPath('data.setup');
    $version = $start['two_factor']['version'];
    $this->postJson(route('mobile.v1.account.two-factor.confirm'), ['expected_version' => $version, 'code' => '00000'])->assertUnprocessable();
    expect($this->user->tokens()->count())->toBe(2);
    $code = app(Google2FA::class)->getCurrentOtp($start['setup']['secret']);
    $active = $this->postJson(route('mobile.v1.account.two-factor.confirm'), ['expected_version' => $version, 'code' => $code])
        ->assertOk()->assertJsonCount(8, 'data.recovery_codes')->assertJsonMissingPath('data.setup')
        ->assertJsonPath('data.two_factor.enabled', true)->assertJsonPath('data.two_factor.pending', false)->json('data');
    expect($this->user->tokens()->sole()->id)->toBe($this->device->accessToken->id);
    $this->postJson(route('mobile.v1.account.two-factor.confirm'), ['expected_version' => $version, 'code' => $code])->assertUnprocessable();
    $payload = ['expected_version' => $active['two_factor']['version'], 'password' => 'password'];
    $this->postJson(route('mobile.v1.account.two-factor.setup'), $payload)->assertUnprocessable();
    $this->postJson(route('mobile.v1.account.two-factor.codes'), $payload)->assertOk()
        ->assertJsonPath('data.recovery_codes', $active['recovery_codes']);
    $updated = $this->postJson(route('mobile.v1.account.two-factor.regenerate'), $payload)->assertOk()->json('data');
    expect($updated['recovery_codes'])->not->toBe($active['recovery_codes']);
    $this->deleteJson(route('mobile.v1.account.two-factor.disable'), $payload)->assertUnprocessable();
    $this->deleteJson(route('mobile.v1.account.two-factor.disable'), ['expected_version' => $updated['two_factor']['version'], 'password' => 'password'])
        ->assertOk()->assertJsonPath('data.two_factor.enabled', false)->assertJsonMissingPath('data.recovery_codes');
});

test('profile changes are versioned, and a new address requires re-verification and re-authentication', function () {
    $data = $this->getJson(route('mobile.v1.account.show'))->json('data');
    $payload = ['name' => 'Cliente', 'email' => $this->user->email, 'expected_profile_version' => $data['profile_version'], 'password' => 'password'];
    $url = route('mobile.v1.account.profile');
    $version = $this->putJson($url, $payload)->assertOk()->assertJsonPath('data.requires_sign_in', false)->json('data.profile_version');
    expect($this->user->tokens()->count())->toBe(2);
    $this->putJson($url, $payload)->assertUnprocessable();
    $this->putJson($url, [...$payload, 'expected_profile_version' => $version, 'email' => 'Nova@EXAMPLE.TEST'])
        ->assertOk()->assertJsonPath('data.email', 'nova@example.test')->assertJsonPath('data.requires_sign_in', true);
    expect($this->user->refresh()->hasVerifiedEmail())->toBeFalse()->and($this->user->tokens()->count())->toBe(0);
    Notification::assertSentTo($this->user, VerifyEmail::class);
});

test('changing a password requires a new confirmed password and ends all phone sessions', function () {
    $payload = ['password' => 'password', 'new_password' => ' Amostra-Ficticia-72! '];
    $this->putJson(route('mobile.v1.account.password'), $payload)->assertJsonValidationErrors('new_password');
    $this->putJson(route('mobile.v1.account.password'), $payload + ['new_password_confirmation' => $payload['new_password']])
        ->assertOk()->assertJsonPath('data.requires_sign_in', true);
    expect($this->user->tokens()->count())->toBe(0)->and(Hash::check($payload['new_password'], $this->user->refresh()->password))->toBeTrue();
});

test('revoking visible sessions never exposes a browser credential or affects another account', function () {
    config(['session.driver' => 'database']);
    $owner = $this->user;
    $unrelated = User::factory()->create();
    $otherPhone = $unrelated->createToken('other account', [SignInMobileDevice::TOKEN_ABILITY]);
    foreach ([$owner, $unrelated] as $user) {
        DB::table('sessions')->insert(['id' => 'local-session-'.$user->id, 'user_id' => $user->id, 'last_activity' => time(), 'payload' => '', 'user_agent' => 'Safari iPhone']);
    }
    $proof = ['password' => 'password'];
    $data = $this->postJson(route('mobile.v1.account.sessions.index'), $proof)->assertOk()->assertJsonCount(2, 'data.mobile')
        ->assertJsonPath('data.mobile.0.current', true)->assertJsonPath('data.mobile.0.id', (string) $this->device->accessToken->id)
        ->assertJsonCount(1, 'data.web')->assertJsonPath('data.web.0.platform', 'iOS')
        ->assertDontSee('local-session-')->json('data');
    $this->deleteJson(route('mobile.v1.account.sessions.destroy', ['mobile', $this->device->accessToken->id]), $proof)
        ->assertUnprocessable();
    $this->deleteJson(route('mobile.v1.account.sessions.destroy', ['mobile', $otherPhone->accessToken->id]), $proof)->assertOk();
    $before = $owner->getRememberToken();
    $this->deleteJson(route('mobile.v1.account.sessions.destroy', ['web', $data['web'][0]['id']]), $proof)->assertOk();
    expect($owner->refresh()->getRememberToken())->not->toBe($before);
    $this->deleteJson(route('mobile.v1.account.sessions.others'), $proof)->assertOk()->assertJsonPath('data.revoked', true);
    expect($owner->tokens()->sole()->id)->toBe($this->device->accessToken->id)
        ->and($unrelated->tokens()->count())->toBe(1)
        ->and(DB::table('sessions')->sole()->user_id)->toBe($unrelated->id);
});

test('the verified browser assistant appears only with a permitted company and two factor access', function () {
    $entity = LegalEntity::factory()->configured()->create(['workspace_id' => $this->user->current_workspace_id]);
    config(['assistant.enabled' => true]);
    $url = route('mobile.v1.me');
    $this->getJson($url)->assertOk()->assertJsonPath('data.assistant_web_entity', null);
    $this->user->forceFill(['two_factor_secret' => encrypt('test'), 'two_factor_confirmed_at' => now()])->save();
    Auth::forgetGuards();
    $this->getJson($url)->assertOk()->assertJsonPath('data.two_factor_enabled', true)->assertJsonPath('data.assistant_web_entity', $entity->public_id);
    config(['assistant.enabled' => false]);
    $this->getJson($url)->assertOk()->assertJsonPath('data.assistant_web_entity', null);
});
