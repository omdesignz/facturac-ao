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
    $this->getJson(route('mobile.v1.recurring.index'))->assertOk()->assertJsonPath('meta.can_create', true);
    $this->getJson(route('mobile.v1.recurring.setup'))->assertOk()
        ->assertJsonPath('data.customer_search', false)
        ->assertJsonPath('data.can_manage', true)->assertJsonPath('data.customers.0.value', $this->client->public_id)
        ->assertJsonPath('data.establishments.0.value', $this->company['establishment']->public_id)
        ->assertJsonPath('data.configuration', null);
    $id = $this->postJson($this->createUrl, $this->newProfile)->assertOk()
        ->assertJsonPath('data.estimated_total_minor', 17100)->assertJsonPath('data.can_edit', true)->json('data.public_id');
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

test('large companies retain the active selection and can search without transferring the full directory', function () {
    $entity = $this->company['legalEntity'];
    $attributes = ['workspace_id' => $entity->workspace_id, 'legal_entity_id' => $entity->id, 'is_active' => true];
    $this->client->update(['name' => 'Zed']);
    $id = $this->postJson($this->createUrl, $this->newProfile)->assertOk()->json('data.public_id');
    Customer::factory()->count(29)->create(['name' => 'Acme'] + $attributes);
    Customer::factory()->create(['name' => 'Zed inactivo', 'is_active' => false] + $attributes);
    $this->getJson(route('mobile.v1.recurring.setup'))->assertOk()
        ->assertJsonCount(25, 'data.customers')->assertJsonPath('data.customer_search', true);
    $this->getJson(route('mobile.v1.recurring.setup', ['profile' => $id]))->assertOk()
        ->assertJsonPath('data.customers.25.value', $this->client->public_id);
    $this->getJson(route('mobile.v1.customers.index', ['q' => 'Zed', 'only_active' => 1]))->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.public_id', $this->client->public_id);

    Sanctum::actingAs(posMember($this->company, WorkspaceRole::Viewer), [SignInMobileDevice::TOKEN_ABILITY]);
    $this->getJson(route('mobile.v1.recurring.index'))->assertOk()->assertJsonPath('meta.can_create', false);
    $this->getJson(route('mobile.v1.recurring.show', $id))->assertOk()->assertJsonPath('data.can_edit', false);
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

test('mobile recurring schedules reject VAT from another regime before saving', function (): void {
    $this->company['legalEntity']->update(['tax_regime' => 'simplified']);
    $this->postJson($this->createUrl, $this->newProfile)->assertUnprocessable()->assertJsonValidationErrors('lines.0.tax_percentage');
    $profile = $this->newProfile;
    $profile['client_key'] = (string) Str::uuid();
    $profile['lines'][0] = [...$profile['lines'][0], 'tax_code' => 'ISE', 'tax_percentage' => '0', 'tax_exemption_code' => 'M00'];
    $this->postJson($this->createUrl, $profile)->assertOk()->assertJsonPath('data.estimated_total_minor', 15000);
});
