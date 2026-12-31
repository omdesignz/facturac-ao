<?php

use App\Actions\AcceptWiPayCallback;
use App\Actions\FulfillHostedPayment;
use App\Actions\SaveSubscriptionPackage;
use App\Billing\Contracts\WiPayTokenStore;
use App\Billing\Data\GatewayAccessTokenData;
use App\Billing\Exceptions\PaymentGatewayException;
use App\Jobs\FulfillPayment;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\SubscriptionCharge;
use App\Models\SubscriptionPackage;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceSubscription;
use App\Notifications\SubscriptionActivated;
use App\PaymentStatus;
use App\SubscriptionChargeStatus;
use App\SubscriptionInterval;
use App\WorkspaceSubscriptionStatus;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Fortify;

require_once __DIR__.'/../HostedBillingFixtures.php';

beforeEach(function (): void {
    configureHostedBilling();
});

/** @return array{user: User, workspace: Workspace, plan: SubscriptionPlan} */
function hostedBillingCompany(): array
{
    $user = User::factory()->withWorkspace('Hosted billing')->create([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('hosted-secret'),
        'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt('["hosted-recovery"]'),
        'two_factor_confirmed_at' => now(),
    ]);
    $workspace = $user->currentWorkspace()->firstOrFail();
    $plan = SubscriptionPlan::factory()->create(['amount_minor' => 2_500_000, 'currency_code' => 'AOA']);

    return compact('user', 'workspace', 'plan');
}

test('inline checkout keeps the review in the browser until an explicit submission after password confirmation', function (): void {
    fakeHostedProvider();
    $company = hostedBillingCompany();
    $headers = ['X-Inertia' => 'true', 'X-Billing-Confirmation' => 'inline'];
    $checkout = [
        'plan_public_id' => $company['plan']->public_id,
        'workspace_public_id' => $company['workspace']->public_id,
        'customer_phone' => '900000000',
    ];

    $this->actingAs($company['user'])->from(route('billing.show'))
        ->withSession(['auth.password_confirmed_at' => now()->subDay()->timestamp, 'url.intended' => '/previous'])
        ->post(route('billing.checkout'), $checkout, $headers)
        ->assertStatus(423)->assertExactJson(['code' => 'confirm_password'])
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertSessionHas('url.intended', '/previous')
        ->assertSessionMissing('_old_input');

    $this->postJson(route('password.confirm.store'), ['password' => 'invalid'])->assertUnprocessable();
    $this->post(route('billing.checkout'), $checkout, $headers)->assertStatus(423);
    $this->postJson(route('password.confirm.store'), ['password' => 'password'])->assertCreated();
    Http::assertNothingSent();
    expect(Payment::query()->count())->toBe(0)->and(SubscriptionCharge::query()->count())->toBe(0);

    $this->post(route('billing.checkout'), $checkout, $headers)
        ->assertStatus(409)->assertHeader('X-Inertia-Location');
    expect(Payment::query()->sole()->status)->toBe(PaymentStatus::Pending)
        ->and(SubscriptionCharge::query()->count())->toBe(1);
    Http::assertSentCount(3);
});

test('inline checkout prompts for packs and free days while older forms still get the normal confirmation page', function (): void {
    $company = hostedBillingCompany();
    $this->actingAs($company['user']);
    foreach (['billing.documents', 'billing.coupon.redeem'] as $name) {
        $this->post(route($name), [], ['X-Inertia' => 'true', 'X-Billing-Confirmation' => 'inline'])
            ->assertStatus(423)->assertSessionMissing('url.intended');
    }

    $this->post(route('billing.checkout'), [], ['X-Inertia' => 'true'])->assertRedirect(route('password.confirm'));
    $this->post(route('billing.checkout'), [], ['X-Billing-Confirmation' => 'inline'])->assertRedirect(route('password.confirm'));
    Http::assertNothingSent();
    expect(Payment::query()->count())->toBe(0)->and(SubscriptionCharge::query()->count())->toBe(0);
});

test('inline checkout refuses a different company after confirmation', function (string $name): void {
    $company = hostedBillingCompany();
    $other = hostedBillingCompany();
    $this->actingAs($company['user'])->withSession(['auth.password_confirmed_at' => time()])
        ->from(route('billing.show'))
        ->post(route($name), [
            'workspace_public_id' => $other['workspace']->public_id,
            'plan_public_id' => $company['plan']->public_id,
            'customer_phone' => '900000000',
            'coupon_code' => 'ACESSO',
        ], ['X-Inertia' => 'true', 'X-Billing-Confirmation' => 'inline'])
        ->assertSessionHasErrors('workspace_public_id');
    Http::assertNothingSent();
    expect(Payment::query()->count())->toBe(0)->and(SubscriptionCharge::query()->count())->toBe(0);
})->with(['billing.checkout', 'billing.coupon.redeem']);

