<?php

use App\Actions\FulfillHostedPayment;
use App\Billing\PlatformRevenue;
use App\Jobs\FulfillPayment;
use App\Models\PaymentEvent;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\WorkspaceSubscription;
use App\Notifications\SubscriptionActivated;
use App\PaymentEnvironment;
use App\PaymentStatus;
use App\SubscriptionChargeStatus;
use App\SubscriptionInterval;
use App\WorkspaceSubscriptionStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Fortify;
use Spatie\Activitylog\Models\Activity;

require_once __DIR__.'/../HostedBillingFixtures.php';

beforeEach(function (): void {
    configureHostedBilling();
    app()->instance('env', 'production');
    config([
        'billing.wipay.environment' => 'production',
        'billing.wipay.production_enabled' => true,
        'billing.wipay.manual_reconciliation_enabled' => true,
    ]);
    $this->travelTo(CarbonImmutable::parse('2026-12-31 12:43:28', 'Africa/Luanda'));
    fakeHostedProvider(fn () => Http::response('', 303, [
        'Location' => 'https://hosted.wipay.ao/?id='.Str::uuid().'&nonce='.str_repeat('a', 64),
    ]));
    $this->reviewer = User::factory()->supportStaff()->create([
        'can_manage_wipay' => true, 'two_factor_secret' => Fortify::currentEncrypter()->encrypt('fixture-only'),
        'two_factor_confirmed_at' => now(),
    ]);
    $this->owner = User::factory()->withWorkspace('Oficina de teste')->create();
    $this->workspace = $this->owner->currentWorkspace()->firstOrFail();
    $this->plan = SubscriptionPlan::factory()->create(['interval' => SubscriptionInterval::Monthly, 'amount_minor' => 1_750_000]);
    $this->subscription = WorkspaceSubscription::factory()->create([
        'workspace_id' => $this->workspace->id, 'subscription_plan_id' => $this->plan->id,
        'status' => WorkspaceSubscriptionStatus::Active, 'current_period_started_at' => now()->subDays(3),
        'current_period_ends_at' => CarbonImmutable::parse('2027-03-28 12:00:00', 'Africa/Luanda'),
    ]);
    $this->payment = startHostedTestPayment(['workspace' => $this->workspace, 'plan' => $this->plan, 'user' => $this->owner]);
    $this->evidence = [
        'reference' => $this->payment->public_id, 'transaction_id' => (string) Str::uuid(), 'order' => '8134097',
        'amount' => '17500,00', 'processed_at' => '2026-12-31T12:43', 'confirmed' => true,
    ];
    $this->listUrl = route('support.wipay.reconciliations.index');
    $this->reconcileUrl = route('support.wipay.reconciliations.store', $this->payment);
    $token = str_repeat('f', 40);
    $this->actingAs($this->reviewer)->withHeader('X-CSRF-TOKEN', $token)
        ->withSession(['auth.password_confirmed_at' => now()->timestamp, '_token' => $token]);
});

afterEach(function (): void {
    app()->instance('env', 'testing');
});

