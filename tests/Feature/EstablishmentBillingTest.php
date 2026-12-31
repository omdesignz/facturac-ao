<?php

use App\Actions\FulfillHostedPayment;
use App\Actions\RedeemFreeSubscriptionCoupon;
use App\Actions\SignInMobileDevice;
use App\Actions\StartWiPaySubscriptionCheckout;
use App\Billing\Data\SubscriptionPrice;
use App\Billing\EstablishmentBilling;
use App\Billing\EstablishmentProration;
use App\Billing\PlatformRevenue;
use App\Billing\PlatformRevenueWorkbook;
use App\Billing\SubscriptionAccess;
use App\Billing\SubscriptionCouponPricer;
use App\Exceptions\BillingActionRefused;
use App\Models\Establishment;
use App\Models\LegalEntity;
use App\Models\Payment;
use App\Models\SubscriptionCharge;
use App\Models\SubscriptionCoupon;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\WorkspaceMembership;
use App\Models\WorkspaceSubscription;
use App\PaymentEnvironment;
use App\PaymentStatus;
use App\SubscriptionChargeStatus;
use App\SubscriptionInterval;
use App\WorkspaceRole;
use Carbon\CarbonImmutable;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Fortify;
use Laravel\Sanctum\Sanctum;

require_once __DIR__.'/../HostedBillingFixtures.php';

beforeEach(function (): void {
    configureHostedBilling();
    fakeHostedProvider(fn () => Http::response('', 303, [
        'Location' => 'https://hosted.wipay.ao/?id='.Str::uuid().'&nonce='.str_repeat('a', 64),
    ]));
    $this->travelTo(CarbonImmutable::parse('2027-04-01 00:00:00', 'Africa/Luanda'));
    $this->owner = User::factory()->withWorkspace('Empresa de ensaio')->create([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('site-secret'),
        'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt('["recovery"]'),
        'two_factor_confirmed_at' => now(),
    ]);
    $this->company = $this->owner->currentWorkspace()->firstOrFail();
    $this->entity = LegalEntity::factory()->configured()->create(['workspace_id' => $this->company->id]);
    $this->head = Establishment::factory()->headOffice()->create(['legal_entity_id' => $this->entity->id]);
    $this->site = Establishment::factory()->create(['legal_entity_id' => $this->entity->id, 'name' => 'Loja do Sul', 'code' => 'SUL', 'is_active' => false]);
    $this->plan = SubscriptionPlan::factory()->create(['amount_minor' => 1_750_000, 'limits' => ['monthly_document_limit' => 100]]);
    $this->fields = [
        'code' => 'NORTE', 'name' => 'Loja do Norte', 'municipality' => 'Luanda', 'address_line' => 'Rua da Loja',
        'province_code' => 'LUA', 'is_head_office' => false, 'is_active' => true,
    ];
    $this->actingAs($this->owner);
    $this->review = fn (): array => [
        'workspace_public_id' => $this->company->public_id, 'customer_phone' => '900000000',
        'establishment_public_id' => $this->site->public_id,
        'establishment_revision' => app(EstablishmentProration::class)->offer($this->site->fresh())['revision'],
    ];
    $this->usage = fn (): array => app(SubscriptionAccess::class)->status($this->company->id)['document_usage'];
    $this->overview = fn (): array => app(EstablishmentBilling::class)->overview($this->company->id);
    $this->checkout = function (): Payment {
        $revision = ($this->review)()['establishment_revision'];

        return app(StartWiPaySubscriptionCheckout::class)->activateEstablishment(
            $this->company, $this->owner, '900000000', $this->site->public_id, $revision,
        );
    };
});

function settleSitePayment(Payment $payment, bool $accepted = true): void
{
    $body = hostedCallback($payment, $accepted ? [] : ['status' => 'rejected', 'status_reason' => '3002']);
    sendHostedCallback($body)->assertAccepted();
    app(FulfillHostedPayment::class)->execute($payment);
}

