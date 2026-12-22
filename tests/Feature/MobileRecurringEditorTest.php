<?php

use App\Actions\SignInMobileDevice;
use App\Models\Customer;
use App\Models\FiscalDocument;
use App\Models\RecurringInvoice;
use App\WorkspaceRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

require_once __DIR__.'/../PosFixtures.php';

beforeEach(function () {
    Http::preventStrayRequests();
    Notification::fake();
    $this->company = posCompany();
    $entity = $this->company['legalEntity'];
    $this->client = Customer::factory()->create(['workspace_id' => $entity->workspace_id, 'legal_entity_id' => $entity->id, 'is_active' => true]);
    $this->withHeader('X-Company', $entity->workspace->public_id);
    Sanctum::actingAs($this->company['owner'], [SignInMobileDevice::TOKEN_ABILITY]);
    $this->newProfile = [
        'name' => 'Manutenção', 'client_key' => (string) Str::uuid(),
        'customer_public_id' => $this->client->public_id, 'establishment_public_id' => $this->company['establishment']->public_id,
        'document_type' => 'FT', 'frequency' => 'monthly', 'starts_on' => now()->addWeek()->toDateString(), 'ends_on' => null, 'is_active' => true, 'auto_issue' => false,
        'notes' => null, 'lines' => [['product_description' => 'Serviço', 'unit_of_measure' => 'UN', 'quantity' => '1.2500', 'unit_price' => '120.00', 'tax_type' => 'IVA', 'tax_code' => 'NOR', 'tax_percentage' => '14', 'tax_exemption_code' => null]],
    ];
    $this->createUrl = route('mobile.v1.recurring.store');
});

test('the mobile schedule carries exact fractions and never re-bills when edited or retried', function () {
    $this->getJson(route('mobile.v1.recurring.setup'))->assertOk()
        ->assertJsonPath('data.can_manage', true)->assertJsonPath('data.customers.0.value', $this->client->public_id)
        ->assertJsonPath('data.establishments.0.value', $this->company['establishment']->public_id)
        ->assertJsonPath('data.configuration', null);
    $id = $this->postJson($this->createUrl, $this->newProfile)->assertOk()
        ->assertJsonPath('data.estimated_total_minor', 17100)->json('data.public_id');
    $this->postJson($this->createUrl, $this->newProfile)->assertOk()->assertJsonPath('data.public_id', $id);
    $this->postJson($this->createUrl, ['name' => 'Outra'] + $this->newProfile)->assertJsonValidationErrors('client_key');
    $config = $this->getJson(route('mobile.v1.recurring.setup', ['profile' => $id]))->assertOk()->json('data.configuration');
    $edit = ['name' => 'Manutenção anual', 'change_key' => (string) Str::uuid(), 'starts_on' => now()->addMonth()->toDateString()] + $config;
    $url = route('mobile.v1.recurring.update', $id);
    $this->putJson($url, $edit)->assertOk()->assertJsonPath('data.name', 'Manutenção anual')->assertJsonPath('data.estimated_total_minor', 17100);
    $this->putJson($url, $edit)->assertOk();
    $this->putJson($url, ['change_key' => (string) Str::uuid(), 'name' => 'Outra'] + $edit)->assertConflict()->assertJsonPath('error.code', 'RECURRING_CONFIGURATION_CHANGED');
    expect(RecurringInvoice::sole()->next_run_on->toDateString())->toBe($this->newProfile['starts_on']);
    expect(FiscalDocument::count())->toBe(0);
});

test('a standing approval requires identity and a replay does not extend it', function () {
    $auto = ['auto_issue' => true] + $this->newProfile;
    $this->postJson($this->createUrl, $auto)->assertJsonValidationErrors('password');
    $this->postJson($this->createUrl, ['password' => 'wrong'] + $auto)->assertUnprocessable();
    $this->assertDatabaseCount('recurring_invoices', 0);
    $request = ['password' => 'password'] + $auto;
    $this->postJson($this->createUrl, $request)->assertOk()->assertJsonPath('data.auto_issue', true);
    $expires = DB::table('recurring_approvals')->sole()->expires_at;
    $this->travel(2)->hours();
    $this->postJson($this->createUrl, $request)->assertOk();
    expect(DB::table('recurring_approvals')->sole()->expires_at)->toBe($expires);
    $this->assertDatabaseCount('fiscal_documents', 0);
});

test('unavailable customers and readers cannot save a schedule', function () {
    $foreign = Customer::factory()->create();
    $this->postJson($this->createUrl, ['customer_public_id' => $foreign->public_id] + $this->newProfile)->assertJsonValidationErrors('customer_public_id');
    Sanctum::actingAs(posMember($this->company, WorkspaceRole::Viewer), [SignInMobileDevice::TOKEN_ABILITY]);
    $this->getJson(route('mobile.v1.recurring.setup'))->assertOk()->assertJsonPath('data.can_manage', false)->assertJsonCount(0, 'data.customers');
    $this->postJson($this->createUrl, $this->newProfile)->assertForbidden();
    $this->assertDatabaseCount('recurring_invoices', 0);
});