test('billing status reads and password confirmation leave an outstanding checkout unchanged', function (): void {
    fakeHostedProvider();
    $company = hostedBillingCompany();
    $payment = startHostedTestPayment($company);
    $headers = ['X-Inertia' => 'true', 'X-Billing-Confirmation' => 'inline'];
    $this->actingAs($company['user'])->post(route('billing.payments.resume', $payment), [], $headers)
        ->assertStatus(423);
    $this->get(route('billing.show'))->assertInertia(fn (Assert $page) => $page
        ->where('activePayment.status', 'pending')->where('activePayment.public_id', $payment->public_id)
        ->missing('activePayment.checkout_url')->missing('activePayment.customer_identifier'));
    $this->postJson(route('password.confirm.store'), ['password' => 'password'])->assertCreated();
    $this->post(route('billing.payments.resume', $payment), [], $headers)
        ->assertStatus(409)->assertHeader('X-Inertia-Location');
    Http::assertSentCount(3);
    expect(Payment::query()->sole()->status)->toBe(PaymentStatus::Pending)
        ->and(SubscriptionCharge::query()->count())->toBe(1)
        ->and(PaymentEvent::query()->count())->toBe(1);
});

test('checkout reuses a durable attempt and produces an Inertia external redirect', function () {
    fakeHostedProvider();
    $company = hostedBillingCompany();
    foreach (range(1, 2) as $attempt) {
        $this->actingAs($company['user'])->withSession(['auth.password_confirmed_at' => time()])
            ->withHeader('X-Inertia', 'true')->post(route('billing.checkout'), [
                'plan_public_id' => $company['plan']->public_id, 'customer_phone' => '900000000',
            ])->assertStatus(409)->assertHeader('X-Inertia-Location', 'https://hosted.wipay.ao/?id=f3c6ff4c-3f05-4ce6-a253-28b871d682ab&nonce='.str_repeat('a', 64));
    }
    expect(Payment::query()->count())->toBe(1)->and(SubscriptionCharge::query()->count())->toBe(1);
    Http::assertSentCount(3);
    $payment = Payment::query()->sole();
    expect($payment->status)->toBe(PaymentStatus::Pending)
        ->and($payment->provider_checkout_id)->toBe('f3c6ff4c-3f05-4ce6-a253-28b871d682ab')
        ->and($payment->provider_payment_id)->toBeNull()
        ->and($payment->getRawOriginal('signature_token'))->not->toContain('hosted-signature-token')
        ->and($payment->getRawOriginal('customer_identifier'))->not->toContain('900000000')
        ->and($payment->getRawOriginal('checkout_url'))->not->toContain('nonce=')
        ->and($payment->toArray())->not->toHaveKeys(['provider_checkout_id', 'checkout_url', 'signature_token', 'customer_identifier']);
    expect(WorkspaceSubscription::query()->count())->toBe(0);
});

