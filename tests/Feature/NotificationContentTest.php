<?php

use App\Models\DataImport;
use App\Models\LegalEntity;
use App\Models\User;
use App\Models\WorkspaceSubscription;
use App\Notifications\AccountAccessedBySupport;
use App\Notifications\DataImportCompleted;
use App\Notifications\NotificationFeed;
use App\Notifications\SubscriptionActivated;
use App\NotificationTopic;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/** @param array<string, mixed> $data */
function storedNotice(User $user, string $type, array $data): DatabaseNotification
{
    return $user->notifications()->create([
        'id' => (string) Str::uuid(),
        'type' => $type,
        'data' => $data,
    ]);
}

test('older events have the same meaningful title in Hoje, the bell and the filtered centre without rewriting them', function (string $class, string $type, NotificationTopic $topic, string $title) {
    $owner = User::factory()->withWorkspace()->create();
    $row = storedNotice($owner, $class, [
        'type' => $type, 'reason' => 'private support context', 'plan_name' => 'unscoped plan',
        'payment_reference_public_id' => 'private payment reference',
    ]);
    $snapshot = $row->fresh()->getRawOriginal();

    $this->actingAs($owner)->get(route('dashboard'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('notifications.unread', 1)
            ->where('notifications.recent.0.title', $title)
            ->where('notifications.recent.0.topic_label', $topic->label())
            ->where('notifications.recent.0.body', fn (string $body): bool => $body !== ''));

    $this->get(route('notifications.index', ['tema' => $topic->value]))
        ->assertOk()->assertDontSee('private support context')->assertDontSee('private payment reference')->assertDontSee('unscoped plan')
        ->assertInertia(fn (Assert $page) => $page
            ->where('notifications.recent.0.title', $title)
            ->where('notifications.data.0.title', $title)
            ->where('notifications.data.0.topic', $topic->value)
            ->where('notifications.unread', 1)
            ->where('notifications.total', 1));
    expect($row->fresh()->getRawOriginal())->toBe($snapshot);
})->with([
    [SubscriptionActivated::class, 'subscription_activated', NotificationTopic::BillingActivity, 'Pagamento confirmado'],
    [DataImportCompleted::class, 'data_import_completed', NotificationTopic::ImportCompleted, 'Importação concluída'],
    [AccountAccessedBySupport::class, 'account_accessed_by_support', NotificationTopic::SupportAccess, 'A equipa de apoio acedeu à sua conta'],
]);

test('new notices store safe copy, a topic and the relevant internal destination', function () {
    $user = User::factory()->withWorkspace()->create();
    $workspaceId = $user->current_workspace_id;
    $id = (string) Str::ulid();
    $subscription = new SubscriptionActivated($id, 'Avançado', '2027-04-28T00:00:00+01:00', 'private-payment', workspaceId: $workspaceId);
    $import = new DataImportCompleted($id, 'Clientes', 1, 1, 0, workspaceId: $workspaceId);
    $support = new AccountAccessedBySupport($id, 'private-name', 'private-reason', now()->toIso8601String(), 20);
    $billing = $subscription->toArray($user);
    $imported = $import->toArray($user);
    $access = $support->toArray($user);

    expect($billing['title'])->toBe('Pagamento confirmado')
        ->and($billing['body'])->toContain('Avançado', '28/04/2027')
        ->and($billing['workspace_id'])->toBe($workspaceId)
        ->and($billing['topic'])->toBe('billing_activity')
        ->and($billing['url'])->toBe(route('billing.show'))
        ->and($imported['title'])->toBe('Importação concluída')
        ->and($imported['body'])->toContain('Clientes', '1 registo processado')
        ->and($imported['workspace_id'])->toBe($workspaceId)
        ->and($imported['url'])->toBe(route('imports.index', ['import' => $id]))
        ->and($access['title'])->toBe('A equipa de apoio acedeu à sua conta')
        ->and($access['body'])->not->toContain('private-name', 'private-reason')
        ->and($access['url'])->toBe(route('settings.security'));

    $row = storedNotice($user, SubscriptionActivated::class, $billing);
    $this->actingAs($user)->post(route('notifications.read', $row->id))->assertRedirect(route('billing.show'));
    expect($row->refresh()->read_at)->not->toBeNull();
});

test('opening an old notice without a saved link requires a matching company record', function () {
    $user = User::factory()->withWorkspace()->create();
    $workspaceId = $user->current_workspace_id;
    $subscription = WorkspaceSubscription::factory()->create(['workspace_id' => $workspaceId]);
    $foreign = WorkspaceSubscription::factory()->create();
    $company = LegalEntity::factory()->configured()->create(['workspace_id' => $workspaceId]);
    $import = DataImport::factory()->create(['legal_entity_id' => $company->id, 'uploaded_by_user_id' => $user->id]);
    $billing = storedNotice($user, SubscriptionActivated::class, ['subscription_public_id' => $subscription->public_id]);
    $elsewhere = storedNotice($user, SubscriptionActivated::class, ['subscription_public_id' => $foreign->public_id]);
    $imported = storedNotice($user, DataImportCompleted::class, ['import_public_id' => $import->public_id]);
    $support = storedNotice($user, AccountAccessedBySupport::class, ['reason' => 'private']);

    $this->actingAs($user)->from(route('notifications.index'));
    $this->post(route('notifications.read', $billing->id))->assertRedirect(route('billing.show'));
    $this->post(route('notifications.read', $elsewhere->id))->assertRedirect(route('notifications.index'));
    $this->post(route('notifications.read', $imported->id))->assertRedirect(route('imports.index', ['import' => $import->public_id]));
    $this->post(route('notifications.read', $support->id))->assertRedirect(route('settings.security'));
    expect(DataImportCompleted::fromModel($import)->toArray($user)['workspace_id'])->toBe($workspaceId);
});

test('explicit presentation wins and notification filters leave the bell and other companies alone', function () {
    $user = User::factory()->withWorkspace()->create();
    $other = storedNotice($user, SubscriptionActivated::class, [
        'workspace_id' => $user->current_workspace_id + 100, 'topic' => 'billing_activity', 'title' => 'Other company',
    ]);
    $saved = storedNotice($user, SubscriptionActivated::class, [
        'title' => 'O seu plano foi renovado', 'topic' => 'billing_activity',
        'body' => 'Mensagem original', 'url' => route('notifications.index'), 'tone' => 'warning',
    ]);
    $this->actingAs($user)->get(route('notifications.index', ['tema' => 'billing_activity']))
        ->assertOk()->assertDontSee('Other company')
        ->assertInertia(fn (Assert $page) => $page->where('notifications.total', 1));
    $this->get(route('notifications.index', ['tema' => 'stock_low']))
        ->assertOk()->assertDontSee('Other company')
        ->assertInertia(fn (Assert $page) => $page
            ->where('notifications.total', 0)
            ->where('notifications.unread', 1)
            ->where('notifications.recent.0.title', 'O seu plano foi renovado')
            ->where('notifications.recent.0.body', 'Mensagem original')
            ->where('notifications.recent.0.tone', 'warning'));
    $this->post(route('notifications.read', $saved->id))->assertRedirect(route('notifications.index'));
    $this->post(route('notifications.read', $other->id))->assertNotFound();
    expect($other->refresh()->read_at)->toBeNull();
});

test('missing, blank and placeholder titles use the event or topic without exposing raw metadata', function () {
    $user = User::factory()->withWorkspace()->create();
    $feed = app(NotificationFeed::class);
    foreach ([null, '   ', 'Notificação', ['internal']] as $title) {
        $notice = storedNotice($user, 'old', ['topic' => 'stock_low', 'title' => $title, 'body' => 'Encomende papel.']);
        expect($feed->present($notice)['title'])->toBe(NotificationTopic::StockLow->label())
            ->and($feed->present($notice)['body'])->toBe('Encomende papel.');
    }

    $empty = storedNotice($user, 'unknown', ['type' => 'internal_token', 'reason' => 'not for display']);
    $copy = $feed->present($empty);
    expect($copy['title'])->toBe('Actualização da conta')
        ->and($copy['body'])->toBe('')
        ->and($copy['url'])->toBeNull();
});
