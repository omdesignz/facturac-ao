<?php

use App\Actions\CompletePosSale;
use App\Actions\FulfillHostedPayment;
use App\Actions\StartWiPaySubscriptionCheckout;
use App\AgtEnvironment;
use App\Billing\SubscriptionAccess;
use App\Exceptions\FiscalFinalizationBlocked;
use App\Jobs\FulfillPayment;
use App\Models\DocumentPack;
use App\Models\FiscalDocument;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PosSale;
use App\Models\SubscriptionCharge;
use App\Models\SubscriptionPlan;
use App\Models\WorkspaceSubscription;
use App\Notifications\MonthlyDocumentLimitReached;
use App\Notifications\SubscriptionActivated;
use App\PaymentMethod;
use App\SubscriptionChargeStatus;
use App\WorkspaceRole;
use App\WorkspaceSubscriptionStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../HostedBillingFixtures.php';
require_once __DIR__.'/../PosFixtures.php';

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-25 12:00', 'Africa/Luanda'));
    configureHostedBilling();
    config(['agt.environments.production.enabled' => true]);
});

/** @return array<string, mixed> */
function packCompany(?int $limit = 1): array
{
    $company = posCompany();
    $user = $company['owner'];
    $workspace = $user->currentWorkspace;
    $plan = SubscriptionPlan::factory()->create(['limits' => [
        'entitlement_version' => 1, 'feature_invoicing' => true, 'feature_pos' => true, 'monthly_document_limit' => 500,
    ]]);
    $subscription = WorkspaceSubscription::factory()->create([
        'workspace_id' => $workspace->id, 'subscription_plan_id' => $plan->id, 'cancel_at_period_end' => true,
        'current_period_ends_at' => now()->addYear(),
    ]);
    SubscriptionCharge::factory()->paid()->create([
        'workspace_id' => $workspace->id, 'workspace_subscription_id' => $subscription->id,
        'subscription_plan_id' => $plan->id, 'monthly_document_limit' => $limit, 'period_ends_at' => now()->addYear(),
    ]);
    $issue = function (int $quantity) use ($company, $user): void {
        $offset = FiscalDocument::query()->where('workspace_id', $user->current_workspace_id)->count();
        FiscalDocument::factory()->count($quantity)->issued()
            ->sequence(fn (Sequence $sequence): array => ['document_no' => 'FT PACK/'.($offset + $sequence->index + 1)])
            ->create([
                'environment' => 'production', 'legal_entity_id' => $company['legalEntity']->id,
                'establishment_id' => $company['establishment']->id, 'created_by_user_id' => $user->id, 'updated_by_user_id' => $user->id,
            ]);
    };
    $issue(1);
    $pack = DocumentPack::sole();
    $request = [
        'workspace_public_id' => $workspace->public_id, 'customer_phone' => '900000000',
        'pack_public_id' => $pack->public_id, 'pack_revision' => $pack->revision,
    ];
    $usage = fn (): array => app(SubscriptionAccess::class)->status($workspace->id)['document_usage'];
    $buy = fn (): Payment => app(StartWiPaySubscriptionCheckout::class)->buyDocuments(
        $workspace, $user, $request['customer_phone'], $pack->public_id, $pack->revision,
    );

    return [...$company, ...compact('user', 'workspace', 'plan', 'subscription', 'issue', 'request', 'usage', 'buy')];
}