test('the trial lets the company save sites without paying but limits activation to one on the web', function (): void {
    $this->get(route('establishments.index'))->assertInertia(fn (Assert $p) => $p
        ->where('siteBilling.active', 1)->where('siteBilling.covered', 1)
        ->where('siteBilling.can_activate', false)->where('siteBilling.can_purchase', false)->where('canBill', true));
    $this->post(route('establishments.store'), $this->fields)->assertSessionHasErrors('is_active');
    $this->post(route('establishments.store'), [...$this->fields, 'is_active' => false])->assertSessionHasNoErrors();
    $this->put(route('establishments.update', $this->site), [...$this->fields, 'code' => 'SUL', 'is_head_office' => true])
        ->assertSessionHasErrors('is_active');
    $this->put(route('establishments.update', $this->site), [...$this->fields, 'code' => 'SUL', 'is_active' => false, 'is_head_office' => true])
        ->assertSessionHasErrors('is_head_office');
    expect($this->entity->establishments()->count())->toBe(3)
        ->and($this->head->fresh()->is_head_office)->toBeTrue()
        ->and($this->site->fresh()->is_active)->toBeFalse()
        ->and(Payment::count())->toBe(0);
    Http::assertNothingSent();
});

test('the mobile endpoint also checks active capacity on creation and promotion, including filtered pages', function (): void {
    Sanctum::actingAs($this->owner, [SignInMobileDevice::TOKEN_ABILITY]);
    $this->withHeader('X-Company', $this->company->public_id);
    $url = route('mobile.v1.company.establishments.index');
    $this->getJson(route('mobile.v1.company.settings'))->assertOk()
        ->assertJsonPath('data.site_billing.can_activate', false)->assertJsonPath('data.site_billing.active', 1);
    $this->getJson($url.'?q=SUL')->assertOk()->assertJsonPath('meta.total', 1)
        ->assertJsonPath('meta.site_billing.active', 1)->assertJsonPath('meta.site_billing.can_activate', false);
    $fields = [...$this->fields, 'password' => 'password', 'client_key' => (string) Str::uuid()];
    $this->postJson($url, $fields)->assertJsonValidationErrors('is_active');
    $saved = $this->postJson($url, [...$fields, 'is_active' => false])->assertOk()->json('data');
    unset($fields['client_key']);
    $this->putJson($url.'/'.$saved['public_id'], [...$fields, 'is_head_office' => true, 'expected_version' => $saved['version']])
        ->assertJsonValidationErrors('is_active');
    expect(($this->overview)()['active'])->toBe(1);
});

test('a mid-period checkout is reviewed once, requires reauthentication and only a signed payment activates its exact site', function (): void {
    $subscription = prepaidSites($this->company->id, 1, $this->plan);
    $this->travel(15)->days();
    $url = route('billing.show', ['estabelecimento' => $this->site->public_id]);
    $this->get($url)->assertInertia(fn (Assert $p) => $p->where('siteActivation.name', 'Loja do Sul')
        ->where('siteActivation.establishment_count', 2)->where('siteActivation.amount_minor', 875_000)
        ->where('siteActivation.monthly_document_limit', 200)
        ->where('siteActivation.renewal_amount_minor', 3_500_000)->where('siteActivation.unit_amount_minor', 1_750_000)
        ->where('siteBilling.can_purchase', true)->where('siteBilling.can_activate', false)
        ->where('subscription.plan.amount_minor', 1_750_000)->where('subscription.plan.monthly_document_limit', 100));
    $request = ($this->review)();
    $headers = ['X-Inertia' => 'true', 'X-Billing-Confirmation' => 'inline'];
    $this->from($url)->post(route('billing.establishments'), $request, $headers)->assertStatus(423);
    Http::assertNothingSent();
    $this->travel(25)->seconds();
    $this->withSession(['auth.password_confirmed_at' => now()->timestamp]);
    foreach ([1, 2] as $attempt) {
        $this->post(route('billing.establishments'), $request, $headers)->assertStatus(409)->assertHeader('X-Inertia-Location');
    }
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/hosts/payments') && $request['amount'] === '8750.00');
    $payment = Payment::sole();
    expect($payment->amount_minor)->toBe(875_000)->and($payment->payable->establishment_count)->toBe(2)
        ->and(($this->usage)()['limit'])->toBe(100)->and($this->site->fresh()->is_active)->toBeFalse();
    $this->get(route('billing.show'))->assertInertia(fn (Assert $p) => $p->where('activePayment.establishment_name', 'Loja do Sul'));
    $this->put(route('establishments.update', $this->site), [...$this->fields, 'is_active' => false])->assertSessionHasErrors('is_active');
    $this->delete(route('establishments.destroy', $this->site))->assertSessionHasErrors('is_active');
    sendHostedCallback(hostedCallback($payment), 'invalid')->assertUnauthorized();
    expect($this->site->fresh()->is_active)->toBeFalse();
    settleSitePayment($payment);
    settleSitePayment($payment);
    expect($payment->fresh()->fulfilled_at)->not->toBeNull()->and($payment->fresh()->payable->status)->toBe(SubscriptionChargeStatus::Paid)
        ->and($payment->events()->where('event_type', 'establishment-activated')->count())->toBe(1)
        ->and($this->site->fresh()->is_active)->toBeTrue()
        ->and($subscription->fresh()->current_period_ends_at->equalTo($subscription->current_period_ends_at))->toBeTrue()
        ->and(($this->usage)()['limit'])->toBe(200)->and(($this->overview)()['covered'])->toBe(2);
    $this->get(route('billing.show'))->assertInertia(fn (Assert $p) => $p->where('subscription.plan.amount_minor', 3_500_000)
        ->where('subscription.plan.monthly_document_limit', 200)->where('subscription.plan.limits.monthly_document_limit', 200)->where('activePayment', null)
        ->where('charges.0.is_establishment', true)->where('charges.0.amount_minor', 875_000));
});

