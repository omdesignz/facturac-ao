<?php

use App\AgentAbility;
use App\Models\AgentClient;
use App\Models\AgentConnection;
use App\Models\AgentTask;
use App\Models\CatalogueItem;
use App\Models\Customer;
use App\Models\Establishment;
use App\Models\Expense;
use App\Models\ExpenseItem;
use App\Models\FiscalDocument;
use App\Models\LegalEntity;
use App\Models\Quote;
use App\Models\StockLevel;
use App\Models\Supplier;
use App\Models\SupplyItem;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use App\QuoteStatus;
use App\WorkspaceRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Mail::fake();
    config(['app.url' => 'https://facturac.test', 'inertia.ssr.enabled' => false, 'integrations.agents_enabled' => true]);
    $this->grant = AgentConnection::factory()->create(['abilities' => array_column(AgentAbility::cases(), 'value')]);
    $this->owner = User::findOrFail($this->grant->user_id);
    $this->company = LegalEntity::findOrFail($this->grant->legal_entity_id);
    $this->scope = ['workspace_id' => $this->company->workspace_id, 'legal_entity_id' => $this->company->id];
    $this->place = Establishment::factory()->headOffice()->create($this->scope);
    $this->customer = Customer::factory()->create([...$this->scope, 'name' => 'Armazém de teste', 'is_active' => true, 'email' => 'hidden@example.test']);
    $this->item = CatalogueItem::factory()->tracked(1000)->create([...$this->scope, 'unit_of_measure' => 'UN', 'unit_price_minor' => 10000, 'name' => 'Cabo azul']);
    $secret = bin2hex(random_bytes(40));
    DB::table('agent_credentials')->insert([
        'digest' => hash('sha256', $secret), 'agent_connection_id' => $this->grant->id, 'kind' => 'access', 'expires_at' => now()->addMinutes(15),
    ]);
    $this->headers = ['Authorization' => 'Bearer fcmcp_'.$secret];
    $this->rpc = fn (string $method, array $params = [], array $headers = []) => $this->postJson('/mcp',
        ['id' => 42, 'jsonrpc' => '2.0', 'method' => $method, 'params' => $params], [...$this->headers, ...$headers]);
    $this->tool = fn (string $name, array $args = []) => ($this->rpc)('tools/call', ['name' => $name, 'arguments' => $args]);
    $this->ownerSession = function (): void {
        $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time(), config('work_session.started_at_key') => time()]);
    };
    $this->quoteInput = ['request_id' => 'teste-01', 'customer_id' => $this->customer->public_id, 'days' => 15, 'lines' => [['item_id' => $this->item->public_id, 'quantity' => '2']]];
    $this->newCustomer = ['request_id' => 'cliente-01', 'name' => 'Armazém da Praia', 'nif' => '5000000066'];
});

test('the HTTP protocol advertises only selected tools and fails closed on unknown tools and browser origins', function (): void {
    ($this->rpc)('initialize', ['protocolVersion' => '2025-11-25', 'capabilities' => new stdClass, 'clientInfo' => ['name' => 'Local test', 'version' => '1.0']])
        ->assertOk()->assertJsonPath('result.serverInfo.name', 'Facturac');
    $tools = ($this->rpc)('tools/list')->assertOk()->assertJsonCount(14, 'result.tools')->json('result.tools');
    foreach ($tools as $tool) {
        expect($tool['inputSchema']['additionalProperties'])->toBeFalse()
            ->and($tool['annotations']['readOnlyHint'])->toBe(AgentAbility::from($tool['name'])->mode() === 'read')
            ->and($tool['annotations']['openWorldHint'])->toBeFalse();
    }
    $this->grant->update(['abilities' => ['company_profile']]);
    ($this->rpc)('tools/list')->assertJsonCount(1, 'result.tools')->assertJsonPath('result.tools.0.name', 'company_profile');
    ($this->tool)('company_profile')->assertOk()->assertJsonPath('result.structuredContent.nif', $this->company->tax_identification_number);
    ($this->tool)('company_profile', ['workspace_id' => 99])->assertJsonPath('result.isError', true);
    foreach (['issue_invoice', 'accept_invoice', 'move_stock', 'send_invitation', 'record_payment', 'list_expenses', 'create_quote_draft'] as $name) {
        ($this->tool)($name)->assertBadRequest()->assertJsonPath('error.code', -32602);
    }
    ($this->rpc)('tools/list', [], ['Origin' => 'https://foreign.example'])->assertForbidden();
    ($this->rpc)('tools/list', [], ['Authorization' => 'Bearer unrelated'])->assertUnauthorized();
    $this->assertDatabaseCount('fiscal_documents', 0)->assertDatabaseCount('agent_tasks', 0)->assertDatabaseCount('quotes', 0);
});