test('only the selected sandbox workspace can exercise a capped plan without issuing fiscal documents', function (): void {
    fakeHostedProvider();
    $company = packCompany(100);
    $other = packCompany(100);
    $workspaceId = $company['workspace']->id;
    $key = 'wipay:staging:used-extras:'.$workspaceId.':2026-11';
    Cache::put($key, 0, now()->addMonth());
    $before = $company['subscription']->refresh()->getAttributes();
    expect($company['usage']()['remaining'])->toBe(99);
    app()->instance('env', 'staging');
    expect($company['usage']()['remaining'])->toBe(99);
    config(['agt.environments.production.enabled' => false]);
    expect($company['usage']())->toMatchArray(['used' => 100, 'remaining' => 0, 'sandbox_usage' => true])
        ->and($other['usage']()['remaining'])->toBe(99);
    $this->actingAs($company['user'])->withSession([...posPasswordConfirmed(), '_token' => 'test-token'])
        ->post(route('billing.documents'), [...$company['request'], '_token' => 'test-token', 'customer_phone' => '923456789'])
        ->assertSessionHasErrors('customer_phone');
    Http::assertNothingSent();
    $this->post(route('billing.documents'), [...$company['request'], '_token' => 'test-token'])
        ->assertRedirectContains('https://hosted.wipay.ao/');
    $payment = Payment::sole();
    $returnUrl = route('billing.show', ['pagamento' => $payment->public_id]);
    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.wipay.ao/v1/hosts/payments'
        && $request['success_url'] === $returnUrl && $request['failure_url'] === $returnUrl
        && $request['amount'] === '1500.00' && $request['customer'] === '900000000');
    $this->get($returnUrl)->assertInertia(fn (Assert $page) => $page->where('charges.0.returned', false)
        ->where('subscriptionAccess.document_usage.remaining', 0));
    $body = hostedCallback($payment, ['processor' => 'emis-gpo']);
    foreach ([1, 2] as $delivery) {
        sendHostedCallback($body)->assertAccepted();
        app(FulfillHostedPayment::class)->execute($payment);
    }
    $this->get($returnUrl)->assertInertia(fn (Assert $page) => $page->where('charges.0.returned', true)
        ->where('charges.0.payment.sandbox_result.method', 'Multicaixa Express')
        ->where('charges.0.extra_documents', 50)->where('subscriptionAccess.document_usage.remaining', 50));
    Queue::assertPushedOn('wipay-sandbox', FulfillPayment::class, fn (FulfillPayment $job): bool => $job->paymentId === $payment->id);
    expect($company['subscription']->refresh()->getAttributes())->toBe($before)
        ->and(PaymentEvent::where('event_type', 'documents-credited')->count())->toBe(1)
        ->and(FiscalDocument::where('workspace_id', $workspaceId)->count())->toBe(1)
        ->and($company['buy'])->toThrow(DomainException::class);
    Cache::put($key, 50, now()->addMonth());
    expect($company['usage']()['remaining'])->toBe(0);
    app()->instance('env', 'production');
    expect($company['usage']()['remaining'])->toBe(149);
    app()->instance('env', 'staging');
    $this->travelTo(CarbonImmutable::parse('2026-12-01 00:01', 'Africa/Luanda'));
    expect($company['usage']()['remaining'])->toBe(100);
});