test('untrusted or stale site quotes and attempts to reuse a quote for a different site never contact WiPay', function (): void {
    prepaidSites($this->company->id, 1, $this->plan);
    $review = ($this->review)();
    $this->withSession(['auth.password_confirmed_at' => now()->timestamp]);
    $this->post(route('billing.establishments'), [...$review, 'amount_minor' => 1, 'quantity' => 5, 'coupon_code' => 'TESTE'])
        ->assertSessionHasErrors(['amount_minor', 'quantity', 'coupon_code']);
    $other = Establishment::factory()->create(['is_active' => false]);
    $this->get(route('billing.show', ['estabelecimento' => $other->public_id]))->assertNotFound();
    $this->post(route('billing.establishments'), [...$review, 'establishment_public_id' => $other->public_id])->assertNotFound();
    $this->post(route('billing.establishments'), [...$review, 'workspace_public_id' => (string) Str::ulid()])
        ->assertSessionHasErrors('workspace_public_id');
    $second = Establishment::factory()->create(['legal_entity_id' => $this->entity->id, 'is_active' => false]);
    $this->post(route('billing.establishments'), [...$review, 'establishment_public_id' => $second->public_id])->assertSessionHasErrors('establishment_revision');
    $this->site->update(['name' => 'Loja alterada']);
    $this->post(route('billing.establishments'), $review)->assertSessionHasErrors('establishment_revision');
    $review = ($this->review)();
    $this->travel(15)->minutes();
    $this->post(route('billing.establishments'), $review)->assertSessionHasErrors('establishment_revision');
    Http::assertNothingSent();
    expect(Payment::count())->toBe(0);
});

test('a replaced or renamed site cannot inherit a previous approved checkout', function (): void {
    prepaidSites($this->company->id, 1, $this->plan);
    $payment = ($this->checkout)();
    $this->site->update(['name' => 'Novo local']);
    settleSitePayment($payment);
    expect($payment->fresh()->status)->toBe(PaymentStatus::Review)
        ->and($payment->fresh()->fulfilled_at)->toBeNull()
        ->and($this->site->fresh()->is_active)->toBeFalse()
        ->and(($this->usage)()['limit'])->toBe(100);
});

test('a declined site payment keeps the site inactive and a fresh checkout can proceed', function (): void {
    prepaidSites($this->company->id, 1, $this->plan);
    $payment = ($this->checkout)();
    settleSitePayment($payment, false);
    expect($payment->fresh()->payable->status)->toBe(SubscriptionChargeStatus::Failed)
        ->and(($this->overview)()['pending'])->toBeFalse()->and(($this->usage)()['limit'])->toBe(100);
    $this->travel(1)->minute();
    $retry = ($this->checkout)();
    expect($retry->id)->not->toBe($payment->id);
    settleSitePayment($retry);
    expect(($this->usage)()['limit'])->toBe(200);
});