test('production reporting excludes sandbox, drafts and foreign data and never includes NIFs, notes or contacts', function (): void {
    $other = AgentConnection::factory()->create();
    $foreign = ['workspace_id' => $other->workspace_id, 'legal_entity_id' => $other->legal_entity_id];
    Customer::factory()->create([...$foreign, 'name' => 'Armazém privado']);
    CatalogueItem::factory()->create([...$foreign, 'name' => 'Cabo privado']);
    $invoice = FiscalDocument::factory()->issued()->create([...$this->scope, 'environment' => 'production', 'establishment_id' => $this->place->id,
        'customer_id' => $this->customer->id, 'customer_name' => $this->customer->name, 'gross_total_minor' => 11400, 'notes' => 'secret note']);
    FiscalDocument::factory()->create([...$this->scope, 'environment' => 'production', 'establishment_id' => $this->place->id]);
    FiscalDocument::factory()->issued()->create([...$this->scope, 'establishment_id' => $this->place->id]);
    FiscalDocument::factory()->issued()->create([...$foreign, 'environment' => 'production']);
    ($this->tool)('sales_summary')->assertJsonPath('result.structuredContent.totals.0.billed_minor', '11400')
        ->assertJsonPath('result.structuredContent.totals.0.by_type.0.documents', 1)
        ->assertJsonPath('result.structuredContent.totals.0.by_type.0.gross_minor', '11400');
    ($this->tool)('list_documents')->assertJsonCount(1, 'result.structuredContent.items')
        ->assertJsonPath('result.structuredContent.items.0.document_no', $invoice->document_no)
        ->assertDontSee('secret note')->assertDontSee($invoice->customer_tax_identification_number);
    ($this->tool)('outstanding_invoices')->assertJsonCount(1, 'result.structuredContent.items')
        ->assertJsonPath('result.structuredContent.items.0.outstanding_minor', '11400');
    ($this->tool)('find_customers', ['search' => 'Armaz'])->assertJsonCount(1, 'result.structuredContent.items')
        ->assertJsonPath('result.structuredContent.items.0.id', $this->customer->public_id)->assertDontSee('hidden@example.test')
        ->assertDontSee($this->customer->tax_identification_number);
    ($this->tool)('find_catalogue_items', ['search' => 'Cabo'])->assertJsonCount(1, 'result.structuredContent.items')
        ->assertJsonPath('result.structuredContent.items.0.id', $this->item->public_id)
        ->assertJsonPath('result.structuredContent.items.0.unit_price_minor', (string) $this->item->unit_price_minor);
    ($this->tool)('list_quotes')->assertJsonCount(0, 'result.structuredContent.items');
    ($this->tool)('find_customers', ['search' => '%%'])->assertJsonPath('result.isError', true);
    ($this->tool)('list_documents', ['month' => '2026-13'])->assertJsonPath('result.isError', true);
    ($this->tool)('list_documents', ['environment' => 'homologation'])->assertJsonPath('result.isError', true);
    $this->owner->forceFill(['current_workspace_id' => $other->workspace_id])->save();
    ($this->tool)('company_profile')->assertJsonPath('result.structuredContent.nif', $this->company->tax_identification_number);
    Http::assertNothingSent();
});