test('staff reconcile once and signed confirmation, retries and recovery preserve the original credit', function (bool $legacy, bool $late): void {
    $payment = $this->payment;
    $checkoutId = $payment->provider_checkout_id;
    if ($legacy) {
        $payment->forceFill(['provider_payment_id' => $checkoutId, 'provider_checkout_id' => null])->save();
    }
    if ($late) {
        $this->travel(2)->days();
        $this->artisan('payments:recover')->assertSuccessful();
        expect($payment->refresh()->failure_code)->toBe('callback_missing');
        $this->withSession(['auth.password_confirmed_at' => now()->timestamp]);
    }

    $this->postJson($this->reconcileUrl, $this->evidence)->assertOk()
        ->assertExactJson(['reconciled' => true, 'reference' => $payment->public_id]);
    $payment->refresh();
    $applied = $payment->fulfilled_at;
    $finalized = $payment->finalized_at;
    expect($payment->status)->toBe(PaymentStatus::Paid)
        ->and($payment->provider_payment_id)->toBeNull()->and($payment->provider_checkout_id)->toBe($checkoutId)
        ->and($payment->paid_at->format('Y-m-d H:i:s'))->toBe('2026-12-31 12:43:00')
        ->and($applied)->not->toBeNull()->and($payment->payable->active_checkout_key)->toBeNull()
        ->and($payment->payable->status)->toBe(SubscriptionChargeStatus::Paid)
        ->and($payment->payable->paid_at)->toEqual($payment->paid_at)
        ->and($payment->reconciliation->safe_context['reviewer_id'])->toBe($this->reviewer->id)
        ->and($payment->reconciliation->ekwanza_order)->toBe($this->evidence['order'])
        ->and($payment->reconciliation->reconciled_transaction_id)->toBe($this->evidence['transaction_id'])
        ->and($payment->reconciliation->toArray())->not->toHaveKeys(['ekwanza_order', 'reconciled_transaction_id'])
        ->and(Activity::forEvent('wipay-reconciled')->sole()->causer_id)->toBe($this->reviewer->id);
    $this->postJson($this->reconcileUrl, $this->evidence)->assertUnprocessable();
    $this->travel(4)->days();
    $body = hostedCallback($payment, ['id' => $this->evidence['transaction_id']]);
    sendHostedCallback($body, 'invalid')->assertUnauthorized();
    expect($payment->refresh()->provider_payment_id)->toBeNull();
    sendHostedCallback($body)->assertAccepted();
    sendHostedCallback($body)->assertAccepted();
    app(FulfillHostedPayment::class)->execute($payment);
    $this->artisan('payments:recover')->assertSuccessful();
    expect($payment->refresh()->provider_payment_id)->toBe($this->evidence['transaction_id'])
        ->and($payment->paid_at->format('Y-m-d H:i:s'))->toBe('2026-12-31 12:43:00')
        ->and($payment->finalized_at)->toEqual($finalized)->and($payment->fulfilled_at)->toEqual($applied)
        ->and($this->subscription->refresh()->current_period_ends_at->format('Y-m-d H:i:s'))->toBe('2027-04-28 12:00:00')
        ->and($payment->events()->where('event_type', 'subscription-activated')->count())->toBe(1)
        ->and($payment->events()->where('event_type', PaymentEvent::RECONCILED)->count())->toBe(1)
        ->and($payment->events()->where('event_type', 'callback-accepted')->count())->toBe(1)
        ->and((new PlatformRevenue('2026-12-31', '2026-12-31'))->summary()['total'])->toBe(['sales_count' => 1, 'revenue_minor' => 1_750_000]);
    Notification::assertSentToTimes($this->owner, SubscriptionActivated::class, 1);
    Queue::assertNotPushed(FulfillPayment::class);
    Http::assertSentCount(3);
})->with([[false, false], [true, false], [true, true], [false, true]]);

test('only authorised staff can see pending production details and the manual audit trail', function (): void {
    $this->get($this->listUrl)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Support/WiPayReconciliations')->where('canReconcile', true)
        ->where('counts.pending', 1)->where('counts.history', 0)->where('counts.conflicts', 0)
        ->where('payments.data.0.reference', $this->payment->public_id)
        ->where('payments.data.0.phoneEnding', '0000')->where('payments.data.0.amountMinor', 1_750_000)
        ->missing('payments.data.0.customer_identifier')->missing('payments.data.0.signature_token')
        ->missing('payments.data.0.client_fingerprint')->missing('payments.data.0.checkout_url')
        ->missing('payments.data.0.provider_checkout_id'))
        ->assertDontSee('900000000')->assertDontSee('hosted-signature-token')
        ->assertDontSee($this->payment->provider_checkout_id)->assertDontSee('hosted.wipay.ao');
    $this->get($this->listUrl.'?search=Oficina')->assertInertia(fn (Assert $page) => $page->where('payments.total', 1));
    $this->get($this->listUrl.'?search=unrelated')->assertInertia(fn (Assert $page) => $page->where('payments.total', 0));
    $this->postJson($this->reconcileUrl, $this->evidence)->assertOk();
    $this->get($this->listUrl.'?view=history')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('counts.pending', 0)->where('counts.history', 1)
        ->where('payments.data.0.reconciliation.reviewer', $this->reviewer->name)
        ->where('payments.data.0.reconciliation.confirmed', false)
        ->where('payments.data.0.reconciliation.transactionId', $this->evidence['transaction_id'])
        ->where('payments.data.0.reconciliation.order', $this->evidence['order'])
        ->where('payments.data.0.phoneEnding', null));
    sendHostedCallback(hostedCallback($this->payment, ['id' => $this->evidence['transaction_id']]))->assertAccepted();
    $this->get($this->listUrl.'?view=history')->assertInertia(fn (Assert $page) => $page
        ->where('payments.data.0.reconciliation.confirmed', true)->where('counts.conflicts', 0));
    $this->actingAs($this->owner)->get(route('billing.show'))->assertOk()
        ->assertDontSee($this->evidence['order'])->assertDontSee($this->reviewer->email);
});