test('late money is flagged for review without blocking renewal or activating the old site', function (): void {
    prepaidSites($this->company->id, 1, $this->plan);
    $payment = ($this->checkout)();
    $this->travel(31)->days();
    $this->get(route('billing.show'))->assertInertia(fn (Assert $p) => $p->where('activePayment', null)->where('charges.0.payment.can_resume', false));
    $this->withSession(['auth.password_confirmed_at' => now()->timestamp])->post(route('billing.payments.resume', $payment))->assertSessionHas('error');
    $renewal = app(StartWiPaySubscriptionCheckout::class)->execute($this->company, $this->plan, $this->owner, '900000000');
    settleSitePayment($payment);
    $this->travel(10)->seconds();
    settleSitePayment($payment);
    expect($payment->fresh()->status)->toBe(PaymentStatus::Review)
        ->and($payment->fresh()->failure_code)->toBe('establishment_review')
        ->and($payment->fresh()->payable->active_checkout_key)->toBeNull()
        ->and($payment->events()->where('event_type', 'establishment-review')->count())->toBe(1)
        ->and($this->site->fresh()->is_active)->toBeFalse();
    settleSitePayment($renewal);
    expect(($this->usage)()['limit'])->toBe(100)->and(($this->overview)()['active'])->toBe(1);
});

test('the mobile plan shows all active places at renewal and keeps the current paid allowance separate', function (): void {
    prepaidSites($this->company->id, 2, $this->plan);
    $this->site->update(['is_active' => true]);
    Sanctum::actingAs($this->owner, [SignInMobileDevice::TOKEN_ABILITY]);
    $this->withHeader('X-Company', $this->company->public_id);
    $url = route('mobile.v1.company.subscription');
    $this->getJson($url)->assertOk()->assertJsonPath('data.plan.amount_minor', 3_500_000)
        ->assertJsonPath('data.plan.unit_amount_minor', 1_750_000)->assertJsonPath('data.plan.establishment_count', 2)
        ->assertJsonPath('data.document_usage.limit', 200);
    $this->site->update(['is_active' => false]);
    $this->getJson($url)->assertOk()->assertJsonPath('data.plan.amount_minor', 1_750_000)
        ->assertJsonPath('data.site_billing.can_activate', true)->assertJsonPath('data.document_usage.limit', 200);
    Http::assertNothingSent();
});

