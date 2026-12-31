<?php

use App\Actions\CompletePosSale;
use App\Actions\SignInMobileDevice;
use App\AgtEnvironment;
use App\Exceptions\FiscalFinalizationBlocked;
use App\Models\DocumentPack;
use App\Models\FiscalDocument;
use App\Models\NotificationDigest;
use App\Models\PosSale;
use App\Models\PushDevice;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\WorkspaceSubscription;
use App\Notifications\MonthlyDocumentLimitReached;
use App\Notifications\PushChannel;
use App\NotificationTopic;
use App\PaymentMethod;
use App\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/../PosFixtures.php';
require_once __DIR__.'/../HostedBillingFixtures.php';

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-30 15:00:00', 'Africa/Luanda'));
    Queue::fake();
    Http::preventStrayRequests();
    config([
        'agt.environments.production.enabled' => true,
        'services.apns.key_id' => 'fake-key',
        'services.apns.team_id' => 'fake-team',
        'services.apns.private_key' => 'fake-private-key',
    ]);
});

/** @return array<string, mixed> */
function documentAlertCompany(?int $limit, int $issued = 0, bool $production = true, int $paidSites = 1): array
{
    $company = posCompany();
    $entity = $company['legalEntity'];
    if ($production) {
        $connection = $company['connection']->replicate();
        $connection->environment = AgtEnvironment::Production;
        configureTestDocumentSigning($connection);
        $connection->save();
        posSeries($entity, $company['establishment'], $connection, ['series_code' => 'FR01']);
    }

    $plan = SubscriptionPlan::factory()->create(['limits' => [
        'entitlement_version' => 1, 'feature_invoicing' => true, 'feature_pos' => true, 'monthly_document_limit' => $limit,
    ]]);
    if ($paidSites > 1) {
        prepaidSites($entity->workspace_id, $paidSites, $plan);
    } else {
        WorkspaceSubscription::factory()->create(['workspace_id' => $entity->workspace_id, 'subscription_plan_id' => $plan->id]);
    }
    FiscalDocument::factory()->count($issued)->issued()
        ->sequence(fn (Sequence $sequence): array => ['document_no' => 'FT ALERT/'.($sequence->index + 1)])
        ->create([
            'environment' => 'production', 'legal_entity_id' => $entity->id, 'establishment_id' => $company['establishment']->id,
            'created_by_user_id' => $company['owner']->id, 'updated_by_user_id' => $company['owner']->id,
        ]);

    $session = posOpenSession($company);
    $item = posItem($company);
    $company['issue'] = fn (string $key): PosSale => app(CompletePosSale::class)->execute(
        $session, $company['owner'], posSalePayload([[$item]], 11_400, ['client_key' => $key, 'payment_method' => PaymentMethod::Cash]),
    );

    return $company;
}

test('the 90 and 100 percent alerts use the pooled allowance across paid establishments', function (): void {
    Notification::fake();
    $company = documentAlertCompany(5, 7, paidSites: 2);
    $company['issue']('eight');
    Notification::assertNothingSent();
    $company['issue']('nine');
    $company['issue']('ten');
    $alerts = Notification::sent($company['owner'], MonthlyDocumentLimitReached::class);
    expect($alerts->pluck('threshold')->all())->toBe([90, 100])
        ->and($alerts->pluck('used')->all())->toBe([9, 10])
        ->and($alerts->pluck('limit')->all())->toBe([10, 10]);
    expect(fn () => $company['issue']('eleven'))->toThrow(FiscalFinalizationBlocked::class);
});