test('denies access to ordinary staff, company managers and impersonated sessions', function (): void {
    foreach ([$this->owner, User::factory()->supportStaff()->create()] as $other) {
        $this->actingAs($other)->get($this->listUrl)->assertNotFound();
        $this->postJson($this->reconcileUrl, $this->evidence)->assertNotFound();
    }
    $this->actingAs($this->reviewer)->withSession([(string) config('impersonation.session.impersonator') => $other->id]);
    $this->get($this->listUrl)->assertNotFound();
    $this->postJson($this->reconcileUrl, $this->evidence)->assertNotFound();
    expect($this->payment->refresh()->status)->toBe(PaymentStatus::Pending);
});

test('requires MFA and recent password confirmation on both routes', function (): void {
    $this->withSession(['auth.password_confirmed_at' => now()->subSeconds(301)->timestamp])->get($this->listUrl)
        ->assertRedirect(route('password.confirm'));
    $this->postJson($this->reconcileUrl, $this->evidence)->assertStatus(423);
    $this->reviewer->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();
    $this->withSession(['auth.password_confirmed_at' => now()->timestamp])->get($this->listUrl)->assertRedirect(route('settings.security'));
    $this->postJson($this->reconcileUrl, $this->evidence)->assertRedirect(route('settings.security'));
    expect($this->payment->refresh()->fulfilled_at)->toBeNull();
});

test('denies unsafe writes, disabled manual mode and a stale administrator permission', function (): void {
    $this->postJson(str_replace('https:', 'http:', $this->reconcileUrl), $this->evidence)->assertForbidden();
    $this->post($this->reconcileUrl, $this->evidence)->assertForbidden();
    $this->postJson($this->reconcileUrl.'?confirmed=1', $this->evidence)->assertForbidden();
    app()->instance('env', 'testing');
    $this->postJson($this->reconcileUrl, $this->evidence)->assertForbidden();
    app()->instance('env', 'production');
    config(['billing.wipay.manual_reconciliation_enabled' => false]);
    $this->postJson($this->reconcileUrl, $this->evidence)->assertForbidden();
    $this->get($this->listUrl)->assertInertia(fn (Assert $page) => $page->where('canReconcile', false));
    config(['billing.wipay.manual_reconciliation_enabled' => true]);
    User::whereKey($this->reviewer->id)->update(['can_manage_wipay' => false]);
    $this->postJson($this->reconcileUrl, $this->evidence)->assertForbidden();
    expect($this->payment->refresh()->paid_at)->toBeNull();
});

test('rejects missing or inconsistent evidence without a payment or grant', function (string $field, mixed $value): void {
    $this->postJson($this->reconcileUrl, [...$this->evidence, $field => $value])->assertUnprocessable()
        ->assertJsonValidationErrors($field);
    expect($this->payment->refresh()->status)->toBe(PaymentStatus::Pending)
        ->and($this->payment->reconciliation)->toBeNull()
        ->and($this->payment->payable->active_checkout_key)->toBe((string) $this->workspace->id);
    Notification::assertNothingSent();
})->with([
    'negative amount' => ['amount', '-17500'], 'only the fee' => ['amount', '175'], 'net amount' => ['amount', '17325'],
    'rounded amount' => ['amount', '17500.001'], 'float' => ['amount', 17500.0], 'another company' => ['reference', '01jnnvt07nvsv0gnjyy7edww6n'],
    'not an order' => ['order', 'N/A'], 'padded order' => ['order', '0008134097'], 'missing transaction' => ['transaction_id', ''],
    'fake uuid' => ['transaction_id', '00000000-0000-0000-0000-000000000000'], 'future' => ['processed_at', '2027-01-01T11:00'],
    'before checkout' => ['processed_at', '2026-12-31T12:42'], 'invalid time' => ['processed_at', '2026-12-31T24:07'],
    'unconfirmed' => ['confirmed', false],
]);

test('refuses the checkout identifier and an unproven legacy identity', function (): void {
    $this->postJson($this->reconcileUrl, [...$this->evidence, 'transaction_id' => $this->payment->provider_checkout_id])
        ->assertJsonValidationErrors('transaction_id');
    $this->payment->forceFill(['provider_payment_id' => (string) Str::uuid(), 'provider_checkout_id' => null])->save();
    $this->postJson($this->reconcileUrl, $this->evidence)->assertJsonValidationErrors('payment');
    expect($this->payment->refresh()->status)->toBe(PaymentStatus::Pending);
});