test('only a company billing manager may view or start an activation', function (): void {
    prepaidSites($this->company->id, 1, $this->plan);
    $review = ($this->review)();
    WorkspaceMembership::query()->where('user_id', $this->owner->id)->update(['role' => WorkspaceRole::Viewer]);
    $this->get(route('billing.show', ['estabelecimento' => $this->site->public_id]))->assertForbidden();
    $this->withSession(['auth.password_confirmed_at' => now()->timestamp])->post(route('billing.establishments'), $review)->assertForbidden();
    Http::assertNothingSent();
});
test('the total, discount and allowance are frozen for three active sites while inactive records never inflate checkout', function (): void {
    Establishment::factory()->count(2)->create(['legal_entity_id' => $this->entity->id]);
    $url = route('billing.checkout');
    $data = ['workspace_public_id' => $this->company->public_id, 'plan_public_id' => $this->plan->public_id, 'customer_phone' => '900000000'];
    $price = SubscriptionPrice::forWorkspace($this->company, $this->plan);
    $this->get(route('billing.show'))->assertInertia(fn (Assert $p) => $p
        ->where('siteBilling.active', 3)->where('plans.0.amount_minor', 5_250_000)
        ->where('plans.0.establishment_count', 3)->where('plans.0.monthly_document_limit', 300)
        ->where('plans.0.price_revision', $price->revision));
    $this->withSession(['auth.password_confirmed_at' => now()->timestamp]);
    $this->post($url, $data)->assertSessionHasErrors('plan_public_id');
    $review = [...$data, 'price_revision' => $price->revision, 'reviewed_amount_minor' => $price->amountMinor];
    $this->post($url, [...$review, 'reviewed_amount_minor' => 1_750_000])->assertSessionHasErrors('plan_public_id');
    $this->post($url, [...$review, 'establishment_count' => 1])->assertSessionHasErrors('establishment_count');
    $coupon = SubscriptionCoupon::factory()->amountOff(100_000)->create();
    $percent = SubscriptionCoupon::factory()->percentOff(10)->create();
    $pricer = app(SubscriptionCouponPricer::class);
    expect($pricer->quote($this->company, $this->plan, $percent->code)->amountMinor())->toBe(4_725_000);
    $this->post($url, [...$review, 'coupon_code' => $coupon->code])->assertSessionHasErrors('plan_public_id');
    Http::assertNothingSent();
    $this->post($url, [...$review, 'reviewed_amount_minor' => 5_150_000, 'coupon_code' => $coupon->code], ['X-Inertia' => 'true'])->assertStatus(409);
    $payment = Payment::sole();
    expect($payment->amount_minor)->toBe(5_150_000)->and($payment->payable->unit_amount_minor)->toBe(1_750_000)
        ->and($payment->payable->establishment_count)->toBe(3)
        ->and($payment->payable->couponRedemption->list_amount_minor)->toBe(5_250_000);
    $this->post($url, $data)->assertSessionHasErrors('plan_public_id');
    expect(Payment::count())->toBe(1);
    $active = $this->entity->establishments()->where('is_active', true)->where('is_head_office', false)->firstOrFail();
    $this->delete(route('establishments.destroy', $active))->assertSessionHasErrors('is_active');
    $this->plan->update(['amount_minor' => 2_000_000, 'limits' => ['monthly_document_limit' => 500]]);
    settleSitePayment($payment);
    expect(($this->usage)()['limit'])->toBe(300)->and(($this->overview)()['covered'])->toBe(3);
    $this->get(route('billing.show'))->assertInertia(fn (Assert $p) => $p->where('subscription.plan.amount_minor', 6_000_000)
        ->where('subscription.plan.monthly_document_limit', 1500)->where('charges.0.establishment_count', 3));
});

test('the catalogue pools Essencial and Negócio limits across locations and scales every offered interval', function (): void {
    $this->seed(SubscriptionCatalogueSeeder::class);
    $basic = SubscriptionPlan::where('code', 'essencial-monthly')->sole();
    prepaidSites($this->company->id, 1, $basic);
    $this->travel(15)->days();
    $payment = ($this->checkout)();
    expect($payment->amount_minor)->toBe(225_000);
    settleSitePayment($payment);
    expect(($this->usage)()['remaining'])->toBe(200);
    $this->get(route('billing.show'))->assertInertia(fn (Assert $p) => $p
        ->where('packages.0.name', 'Essencial')->where('packages.0.monthly_document_limit', 200)
        ->where('packages.0.plans.0.unit_amount_minor', 450_000)
        ->where('packages.0.plans.0.amount_minor', 900_000)
        ->where('packages.0.plans.1.amount_minor', 2_565_000)
        ->where('packages.0.plans.2.amount_minor', 4_860_000)
        ->where('packages.0.plans.3.amount_minor', 9_000_000)
        ->where('packages.0.plans.3.monthly_document_limit', 200)
        ->where('packages.1.name', 'Negócio')->where('packages.1.monthly_document_limit', 1000)
        ->where('packages.1.plans.0.amount_minor', 1_900_000)
        ->where('packages.2.name', 'Avançado')->where('packages.2.monthly_document_limit', null)
        ->where('packages.2.plans.0.amount_minor', 3_500_000));
});