test('one hosted payment credits exactly 50 production documents without renewing or switching plans', function (): void {
    fakeHostedProvider();
    $company = packCompany();
    $before = $company['subscription']->refresh()->getAttributes();
    $admin = posMember($company, WorkspaceRole::Administrator);
    $this->actingAs($admin)->withSession(posPasswordConfirmed())
        ->get(route('billing.show'))->assertInertia(fn (Assert $page) => $page
        ->where('documentPacks.0.quantity', 50)->where('documentPacks.0.amount_minor', 150000)
        ->missing('documentPacks.0.sales_count')->missing('documentPacks.0.companies_count')->missing('documentPacks.0.revenue_minor')
        ->where('subscriptionAccess.document_usage.remaining', 0));
    foreach ([1, 2] as $attempt) {
        $this->withHeader('X-Inertia', 'true')->post(route('billing.documents'), $company['request'])
            ->assertStatus(409)->assertHeader('X-Inertia-Location', 'https://hosted.wipay.ao/?id=f3c6ff4c-3f05-4ce6-a253-28b871d682ab&nonce='.str_repeat('a', 64));
    }
    $this->withoutHeader('X-Inertia');
    Http::assertSentCount(3);
    $payment = Payment::sole();
    expect($payment->amount_minor)->toBe(150000)->and($payment->currency_code)->toBe('AOA')
        ->and($payment->payable->extra_documents)->toBe(50)->and($payment->payable->created_by_user_id)->toBe($admin->id);
    $this->get(route('billing.show', ['paid' => true]))->assertInertia(fn (Assert $page) => $page
        ->where('activePayment.extra_documents', 50)->where('subscriptionAccess.document_usage.remaining', 0));
    expect(fn () => startHostedTestPayment($company))->toThrow(DomainException::class);
    $connection = $company['connection']->replicate();
    $connection->environment = AgtEnvironment::Production;
    $connection->save();
    posSeries($company['legalEntity'], $company['establishment'], $connection, ['series_code' => 'FR01']);
    $session = posOpenSession($company);
    $item = posItem($company);
    $sell = fn (): PosSale => app(CompletePosSale::class)->execute(
        $session, $company['owner'], posSalePayload([[$item]], 11_400, ['payment_method' => PaymentMethod::Cash]),
    );
    expect($sell)->toThrow(FiscalFinalizationBlocked::class);
    $callback = hostedCallback($payment);
    sendHostedCallback($callback)->assertAccepted();
    expect($company['usage']()['remaining'])->toBe(0);
    foreach ([1, 2] as $attempt) {
        app(FulfillHostedPayment::class)->execute($payment);
        sendHostedCallback($callback)->assertAccepted();
    }
    expect($company['subscription']->refresh()->getAttributes())->toBe($before)
        ->and($company['usage']())->toMatchArray(['limit' => 51, 'extra_documents' => 50, 'remaining' => 50, 'near_limit' => false])
        ->and(PaymentEvent::where('event_type', 'documents-credited')->count())->toBe(1)
        ->and($payment->fresh()->payable->active_checkout_key)->toBeNull();
    Notification::assertNotSentTo($admin, SubscriptionActivated::class);
    $this->get(route('billing.show'))->assertInertia(fn (Assert $page) => $page
        ->where('activePayment', null)->where('charges.0.plan_name', '50 documentos extra')
        ->where('charges.0.status', 'paid')->where('subscriptionAccess.document_usage.remaining', 50));
    $sell();
    expect($company['usage']()['remaining'])->toBe(49);
    $company['issue'](43);
    $sell();
    Notification::assertSentTo($admin, MonthlyDocumentLimitReached::class,
        fn (MonthlyDocumentLimitReached $notice): bool => $notice->threshold === 90 && $notice->limit === 51);
    $company['issue'](4);
    $sell();
    expect($sell)->toThrow(FiscalFinalizationBlocked::class);
    Notification::assertSentTo($admin, MonthlyDocumentLimitReached::class,
        fn (MonthlyDocumentLimitReached $notice): bool => $notice->threshold === 100 && $notice->limit === 51);
    $this->travelTo(CarbonImmutable::parse('2026-12-01 00:00', 'Africa/Luanda'));
    expect($company['usage']())->toMatchArray(['limit' => 1, 'extra_documents' => 0, 'remaining' => 1]);
});

test('packs use the month of payment confirmation in Luanda, independently of checkout and worker time', function (): void {
    fakeHostedProvider();
    $company = packCompany();
    $payment = $company['buy']();
    $this->travelTo(CarbonImmutable::parse('2026-12-01 00:02', 'Africa/Luanda'));
    sendHostedCallback(hostedCallback($payment, ['status_datetime' => '2026-11-30T23:01:00Z']))->assertAccepted();
    DocumentPack::sole()->update(['quantity' => 10]);
    app(FulfillHostedPayment::class)->execute($payment);
    expect($company['usage']()['remaining'])->toBe(51)
        ->and($payment->fresh()->payable->period_ends_at->toIso8601String())->toBe('2027-01-01T00:00:00+01:00');
    $this->travelTo(CarbonImmutable::parse('2027-01-01 00:00', 'Africa/Luanda'));
    expect($company['usage']()['extra_documents'])->toBe(0);
});

