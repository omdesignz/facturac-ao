<?php

use App\Fiscal\Agt\EstablishmentRepresentatives;
use App\Models\AgentConnection;
use App\Models\Establishment;
use App\Models\Integration;
use App\Models\LegalEntity;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Models\WorkspaceMembership;
use App\Notifications\WelcomeToFacturac;
use App\Notifications\WorkspaceAdministratorInvitation;
use App\WorkspaceRole;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    config(['inertia.ssr.enabled' => false]);
    Notification::fake();
    Http::preventStrayRequests();
    $this->mfa = ['two_factor_secret' => 'example', 'two_factor_confirmed_at' => now()];
    $this->owner = User::factory()->withWorkspace('Loja de exemplo')->create($this->mfa);
    $this->workspace = $this->owner->currentWorkspace;
    $this->company = LegalEntity::factory()->configured()->for($this->workspace)->create();
    $this->site = Establishment::factory()->headOffice()->for($this->workspace)->for($this->company)->create();
    $this->invite = ['workspace' => $this->workspace->public_id, 'email' => 'Admin@Example.org', 'confirm_admin' => true];
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()]);
});

test('an invitation cannot be sent or retained without its audit record', function (): void {
    $this->withoutExceptionHandling();
    config(['activitylog.buffer.enabled' => true]);
    expect(fn () => $this->post(route('team.invite'), $this->invite))
        ->toThrow(RuntimeException::class, 'Required audit cannot be deferred.');
    expect(WorkspaceInvitation::query()->exists())->toBeFalse();
    Notification::assertNothingSent();
});

test('owner invitations are single use, email bound, opt in and require confirmed MFA before a workspace is joined', function (): void {
    $this->post(route('team.invite'), $this->invite)->assertSessionHasNoErrors();
    $invitation = WorkspaceInvitation::query()->sole();
    expect($invitation->email)->toBe('admin@example.org')->and($invitation->expires_at->isFuture())->toBeTrue();
    $url = route('team.invitation', $invitation);
    Notification::assertSentOnDemand(WorkspaceAdministratorInvitation::class, function ($mail, $channels, $recipient) use ($url) {
        expect($recipient->routes['mail'])->toBe('admin@example.org')
            ->and($mail->shouldSend($recipient, 'mail'))->toBeTrue()
            ->and($mail->toMail($recipient)->actionUrl)->toBe($url);

        return true;
    });
    $this->post(route('team.invite'), $this->invite)->assertSessionHasErrors('email');
    expect($this->workspace->memberships()->count())->toBe(1);
    Auth::logout();
    $this->get($url)->assertRedirect(route('login'));
    $this->get(route('login'))->assertInertia(fn (Assert $p) => $p->where('invitation', $invitation->public_id));
    config(['notifications.profile_reminder' => true]);
    $this->get(route('register'))->assertInertia(fn (Assert $p) => $p->where('invitation', $invitation->public_id)->where('googleEnabled', false)->where('canRequestReminder', false));
    $registration = [
        'name' => 'Ana Exemplo', 'email' => $this->invite['email'], 'invitation' => $invitation->public_id,
        'password' => 'TestExample!2026', 'password_confirmation' => 'TestExample!2026',
    ];
    $this->post(route('register.store'), [...$registration, 'email' => 'wrong@example.org'])->assertSessionHasErrors('email');
    $this->post(route('register.store'), [...$registration, 'profile_reminder' => true])->assertSessionHasErrors('profile_reminder');
    $this->post(route('register.store'), $registration)->assertSessionHasNoErrors()->assertRedirect($url);
    $this->assertDatabaseCount('company_profile_reminders', 0);
    $actor = User::query()->where('email', $invitation->email)->sole();
    expect(Workspace::query()->count())->toBe(1)->and($actor->workspaceMemberships()->exists())->toBeFalse();
    $this->get($url)->assertRedirect(route('verification.notice'));
    $this->get((new VerifyEmail)->toMail($actor)->actionUrl)->assertRedirect($url);
    Notification::assertSentTo($actor, WelcomeToFacturac::class, fn ($mail): bool => $mail->toMail($actor->fresh())->actionUrl === $url);
    $this->get(route('workspace.setup'))->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertInertia(fn (Assert $p) => $p->component('WorkspaceSetup')
            ->where('auth.user.is_support_staff', false)->where('auth.user.can_manage_wipay', false)
            ->where('invitations', [['id' => $invitation->public_id, 'company' => $this->workspace->name]]));
    $this->actingAs($actor->refresh())->withSession(['auth.password_confirmed_at' => time()])
        ->get($url)->assertOk()->assertInertia(fn (Assert $p) => $p->component('Auth/Invitation')
        ->where('twoFactor.confirmed', false)->where('invitation.company', $this->workspace->name));
    $this->post(route('team.accept', $invitation))->assertForbidden();
    $provider = $this->mock(TwoFactorAuthenticationProvider::class);
    $provider->shouldReceive('generateSecretKey')->once()->andReturn('invitation-totp-example');
    $provider->shouldReceive('verify')->once()->with('invitation-totp-example', '123456')->andReturnTrue();
    $this->postJson(route('two-factor.enable'))->assertSuccessful();
    $this->post(route('team.accept', $invitation))->assertForbidden();
    $this->postJson(route('two-factor.confirm'), ['code' => '123456'])->assertSuccessful();
    expect($actor->workspaceMemberships()->count())->toBe(0);
    $this->post(route('team.accept', $invitation), ['role' => 'owner'])->assertRedirect(route('establishments.index'));
    expect($actor->refresh()->current_workspace_id)->toBe($this->workspace->id)
        ->and($actor->workspaceMemberships()->sole()->role)->toBe(WorkspaceRole::Administrator)
        ->and($invitation->refresh()->accepted_at)->not->toBeNull();
    $this->post(route('team.accept', $invitation))->assertNotFound();
    expect(Activity::query()->where('event', 'administrator-joined')->count())->toBe(1)
        ->and($this->site->representatives()->count())->toBe(0);
    Http::assertNothingSent();
});