test('only active company managers receive email and push at 90 and 100 percent, once each', function (): void {
    Notification::fake();
    $company = documentAlertCompany(20, 16);
    $owner = $company['owner'];
    $admin = posMember($company, WorkspaceRole::Administrator);
    $inactive = posMember($company, WorkspaceRole::Administrator);
    $inactive->workspaceMemberships()->update(['is_active' => false]);
    $others = [$inactive, posMember($company, WorkspaceRole::Billing), posMember($company, WorkspaceRole::Accountant),
        posMember($company, WorkspaceRole::Viewer), User::factory()->withWorkspace()->create()];
    foreach ([$owner, $admin] as $recipient) {
        PushDevice::factory()->for($recipient)->create();
    }

    $company['issue']('before');
    Notification::assertNothingSent();
    $company['issue']('warning');
    $company['issue']('warning');
    $company['issue']('still-near');
    Notification::assertSentToTimes($owner, MonthlyDocumentLimitReached::class, 1);
    $company['issue']('full');
    $company['issue']('full');
    expect(fn () => $company['issue']('blocked'))->toThrow(FiscalFinalizationBlocked::class);

    foreach ([$owner, $admin] as $recipient) {
        $alerts = Notification::sent($recipient, MonthlyDocumentLimitReached::class);
        expect($alerts->pluck('threshold')->all())->toBe([90, 100])
            ->and($alerts->pluck('used')->all())->toBe([18, 20]);
        foreach ($alerts as $alert) {
            Notification::assertSentTo($recipient, MonthlyDocumentLimitReached::class,
                fn (MonthlyDocumentLimitReached $sent, array $channels): bool => $sent->threshold === $alert->threshold
                    && in_array('mail', $channels, true) && in_array(PushChannel::class, $channels, true));
            $mail = $alert->toMail($recipient);
            $push = $alert->toPush($recipient);
            expect($mail->subject)->toContain('VAP Loja', $alert->threshold.'%')
                ->and($mail->actionUrl)->toBe(route('billing.show'))
                ->and($push['workspace'])->toBe($owner->currentWorkspace->public_id)
                ->and($push['aps']['alert']['title'])->toContain($alert->threshold.'%')
                ->and($push['aps']['alert']['body'])->toContain('01/12/2026', $alert->threshold === 90 ? 'Restam 2 documentos' : 'rascunhos');
        }
    }
    Notification::assertNotSentTo($others, MonthlyDocumentLimitReached::class);
    $alerts->first()->sendToAdministrators();
    expect(NotificationDigest::count())->toBe(2);
    Notification::assertCount(4);
    Http::assertNothingSent();
});

test('a rollback cannot consume an alert and a one-document plan only sends the full notice', function (): void {
    Notification::fake();
    $company = documentAlertCompany(1);
    DB::beginTransaction();
    try {
        $company['issue']('aborted');
        Notification::assertNothingSent();
    } finally {
        DB::rollBack();
    }

    expect(NotificationDigest::count())->toBe(0);
    $company['issue']('committed');
    $this->travelTo(CarbonImmutable::parse('2026-12-01 00:01:00', 'Africa/Luanda'));
    $company['issue']('next-month');
    $alerts = Notification::sent($company['owner'], MonthlyDocumentLimitReached::class);
    expect($alerts->pluck('threshold')->all())->toBe([100, 100])
        ->and($alerts->first()->dedupeKey())->not->toBe($alerts->last()->dedupeKey())
        ->and($alerts->first()->shouldSend($company['owner'], 'mail'))->toBeFalse();
});

test('the full notice and issuance error do not advertise withdrawn document packs', function (): void {
    Notification::fake();
    DocumentPack::sole()->update(['is_active' => false]);
    $company = documentAlertCompany(1);
    $company['issue']('last');
    $notice = Notification::sent($company['owner'], MonthlyDocumentLimitReached::class)->sole();
    expect($notice->body())->toContain('rascunhos')->not->toContain('comprar')
        ->and($notice->toMail($company['owner'])->actionText)->toBe('Ver assinatura e planos');
    expect(fn () => $company['issue']('blocked'))->toThrow(FiscalFinalizationBlocked::class, 'Pode voltar a emitir em 01/12/2026.');
});

test('test issuance and unlimited plans never trigger a monthly limit alert', function (?int $limit, bool $production): void {
    Notification::fake();
    $company = documentAlertCompany($limit, 9, $production);
    $company['issue']('unlimited-or-test');
    Notification::assertNothingSent();
    expect(NotificationDigest::count())->toBe(0);
})->with([[10, false], [null, true]]);