test('a late worker does not carry unused documents into the next month', function (): void {
    fakeHostedProvider();
    $company = packCompany();
    $payment = $company['buy']();
    sendHostedCallback(hostedCallback($payment))->assertAccepted();
    $this->travelTo(CarbonImmutable::parse('2026-12-01 00:00', 'Africa/Luanda'));
    app(FulfillHostedPayment::class)->execute($payment);
    expect($company['usage']()['remaining'])->toBe(1);
});

test('the company can buy again only after exhausting its pack, even after a downgrade', function (): void {
    fakeHostedProvider(fn (Request $request) => Http::response('', 303, [
        'Location' => 'https://hosted.wipay.ao/?id='.str()->uuid().'&nonce='.str_repeat('b', 64),
    ]));
    $company = packCompany();
    $company['issue'](3);
    foreach ([50, 100] as $total) {
        $payment = $company['buy']();
        sendHostedCallback(hostedCallback($payment))->assertAccepted();
        app(FulfillHostedPayment::class)->execute($payment);
        expect($company['usage']())->toMatchArray(['remaining' => 50, 'extra_documents' => $total]);
        expect($company['buy'])->toThrow(DomainException::class);
        $company['issue'](50);
    }
    expect($company['usage']()['remaining'])->toBe(0)->and(Payment::count())->toBe(2);
});

test('unlimited, unexhausted, expired and trial companies cannot start a pack payment', function (string $state): void {
    $company = packCompany(match ($state) {
        'unlimited' => null, 'unused' => 2, default => 1,
    });
    if ($state === 'expired') {
        $company['subscription']->update(['current_period_ends_at' => now()]);
    } elseif ($state === 'trial') {
        $company['subscription']->update(['status' => WorkspaceSubscriptionStatus::Pending]);
    }
    $this->actingAs($company['user'])->withSession(posPasswordConfirmed())
        ->post(route('billing.documents'), $company['request'])->assertSessionHas('error');
    expect(Payment::count())->toBe(0);
    Http::assertNothingSent();
})->with(['unlimited', 'unused', 'expired', 'trial']);

test('the document pack checkout is scoped to the current manager and rejects client prices and coupons', function (): void {
    $company = packCompany();
    $this->actingAs($company['user'])->withSession(posPasswordConfirmed())
        ->post(route('billing.documents'), [
            'workspace_public_id' => posCompany()['owner']->currentWorkspace->public_id,
            'customer_phone' => '000', 'amount_minor' => 1, 'quantity' => 999, 'coupon_code' => 'FREE', 'plan_public_id' => $company['plan']->public_id,
        ])->assertSessionHasErrors(['workspace_public_id', 'customer_phone', 'amount_minor', 'quantity', 'coupon_code', 'plan_public_id']);
    $this->actingAs(posMember($company, WorkspaceRole::Billing))->withSession(posPasswordConfirmed())
        ->post(route('billing.documents'), $company['request'])->assertForbidden();
    expect(Payment::count())->toBe(0);
    Http::assertNothingSent();
});

test('an unsigned, mismatched or rejected payment cannot credit a pack', function (): void {
    fakeHostedProvider();
    $company = packCompany();
    $payment = $company['buy']();
    sendHostedCallback(hostedCallback($payment), '')->assertUnauthorized();
    sendHostedCallback(hostedCallback($payment, ['amount' => '0.01']))->assertUnprocessable();
    app(FulfillHostedPayment::class)->execute($payment);
    expect($company['usage']()['remaining'])->toBe(0);
    sendHostedCallback(hostedCallback($payment, ['status' => 'rejected', 'status_reason' => '3002']))->assertAccepted();
    app(FulfillHostedPayment::class)->execute($payment);
    expect($payment->fresh()->payable->status)->toBe(SubscriptionChargeStatus::Failed)
        ->and($payment->fresh()->payable->active_checkout_key)->toBeNull()
        ->and($company['usage']()['remaining'])->toBe(0);
});