test('only an owner may invite and explicit acknowledgement and current company are mandatory', function (): void {
    foreach ([
        ['confirm_admin' => false], ['role' => 'owner'], ['workspace' => fake()->uuid()],
        ['email' => $this->owner->email], ['email' => 'invalid'],
    ] as $invalid) {
        $this->post(route('team.invite'), [...$this->invite, ...$invalid])->assertSessionHasErrors();
    }
    $member = User::factory()->create([...$this->mfa, 'current_workspace_id' => $this->workspace->id]);
    WorkspaceMembership::factory()->for($this->workspace)->for($member)->create(['role' => WorkspaceRole::Administrator]);
    $this->actingAs($member)->post(route('team.invite'), $this->invite)->assertForbidden();
    $this->delete(route('team.revoke', $this->workspace->memberships()->oldest('id')->first()->teamReference()))->assertForbidden();
    $this->actingAs($this->owner)->delete(route('team.revoke', $this->owner->workspaceMemberships()->sole()->teamReference()))->assertNotFound();
    $this->withSession(['auth.password_confirmed_at' => time() - 301])->post(route('team.invite'), $this->invite)->assertRedirect(route('password.confirm'));
    Notification::assertNothingSent();
});

test('a recipient with invitations from two companies joins only the one explicitly accepted', function (): void {
    $actor = User::factory()->create($this->mfa);
    [$first, $second] = WorkspaceInvitation::factory()->count(2)->create(['email' => $actor->email]);
    $this->actingAs($actor)->get(route('workspace.setup'))->assertInertia(fn (Assert $p) => $p->has('invitations', 2));
    $this->post(route('team.accept', $second))->assertRedirect(route('establishments.index'));
    expect($actor->refresh()->current_workspace_id)->toBe($second->workspace_id)
        ->and($actor->workspaceMemberships()->sole()->workspace_id)->toBe($second->workspace_id)
        ->and($first->refresh()->forRecipient($actor->email))->toBeTrue()
        ->and($second->refresh()->accepted_at)->not->toBeNull();
    Notification::assertNothingSent();
});

