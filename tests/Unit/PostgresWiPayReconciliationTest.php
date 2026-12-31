<?php

use App\Actions\AcceptWiPayCallback;
use App\Actions\FulfillHostedPayment;
use App\Actions\ReconcileWiPayPayment;
use App\Actions\StartWiPaySubscriptionCheckout;
use App\Billing\EstablishmentProration;
use App\Billing\SubscriptionAccess;
use App\Models\Establishment;
use App\Models\LegalEntity;
use App\Models\PaymentEvent;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\WorkspaceSubscription;
use App\PaymentStatus;
use App\SubscriptionInterval;
use App\WorkspaceSubscriptionStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Fortify;
use Tests\TestCase;

require_once __DIR__.'/../HostedBillingFixtures.php';

uses(TestCase::class)->group('postgresql');

beforeEach(function (): void {
    if (getenv('FISCAL_PG_GATE') !== '1') {
        $this->markTestSkipped('Separate PostgreSQL billing concurrency gate.');
    }
    expect(app()->environment())->toBe('testing')->and(DB::getDriverName())->toBe('pgsql')
        ->and(str_starts_with(DB::connection()->getDatabaseName(), 'facturac_test_'))->toBeTrue();
    $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    configureHostedBilling();
    fakeHostedProvider(fn () => Http::response('', 303, [
        'Location' => 'https://hosted.wipay.ao/?id='.Str::uuid().'&nonce='.str_repeat('a', 64),
    ]));
    app()->instance('env', 'production');
    config(['billing.wipay.environment' => 'production', 'billing.wipay.production_enabled' => true,
        'billing.wipay.manual_reconciliation_enabled' => true]);
});

afterEach(function (): void {
    app()->instance('env', 'testing');
});

test('PostgreSQL serialises manual and signed decisions on the same live checkout', function (bool $twoReviewers, bool $isActivation): void {
    $reviewers = User::factory()->supportStaff()->count(2)->create([
        'can_manage_wipay' => true, 'two_factor_secret' => Fortify::currentEncrypter()->encrypt('fixture-only'),
        'two_factor_confirmed_at' => now(),
    ]);
    $owner = User::factory()->withWorkspace()->create();
    $workspace = $owner->currentWorkspace;
    $plan = SubscriptionPlan::factory()->create(['interval' => SubscriptionInterval::Monthly, 'amount_minor' => 1_750_000,
        'limits' => ['monthly_document_limit' => 100]]);
    $subscription = WorkspaceSubscription::factory()->create([
        'workspace_id' => $workspace->id, 'subscription_plan_id' => $plan->id,
        'status' => WorkspaceSubscriptionStatus::Active, 'current_period_ends_at' => now()->addDays(21)->startOfDay(),
    ]);
    if ($isActivation) {
        $company = LegalEntity::factory()->configured()->create(['workspace_id' => $workspace->id]);
        Establishment::factory()->headOffice()->create(['legal_entity_id' => $company->id]);
        $site = Establishment::factory()->create(['legal_entity_id' => $company->id, 'is_active' => false]);
        $offer = app(EstablishmentProration::class)->offer($site);
        $payment = app(StartWiPaySubscriptionCheckout::class)->activateEstablishment(
            $workspace, $owner, '900000000', $site->public_id, $offer['revision'],
        );
        $expectedEnd = $subscription->current_period_ends_at;
    } else {
        $payment = startHostedTestPayment(['workspace' => $workspace, 'plan' => $plan, 'user' => $owner]);
        $expectedEnd = $subscription->current_period_ends_at->addMonthNoOverflow();
    }
    $evidence = [
        'reference' => $payment->public_id, 'transaction_id' => (string) Str::uuid(), 'order' => (string) random_int(10_000_000, 99_999_999),
        'amount_minor' => $payment->amount_minor, 'processed_at' => $payment->request_started_at->startOfMinute(), 'confirmed' => true,
    ];
    $body = hostedCallback($payment, ['id' => $evidence['transaction_id']]);
    $signature = hash_hmac('sha256', $body, 'hosted-signature-token');
    $review = static function (User $actor) use ($payment, $evidence): string {
        try {
            app(ReconcileWiPayPayment::class)->execute($actor, $payment, $evidence);

            return 'applied';
        } catch (ValidationException $e) {
            if (! isset($e->errors()['payment'])) {
                throw $e;
            }

            return 'already handled';
        }
    };

    DB::purge();
    [$parent, $child] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    $worker = pcntl_fork();
    if ($worker === -1) {
        throw new RuntimeException('Unable to fork the second billing worker.');
    }
    if ($worker === 0) {
        fclose($parent);
        stream_set_timeout($child, 20);
        try {
            DB::connection()->getPdo();
            fwrite($child, "ready\n");
            if (fgets($child) !== "start\n") {
                exit(2);
            }
            if ($twoReviewers) {
                $outcome = $review($reviewers->last());
            } else {
                $signed = app(AcceptWiPayCallback::class)->execute($body, $signature);
                app(FulfillHostedPayment::class)->execute($signed);
                $outcome = 'signed';
            }
            fwrite($child, $outcome."\n");
        } catch (Throwable $e) {
            fwrite($child, $e::class."\n");
        }
        fclose($child);
        exit(0);
    }

    fclose($child);
    stream_set_timeout($parent, 20);
    try {
        DB::connection()->getPdo();
        expect(fgets($parent))->toBe("ready\n");
        fwrite($parent, "start\n");
        $result = $review($reviewers->first());
        $other = trim((string) fgets($parent));
        if ($twoReviewers) {
            expect([$result, $other])->toContain('applied', 'already handled');
        } else {
            expect($other)->toBe('signed');
        }
    } finally {
        fclose($parent);
        pcntl_waitpid($worker, $status);
    }
    expect(pcntl_wexitstatus($status))->toBe(0);
    app(AcceptWiPayCallback::class)->execute($body, $signature);
    app(FulfillHostedPayment::class)->execute($payment);
    expect($payment->refresh()->status)->toBe(PaymentStatus::Paid)
        ->and($payment->provider_payment_id)->toBe($evidence['transaction_id'])
        ->and($payment->fulfilled_at)->not->toBeNull()
        ->and($subscription->refresh()->current_period_ends_at)->toEqual($expectedEnd)
        ->and($payment->events()->where('event_type', 'subscription-activated')->count())->toBe($isActivation ? 0 : 1)
        ->and($payment->events()->where('event_type', 'establishment-activated')->count())->toBe($isActivation ? 1 : 0)
        ->and($payment->events()->where('event_type', 'callback-accepted')->count())->toBe(1)
        ->and($payment->events()->where('event_type', PaymentEvent::RECONCILED)->count())->toBeLessThanOrEqual(1);
    if ($isActivation) {
        expect($site->refresh()->is_active)->toBeTrue()
            ->and(app(SubscriptionAccess::class)->status($workspace->id)['document_usage']['limit'])->toBe(200);
    }
})->with(['two staff approvals' => true, 'approval and signed callback' => false])
    ->with(['plan renewal' => false, 'site activation' => true]);
