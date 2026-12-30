<?php

use App\Actions\ImportReceivedInvoices;
use App\Actions\SignInMobileDevice;
use App\Models\Expense;
use App\Models\LegalEntity;
use App\Models\Supplier;
use App\Models\User;
use App\WorkspaceRole;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Fortify\Fortify;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->user = User::factory()->withWorkspace()->create();
    $this->company = LegalEntity::factory()->configured()->create([
        'workspace_id' => $this->user->current_workspace_id, 'tax_identification_number' => '5000000099',
    ]);
    $this->workspace = $this->company->workspace->public_id;
    $this->list = route('mobile.v1.suppliers.index');
    $this->create = route('mobile.v1.suppliers.store');
    $this->payload = ['company' => $this->company->public_id, 'name' => '  Oficina   da Ilha ', 'nif' => '000 000 001-la-123'];
    $this->token = $this->user->createToken('test phone', [SignInMobileDevice::TOKEN_ABILITY])->plainTextToken;
});

afterEach(function (): void {
    Http::assertNothingSent();
});

test('purchases members add a supplier from a pinned phone and reuse its BI without creating duplicates', function (WorkspaceRole $role): void {
    $this->user->workspaceMemberships()->sole()->update(['role' => $role]);
    $this->withToken($this->token)->withHeader('X-Company', $this->workspace);
    $this->getJson(route('mobile.v1.me'))->assertOk()
        ->assertJsonPath('data.supplier_company_id', $this->company->public_id);

    $this->getJson($this->list)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonCount(0, 'data')->assertJsonPath('meta.total', 0);
    $this->postJson($this->create, $this->payload)->assertCreated()
        ->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('data.name', 'Oficina da Ilha')
        ->assertJsonPath('data.nif', '000000001LA123')->assertJsonPath('data.workspace_public_id', $this->workspace)
        ->assertJsonPath('data.company_public_id', $this->company->public_id);
    $supplier = Supplier::sole();
    $this->getJson($this->list.'?q=000000001la123')->assertOk()
        ->assertJsonPath('meta.company_public_id', $this->company->public_id)
        ->assertJsonPath('meta.workspace_public_id', $this->workspace)
        ->assertJsonPath('data.0.id', $supplier->public_id)
        ->assertJsonPath('data.0.name', 'Oficina da Ilha')->assertJsonPath('data.0.count', 0)
        ->assertJsonPath('data.0.lastDate', null)->assertJsonPath('data.0.totals', []);
    $this->postJson($this->create, [...$this->payload, 'nif' => '000000001LA123', 'name' => 'Outro nome'])
        ->assertUnprocessable()->assertJsonValidationErrors('nif');
    expect(Supplier::sole()->name)->toBe('Oficina da Ilha')
        ->and(Activity::where('event', 'supplier.created')->sole()->causer_id)->toBe($this->user->id);
    $this->assertDatabaseCount('expenses', 0)->assertDatabaseCount('customers', 0)
        ->assertDatabaseCount('stock_movements', 0)->assertDatabaseCount('fiscal_documents', 0);
})->with([WorkspaceRole::Owner, WorkspaceRole::Administrator, WorkspaceRole::Accountant]);

test('a later inbox import recognises a supplier added by phone and updates its purchase totals', function (): void {
    $this->withToken($this->token)->withHeader('X-Company', $this->workspace);
    $this->postJson($this->create, $this->payload)->assertCreated();
    $supplier = Supplier::sole();
    $this->user->forceFill([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('expense-test'),
        'two_factor_confirmed_at' => now(),
    ])->save();
    $row = [
        'supplier' => '000000001la123', 'supplierName' => 'Outro nome', 'number' => 'FT OF/3', 'type' => 'FT',
        'date' => '2026-09-10', 'net' => 10000, 'gross' => 11400, 'tax' => 1400, 'currency' => 'AOA',
        'summary' => false, 'status' => 'N', 'acceptance' => 'V',
    ];
    $import = app(ImportReceivedInvoices::class);
    $preview = $import->prepare($this->company, $this->user, ['lists' => ['RECEBIDAS' => ['rows' => [$row]]]]);
    $expense = $preview['lists']['RECEBIDAS']['rows'][0]['expense'];
    expect($expense['newSupplier'])->toBeFalse();
    $import->execute($this->company, $this->user, [['token' => $expense['token'], 'category' => 'bank']]);
    expect(Expense::sole()->supplier_id)->toBe($supplier->id)->and(Supplier::sole()->name)->toBe('Oficina da Ilha');
    $this->getJson($this->list)->assertOk()->assertJsonPath('data.0.count', 1)
        ->assertJsonPath('data.0.totals.0.gross', '11400')->assertJsonPath('meta.total', 1);
    $this->assertDatabaseCount('stock_movements', 0)->assertDatabaseCount('fiscal_documents', 0);
});

