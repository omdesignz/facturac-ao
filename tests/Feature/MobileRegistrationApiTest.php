<?php

use App\Models\User;
use App\Models\Workspace;
use App\Notifications\MobileRegistrationCode;
use App\Notifications\WelcomeToFacturac;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Features;
use Laravel\Sanctum\PersonalAccessToken;

use function Pest\Laravel\postJson;

beforeEach(function () {
    $this->registrationNotifier = Notification::getFacadeRoot();
    Notification::fake();
});

function registrationFields(string $email = 'bela@example.test'): array
{
    return [
        'name' => 'Bela Miguel',
        'email' => $email,
        'workspace_name' => 'Ginga Cafés',
        'password' => 'Cafe-Exemplo-84!',
        'password_confirmation' => 'Cafe-Exemplo-84!',
    ];
}

function startDeviceRegistration(string $email = 'bela@example.test'): array
{
    $sent = postJson(route('mobile.v1.registrations.start'), ['email' => $email])
        ->assertAccepted()
        ->assertJsonStructure(['data' => ['challenge']])
        ->assertHeader('Cache-Control', 'no-store, private');

    $mail = Notification::sent(new AnonymousNotifiable, MobileRegistrationCode::class)->last();
    expect($mail)->toBeInstanceOf(MobileRegistrationCode::class)
        ->and($mail->code)->toMatch('/^[0-9]{8}$/D')
        ->and($sent->json())->toBe(['data' => ['challenge' => $sent->json('data.challenge')]]);

    return ['email' => $email, 'challenge' => $sent->json('data.challenge'), 'code' => $mail->code];
}

function verifiedRegistrationTicket(): string
{
    return postJson(route('mobile.v1.registrations.verify'), startDeviceRegistration())
        ->assertOk()->json('data.ticket');
}

test('mobile signup schedules a company profile reminder only on an explicit request', function (bool $optIn): void {
    config(['notifications.profile_reminder' => true]);
    $this->freezeSecond();
    $data = ['ticket' => verifiedRegistrationTicket(), ...registrationFields()];
    if ($optIn) {
        $data['profile_reminder'] = true;
    }

    $this->postJson(route('mobile.v1.registrations.store'), $data)->assertCreated();
    $member = User::query()->sole();
    $this->assertDatabaseCount('company_profile_reminders', $optIn ? 1 : 0);
    if ($optIn) {
        $this->assertDatabaseHas('company_profile_reminders', [
            'user_id' => $member->id, 'workspace_id' => $member->current_workspace_id, 'due_at' => now()->addHours(48),
        ]);
    }
})->with([true, false]);

test('a verified mobile registration creates one workspace and uses the ordinary password sign in', function () {
    $request = startDeviceRegistration(' Bela@EXAMPLE.test ');
    $notification = Notification::sent(new AnonymousNotifiable, MobileRegistrationCode::class)->sole();
    Notification::assertSentOnDemand(MobileRegistrationCode::class,
        fn ($message, $channels, $target) => $channels === ['mail'] && $target->routes['mail'] === 'bela@example.test');
    expect($notification)->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and($notification->shouldSend(new AnonymousNotifiable, 'mail'))->toBeTrue()
        ->and(implode(' ', $notification->toMail(new AnonymousNotifiable)->introLines))->toContain($request['code']);

    $ticket = $this->postJson(route('mobile.v1.registrations.verify'), $request)
        ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('data.ticket');
    expect($ticket)->toHaveLength(64)
        ->and($notification->shouldSend(new AnonymousNotifiable, 'mail'))->toBeFalse()
        ->and(User::query()->count())->toBe(0)
        ->and(Workspace::query()->count())->toBe(0);

    $data = ['ticket' => $ticket, ...registrationFields()];
    $this->postJson(route('mobile.v1.registrations.store'), $data + ['is_support_staff' => true, 'role' => 'admin'])
        ->assertCreated()->assertExactJson(['data' => ['registered' => true]]);
    $member = User::query()->sole();
    expect($member->hasVerifiedEmail())->toBeTrue()
        ->and($member->email)->toBe('bela@example.test')
        ->and($member->currentWorkspace->name)->toBe('Ginga Cafés')
        ->and((bool) $member->is_support_staff)->toBeFalse()
        ->and(PersonalAccessToken::query()->count())->toBe(0);
    $this->assertGuest();
    Notification::assertNotSentTo($member, VerifyEmail::class);
    Notification::assertSentToTimes($member, WelcomeToFacturac::class, 1);

    $this->postJson(route('mobile.v1.registrations.store'), $data)->assertUnprocessable()->assertJsonValidationErrors('ticket');
    expect(User::query()->count())->toBe(1)->and(Workspace::query()->count())->toBe(1);
    $token = $this->postJson(route('mobile.v1.sessions.store'), [
        'email' => $data['email'], 'password' => $data['password'], 'device_name' => 'iPhone',
    ])->assertCreated()->json('data.token');
    $this->withToken($token)->getJson(route('mobile.v1.me'))->assertOk();
});