test('three unlimited Avançado sites cost 52,500 Kz at renewal and stay unlimited', function (): void {
    $this->plan->update(['name' => 'Avançado', 'limits' => ['monthly_document_limit' => null]]);
    prepaidSites($this->company->id, 1, $this->plan);
    $this->travel(15)->days();
    settleSitePayment(($this->checkout)());
    $this->site = Establishment::factory()->create(['legal_entity_id' => $this->entity->id, 'is_active' => false]);
    $offer = app(EstablishmentProration::class)->offer($this->site);
    expect($offer['renewal_amount_minor'])->toBe(5_250_000)->and($offer['monthly_document_limit'])->toBeNull();
    settleSitePayment(($this->checkout)());
    $price = SubscriptionPrice::forWorkspace($this->company, $this->plan);
    $renewal = app(StartWiPaySubscriptionCheckout::class)->execute($this->company, $this->plan, $this->owner, '900000000',
        revision: $price->revision, reviewedAmount: $price->amountMinor);
    expect($renewal->amount_minor)->toBe(5_250_000);
    settleSitePayment($renewal);
    $this->travelTo(CarbonImmutable::parse('2027-05-01', 'Africa/Luanda'));
    expect(($this->overview)()['covered'])->toBe(3)->and(($this->usage)()['limit'])->toBeNull();
});

test('a direct grant preserves old sites but only new paid additions increase its allowance', function (): void {
    WorkspaceSubscription::factory()->create(['workspace_id' => $this->company->id, 'subscription_plan_id' => $this->plan->id]);
    Establishment::factory()->create(['legal_entity_id' => $this->entity->id]);
    expect(($this->usage)()['limit'])->toBe(100);
    $offer = app(EstablishmentProration::class)->offer($this->site);
    expect($offer['monthly_document_limit'])->toBe(200);
    settleSitePayment(($this->checkout)());
    expect(($this->usage)()['limit'])->toBe(200)->and(($this->overview)()['active'])->toBe(3);
});

test('one trial place and one free-days place do not grant any extra free sites', function (): void {
    $free = SubscriptionCoupon::factory()->freeDays(14)->create();
    $sub = app(RedeemFreeSubscriptionCoupon::class)->execute($this->company, $this->plan, $this->owner, $free->code);
    $this->travel(2)->days();
    $this->put(route('establishments.update', $this->site), $this->fields)->assertSessionHasErrors('is_active');
    $payment = ($this->checkout)();
    expect($payment->amount_minor)->toBe(700_000)->and(($this->usage)()['limit'])->toBe(100);
    settleSitePayment($payment);
    expect(($this->usage)()['limit'])->toBe(200)
        ->and($sub->fresh()->current_period_ends_at->toDateString())->toBe('2027-04-15');
    $another = SubscriptionCoupon::factory()->freeDays(7)->create();
    expect(fn () => app(RedeemFreeSubscriptionCoupon::class)->execute($this->company, $this->plan, $this->owner, $another->code))
        ->toThrow(BillingActionRefused::class);
    expect($another->redemptions()->count())->toBe(0);
});

test('FREE-PASS covers one place for 90 days and each remaining monthly fraction is billed only for the addition', function (): void {
    $staff = User::factory()->supportStaff()->withWorkspace()->create();
    $coupon = SubscriptionCoupon::where('code', 'FREE-PASS')->sole();
    $this->entity->update(['tax_identification_number' => '5000000021']);
    $this->actingAs($staff)->withSession(['auth.password_confirmed_at' => now()->timestamp])
        ->post(route('support.coupons.assignment', $coupon), [
            'company' => $this->entity->public_id, 'nif' => '5000000021', 'action' => 'assign',
        ])->assertSessionHasNoErrors()->assertSessionHas('success');
    $this->actingAs($this->owner);
    $sub = app(RedeemFreeSubscriptionCoupon::class)->execute($this->company, $this->plan, $this->owner, $coupon->code);
    $this->travel(15)->days();
    Http::assertNothingSent();
    expect(($this->overview)()['covered'])->toBe(1)->and(($this->usage)()['limit'])->toBe(100);
    $payment = ($this->checkout)();
    // Half of April, May in full and 29 of June's 30 days.
    expect($payment->amount_minor)->toBe(875_000 + 1_750_000 + 1_691_667);
    settleSitePayment($payment);
    expect($sub->fresh()->current_period_ends_at->toDateString())->toBe('2027-06-30')
        ->and(($this->usage)()['limit'])->toBe(200)
        ->and($coupon->redemptions()->count())->toBe(1);
});