test('a signed callback activates once and reordered duplicate bodies cannot extend the subscription', function () {
    fakeHostedProvider();
    $company = hostedBillingCompany();
    $payment = startHostedTestPayment($company);
    $body = hostedCallback($payment);
    sendHostedCallback($body)->assertAccepted();
    app(FulfillHostedPayment::class)->execute($payment);
    $endsAt = WorkspaceSubscription::query()->sole()->current_period_ends_at;
    $reordered = json_encode(array_reverse(json_decode($body, true), true), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
    sendHostedCallback($reordered)->assertAccepted();
    app(FulfillHostedPayment::class)->execute($payment);

    expect($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and($payment->fresh()->fulfilled_at)->not->toBeNull()
        ->and(WorkspaceSubscription::query()->count())->toBe(1)
        ->and(WorkspaceSubscription::query()->sole()->current_period_ends_at)->toEqual($endsAt)
        ->and(SubscriptionCharge::query()->sole()->active_checkout_key)->toBeNull()
        ->and(PaymentEvent::query()->where('event_type', 'callback-accepted')->count())->toBe(1);
    Notification::assertSentToTimes($company['user'], SubscriptionActivated::class, 1);
});

test('checkout migration preserves previously recorded payment rows and adds a scoped unique index', function (): void {
    $migration = require database_path('migrations/2026_12_31_161711_add_provider_checkout_id_to_payments_table.php');
    $migration->down();
    expect(Schema::hasColumn('payments', 'provider_checkout_id'))->toBeFalse();
    $payment = Payment::factory()->create([
        'provider_payment_id' => 'f3c6ff4c-3f05-4ce6-a253-28b871d682ab',
        'checkout_url' => 'https://hosted.wipay.ao/?id=f3c6ff4c-3f05-4ce6-a253-28b871d682ab&nonce='.str_repeat('a', 64),
    ]);
    $before = $payment->refresh()->getRawOriginal();
    $migration->up();
    expect($payment->refresh()->getRawOriginal())->toBe([...$before, 'provider_checkout_id' => null])
        ->and(Schema::hasIndex('payments', ['provider', 'environment', 'client_fingerprint', 'provider_checkout_id'], 'unique'))->toBeTrue()
        ->and(Schema::hasIndex('payments', ['provider', 'environment', 'client_fingerprint', 'provider_payment_id'], 'unique'))->toBeTrue();
    Http::assertNothingSent();
});

test('one hosted checkout cannot be issued to two companies', function (bool $legacy): void {
    fakeHostedProvider();
    $payment = startHostedTestPayment(hostedBillingCompany());
    if ($legacy) {
        $payment->forceFill(['provider_payment_id' => $payment->provider_checkout_id, 'provider_checkout_id' => null])->save();
    }

    $other = hostedBillingCompany();
    expect(fn () => startHostedTestPayment($other))->toThrow(PaymentGatewayException::class);
    $duplicate = Payment::query()->where('workspace_id', $other['workspace']->id)->sole();
    expect($duplicate->status)->toBe(PaymentStatus::Review)
        ->and($duplicate->checkout_url)->toBeNull()->and($duplicate->provider_payment_id)->toBeNull()
        ->and($payment->refresh()->status)->toBe(PaymentStatus::Pending);
    Queue::assertNothingPushed();
})->with(['legacy' => true, 'separate ids' => false]);

test('neither checkout entry point redirects to a different saved session', function (): void {
    fakeHostedProvider();
    $company = hostedBillingCompany();
    $payment = startHostedTestPayment($company);
    $payment->forceFill(['checkout_url' => 'https://pay.wiza.ao/?id=fe3575f1-d4ec-46c9-bbb5-29922f87dd07&nonce='.str_repeat('b', 64)])->save();
    $this->actingAs($company['user'])->withSession(['auth.password_confirmed_at' => time()])
        ->from(route('billing.show'))->post(route('billing.payments.resume', $payment))
        ->assertRedirect(route('billing.show'))->assertSessionHas('error');
    $this->from(route('billing.show'))->post(route('billing.checkout'), [
        'plan_public_id' => $company['plan']->public_id, 'customer_phone' => '900000000',
    ])->assertRedirect(route('billing.show'))->assertSessionHas('error');
    Http::assertSentCount(3);
    expect(Payment::sole()->status)->toBe(PaymentStatus::Pending);
});

test('a rejected callback releases checkout without granting a subscription', function () {
    fakeHostedProvider();
    $company = hostedBillingCompany();
    $payment = startHostedTestPayment($company);
    sendHostedCallback(hostedCallback($payment, ['status' => 'rejected', 'status_reason' => '3002']))->assertAccepted();
    app(FulfillHostedPayment::class)->execute($payment);
    expect($payment->fresh()->status)->toBe(PaymentStatus::Rejected)
        ->and(SubscriptionCharge::query()->sole()->status)->toBe(SubscriptionChargeStatus::Failed)
        ->and(SubscriptionCharge::query()->sole()->active_checkout_key)->toBeNull()
        ->and(WorkspaceSubscription::query()->count())->toBe(0);
});

test('unsigned and altered bodies cannot change payment state', function () {
    fakeHostedProvider();
    $company = hostedBillingCompany();
    $payment = startHostedTestPayment($company);
    $body = hostedCallback($payment);
    sendHostedCallback($body, '')->assertUnauthorized();
    sendHostedCallback($body."\n", hash_hmac('sha256', $body, 'hosted-signature-token'))->assertUnauthorized();
    expect($payment->fresh()->status)->toBe(PaymentStatus::Pending);
    Queue::assertNothingPushed();
});

test('an unrelated reference or an unstarted request cannot bind a transaction', function (): void {
    fakeHostedProvider(fn () => Http::response('', 429, ['Retry-After' => '10']));
    expect(fn () => startHostedTestPayment(hostedBillingCompany()))->toThrow(PaymentGatewayException::class);
    $payment = Payment::sole();
    sendHostedCallback(hostedCallback($payment, ['reference_id' => 'unknown-order']))->assertNotFound();
    sendHostedCallback(hostedCallback($payment))->assertUnprocessable();
    expect($payment->refresh()->status)->toBe(PaymentStatus::Created)
        ->and($payment->provider_payment_id)->toBeNull()->and($payment->provider_checkout_id)->toBeNull();
    Queue::assertNothingPushed();
    Http::assertSentCount(3);
});

test('a different amount or a transaction already bound to another payment requires review', function (array $override) {
    fakeHostedProvider();
    $company = hostedBillingCompany();
    $payment = startHostedTestPayment($company);
    if (isset($override['id'])) {
        Payment::factory()->create([
            'client_fingerprint' => $payment->client_fingerprint, 'environment' => $payment->environment,
            'provider_payment_id' => $override['id'], 'status' => PaymentStatus::Paid, 'finalized_at' => now(),
        ]);
    }
    $body = hostedCallback($payment, $override);
    sendHostedCallback($body)->assertUnprocessable();
    sendHostedCallback($body)->assertUnprocessable();
    expect($payment->refresh()->status)->toBe(PaymentStatus::Review)->and(WorkspaceSubscription::query()->count())->toBe(0)
        ->and($payment->provider_payment_id)->toBeNull()
        ->and($payment->events()->where('event_type', 'callback-mismatch')->count())->toBe(1)
        ->and($payment->events()->where('event_type', 'callback-accepted')->exists())->toBeFalse();
    Queue::assertNothingPushed();
})->with([
    'amount' => [['amount' => '24999.99']],
    'transaction id used by another workspace' => [['id' => 'a3c6ff4c-3f05-4ce6-a253-28b871d682ab']],
]);

test('a pending legacy checkout can renew once with its own signed transaction even after a delay', function (bool $late): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-31 12:43:00', 'Africa/Luanda'));
    config()->set(['billing.wipay.environment' => 'production', 'billing.wipay.production_enabled' => true]);
    fakeHostedProvider();
    $company = hostedBillingCompany();
    $company['plan']->update(['interval' => SubscriptionInterval::Monthly, 'amount_minor' => 1_750_000]);
    $endsAt = CarbonImmutable::parse('2027-03-28 12:00:00', 'Africa/Luanda');
    $subscription = WorkspaceSubscription::factory()->create([
        'workspace_id' => $company['workspace']->id, 'subscription_plan_id' => $company['plan']->id,
        'status' => WorkspaceSubscriptionStatus::Active, 'current_period_started_at' => now()->subDays(3), 'current_period_ends_at' => $endsAt,
    ]);
    $payment = startHostedTestPayment($company);
    $checkoutId = 'f3c6ff4c-3f05-4ce6-a253-28b871d682ab';
    $transactionId = '477b959a-81bc-47b2-afcf-7fb28586eeca';
    $payment->forceFill(['provider_payment_id' => $checkoutId, 'provider_checkout_id' => null])->save();
    $encryptedUrl = $payment->getRawOriginal('checkout_url');
    $this->actingAs($company['user'])->get(route('billing.show'))->assertInertia(fn (Assert $page) => $page
        ->where('activePayment.provider_id', null)->missing('activePayment.provider_checkout_id'));
    $this->withSession(['auth.password_confirmed_at' => time()])->post(route('billing.payments.resume', $payment))
        ->assertRedirect($payment->checkout_url);
    auth()->logout();
    $this->flushSession();

    if ($late) {
        $this->travel(2)->days();
        $this->artisan('payments:recover')->assertSuccessful();
        expect($payment->refresh()->failure_code)->toBe('callback_missing');
    }

    $body = hostedCallback($payment, ['id' => $transactionId]);
    sendHostedCallback($body, 'invalid')->assertUnauthorized();
    expect($payment->refresh()->provider_payment_id)->toBe($checkoutId)
        ->and($payment->provider_checkout_id)->toBeNull()->and($subscription->refresh()->current_period_ends_at)->toEqual($endsAt);
    sendHostedCallback($body)->assertAccepted();
    app(FulfillHostedPayment::class)->execute($payment);
    sendHostedCallback($body)->assertAccepted();
    app(FulfillHostedPayment::class)->execute($payment);

    expect($payment->refresh()->status)->toBe(PaymentStatus::Paid)
        ->and($payment->provider_checkout_id)->toBe($checkoutId)
        ->and($payment->provider_payment_id)->toBe($transactionId)
        ->and($payment->getRawOriginal('checkout_url'))->toBe($encryptedUrl)
        ->and($payment->events()->where('event_type', 'callback-accepted')->count())->toBe(1)
        ->and($payment->events()->where('event_type', 'subscription-activated')->count())->toBe(1)
        ->and($subscription->refresh()->current_period_ends_at)->toEqual($endsAt->addMonth())
        ->and($payment->payable->amount_minor)->toBe(1_750_000);
    $this->actingAs($company['user'])->get(route('billing.show'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('charges.0.payment.provider_id', $transactionId)->missing('charges.0.payment.provider_checkout_id'));
    Http::assertSentCount(3);
})->with(['pending' => false, 'past the review threshold' => true]);

test('a signed transaction cannot replace a previously established identity', function (string $status, bool $legacy): void {
    fakeHostedProvider();
    $payment = startHostedTestPayment(hostedBillingCompany());
    $checkoutId = $payment->provider_checkout_id;
    $transactionId = '477b959a-81bc-47b2-afcf-7fb28586eeca';
    $firstId = $legacy ? $checkoutId : $transactionId;
    sendHostedCallback(hostedCallback($payment, [
        'id' => $firstId, 'status' => $status, 'status_reason' => $status === 'accepted' ? '2000' : '3002',
    ]))->assertAccepted();
    $payment->refresh();
    $finalized = $payment->finalized_at;
    if ($legacy) {
        $payment->forceFill(['provider_checkout_id' => null])->save();
    }

    sendHostedCallback(hostedCallback($payment, ['id' => $legacy ? $transactionId : $checkoutId]))->assertUnprocessable();
    expect($payment->refresh()->provider_payment_id)->toBe($firstId)
        ->and($payment->status)->toBe($status === 'accepted' ? PaymentStatus::Paid : PaymentStatus::Rejected)
        ->and($payment->finalized_at)->toEqual($finalized)
        ->and($payment->events()->where('event_type', 'callback-mismatch')->count())->toBe(1);
    Queue::assertPushed(FulfillPayment::class, 1);
})->with(['accepted', 'rejected'])->with(['previously finalised' => true, 'separate ids' => false]);

test('an unrelated stored id cannot be reclassified as a legacy checkout', function (): void {
    fakeHostedProvider();
    $payment = startHostedTestPayment(hostedBillingCompany());
    $unrelatedId = '67d6a863-914f-42bd-a59d-1e7a5a55bd05';
    $payment->forceFill(['provider_payment_id' => $unrelatedId, 'provider_checkout_id' => null])->save();
    sendHostedCallback(hostedCallback($payment))->assertUnprocessable();
    expect($payment->refresh()->status)->toBe(PaymentStatus::Review)
        ->and($payment->provider_payment_id)->toBe($unrelatedId)->and($payment->provider_checkout_id)->toBeNull();
    Queue::assertNothingPushed();
});

test('a timeout retains the original attempt even after its local deadline', function () {
    fakeHostedProvider(Http::failedConnection());
    $company = hostedBillingCompany();
    expect(fn () => startHostedTestPayment($company))->toThrow(PaymentGatewayException::class);
    $this->travel(2)->days();
    expect(fn () => startHostedTestPayment($company))->toThrow(PaymentGatewayException::class);
    Http::assertSentCount(3);
    expect(Payment::query()->count())->toBe(1)
        ->and(Payment::query()->sole()->status)->toBe(PaymentStatus::Review)
        ->and(SubscriptionCharge::query()->sole()->active_checkout_key)->toBe((string) $company['workspace']->id);
    $payment = Payment::query()->sole();
    sendHostedCallback(hostedCallback($payment))->assertAccepted();
    app(FulfillHostedPayment::class)->execute($payment);
    expect(WorkspaceSubscription::query()->count())->toBe(1);
});

test('a callback racing the creation response is durably accepted without a state regression', function () {
    fakeHostedProvider(function (Request $request) {
        $payment = Payment::query()->where('public_id', $request['reference_id'])->sole();
        $body = hostedCallback($payment);
        app(AcceptWiPayCallback::class)->execute($body, hash_hmac('sha256', $body, 'hosted-signature-token'));

        return Http::response('', 303, ['Location' => 'https://hosted.wipay.ao/?id=f3c6ff4c-3f05-4ce6-a253-28b871d682ab&nonce='.str_repeat('a', 64)]);
    });
    $company = hostedBillingCompany();
    $payment = startHostedTestPayment($company);
    expect($payment->status)->toBe(PaymentStatus::Paid)
        ->and($payment->provider_checkout_id)->toBe('f3c6ff4c-3f05-4ce6-a253-28b871d682ab')
        ->and($payment->provider_payment_id)->toBe(json_decode(hostedCallback($payment))->id)
        ->and($payment->events()->where('event_type', 'checkout-created')->count())->toBe(1);
    app(FulfillHostedPayment::class)->execute($payment);
    expect(WorkspaceSubscription::query()->count())->toBe(1);
});

test('scheduler recovery requeues unfulfilled payments without calling the provider', function () {
    $payment = Payment::factory()->create(['status' => PaymentStatus::Paid]);
    $this->artisan('payments:recover')->assertSuccessful();
    Queue::assertPushed(FulfillPayment::class, fn (FulfillPayment $job): bool => $job->paymentId === $payment->id);
    Http::assertNothingSent();
    app(FulfillHostedPayment::class)->execute($payment);
    expect($payment->fresh()->fulfilled_at)->not->toBeNull();
});

test('unresolved requests are flagged for review without being expired or charged again', function () {
    $payment = Payment::factory()->create(['status' => PaymentStatus::Creating]);
    $payment->forceFill(['request_started_at' => now()->subMinutes(3)])->save();
    $charge = $payment->payable;
    $charge->forceFill(['active_checkout_key' => (string) $payment->workspace_id])->save();
    $this->artisan('payments:recover')->assertSuccessful();
    expect($payment->fresh()->status)->toBe(PaymentStatus::Review)
        ->and($charge->fresh()->active_checkout_key)->not->toBeNull();
    Http::assertNothingSent();
});

test('a browser success return never counts as payment confirmation', function () {
    fakeHostedProvider();
    $company = hostedBillingCompany();
    $payment = startHostedTestPayment($company);
    $response = $this->actingAs($company['user'])->get(route('billing.show', ['status' => 'accepted', 'paid' => true]));
    $response->assertSuccessful()->assertInertia(fn (Assert $page) => $page
        ->where('activePayment.public_id', $payment->public_id)->where('subscription', null)
        ->missing('activePayment.checkout_url')->missing('activePayment.signature_token')->missing('activePayment.customer_identifier'));
    expect($payment->fresh()->status)->toBe(PaymentStatus::Pending);
});

test('another workspace cannot resume a hosted payment', function () {
    fakeHostedProvider();
    $owner = hostedBillingCompany();
    $payment = startHostedTestPayment($owner);
    $other = hostedBillingCompany();
    $this->actingAs($other['user'])->withSession(['auth.password_confirmed_at' => time()])
        ->post(route('billing.payments.resume', $payment))->assertNotFound();
});

test('payment mutation still requires MFA and a valid customer phone', function () {
    $company = hostedBillingCompany();
    $this->actingAs($company['user'])->withSession(['auth.password_confirmed_at' => time()])
        ->post(route('billing.checkout'), ['plan_public_id' => $company['plan']->public_id, 'customer_phone' => '+244900000000'])
        ->assertSessionHasErrors('customer_phone');
    $company['user']->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();
    $this->post(route('billing.checkout'), ['plan_public_id' => $company['plan']->public_id, 'customer_phone' => '900000000'])
        ->assertRedirect(route('settings.security'));
    Http::assertNothingSent();
});

test('sandbox callbacks cannot grant a real production subscription', function () {
    $payment = Payment::factory()->create(['status' => PaymentStatus::Paid]);
    app()->instance('env', 'production');
    app(FulfillHostedPayment::class)->execute($payment);
    expect($payment->fresh()->status)->toBe(PaymentStatus::Review)->and(WorkspaceSubscription::query()->count())->toBe(0);
    app()->instance('env', 'testing');
});

test('conflicting terminal callbacks never downgrade a paid payment', function () {
    fakeHostedProvider();
    $company = hostedBillingCompany();
    $payment = startHostedTestPayment($company);
    sendHostedCallback(hostedCallback($payment))->assertAccepted();
    app(FulfillHostedPayment::class)->execute($payment);
    sendHostedCallback(hostedCallback($payment, ['status' => 'rejected', 'status_reason' => '3002']))->assertAccepted();
    expect($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and($payment->fresh()->failure_code)->toBe('callback_conflict')
        ->and(PaymentEvent::query()->where('event_type', 'callback-conflict')->count())->toBe(1);
});

test('rate limited creation resumes the same uncharged attempt only after the documented delay', function () {
    fakeHostedProvider(Http::sequence()->push('', 429, ['Retry-After' => '10'])
        ->push('', 303, ['Location' => 'https://hosted.wipay.ao/?id=f3c6ff4c-3f05-4ce6-a253-28b871d682ab&nonce='.str_repeat('a', 64)]));
    $company = hostedBillingCompany();
    expect(fn () => startHostedTestPayment($company))->toThrow(PaymentGatewayException::class);
    $payment = Payment::query()->sole();
    expect($payment->status)->toBe(PaymentStatus::Created)->and($payment->request_started_at)->toBeNull();
    expect(fn () => startHostedTestPayment($company))->toThrow(PaymentGatewayException::class);
    Http::assertSentCount(3);
    $this->travel(11)->seconds();
    $resumed = startHostedTestPayment($company);
    expect($resumed->id)->toBe($payment->id)->and($resumed->status)->toBe(PaymentStatus::Pending)
        ->and(Payment::query()->count())->toBe(1)->and(SubscriptionCharge::query()->count())->toBe(1);
    Http::assertSentCount(4);
});

test('a signed acceptance received before an HTTP failure remains authoritative', function () {
    fakeHostedProvider(function (Request $request) {
        $payment = Payment::query()->where('public_id', $request['reference_id'])->sole();
        $body = hostedCallback($payment);
        app(AcceptWiPayCallback::class)->execute($body, hash_hmac('sha256', $body, 'hosted-signature-token'));

        return Http::response('', 503);
    });
    $payment = startHostedTestPayment(hostedBillingCompany());
    expect($payment->status)->toBe(PaymentStatus::Paid);
    app(FulfillHostedPayment::class)->execute($payment);
    expect(WorkspaceSubscription::query()->count())->toBe(1);
});

test('renewal preserves already paid time and honors the purchased interval after a plan edit', function () {
    fakeHostedProvider();
    $company = hostedBillingCompany();
    $company['plan']->update(['interval' => SubscriptionInterval::Monthly]);
    $oldStart = now()->subDays(10)->startOfSecond();
    $oldEnd = now()->addDays(20)->startOfSecond();
    WorkspaceSubscription::factory()->create([
        'workspace_id' => $company['workspace']->id, 'subscription_plan_id' => $company['plan']->id,
        'status' => WorkspaceSubscriptionStatus::Active, 'current_period_started_at' => $oldStart, 'current_period_ends_at' => $oldEnd,
    ]);
    $payment = startHostedTestPayment($company);
    $company['plan']->update(['interval' => SubscriptionInterval::Annual, 'amount_minor' => 99_000_000]);
    sendHostedCallback(hostedCallback($payment))->assertAccepted();
    app(FulfillHostedPayment::class)->execute($payment);
    expect(WorkspaceSubscription::query()->sole()->current_period_started_at)->toEqual($oldStart)
        ->and(WorkspaceSubscription::query()->sole()->current_period_ends_at)->toEqual($oldEnd->toImmutable()->addMonthNoOverflow())
        ->and(SubscriptionCharge::query()->sole()->amount_minor)->toBe(2_500_000);
});

test('payment amounts and evidence cannot be changed after recording', function () {
    $payment = Payment::factory()->create();
    expect(fn () => $payment->forceFill(['amount_minor' => $payment->amount_minor + 1])->save())->toThrow(DomainException::class);
    $event = PaymentEvent::factory()->create(['payment_id' => $payment->id]);
    expect(fn () => $event->update(['event_type' => 'tampered']))->toThrow(DomainException::class);
    expect(fn () => $event->delete())->toThrow(DomainException::class);
});

test('disabled payment environments cannot be resumed through a previously saved checkout URL', function () {
    fakeHostedProvider();
    $company = hostedBillingCompany();
    $payment = startHostedTestPayment($company);
    config()->set('billing.wipay.client_secret', '');
    $this->actingAs($company['user'])->withSession(['auth.password_confirmed_at' => time()])
        ->from(route('billing.show'))->post(route('billing.payments.resume', $payment))
        ->assertRedirect(route('billing.show'))->assertSessionHas('error');
    $this->get(route('billing.show'))->assertInertia(fn (Assert $page) => $page->where('activePayment.can_resume', false));
    Http::assertSentCount(3);
});

test('callback verification tolerates signature key rotation without trusting another client', function () {
    fakeHostedProvider();
    $payment = startHostedTestPayment(hostedBillingCompany());
    app(WiPayTokenStore::class)->remember($payment->client_fingerprint,
        new GatewayAccessTokenData('new-signature-token', 'signature', CarbonImmutable::now()->addDay()));
    $body = hostedCallback($payment);
    sendHostedCallback($body, hash_hmac('sha256', $body, 'different-merchant-token'))->assertUnauthorized();
    config()->set('billing.wipay.client_secret', 'WPS_rotated_secret');
    sendHostedCallback($body, hash_hmac('sha256', $body, 'new-signature-token'))->assertAccepted();
    expect($payment->fresh()->status)->toBe(PaymentStatus::Paid);
});

test('fulfillment rejects a payable belonging to another workspace', function () {
    $payment = Payment::factory()->create(['workspace_id' => Workspace::factory(), 'status' => PaymentStatus::Paid]);
    expect(fn () => app(FulfillHostedPayment::class)->execute($payment))->toThrow(DomainException::class);
    expect($payment->fresh()->fulfilled_at)->toBeNull()->and(WorkspaceSubscription::query()->count())->toBe(0);
});

test('callback timestamps preserve their instant when the provider uses a different timezone', function () {
    fakeHostedProvider();
    $payment = startHostedTestPayment(hostedBillingCompany());
    $occurredAt = CarbonImmutable::now('UTC')->startOfSecond();
    sendHostedCallback(hostedCallback($payment, ['status_datetime' => $occurredAt->toIso8601String()]))->assertAccepted();
    expect($payment->fresh()->paid_at->getTimestamp())->toBe($occurredAt->getTimestamp())
        ->and($payment->events()->where('event_type', 'callback-accepted')->sole()->occurred_at->getTimestamp())->toBe($occurredAt->getTimestamp());
});

test('each hosted payment period ends exactly where it always did for monthly and annual plans', function (SubscriptionInterval $interval, string $endsAt) {
    fakeHostedProvider();
    $this->travelTo(CarbonImmutable::parse('2027-01-31 10:00:00', 'Africa/Luanda'));
    $company = hostedBillingCompany();
    $company['plan']->update(['interval' => $interval]);
    $payment = startHostedTestPayment($company);
    sendHostedCallback(hostedCallback($payment))->assertAccepted();
    app(FulfillHostedPayment::class)->execute($payment);

    expect(SubscriptionCharge::query()->sole()->period_ends_at->equalTo(CarbonImmutable::parse($endsAt, 'Africa/Luanda')))->toBeTrue()
        ->and(WorkspaceSubscription::query()->sole()->current_period_ends_at->equalTo(CarbonImmutable::parse($endsAt, 'Africa/Luanda')))->toBeTrue();
})->with([
    'monthly from 31 January stops at the end of February' => [SubscriptionInterval::Monthly, '2027-02-28 10:00:00'],
    'annual from 31 January' => [SubscriptionInterval::Annual, '2028-01-31 10:00:00'],
]);

test('a quarterly or semi-annual plan is paid online and activated for the whole period', function (SubscriptionInterval $interval, string $endsAt) {
    fakeHostedProvider();
    $this->travelTo(CarbonImmutable::parse('2027-01-31 10:00:00', 'Africa/Luanda'));
    $company = hostedBillingCompany();
    $company['plan']->update(['interval' => $interval, 'amount_minor' => 7_000_000]);
    $payment = startHostedTestPayment($company);
    $expectedEnd = CarbonImmutable::parse($endsAt, 'Africa/Luanda');

    expect(SubscriptionCharge::query()->sole()->period_ends_at->equalTo($expectedEnd))->toBeTrue();

    sendHostedCallback(hostedCallback($payment))->assertAccepted();
    app(FulfillHostedPayment::class)->execute($payment);
    app(FulfillHostedPayment::class)->execute($payment);

    $subscription = WorkspaceSubscription::query()->sole();

    expect($subscription->status)->toBe(WorkspaceSubscriptionStatus::Active)
        ->and($subscription->subscription_plan_id)->toBe($company['plan']->id)
        ->and($subscription->current_period_ends_at->equalTo($expectedEnd))->toBeTrue()
        ->and(SubscriptionCharge::query()->sole()->status)->toBe(SubscriptionChargeStatus::Paid)
        ->and(SubscriptionCharge::query()->sole()->period_ends_at->equalTo($expectedEnd))->toBeTrue();
})->with([
    'quarterly from 31 January' => [SubscriptionInterval::Quarterly, '2027-04-30 10:00:00'],
    'semi-annual from 31 January' => [SubscriptionInterval::Semiannual, '2027-07-31 10:00:00'],
]);

test('a renewal early in the paid period keeps its quarterly length after the plan is edited', function () {
    fakeHostedProvider();
    $company = hostedBillingCompany();
    $company['plan']->update(['interval' => SubscriptionInterval::Quarterly]);
    $oldStart = now()->subDays(10)->startOfSecond();
    $oldEnd = now()->addDays(20)->startOfSecond();
    WorkspaceSubscription::factory()->create([
        'workspace_id' => $company['workspace']->id, 'subscription_plan_id' => $company['plan']->id,
        'status' => WorkspaceSubscriptionStatus::Active, 'current_period_started_at' => $oldStart, 'current_period_ends_at' => $oldEnd,
    ]);
    $payment = startHostedTestPayment($company);
    $company['plan']->update(['interval' => SubscriptionInterval::Monthly, 'amount_minor' => 1_000_000]);
    sendHostedCallback(hostedCallback($payment))->assertAccepted();
    app(FulfillHostedPayment::class)->execute($payment);

    expect(WorkspaceSubscription::query()->sole()->current_period_ends_at)->toEqual($oldEnd->toImmutable()->addMonthsNoOverflow(3))
        ->and(SubscriptionCharge::query()->sole()->amount_minor)->toBe(2_500_000);
});

test('changing a package price after checkout started does not touch the charge or its payment', function () {
    fakeHostedProvider();
    $actor = User::factory()->supportStaff()->create();
    $company = hostedBillingCompany();
    $package = SubscriptionPackage::factory()->withPlans(['monthly' => 2_500_000])->create(['code' => 'ajuste-wipay']);
    $company['plan'] = $package->plans->first();
    $payment = startHostedTestPayment($company);

    app(SaveSubscriptionPackage::class)->execute($package, [
        'name' => $package->name,
        'summary' => $package->summary,
        'features' => $package->features,
        'trial_days' => $package->trial_days,
        'currency_code' => 'AOA',
        'is_active' => true,
        'is_featured' => false,
        'sort_order' => $package->sort_order,
        'periods' => [['interval' => SubscriptionInterval::Monthly, 'amount_minor' => 4_000_000, 'is_active' => true]],
    ], $actor);

    expect($company['plan']->fresh()->amount_minor)->toBe(4_000_000)
        ->and(SubscriptionCharge::query()->sole()->amount_minor)->toBe(2_500_000)
        ->and($payment->fresh()->amount_minor)->toBe(2_500_000);

    sendHostedCallback(hostedCallback($payment))->assertAccepted();
    app(FulfillHostedPayment::class)->execute($payment);

    expect(SubscriptionCharge::query()->sole()->status)->toBe(SubscriptionChargeStatus::Paid)
        ->and(SubscriptionCharge::query()->sole()->amount_minor)->toBe(2_500_000)
        ->and(WorkspaceSubscription::query()->sole()->status)->toBe(WorkspaceSubscriptionStatus::Active);
});