test('registration codes and tickets cannot cross mailboxes or be replayed', function () {
    $request = startDeviceRegistration();
    $verify = route('mobile.v1.registrations.verify');
    $this->postJson($verify, ['email' => 'outro@example.test'] + $request)
        ->assertUnprocessable()->assertJsonValidationErrors('challenge');
    $this->postJson($verify, ['challenge' => str_repeat('z', 64)] + $request)
        ->assertUnprocessable()->assertJsonValidationErrors('challenge');
    $ticket = $this->postJson($verify, $request)->assertOk()->json('data.ticket');
    $this->postJson($verify, $request)->assertUnprocessable()->assertJsonValidationErrors('challenge');
    $this->postJson(route('mobile.v1.registrations.store'), ['ticket' => $ticket, ...registrationFields('outro@example.test')])
        ->assertUnprocessable()->assertJsonValidationErrors('ticket');
    $this->postJson(route('mobile.v1.registrations.store'), ['ticket' => $request['challenge'], ...registrationFields()])
        ->assertUnprocessable()->assertJsonValidationErrors('ticket');
    expect(User::query()->count())->toBe(0);
});

test('codes check attempts, expiry, resend cooldown and replacement', function () {
    $first = startDeviceRegistration();
    $this->postJson(route('mobile.v1.registrations.start'), ['email' => ' BELA@Example.test '])->assertTooManyRequests();
    Notification::assertSentOnDemandOnce(MobileRegistrationCode::class);
    $this->travel(61)->seconds();
    $second = startDeviceRegistration();
    $this->postJson(route('mobile.v1.registrations.verify'), $first)->assertUnprocessable()->assertJsonValidationErrors('challenge');
    $this->travel(11)->minutes();
    $this->postJson(route('mobile.v1.registrations.verify'), $second)->assertUnprocessable()->assertJsonValidationErrors('challenge');
    $third = startDeviceRegistration();
    for ($i = 1; $i <= 5; $i++) {
        $this->postJson(route('mobile.v1.registrations.verify'), ['code' => '00000000'] + $third)
            ->assertUnprocessable()->assertJsonValidationErrors($i === 5 ? 'challenge' : 'code');
    }
    $this->postJson(route('mobile.v1.registrations.verify'), $third)->assertUnprocessable()->assertJsonValidationErrors('challenge');
    expect(User::query()->count())->toBe(0);
});

test('an expired or missing registration ticket cannot create an account', function () {
    $this->postJson(route('mobile.v1.registrations.store'), registrationFields())->assertUnprocessable()->assertJsonValidationErrors('ticket');
    $ticket = verifiedRegistrationTicket();
    $this->travel(16)->minutes();
    $this->postJson(route('mobile.v1.registrations.store'), ['ticket' => $ticket, ...registrationFields()])
        ->assertUnprocessable()->assertJsonValidationErrors('ticket');
    expect(User::query()->count())->toBe(0);
});