test('a different account, disabled inviter, expired or cancelled invitation cannot reveal or grant access', function (string $reason): void {
    $this->post(route('team.invite'), $this->invite)->assertSessionHasNoErrors();
    $invitation = WorkspaceInvitation::query()->sole();
    $user = User::factory()->withWorkspace()->create([...$this->mfa, 'email' => $reason === 'mismatch' ? 'unknown@example.org' : $invitation->email]);
    $other = $user->current_workspace_id;
    $this->actingAs($user)->delete(route('team.cancel', $invitation))->assertNotFound();
    $this->actingAs($this->owner);
    match ($reason) {
        'inactive' => $this->owner->workspaceMemberships()->update(['is_active' => false]),
        'expired' => $invitation->update(['expires_at' => now()->subMinute()]),
        'cancelled' => $this->delete(route('team.cancel', $invitation))->assertSessionHasNoErrors(),
        default => null,
    };
    $this->actingAs($user)->get(route('team.invitation', $invitation))->assertInertia(fn (Assert $p) => $p->where('invitation', null));
    $user->workspaceMemberships()->update(['is_active' => false]);
    $this->get(route('workspace.setup'))->assertInertia(fn (Assert $p) => $p->where('invitations', []));
    $this->post(route('team.accept', $invitation))->assertNotFound();
    expect($user->refresh()->current_workspace_id)->toBe($other)->and($user->workspaceMemberships()->count())->toBe(1);
    if ($reason !== 'mismatch') {
        Notification::assertSentOnDemand(WorkspaceAdministratorInvitation::class, fn ($mail, $channels, $recipient): bool => ! $mail->shouldSend($recipient, 'mail'));
    }
})->with(['mismatch', 'inactive', 'expired', 'cancelled']);

test('revocation detaches only this company, invalidates the last selection and keeps old permissions out on rejoining', function (): void {
    $actor = User::factory()->withWorkspace()->create([...$this->mfa, 'email' => 'admin@example.org']);
    $previous = $actor->current_workspace_id;
    $this->post(route('team.invite'), $this->invite)->assertSessionHasNoErrors();
    $invitation = WorkspaceInvitation::query()->sole();
    $this->actingAs($actor)->post(route('team.accept', $invitation))->assertSessionHasNoErrors();
    $member = $actor->workspaceMemberships()->where('workspace_id', $this->workspace->id)->sole();
    $connection = AgentConnection::factory()->create(['workspace_membership_id' => $member->id, 'workspace_id' => $this->workspace->id,
        'user_id' => $actor->id, 'legal_entity_id' => $this->company->id]);
    $integration = Integration::factory()->create([
        'workspace_id' => $this->workspace->id, 'legal_entity_id' => $this->company->id, 'sponsor_user_id' => $actor->id,
        'sponsor_membership_id' => $member->id, 'creator_attribution_id' => $actor->attribution_id,
    ]);
    $unrelated = Integration::factory()->create();
    $this->actingAs($this->owner)->put(route('representatives.update', $this->site), [
        'mode' => 'selected', 'members' => [$member->teamReference()], 'version' => 0,
    ])->assertSessionHasNoErrors();
    $this->delete(route('team.cancel', $invitation))->assertSessionHasErrors('access');
    $prior = $member->teamReference();
    $this->withSession([(string) config('work_session.started_at_key') => time()])
        ->delete(route('team.revoke', $prior))->assertRedirect()->assertSessionHasNoErrors();
    expect($this->site->refresh()->representatives_restricted)->toBeTrue()
        ->and($this->site->representatives_version)->toBe(2)
        ->and($this->site->representatives()->count())->toBe(0)
        ->and($member->refresh()->is_active)->toBeFalse()
        ->and($member->access_version)->toBe(1)
        ->and($actor->refresh()->current_workspace_id)->toBeNull()
        ->and($actor->workspaceMemberships()->where('is_active', true)->sole()->workspace_id)->toBe($previous)
        ->and($connection->refresh()->revoked_at)->not->toBeNull()
        ->and($integration->refresh()->revoked_at)->not->toBeNull()
        ->and($integration->revocation_reason)->toBe('authority_withdrawn')
        ->and($unrelated->refresh()->revoked_at)->toBeNull()
        ->and(EstablishmentRepresentatives::blocked($this->owner, $this->company))->toHaveKey($this->site->public_id);
    $this->post(route('team.invite'), $this->invite)->assertSessionHasNoErrors();
    $second = WorkspaceInvitation::query()->pending()->sole();
    $this->actingAs($actor)->post(route('team.accept', $second))->assertSessionHasNoErrors();
    expect($member->refresh()->is_active)->toBeTrue()
        ->and($integration->refresh()->revoked_at)->not->toBeNull()
        ->and($connection->refresh()->revoked_at)->not->toBeNull()
        ->and($member->teamReference())->not->toBe($prior)
        ->and(EstablishmentRepresentatives::blocked($actor, $this->company))->toHaveKey($this->site->public_id)
        ->and(Activity::query()->where('event', 'administrator-revoked')->count())->toBe(1);
    $this->actingAs($this->owner)->delete(route('team.revoke', $prior))->assertNotFound();
    expect($member->refresh()->is_active)->toBeTrue();
});