test('conflicting late notifications stay visible without reversing or reapplying a manual grant', function (array $change, int $response): void {
    $this->postJson($this->reconcileUrl, $this->evidence)->assertOk();
    $payment = $this->payment->refresh();
    $original = $this->subscription->refresh()->current_period_ends_at;
    $body = hostedCallback($payment, ['id' => $this->evidence['transaction_id'], ...$change]);
    sendHostedCallback($body)->assertStatus($response);
    sendHostedCallback($body)->assertStatus($response);
    app(FulfillHostedPayment::class)->execute($payment);
    expect($payment->refresh()->status)->toBe(PaymentStatus::Paid)
        ->and($payment->provider_payment_id)->toBeNull()->and($payment->failure_code)->toBe('callback_conflict')
        ->and($payment->events()->whereIn('event_type', ['callback-conflict', 'callback-mismatch'])->count())->toBe(1)
        ->and($this->subscription->refresh()->current_period_ends_at)->toEqual($original);
    $this->get($this->listUrl.'?view=conflicts')->assertInertia(fn (Assert $page) => $page
        ->where('counts.pending', 0)->where('counts.conflicts', 1)->where('payments.data.0.reconciliation.conflict', true));
    sendHostedCallback(hostedCallback($payment, ['id' => $this->evidence['transaction_id']]))->assertAccepted();
    expect($payment->refresh()->failure_code)->toBe('callback_conflict')
        ->and($payment->events()->where('event_type', 'subscription-activated')->count())->toBe(1);
    Notification::assertSentToTimes($this->owner, SubscriptionActivated::class, 1);
    Queue::assertNotPushed(FulfillPayment::class);
})->with([
    'rejection' => [['status' => 'rejected', 'status_reason' => '4000'], 202],
    'wrong amount' => [['amount' => '17325.00'], 422],
    'different transaction' => [['id' => 'db39beed-d680-4e31-ba36-27299b0d13f9'], 422],
]);

test('a provider decision arriving while a staff form is open wins even before the queue runs', function (string $status, string $reason): void {
    $body = hostedCallback($this->payment, ['id' => $this->evidence['transaction_id'], 'status' => $status, 'status_reason' => $reason]);
    sendHostedCallback($body)->assertAccepted();
    $this->postJson($this->reconcileUrl, $this->evidence)->assertJsonValidationErrors('payment');
    app(FulfillHostedPayment::class)->execute($this->payment);
    $this->postJson($this->reconcileUrl, $this->evidence)->assertJsonValidationErrors('payment');
    expect($this->payment->refresh()->reconciliation)->toBeNull()
        ->and($this->subscription->refresh()->current_period_ends_at->format('Y-m-d'))->toBe($status === 'accepted' ? '2027-04-28' : '2027-03-28');
})->with([['accepted', '2000'], ['rejected', '4000']]);

test('a processed order and a WiPay transaction cannot fund a second company', function (): void {
    $another = User::factory()->withWorkspace('Segunda empresa de teste')->create();
    $second = startHostedTestPayment(['workspace' => $another->currentWorkspace, 'plan' => $this->plan, 'user' => $another]);
    $nextUrl = route('support.wipay.reconciliations.store', $second);
    $this->postJson($this->reconcileUrl, $this->evidence)->assertOk();
    $secondEvidence = [...$this->evidence, 'reference' => $second->public_id];
    $this->postJson($nextUrl, [...$secondEvidence, 'transaction_id' => (string) Str::uuid()])->assertJsonValidationErrors('order');
    $this->postJson($nextUrl, [...$secondEvidence, 'order' => '8134098', 'transaction_id' => strtoupper($this->evidence['transaction_id'])])->assertJsonValidationErrors('transaction_id');
    $differentReference = hostedCallback($second, ['id' => $this->evidence['transaction_id']]);
    sendHostedCallback($differentReference, 'invalid')->assertUnauthorized();
    expect($this->payment->refresh()->failure_code)->toBeNull();
    sendHostedCallback($differentReference)->assertUnprocessable();
    sendHostedCallback($differentReference)->assertUnprocessable();
    $this->get($this->listUrl.'?view=conflicts')->assertInertia(fn (Assert $page) => $page
        ->where('counts.conflicts', 1)->where('payments.data.0.reference', $this->payment->public_id)
        ->where('payments.data.0.reconciliation.conflict', true))->assertDontSee($second->public_id);
    expect($this->payment->refresh()->status)->toBe(PaymentStatus::Paid)
        ->and($this->payment->events()->where('event_type', 'callback-mismatch')->count())->toBe(1)
        ->and($this->payment->events()->where('event_type', 'subscription-activated')->count())->toBe(1);
    $this->postJson($nextUrl, [...$secondEvidence, 'order' => '8134098', 'transaction_id' => (string) Str::uuid()])->assertJsonValidationErrors('payment');
    expect($second->refresh()->status)->toBe(PaymentStatus::Review)
        ->and($second->fulfilled_at)->toBeNull()->and(WorkspaceSubscription::count())->toBe(1)
        ->and(PaymentEvent::where('event_type', PaymentEvent::RECONCILED)->count())->toBe(1);
});