test('after deactivation a prepaid place is reusable and only active places renew', function (): void {
    prepaidSites($this->company->id, 1, $this->plan);
    $this->travel(14)->days();
    settleSitePayment(($this->checkout)());
    $this->put(route('establishments.update', $this->site), [...$this->fields, 'is_active' => false])->assertSessionHasNoErrors();
    expect(($this->overview)()['can_activate'])->toBeTrue()->and(($this->usage)()['limit'])->toBe(200);
    $this->post(route('establishments.store'), [...$this->fields, 'code' => 'OUTRO'])->assertSessionHasNoErrors();
    expect(($this->overview)()['active'])->toBe(2)->and(Payment::count())->toBe(1);
    $this->delete(route('establishments.destroy', $this->entity->establishments()->where('code', 'OUTRO')->sole()))->assertSessionHasNoErrors();
    $price = SubscriptionPrice::forWorkspace($this->company, $this->plan);
    expect($price->amountMinor)->toBe(1_750_000);
    $renewal = app(StartWiPaySubscriptionCheckout::class)->execute($this->company, $this->plan, $this->owner, '900000000',
        revision: $price->revision, reviewedAmount: $price->amountMinor);
    settleSitePayment($renewal);
    expect(($this->usage)()['limit'])->toBe(200)->and(($this->overview)()['covered'])->toBe(1)
        ->and(app(EstablishmentProration::class)->offer($this->site->fresh())['amount_minor'])->toBe(1_750_000);
    $this->travelTo(CarbonImmutable::parse('2027-05-01', 'Africa/Luanda'));
    expect(($this->usage)()['limit'])->toBe(100)->and(($this->overview)()['can_activate'])->toBeFalse();
});

test('an additional site covers the remaining portion and every prepaid term at its own frozen price', function (): void {
    $subscription = prepaidSites($this->company->id, 1, $this->plan);
    $this->travel(15)->days();
    $this->plan->update(['amount_minor' => 2_100_000, 'limits' => ['monthly_document_limit' => 500]]);
    $renewal = app(StartWiPaySubscriptionCheckout::class)->execute($this->company, $this->plan, $this->owner, '900000000');
    settleSitePayment($renewal);
    expect(($this->usage)()['limit'])->toBe(100);
    $offer = app(EstablishmentProration::class)->offer($this->site);
    expect(array_column($offer['breakdown'], 'amount_minor'))->toBe([875_000, 2_100_000])
        ->and($offer['amount_minor'])->toBe(2_975_000);
    settleSitePayment(($this->checkout)());
    expect($subscription->fresh()->current_period_ends_at->toDateString())->toBe('2027-06-01')
        ->and(($this->usage)()['limit'])->toBe(200);
    $this->travelTo(CarbonImmutable::parse('2027-05-01', 'Africa/Luanda'));
    expect(($this->usage)()['limit'])->toBe(1000)->and(($this->overview)()['covered'])->toBe(2);
    $price = SubscriptionPrice::forWorkspace($this->company, $this->plan);
    $next = app(StartWiPaySubscriptionCheckout::class)->execute($this->company, $this->plan, $this->owner, '900000000',
        revision: $price->revision, reviewedAmount: $price->amountMinor);
    expect($next->amount_minor)->toBe(4_200_000);
    settleSitePayment($next);
    $this->travelTo(CarbonImmutable::parse('2027-06-01', 'Africa/Luanda'));
    expect(($this->usage)()['limit'])->toBe(1000)
        ->and($subscription->fresh()->current_period_ends_at->toDateString())->toBe('2027-07-01');
});

test('proration uses integer cents and the true interval even across February', function (SubscriptionInterval $interval): void {
    $this->travelTo(CarbonImmutable::parse('2028-01-31 00:00:00', 'Africa/Luanda'));
    $this->plan->update(['interval' => $interval, 'amount_minor' => 9_975_501, 'limits' => []]);
    $sub = prepaidSites($this->company->id, 1, $this->plan);
    $start = $sub->current_period_started_at->timestamp;
    $this->travelTo(CarbonImmutable::createFromTimestamp(intdiv($sub->current_period_ends_at->timestamp + $start, 2), 'Africa/Luanda'));
    $payment = ($this->checkout)();
    expect($payment->amount_minor)->toBe(4_987_751);
    settleSitePayment($payment);
    expect(($this->usage)()['limit'])->toBeNull()->and(($this->overview)()['covered'])->toBe(2);
})->with(SubscriptionInterval::cases());