test('stock and supply tools keep money and units exact and cannot fetch private evidence', function (): void {
    $supplier = Supplier::factory()->create([...$this->scope, 'name' => 'Loja de Cabos']);
    $expense = Expense::factory()->create(['supplier_id' => $supplier->id, 'note' => 'Anexo privado']);
    $supply = SupplyItem::factory()->create([...$this->scope, 'name' => 'Cabo azul', 'unit' => 'UN']);
    ExpenseItem::factory()->create(['expense_id' => $expense->id, 'supply_item_id' => $supply->id]);
    StockLevel::query()->create([...$this->scope, 'catalogue_item_id' => $this->item->id, 'establishment_id' => $this->place->id,
        'quantity_units' => 250, 'quantity_scale' => 3, 'average_cost_micros' => 0]);
    ($this->tool)('low_stock')->assertJsonPath('result.structuredContent.items.0.quantity_units', 250);
    ($this->tool)('compare_purchase_prices', ['search' => 'Cabo'])->assertJsonPath('result.structuredContent.items.0.unit_net_minor', '5000')
        ->assertJsonPath('result.structuredContent.items.0.supplier', $supplier->name);
    ($this->tool)('find_suppliers', ['search' => 'Loja'])->assertJsonCount(1, 'result.structuredContent.items')->assertDontSee($supplier->tax_identification_number);
    ($this->tool)('list_expenses')->assertJsonPath('result.structuredContent.items.0.gross_total_minor', '11400')
        ->assertDontSee('Anexo privado')->assertDontSee($supplier->tax_identification_number);
    ($this->tool)('list_expenses', ['attachment' => 1])->assertJsonPath('result.isError', true);
    $this->assertDatabaseCount('stock_movements', 0);
});

test('only an explicitly granted direct action can create one unsent non-fiscal quote draft', function (): void {
    $input = $this->quoteInput;
    foreach (['issue' => true, 'send' => true, 'unit_price_minor' => 1, 'tax' => 0, 'workspace_id' => 2] as $key => $value) {
        ($this->tool)('create_quote_draft', [...$input, $key => $value])->assertJsonPath('result.isError', true);
    }
    $other = Customer::factory()->create();
    ($this->tool)('create_quote_draft', [...$input, 'customer_id' => $other->public_id])->assertJsonPath('result.isError', true);
    $this->assertDatabaseCount('agent_tasks', 0)->assertDatabaseCount('quotes', 0);
    $result = ($this->tool)('create_quote_draft', $input)->assertJsonPath('result.isError', false)->json('result.structuredContent');
    expect($result['state'])->toBe('completed')->and($result['sent'])->toBeFalse()->and($result['document_issued'])->toBeFalse();
    ($this->tool)('create_quote_draft', $input)->assertJsonPath('result.structuredContent.task_id', $result['task_id']);
    ($this->tool)('create_quote_draft', [...$input, 'days' => 30])->assertJsonPath('result.isError', true);
    $quote = Quote::sole();
    expect($quote->gross_total_minor)->toBe(22800)->and($quote->status)->toBe(QuoteStatus::Draft)->and($quote->sent_at)->toBeNull();
    $this->assertDatabaseCount('fiscal_documents', 0)->assertDatabaseCount('stock_movements', 0);
    Http::assertNothingSent();
    Mail::assertNothingSent();
});