test('permission changes on an existing mobile session take effect before reads and writes', function (): void {
    $this->withToken($this->token)->withHeader('X-Company', $this->workspace);
    $this->getJson($this->list)->assertOk();
    $this->user->workspaceMemberships()->sole()->update(['role' => WorkspaceRole::Viewer]);
    $this->getJson($this->list)->assertForbidden();
    $this->postJson($this->create, $this->payload)->assertForbidden();
    $this->assertDatabaseCount('suppliers', 0);
});

test('a mobile supplier search is paginated, isolated and includes purchases separated by currency', function (): void {
    Supplier::factory()->create(['name' => 'Oficina alheia', 'tax_identification_number' => '5000000018']);
    $this->withToken($this->token)->withHeader('X-Company', $this->workspace);
    $this->postJson($this->create, [...$this->payload, 'nif' => '5000000018'])->assertCreated();
    $supplier = $this->company->suppliers()->sole();
    Supplier::factory()->count(20)->create(['legal_entity_id' => $this->company->id, 'name' => 'Loja do Norte']);
    Expense::factory()->create(['supplier_id' => $supplier->id, 'document_date' => '2026-09-10']);
    Expense::factory()->create(['supplier_id' => $supplier->id, 'currency_code' => 'USD', 'document_date' => '2026-09-13']);
    $this->getJson($this->list.'?page=2')->assertOk()->assertJsonPath('meta.page', 2)
        ->assertJsonPath('meta.total', 21)->assertJsonPath('meta.last_page', 2)->assertJsonCount(1, 'data');
    $this->getJson($this->list.'?q=Oficina')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $supplier->public_id)->assertJsonPath('data.0.count', 2)
        ->assertJsonPath('data.0.lastDate', '2026-09-13')->assertJsonCount(2, 'data.0.totals')
        ->assertJsonPath('data.0.totals.0.currency', 'AOA')->assertJsonPath('data.0.totals.0.gross', '11400')
        ->assertJsonPath('data.0.totals.1.currency', 'USD')->assertJsonMissingPath('data.0.workspace_id')
        ->assertJsonMissingPath('data.0.legal_entity_id')->assertDontSee('Oficina alheia');
});

test('mobile suppliers reject a missing or stale workspace, a stale company and invalid identities', function (): void {
    $this->getJson($this->list)->assertUnauthorized();
    $this->withToken($this->token);
    $this->getJson($this->list)->assertConflict();
    $this->postJson($this->create, $this->payload)->assertConflict();
    $this->withHeader('X-Company', (string) Str::ulid());
    $this->getJson($this->list)->assertConflict();
    $this->postJson($this->create, $this->payload)->assertConflict();
    $this->withHeader('X-Company', $this->workspace);
    $this->postJson($this->create, [...$this->payload, 'company' => (string) Str::ulid()])->assertConflict();
    foreach (['999999999', '0000000000', '9999999999', '5000000099', '000000001LA12', 'ABC'] as $nif) {
        $this->postJson($this->create, [...$this->payload, 'nif' => $nif])
            ->assertUnprocessable()->assertJsonValidationErrors('nif');
    }
    $this->postJson($this->create, [...$this->payload, 'name' => '  '])
        ->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->getJson($this->list.'?page=0')->assertUnprocessable();
    $this->assertDatabaseCount('suppliers', 0);
});

test('read-only and billing roles have no supplier entry or API access', function (WorkspaceRole $role): void {
    $this->user->workspaceMemberships()->sole()->update(['role' => $role]);
    $this->withToken($this->token)->withHeader('X-Company', $this->workspace);
    $this->getJson(route('mobile.v1.me'))->assertOk()->assertJsonPath('data.supplier_company_id', null);
    $this->getJson($this->list)->assertForbidden();
    $this->postJson($this->create, $this->payload)->assertForbidden();
    $this->assertDatabaseCount('suppliers', 0);
})->with([WorkspaceRole::Viewer, WorkspaceRole::Billing]);