test('Fortify password validation can be corrected without losing the verified step', function () {
    $data = ['ticket' => verifiedRegistrationTicket(), ...registrationFields()];
    $this->postJson(route('mobile.v1.registrations.store'), ['password' => 'x', 'password_confirmation' => 'x'] + $data)
        ->assertUnprocessable()->assertJsonValidationErrors('password');
    $this->postJson(route('mobile.v1.registrations.store'), ['password_confirmation' => 'incorrect'] + $data)
        ->assertUnprocessable()->assertJsonValidationErrors('password');
    expect(User::query()->count())->toBe(0);
    $this->postJson(route('mobile.v1.registrations.store'), $data)->assertCreated();
});

test('a verified code never changes an existing account, verifies it or signs it in', function (bool $alreadyVerified) {
    $account = User::factory()->withWorkspace()->create([
        'email' => 'bela@example.test',
        'email_verified_at' => $alreadyVerified ? now() : null,
    ]);
    $before = $account->fresh()->getAttributes();
    $proof = startDeviceRegistration();
    $this->postJson(route('mobile.v1.registrations.verify'), $proof)
        ->assertOk()->assertExactJson(['data' => ['existing' => true]]);
    $this->postJson(route('mobile.v1.registrations.store'), ['ticket' => $proof['challenge'], ...registrationFields()])
        ->assertUnprocessable()->assertJsonValidationErrors('ticket');
    expect($account->fresh()->getAttributes())->toBe($before)
        ->and(PersonalAccessToken::query()->count())->toBe(0);
    Notification::assertNotSentTo($account, WelcomeToFacturac::class);
})->with([true, false]);

test('an account created while the form is open is never replaced', function () {
    $ticket = verifiedRegistrationTicket();
    $user = User::factory()->withWorkspace()->create(['email' => 'bela@example.test']);
    $this->postJson(route('mobile.v1.registrations.store'), ['ticket' => $ticket, ...registrationFields()])
        ->assertUnprocessable()->assertJsonValidationErrors('email');
    expect(Hash::check('password', $user->fresh()->password))->toBeTrue()
        ->and(PersonalAccessToken::query()->count())->toBe(0);
});

test('invalid input and disabled registration never dispatch mail', function () {
    $this->postJson(route('mobile.v1.registrations.start'), ['email' => ['invalid']])->assertUnprocessable();
    $this->postJson(route('mobile.v1.registrations.start'), ['email' => 'broken'])->assertUnprocessable();
    config(['fortify.features' => [Features::emailVerification()]]);
    $this->postJson(route('mobile.v1.registrations.start'), ['email' => 'valid@example.test'])->assertForbidden();
    Notification::assertNothingSent();
});

test('only the current confirmation travels through the encrypted database queue', function () {
    config(['cache.default' => 'database', 'queue.default' => 'database', 'mail.default' => 'array']);
    Notification::swap($this->registrationNotifier);
    $email = 'entrega@example.test';
    $start = route('mobile.v1.registrations.start');
    postJson($start, compact('email'))->assertAccepted();
    $this->travel(61)->seconds();
    $challenge = postJson($start, compact('email'))->assertAccepted()->json('data.challenge');

    $jobs = DB::table('jobs')->where('queue', 'default')->pluck('payload');
    expect($jobs)->toHaveCount(2);
    foreach ($jobs as $job) {
        expect($job)->not->toContain($email)->not->toContain($challenge);
    }

    // The test worker shares the whole Pest process, including any earlier spreadsheet fixtures.
    $this->artisan('queue:work database --queue=default --sleep=0 --stop-when-empty --tries=1 --memory=512')->assertSuccessful();
    expect(DB::table('failed_jobs')->count())->toBe(0);
    $message = Mail::mailer('array')->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
    expect($message->getTo()[0]->getAddress())->toBe($email);
    expect(preg_match('/\\b[0-9]{8}\\b/', $message->getTextBody(), $matches))->toBe(1);
    $code = $matches[0];
    expect($message->getHtmlBody())->toContain($code);
    postJson(route('mobile.v1.registrations.verify'), compact('email', 'challenge', 'code'))
        ->assertOk()->assertJsonStructure(['data' => ['ticket']]);
});