test('proposals are private and encrypted, and a manager must approve in Facturac', function (): void {
    ($this->tool)('prepare_customer', $this->newCustomer)->assertJsonPath('result.structuredContent.state', 'pending');
    $task = AgentTask::sole();
    expect(DB::table('agent_tasks')->value('payload'))->not->toContain('Armazém', '5000000066')
        ->and(json_encode(Activity::query()->where('log_name', 'agents')->get()))->not->toContain('5000000066');
    $this->assertDatabaseCount('customers', 1);
    $this->actingAs(User::factory()->withWorkspace()->create())->get(route('agents.tasks.show', $task))->assertRedirect();
    ($this->ownerSession)();
    $this->get(route('agents.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('Settings/Agents', false)
        ->has('connections', 1)->has('pending', 1)->has('activity', 1)->missing('connections.0.identity_hash'));
    $this->get(route('agents.tasks.show', $task))->assertOk()->assertInertia(fn (Assert $page) => $page->component('Settings/AgentTask', false)->where('task.review.name', $this->newCustomer['name']));
    $this->post(route('agents.tasks.decide', $task), ['decision' => 'approve'])->assertSessionHasErrors('confirmed');
    $this->post(route('agents.tasks.decide', $task), ['decision' => 'approve', 'confirmed' => true])->assertRedirect(route('agents.index'));
    $this->post(route('agents.tasks.decide', $task), ['decision' => 'approve', 'confirmed' => true])->assertGone();
    expect($task->refresh()->payload)->toBeNull()->and($task->state)->toBe('completed');
    $this->assertDatabaseCount('customers', 2)->assertDatabaseHas('customers', ['tax_identification_number' => '5000000066', 'auto_send_documents' => false]);
    Mail::assertNothingSent();
    Http::assertNothingSent();
});

test('a quote proposal cannot change price between review and approval and can be rejected without a write', function (): void {
    ($this->tool)('prepare_quote', $this->quoteInput)->assertJsonPath('result.structuredContent.state', 'pending');
    $task = AgentTask::sole();
    ($this->ownerSession)();
    $this->item->update(['unit_price_minor' => 11000]);
    $this->post(route('agents.tasks.decide', $task), ['decision' => 'approve', 'confirmed' => true])->assertSessionHasErrors('task');
    $this->post(route('agents.tasks.decide', $task), ['decision' => 'reject', 'confirmed' => true])->assertRedirect(route('agents.index'));
    expect($task->refresh()->payload)->toBeNull()->and($task->state)->toBe('rejected');
    $this->assertDatabaseCount('quotes', 0)->assertDatabaseCount('fiscal_documents', 0);
});

test('revocation cancels the proposal and immediately blocks the bearer', function (): void {
    ($this->tool)('prepare_quote', $this->quoteInput)->assertJsonPath('result.structuredContent.state', 'pending');
    ($this->ownerSession)();
    $this->delete(route('agents.destroy', $this->grant))->assertRedirect(route('agents.index'));
    expect(AgentTask::sole()->state)->toBe('cancelled')->and(AgentTask::sole()->payload)->toBeNull();
    ($this->rpc)('tools/list')->assertUnauthorized();
    $this->assertDatabaseCount('quotes', 0);
});

test('delegated access is verified again on every call', function (string $change): void {
    match ($change) {
        'membership' => WorkspaceMembership::whereKey($this->grant->workspace_membership_id)->update(['is_active' => false]),
        'role' => WorkspaceMembership::whereKey($this->grant->workspace_membership_id)->update(['role' => WorkspaceRole::Viewer->value]),
        'mfa' => $this->owner->forceFill(['two_factor_confirmed_at' => null])->save(),
        'password' => $this->owner->forceFill(['password' => 'changed-very-long-password'])->save(),
        'nif' => $this->company->update(['tax_identification_number' => '5001000001']),
        'expiry' => $this->grant->update(['expires_at' => now()->subMinute()]),
        'plan' => Workspace::query()->whereKey($this->grant->workspace_id)->update(['created_at' => now()->subMonths(3)]),
        'token' => DB::table('agent_credentials')->update(['expires_at' => now()->subMinute()]),
    };
    ($this->rpc)('tools/list')->assertUnauthorized();
})->with(['membership', 'role', 'mfa', 'password', 'nif', 'expiry', 'plan', 'token']);

test('an approved proposal saves exactly the quote reviewed and has no fiscal or customer-facing effects', function (): void {
    $second = CatalogueItem::factory()->create([...$this->scope, 'unit_price_minor' => 1200]);
    $input = $this->quoteInput;
    $input['lines'][] = ['quantity' => '1', 'item_id' => $second->public_id];
    ($this->tool)('prepare_quote', $input)->assertJsonPath('result.structuredContent.review_required', true);
    $task = AgentTask::sole();
    $review = $task->payload['review'];
    expect($review['lines'][0]['tax_percentage'])->toBeString()->and($review['lines'][0]['quantity'])->toBeString();
    ($this->tool)('prepare_quote', [...$input, 'lines' => array_reverse($input['lines'])])->assertJsonPath('result.isError', true);
    ($this->ownerSession)();
    $this->post(route('agents.tasks.decide', $task), ['decision' => 'approve', 'confirmed' => true])->assertRedirect(route('agents.index'));
    $result = Quote::sole();
    expect($result->status)->toBe(QuoteStatus::Draft)->and($result->gross_total_minor)->toBe($review['gross_total_minor']);
    expect($task->refresh()->state)->toBe('completed')->and($task->payload)->toBeNull();
    ($this->tool)('prepare_quote', $input)->assertJsonPath('result.structuredContent.state', 'completed')
        ->assertJsonPath('result.structuredContent.review_required', false);
    $this->assertDatabaseCount('quotes', 1)->assertDatabaseCount('stock_movements', 0)->assertDatabaseCount('fiscal_documents', 0);
    Http::assertNothingSent();
    Mail::assertNothingSent();
});

test('expired proposals immediately stop working and pruning scrubs private data without losing active connections', function (): void {
    ($this->tool)('prepare_customer', $this->newCustomer)->assertJsonPath('result.structuredContent.review_required', true);
    $task = AgentTask::sole();
    $task->update(['expires_at' => now()->subMinute()]);
    $old = AgentConnection::factory()->create(['connected_at' => null, 'created_at' => now()->subDay()]);
    $this->grant->client->forceFill(['created_at' => now()->subDays(60)])->save();
    $unused = AgentClient::factory()->create(['created_at' => now()->subDays(60)]);
    DB::table('agent_credentials')->insert(['digest' => hash('sha256', 'expired'), 'agent_connection_id' => $this->grant->id, 'kind' => 'code', 'expires_at' => now()->subMinute()]);
    ($this->ownerSession)();
    $this->get(route('agents.tasks.show', $task))->assertGone();
    $this->post(route('agents.tasks.decide', $task), ['decision' => 'approve', 'confirmed' => true])->assertGone();
    $this->artisan('agents:prune')->assertSuccessful();
    expect($task->refresh()->payload)->toBeNull()->and($task->state)->toBe('expired');
    $this->assertModelMissing($old)->assertModelMissing($unused)->assertModelExists($this->grant)->assertModelExists($this->grant->client);
    $this->assertDatabaseCount('agent_credentials', 1)->assertDatabaseCount('customers', 1);
    ($this->tool)('prepare_customer', $this->newCustomer)->assertJsonPath('result.structuredContent.state', 'expired');
});

test('removing a read permission immediately removes dependent writes and only their pending proposals', function (): void {
    ($this->tool)('prepare_quote', $this->quoteInput)->assertJsonPath('result.structuredContent.review_required', true);
    ($this->tool)('prepare_customer', $this->newCustomer)->assertJsonPath('result.structuredContent.review_required', true);
    ($this->ownerSession)();
    $route = route('agents.removePermission', ['connection' => $this->grant, 'ability' => 'find_catalogue_items']);
    $this->delete($route)->assertRedirect(route('agents.index'));
    $this->delete($route)->assertNotFound();
    expect($this->grant->refresh()->abilities)->not->toContain('prepare_quote', 'find_catalogue_items', 'create_quote_draft')
        ->and($this->grant->abilities)->toContain('find_customers', 'prepare_customer');
    $this->assertDatabaseHas('agent_tasks', ['ability' => 'prepare_quote', 'state' => 'cancelled', 'payload' => null])
        ->assertDatabaseHas('agent_tasks', ['ability' => 'prepare_customer', 'state' => 'pending']);
    $tools = ($this->rpc)('tools/list')->assertOk()->json('result.tools');
    expect(array_column($tools, 'name'))->not->toContain('find_catalogue_items', 'create_quote_draft', 'prepare_quote');
    ($this->tool)('create_quote_draft', $this->quoteInput)->assertBadRequest();
    ($this->tool)('find_customers', ['search' => 'Armazém'])->assertOk()->assertJsonCount(1, 'result.structuredContent.items');
    $this->assertDatabaseCount('quotes', 0);
});

test('managers cannot read, revoke or narrow access for other companies', function (): void {
    ($this->tool)('prepare_customer', $this->newCustomer)->assertJsonPath('result.structuredContent.review_required', true);
    $task = AgentTask::sole();
    $other = AgentConnection::factory()->create();
    $this->actingAs(User::findOrFail($other->user_id))->withSession(['auth.password_confirmed_at' => time(), config('work_session.started_at_key') => time()]);
    $this->delete(route('agents.removePermission', ['connection' => $this->grant, 'ability' => 'find_catalogue_items']))->assertNotFound();
    $this->delete(route('agents.destroy', $this->grant))->assertNotFound();
    $this->get(route('agents.tasks.show', $task))->assertNotFound();
    $this->post(route('agents.tasks.decide', $task), ['decision' => 'approve', 'confirmed' => true])->assertNotFound();
    $this->get(route('agents.index'))->assertInertia(fn (Assert $page) => $page->has('pending', 0)->has('connections', 1)->has('activity', 0));
    expect($this->grant->refresh()->revoked_at)->toBeNull()->and($task->refresh()->state)->toBe('pending');
});