test('channel choices are independent and a queued notice cannot reach a former administrator', function (): void {
    Notification::fake();
    $company = documentAlertCompany(11, 9);
    $admin = posMember($company, WorkspaceRole::Administrator);
    $owner = $company['owner'];
    $topic = NotificationTopic::MonthlyDocumentLimit->value;
    $admin->forceFill(['notification_preferences' => [$topic => ['mail' => false]]])->save();
    $owner->forceFill(['notification_preferences' => [$topic => ['push' => false]]])->save();
    PushDevice::factory()->for($owner)->create();
    PushDevice::factory()->for($admin)->create();
    $company['issue']('rounded-up');
    Notification::assertSentTo($owner, MonthlyDocumentLimitReached::class, fn (MonthlyDocumentLimitReached $notice, array $channels): bool => $channels === ['database', 'mail']);
    Notification::assertSentTo($admin, MonthlyDocumentLimitReached::class, fn (MonthlyDocumentLimitReached $notice, array $channels): bool => $channels === ['database', PushChannel::class]);
    $notice = Notification::sent($admin, MonthlyDocumentLimitReached::class)->sole();
    expect($notice->body())->toContain('Resta 1 documento.');
    $admin->workspaceMemberships()->update(['role' => WorkspaceRole::Viewer]);
    expect($notice->shouldSend($admin, PushChannel::class))->toBeFalse();
    $owner->forceFill(['notification_preferences' => [$topic => ['mail' => false]]])->save();
    expect($notice->shouldSend($owner, 'mail'))->toBeFalse();
});

test('phone settings only offer monthly alerts to company managers', function (WorkspaceRole $role, ?bool $expected): void {
    $member = posMember(posCompany(), $role);
    $token = $member->createToken('iPhone', [SignInMobileDevice::TOKEN_ABILITY]);
    $topics = $this->withToken($token->plainTextToken)
        ->getJson(route('mobile.v1.notification-preferences.show'))
        ->assertOk()->json('data.topics');

    $setting = collect($topics)->firstWhere('key', NotificationTopic::MonthlyDocumentLimit->value);
    expect($setting['push'] ?? null)->toBe($expected);
})->with([[WorkspaceRole::Administrator, true], [WorkspaceRole::Billing, null]]);

test('queued delivery renders the billing email and reaches signed-in Apple and Android phones', function (): void {
    openssl_pkey_export(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']), $appleKey);
    openssl_pkey_export(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]), $firebaseKey);
    config([
        'mail.default' => 'array',
        'services.apns.private_key' => $appleKey,
        'services.fcm.project_id' => 'facturac-test',
        'services.fcm.client_email' => 'delivery@facturac-test.iam.gserviceaccount.com',
        'services.fcm.private_key' => $firebaseKey,
        'services.fcm.workload_provider' => null,
        'services.fcm.workload_pem' => null,
    ]);
    Http::fake([
        'api.push.apple.com/*' => Http::response([], 200),
        'oauth2.googleapis.com/token' => Http::response(['access_token' => 'test-access', 'expires_in' => 3600]),
        'fcm.googleapis.com/*' => Http::response(['name' => 'projects/facturac-test/messages/test']),
    ]);
    Queue::serializeAndRestore();
    $company = documentAlertCompany(10, 8);
    $owner = $company['owner'];
    $iphone = PushDevice::factory()->for($owner)->create();
    $android = PushDevice::factory()->for($owner)->create([
        'provider' => 'fcm', 'bundle_id' => 'ao.facturac.app.flutter', 'binding' => str_repeat('a', 64),
    ]);

    $company['issue']('queued');
    $jobs = Queue::pushed(SendQueuedNotifications::class,
        fn (SendQueuedNotifications $job): bool => $job->notification instanceof MonthlyDocumentLimitReached);
    expect($jobs)->toHaveCount(3);
    foreach ($jobs as $job) {
        $job->handle(app(ChannelManager::class));
    }

    $email = Mail::mailer('array')->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
    expect($email->getTo()[0]->getAddress())->toBe($owner->email)
        ->and($email->getSubject())->toContain('90%', 'VAP Loja')
        ->and($email->getHtmlBody())->toContain('9 de 10', '01/12/2026', route('billing.show'))
        ->and($owner->notifications()->sole()->data['workspace_id'])->toBe($company['legalEntity']->workspace_id);
    $key = NotificationDigest::sole()->dedupe_key;
    Http::assertSent(fn (Request $request): bool => $request->url() === "https://api.push.apple.com/3/device/{$iphone->token}"
        && $request->hasHeader('apns-collapse-id', $key)
        && str_contains($request['aps']['alert']['body'], 'Resta 1 documento.'));
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'fcm.googleapis.com')
        && $request['message']['token'] === $android->token && $request['message']['data']['event_id'] === $key
        && str_contains($request['message']['data']['payload'], 'Resta 1 documento.'));
    Http::assertSentCount(3);
});
