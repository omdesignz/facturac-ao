<?php

use App\Models\LegalEntity;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\CompleteCompanyProfile;
use App\Notifications\WelcomeToFacturac;
use App\WorkspaceRole;
use Illuminate\Auth\Events\Verified;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;

beforeEach(function (): void {
    config(['notifications.profile_reminder' => true]);
    $this->freezeSecond();
});

function reminderOwner(bool $verify = true, bool $request = true): User
{
    test()->post(route('register.store'), [
        'name' => 'Joana',
        'email' => 'perfil@example.org',
        'workspace_name' => 'Loja da Ilha',
        'password' => 'StrongPassword!2026',
        'password_confirmation' => 'StrongPassword!2026',
        ...($request ? ['profile_reminder' => '1'] : []),
    ])->assertSessionHasNoErrors()->assertRedirect();

    $owner = User::query()->where('email', 'perfil@example.org')->sole();
    if ($verify) {
        $owner->markEmailAsVerified();
        event(new Verified($owner));
    }

    return $owner;
}

test('ordinary registration offers the reminder independently of Google sign in', function (): void {
    config(['services.google.client_id' => null, 'services.google.client_secret' => null, 'services.google.redirect' => null]);
    $path = getenv('GUIDE_REGISTER_PREVIEW');
    if ($path) {
        $this->withVite();
    }

    $response = $this->get(route('register'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Auth/Register')
            ->where('googleEnabled', false)
            ->where('canRequestReminder', true)
            ->where('invitation', null));

    if ($path) {
        file_put_contents($path, $response->getContent());
    }
});

test('an optional registration reminder waits 48 hours from verification and is sent only once', function (): void {
    Notification::fake();
    $this->get(route('register'))->assertInertia(fn (Assert $page) => $page->where('canRequestReminder', true));
    $owner = reminderOwner(verify: false);
    $this->travel(3)->days();
    $this->artisan('onboarding:remind')->assertSuccessful();
    Notification::assertNotSentTo($owner, CompleteCompanyProfile::class);

    $owner->markEmailAsVerified();
    event(new Verified($owner));
    Notification::assertSentToTimes($owner, WelcomeToFacturac::class, 1);
    $this->flushSession();
    $this->actingAs($owner)->get(route('onboarding'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('profileReminderPending', true));
    $this->travel(48 * 60 - 1)->minutes();
    $this->artisan('onboarding:remind')->assertSuccessful();
    Notification::assertNotSentTo($owner, CompleteCompanyProfile::class);

    $this->travel(1)->minute();
    $this->artisan('onboarding:remind')->assertSuccessful();
    $this->artisan('onboarding:remind')->assertSuccessful();
    $this->travel(7)->days();
    $this->artisan('onboarding:remind')->assertSuccessful();
    Notification::assertSentToTimes($owner, CompleteCompanyProfile::class, 1);
    Notification::assertSentTo($owner, CompleteCompanyProfile::class, function ($notice, array $channels) use ($owner): bool {
        $mail = $notice->toMail($owner);
        expect($channels)->toBe(['mail'])
            ->and($mail->actionUrl)->toBe(route('onboarding').'#company-profile')
            ->and($mail->subject)->toContain('perfil')
            ->and(implode(' ', array_map('strval', $mail->outroLines)))->toContain(url(config('user-guide.quick_start')))
            ->and($notice->shouldSend($owner, 'mail'))->toBeFalse();

        return true;
    });
    $this->flushSession();
    $this->actingAs($owner)->get(route('onboarding'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('profileReminderPending', false));
});

test('missing consent and an existing owner never create reminders', function (): void {
    Notification::fake();
    $old = User::factory()->withWorkspace()->create();
    event(new Verified($old));
    reminderOwner(request: false);
    $this->travel(4)->days();
    $this->artisan('onboarding:remind')->assertSuccessful();
    $this->assertDatabaseCount('company_profile_reminders', 0);
    Notification::assertNotSentTo($old, CompleteCompanyProfile::class);
});

test('the feature switch prevents enrolment even with a submitted opt in', function (): void {
    Notification::fake();
    config(['notifications.profile_reminder' => false]);
    $this->get(route('register'))->assertInertia(fn (Assert $page) => $page->where('canRequestReminder', false));
    $user = reminderOwner();
    $this->assertDatabaseCount('company_profile_reminders', 0);
    $this->travel(4)->days();
    $this->artisan('onboarding:remind')->assertSuccessful();
    Notification::assertNotSentTo($user, CompleteCompanyProfile::class);
});

test('a completed company never receives a profile reminder even when AGT setup is unfinished', function (): void {
    Notification::fake();
    $owner = reminderOwner();
    LegalEntity::factory()->configured()->create(['workspace_id' => $owner->current_workspace_id]);
    $this->travel(2)->days();
    $this->artisan('onboarding:remind')->assertSuccessful();
    Notification::assertNotSentTo($owner, CompleteCompanyProfile::class);
    $this->assertDatabaseMissing('company_profile_reminders', ['user_id' => $owner->id, 'queued_at' => now()]);
});

test('a different workspace cannot cancel a reminder and the owner can withdraw it', function (): void {
    Notification::fake();
    $owner = reminderOwner();
    $other = User::factory()->withWorkspace()->create();
    $this->actingAs($other)->delete(route('onboarding.reminder.destroy'))->assertRedirect();
    $this->assertDatabaseHas('company_profile_reminders', ['user_id' => $owner->id, 'cancelled_at' => null]);
    $this->actingAs($owner)->delete(route('onboarding.reminder.destroy'))->assertRedirect();
    $this->travel(2)->days();
    $this->artisan('onboarding:remind')->assertSuccessful();
    Notification::assertNotSentTo($owner, CompleteCompanyProfile::class);
});

test('queued mail checks consent, company and verified active owner again before delivery', function (string $change): void {
    Queue::fake();
    $owner = reminderOwner();
    $workspace = $owner->currentWorkspace;
    $this->travel(48)->hours();
    $this->artisan('onboarding:remind')->assertSuccessful();
    $this->artisan('onboarding:remind')->assertSuccessful();
    $jobs = Queue::pushed(SendQueuedNotifications::class, fn ($job) => $job->notification instanceof CompleteCompanyProfile);
    expect($jobs)->toHaveCount(1);
    $notice = $jobs->first()->notification;
    $this->flushSession();
    match ($change) {
        'completed' => LegalEntity::factory()->configured()->create(['workspace_id' => $workspace->id]),
        'revoked' => $this->actingAs($owner)->delete(route('onboarding.reminder.destroy'))->assertRedirect(route('onboarding')),
        'deactivated' => $owner->workspaceMemberships()->update(['is_active' => false]),
        'demoted' => $owner->workspaceMemberships()->update(['role' => WorkspaceRole::Administrator]),
        'test account' => $workspace->forceFill(['is_test_account' => true])->save(),
        'changed email' => $owner->forceFill(['email' => 'different@example.org', 'email_verified_at' => now()])->save(),
        'unverified' => $owner->forceFill(['email_verified_at' => null])->save(),
        'support' => $owner->forceFill(['is_support_staff' => true])->save(),
        'switched' => $owner->forceFill(['current_workspace_id' => Workspace::factory()->create()->id])->save(),
        'disabled' => config(['notifications.profile_reminder' => false]),
    };

    expect($notice->shouldSend($owner, 'mail'))->toBeFalse();
})->with(['completed', 'revoked', 'deactivated', 'demoted', 'test account', 'changed email', 'unverified', 'support', 'switched', 'disabled']);

test('a queued reminder renders in the memory mailer exactly once and contains no private company data', function (): void {
    config(['mail.default' => 'array', 'queue.default' => 'sync']);
    $owner = reminderOwner();
    $mailer = Mail::mailer('array')->getSymfonyTransport();
    $mailer->flush();
    $this->travel(48)->hours();
    $this->artisan('onboarding:remind')->assertSuccessful();
    $this->artisan('onboarding:remind')->assertSuccessful();
    expect($mailer->messages())->toHaveCount(1);
    $message = $mailer->messages()->first()->getOriginalMessage();
    expect($message->getTo()[0]->getAddress())->toBe($owner->email)
        ->and($message->getHtmlBody())->toContain(route('onboarding').'#company-profile', 'guia ilustrado')
        ->not->toContain('Loja da Ilha', 'password', 'token=')
        ->and($message->getTextBody())->toContain('Concluir o perfil da empresa')
        ->and($message->getAttachments())->toBeEmpty();
});

test('replaying verification neither reschedules the reminder nor grants it to a new address', function (): void {
    Notification::fake();
    $owner = reminderOwner();
    $start = now();
    $this->travel(24)->hours();
    event(new Verified($owner));
    $this->assertDatabaseHas('company_profile_reminders', ['user_id' => $owner->id, 'due_at' => $start->addHours(48)]);
    $owner->forceFill(['email' => 'changed@example.org', 'email_verified_at' => now()])->save();
    event(new Verified($owner));
    $this->travel(3)->days();
    $this->artisan('onboarding:remind')->assertSuccessful();
    Notification::assertNotSentTo($owner, CompleteCompanyProfile::class);
});

test('only a new verified Google registrant can opt in at workspace creation', function (): void {
    Notification::fake();
    config(['services.google.client_id' => 'test', 'services.google.client_secret' => 'test', 'services.google.redirect' => route('social.google.callback')]);
    Socialite::fake('google', SocialiteUser::fake([
        'id' => 'google-new', 'email' => 'google-new@example.org', 'email_verified' => true, 'hd' => 'example.org',
    ]));
    $this->get(route('social.google.redirect'))->assertRedirect();
    $this->get(route('social.google.callback'))->assertRedirect(route('workspace.setup'));
    $this->actingAs(User::query()->where('email', 'google-new@example.org')->sole());
    $this->get(route('workspace.setup'))->assertInertia(fn (Assert $page) => $page->where('canRequestReminder', true));
    $this->post(route('workspace.store'), ['workspace_name' => 'Consultoria', 'profile_reminder' => '1'])->assertRedirect(route('onboarding'));
    $owner = User::query()->where('email', 'google-new@example.org')->sole();
    $this->assertDatabaseHas('company_profile_reminders', ['user_id' => $owner->id, 'due_at' => now()->addHours(48)]);
    $existing = User::factory()->create();
    $this->actingAs($existing)->get(route('workspace.setup'))->assertInertia(fn (Assert $page) => $page->where('canRequestReminder', false));
    $this->post(route('workspace.store'), ['workspace_name' => 'Outra', 'profile_reminder' => '1']);
    $this->assertDatabaseMissing('company_profile_reminders', ['user_id' => $existing->id]);
});