test('old paid terms keep the same access and allowance and only paid additions increase it before renewal', function (): void {
    $sub = prepaidSites($this->company->id, 1, $this->plan);
    $this->site->update(['is_active' => true]);
    $charge = $sub->charges()->sole();
    $charge->update(['establishment_count' => null, 'unit_amount_minor' => null]);
    $migration = require database_path('migrations/2026_12_31_182611_preserve_existing_establishment_access_for_open_subscriptions.php');
    $migration->up();
    $migration->up();
    expect($charge->fresh()->establishment_count)->toBe(2)->and($charge->fresh()->amount_minor)->toBe(1_750_000)
        ->and(($this->usage)()['limit'])->toBe(100)->and(($this->overview)()['covered'])->toBe(2);
    $this->site = Establishment::factory()->create(['legal_entity_id' => $this->entity->id, 'is_active' => false]);
    settleSitePayment(($this->checkout)());
    expect(($this->usage)()['limit'])->toBe(200)->and(($this->overview)()['covered'])->toBe(3);
    $ordinary = $charge->replicate(['public_id', 'checkout_token']);
    $ordinary->forceFill(['checkout_token' => (string) Str::ulid(), 'period_starts_at' => now(), 'period_ends_at' => now()->addMonth(),
        'extra_documents' => 50, 'monthly_document_limit' => null, 'documents_already_issued' => 200])->save();
    expect(($this->usage)()['limit'])->toBe(250)->and(($this->usage)()['extra_documents'])->toBe(50);
});

test('confirmed site revenue appears once in its own source and is never a renewal or a document pack', function (): void {
    prepaidSites($this->company->id, 1, $this->plan);
    $this->travel(15)->days();
    $payment = ($this->checkout)();
    settleSitePayment($payment);
    $sales = new PlatformRevenue('2027-04-16', '2027-04-16');
    expect($sales->summary()['total']['sales_count'])->toBe(0);
    $sale = SubscriptionCharge::factory()->paid()->create([
        'workspace_id' => $this->company->id, 'subscription_plan_id' => $this->plan->id,
        'amount_minor' => $payment->amount_minor, 'establishment_public_id' => $this->site->public_id,
        'establishment_count' => 2, 'unit_amount_minor' => $this->plan->amount_minor,
    ]);
    Payment::factory()->create([
        'payable_id' => $sale->id, 'environment' => PaymentEnvironment::Production,
        'status' => PaymentStatus::Paid, 'paid_at' => $sale->paid_at, 'fulfilled_at' => now(),
    ]);
    $summary = $sales->summary();
    expect($summary['sources']['establishments'])->toBe(['sales_count' => 1, 'revenue_minor' => 875_000])
        ->and($summary['total'])->toBe(['sales_count' => 1, 'revenue_minor' => 875_000])
        ->and($summary['subscriptionBreakdown']['new']['sales_count'])->toBe(0)
        ->and($summary['subscriptionBreakdown']['renewals']['sales_count'])->toBe(0)
        ->and($summary['sources']['subscriptions']['sales_count'])->toBe(0)
        ->and($summary['sources']['document_packs']['sales_count'])->toBe(0);
    $workbook = app(PlatformRevenueWorkbook::class)->build($sales);
    try {
        expect($workbook->getActiveSheet()->rangeToArray('A9:C9', null, false, false)[0])->toEqual(['Activação de locais', 1, 8750])
            ->and($workbook->getActiveSheet()->rangeToArray('A10:C10', null, false, false)[0])->toEqual(['Total', 1, 8750]);
    } finally {
        $workbook->disconnectWorksheets();
    }
    $previous = (new PlatformRevenue('2027-04-17', '2027-04-17'))->summary();
    expect($previous['comparison']['sources']['establishments']->previous_revenue_minor)->toBe(875_000);
});