test('a pending renewal cannot be repurposed as an extra document payment', function (): void {
    fakeHostedProvider();
    $company = packCompany();
    $renewal = startHostedTestPayment($company);
    expect($company['buy'])->toThrow(DomainException::class)
        ->and(Payment::sole()->id)->toBe($renewal->id);
    Http::assertSentCount(3);
});

test('a company selects a staff offer and its pending and paid terms survive edits and deactivation', function (string $environment): void {
    fakeHostedProvider();
    config(['billing.wipay.environment' => $environment, 'billing.wipay.production_enabled' => $environment === 'production']);
    $company = packCompany();
    $pack = DocumentPack::factory()->create(['quantity' => 12, 'amount_minor' => 59995]);
    DocumentPack::factory()->inactive()->create(['quantity' => 5]);
    $this->actingAs($company['user'])->withSession(posPasswordConfirmed())->get(route('billing.show'))
        ->assertInertia(fn (Assert $page) => $page->has('documentPacks', 2)
            ->where('documentPacks.0.public_id', $pack->public_id)->where('documentPacks.0.amount_minor', 59995)
            ->where('documentPacks.1.quantity', 50)->missing('documentPacks.0.id'));
    $this->post(route('billing.documents'), [...$company['request'], 'pack_public_id' => $pack->public_id])
        ->assertRedirect();
    $payment = Payment::sole();
    expect($payment->amount_minor)->toBe(59995)
        ->and($payment->payable->document_pack_id)->toBe($pack->id)
        ->and($payment->payable->extra_documents)->toBe(12);
    expect($company['buy'])->toThrow(DomainException::class);
    $pack->update(['quantity' => 24, 'amount_minor' => 70050, 'is_active' => false]);
    $this->actingAs($company['user'])->withSession(posPasswordConfirmed())
        ->post(route('billing.payments.resume', $payment))->assertRedirect($payment->checkout_url);
    $callback = hostedCallback($payment);
    foreach ([1, 2] as $attempt) {
        sendHostedCallback($callback)->assertAccepted();
        app(FulfillHostedPayment::class)->execute($payment);
    }
    expect($company['usage']()['remaining'])->toBe(12)
        ->and($pack->refresh()->quantity)->toBe(24)
        ->and($payment->fresh()->payable->description())->toBe('12 documentos extra');
    $this->get(route('billing.show'))->assertInertia(fn (Assert $page) => $page->has('documentPacks', 1)
        ->where('charges.0.amount_minor', 59995)->where('charges.0.extra_documents', 12));
    Http::assertSentCount(3);
})->with(['sandbox', 'production']);

test('a stale, withdrawn or missing pack cannot start payment or silently change its price', function (): void {
    $company = packCompany();
    $pack = DocumentPack::sole();
    $pack->update(['quantity' => 55, 'amount_minor' => 170080]);
    $this->actingAs($company['user'])->withSession(posPasswordConfirmed())->from(route('billing.show'))
        ->post(route('billing.documents'), $company['request'])->assertSessionHas('error');
    $this->get(route('billing.show'))->assertInertia(fn (Assert $page) => $page
        ->where('documentPacks.0.amount_minor', 170080)->where('documentPacks.0.quantity', 55)
        ->where('documentPacks.0.revision', 2));
    $pack->refresh()->update(['is_active' => false]);
    $this->post(route('billing.documents'), [...$company['request'], 'pack_revision' => $pack->revision])->assertSessionHas('error');
    $this->get(route('billing.show'))->assertInertia(fn (Assert $page) => $page->has('documentPacks', 0)
        ->where('subscriptionAccess.document_usage.packs_available', false));
    $this->post(route('billing.documents'), ['workspace_public_id' => $company['workspace']->public_id, 'customer_phone' => '900000000'])
        ->assertSessionHasErrors(['pack_public_id', 'pack_revision']);
    expect(Payment::count())->toBe(0);
    Http::assertNothingSent();
});