test('a transaction already bound by a signed callback cannot be claimed manually', function (): void {
    $another = User::factory()->withWorkspace('Outra empresa de teste')->create();
    $second = startHostedTestPayment(['workspace' => $another->currentWorkspace, 'plan' => $this->plan, 'user' => $another]);
    sendHostedCallback(hostedCallback($second, ['id' => $this->evidence['transaction_id']]))->assertAccepted();
    $this->postJson($this->reconcileUrl, $this->evidence)->assertJsonValidationErrors('transaction_id');
    expect($this->payment->refresh()->status)->toBe(PaymentStatus::Pending);
});

test('manual reconciliation is scoped to the production merchant and an unresolved original checkout', function (array $override): void {
    DB::table('payments')->where('id', $this->payment->id)->update($override);
    $this->get($this->listUrl)->assertInertia(fn (Assert $page) => $page->where('counts.pending', 0));
    $this->postJson($this->reconcileUrl, $this->evidence)->assertUnprocessable();
    expect(Activity::forEvent('wipay-reconciled')->count())->toBe(0);
    Notification::assertNothingSent();
})->with([
    'sandbox' => [['environment' => PaymentEnvironment::Sandbox->value]],
    'old merchant' => [['client_fingerprint' => str_repeat('f', 64)]],
    'wrong currency' => [['currency_code' => 'USD']],
    'provider' => [['provider' => 'pay4all']],
    'unsigned creation' => [['status' => 'creating']],
    'failed creation' => [['status' => 'review', 'failure_code' => 'creation_response_missing']],
    'conflict' => [['status' => 'review', 'failure_code' => 'callback_mismatch']],
    'wrong amount' => [['amount_minor' => 1_732_500]],
    'no redirect' => [['checkout_url' => null]],
    'missing checkout identifier' => [['provider_checkout_id' => null, 'provider_payment_id' => null]],
    'already paid' => [['status' => 'paid']],
    'rejected' => [['status' => 'rejected']],
]);

test('document pack uses the verified month once, including a callback over the year boundary', function (): void {
    $charge = $this->payment->payable;
    $charge->forceFill(['extra_documents' => 50, 'workspace_subscription_id' => $this->subscription->id])->save();
    $endsAt = $this->subscription->current_period_ends_at;
    $this->postJson($this->reconcileUrl, $this->evidence)->assertOk();
    $this->travel(2)->days();
    config(['billing.wipay.manual_reconciliation_enabled' => false]);
    sendHostedCallback(hostedCallback($this->payment, ['id' => $this->evidence['transaction_id']]))->assertAccepted();
    app(FulfillHostedPayment::class)->execute($this->payment);
    expect($charge->refresh()->period_ends_at->format('Y-m-d H:i:s'))->toBe('2027-01-01 00:00:00')
        ->and($charge->period_starts_at->format('Y-m-d H:i:s'))->toBe('2026-12-31 12:43:00')
        ->and($this->payment->events()->where('event_type', 'documents-credited')->count())->toBe(1)
        ->and($this->subscription->refresh()->current_period_ends_at)->toEqual($endsAt)
        ->and((new PlatformRevenue('2026-12-31', '2026-12-31'))->summary()['sources']['document_packs']['sales_count'])->toBe(1);
    Notification::assertNothingSent();
});

test('the evidence and paid flag roll back if fulfilment cannot apply the purchased interval', function (): void {
    $this->payment->payable->forceFill(['period_ends_at' => now()->addDays(3)])->save();
    $this->postJson($this->reconcileUrl, $this->evidence)->assertJsonValidationErrors('payment');
    expect($this->payment->refresh()->status)->toBe(PaymentStatus::Pending)
        ->and($this->payment->fulfilled_at)->toBeNull()->and($this->payment->reconciliation)->toBeNull()
        ->and(Activity::forEvent('wipay-reconciled')->count())->toBe(0)
        ->and($this->subscription->refresh()->current_period_ends_at->format('Y-m-d'))->toBe('2027-03-28');
    Notification::assertNothingSent();
});
