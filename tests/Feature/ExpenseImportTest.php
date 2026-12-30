<?php

use App\Actions\ImportReceivedInvoices;
use App\ExpenseCategory;
use App\Models\Expense;
use App\Models\LegalEntity;
use App\Models\Supplier;
use App\Models\SupplyItem;
use App\Models\User;
use App\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Fortify;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    Http::preventStrayRequests();
    config(['inertia.ssr.enabled' => false]);
    $this->owner = User::factory()->withWorkspace()->create([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('expense-test'), 'two_factor_confirmed_at' => now(),
    ]);
    $this->company = LegalEntity::factory()->configured()->create([
        'workspace_id' => $this->owner->current_workspace_id, 'tax_identification_number' => '5000000099',
    ]);
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()]);
    $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
    $this->row = [
        'supplier' => '5000000018', 'supplierName' => 'Oficina da Ilha', 'number' => 'FT LOJA/3', 'type' => 'FT',
        'date' => '2026-09-10', 'net' => 10000, 'gross' => 11400, 'tax' => 1400, 'currency' => 'AOA',
        'summary' => false, 'status' => 'N', 'acceptance' => 'V',
    ];
    $this->preview = function (array $changes = []): array {
        $inbox = ['lists' => ['RECEBIDAS' => ['rows' => [[...$this->row, ...$changes]]]]];

        return app(ImportReceivedInvoices::class)->prepare($this->company, $this->owner, $inbox)['lists']['RECEBIDAS']['rows'][0]['expense'];
    };
    $this->item = fn (array $changes = []): array => ['token' => ($this->preview)($changes)['token'], 'category' => 'bank'];
    $this->capture = ['confirmed' => true, 'source' => 'photo', 'lines' => [
        ['name' => 'Papel A4', 'unit' => 'un', 'type' => 'product', 'quantity' => '1.125', 'net_minor' => 3750],
        ['name' => 'Transporte', 'unit' => 'H', 'type' => 'service', 'quantity' => '1', 'net_minor' => 6250],
    ]];
    $this->store = fn (array $items) => $this->postJson(route('expenses.store'), ['confirmed' => true, 'items' => $items]);
});

test('purchases members add suppliers before the first expense without registering a buyer or moving stock', function (WorkspaceRole $role): void {
    $this->owner->workspaceMemberships()->sole()->update(['role' => $role]);
    $this->get(route('suppliers.index'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->where('company', $this->company->public_id)->where('canAdd', true)
        ->where('canImport', $role !== WorkspaceRole::Accountant));
    $payload = ['company' => $this->company->public_id, 'name' => '  Oficina   da Ilha ', 'nif' => '000 000 001-la-123'];
    $this->post(route('suppliers.store'), $payload)->assertSessionHasNoErrors()->assertRedirect(route('suppliers.index'));
    $supplier = Supplier::sole();
    expect($supplier->name)->toBe('Oficina da Ilha')->and($supplier->tax_identification_number)->toBe('000000001LA123')
        ->and($supplier->workspace_id)->toBe($this->company->workspace_id)->and($supplier->legal_entity_id)->toBe($this->company->id);
    $this->get(route('suppliers.index'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->where('suppliers.data.0.id', $supplier->public_id)->where('suppliers.data.0.count', 0)
        ->where('suppliers.data.0.lastDate', null)->where('suppliers.data.0.totals', []));
    $this->postJson(route('suppliers.store'), [...$payload, 'nif' => '000000001LA123', 'name' => 'Nome diferente'])
        ->assertUnprocessable()->assertJsonValidationErrors('nif');
    expect(Supplier::sole()->name)->toBe('Oficina da Ilha');
    $entry = Activity::where('event', 'supplier.created')->sole();
    expect($entry->subject_id)->toBe($supplier->id)->and($entry->causer_id)->toBe($this->owner->id)
        ->and($entry->properties->all())->toMatchArray(['workspace_id' => $this->company->workspace_id, 'legal_entity_id' => $this->company->id])
        ->and($entry->properties->all())->not->toHaveKeys(['nif', 'name', 'tax_identification_number']);
    $this->assertDatabaseCount('expenses', 0)->assertDatabaseCount('customers', 0)->assertDatabaseCount('supply_items', 0)
        ->assertDatabaseCount('stock_movements', 0)->assertDatabaseCount('fiscal_documents', 0);
    Http::assertNothingSent();
})->with([WorkspaceRole::Owner, WorkspaceRole::Administrator, WorkspaceRole::Accountant]);

test('a later authorised import reuses the manual supplier only inside the same company', function (): void {
    $other = LegalEntity::factory()->configured()->create();
    $other->suppliers()->create(['workspace_id' => $other->workspace_id, 'name' => 'Outra empresa', 'tax_identification_number' => $this->row['supplier']]);
    $payload = ['company' => $this->company->public_id, 'name' => 'Oficina', 'nif' => $this->row['supplier']];
    $this->post(route('suppliers.store'), $payload)->assertSessionHasNoErrors()->assertRedirect(route('suppliers.index'));
    $supplier = $this->company->suppliers()->sole();
    expect(($this->preview)()['newSupplier'])->toBeFalse();
    ($this->store)([($this->item)()])->assertOk()->assertJsonPath('expenses.0.created', true);
    expect($supplier->fresh()->name)->toBe('Oficina')->and(Expense::sole()->supplier_id)->toBe($supplier->id)
        ->and($other->suppliers()->sole()->name)->toBe('Outra empresa');
    $this->get(route('suppliers.index', ['search' => 'Oficina']))->assertInertia(fn (Assert $p) => $p
        ->where('suppliers.total', 1)->where('suppliers.data.0.count', 1)->where('suppliers.data.0.lastDate', '2026-09-10'));
    Http::assertNothingSent();
});

test('manual supplier creation rejects invalid identities without leaking a company or changing its directory', function (): void {
    $payload = ['company' => $this->company->public_id, 'name' => 'Comércio da Ilha', 'nif' => '5000000018'];
    $url = route('suppliers.store');
    foreach (['999999999', '9999999999', '0000000000', 'abc', '123456789', '5000000099', '000000001-LA-00', []] as $nif) {
        $this->postJson($url, [...$payload, 'nif' => $nif])->assertUnprocessable()->assertJsonValidationErrors(['nif']);
    }
    foreach ([' ', '. .', str_repeat('a', 256), "Nome\u{202e}oculto"] as $name) {
        $this->postJson($url, [...$payload, 'name' => $name])->assertUnprocessable()->assertJsonValidationErrors(['name']);
    }
    $this->postJson($url, [...$payload, 'company' => (string) Str::ulid()])->assertConflict();
    $membership = $this->owner->workspaceMemberships()->sole();
    foreach ([WorkspaceRole::Billing, WorkspaceRole::Viewer] as $role) {
        $membership->update(['role' => $role]);
        $this->postJson($url, $payload)->assertForbidden();
    }
    $membership->update(['role' => WorkspaceRole::Administrator]);
    $this->withSession([(string) config('impersonation.session.impersonator') => $this->owner->id])
        ->postJson($url, $payload)->assertForbidden();
    $this->assertDatabaseCount('suppliers', 0);
    Http::assertNothingSent();
});

test('the same invoice from overlapping pages or a repeated confirmation only creates one purchase', function (): void {
    $one = ($this->item)();
    $two = ($this->item)(['number' => 'loja/0003']);
    $this->assertDatabaseCount('expenses', 0)->assertDatabaseCount('suppliers', 0);
    $response = ($this->store)([$one])->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('expenses.0.created', true);
    $id = $response->json('expenses.0.id');
    ($this->store)([$one])->assertOk()->assertJsonPath('expenses.0.created', false);
    ($this->store)([[...$two, 'category' => 'other']])->assertOk()->assertJsonPath('expenses.0.id', $id)->assertJsonPath('expenses.0.created', false);
    expect(($this->preview)())->toEqual(['state' => 'imported', 'id' => $id]);
    $expense = Expense::sole();
    expect($expense->category)->toBe(ExpenseCategory::Bank)->and($expense->imported_by)->toBe($this->owner->id)
        ->and($expense->gross_total_minor)->toBe(11400)->and($expense->supplier->name)->toBe('Oficina da Ilha');
    $this->assertDatabaseCount('customers', 0)->assertDatabaseCount('suppliers', 1)->assertDatabaseCount('fiscal_documents', 0);
    Http::assertNothingSent();
});

test('same numbers for different suppliers and different types stay separate and missing names can be filled', function (): void {
    ($this->store)([($this->item)(['supplierName' => null])])->assertOk();
    expect(Supplier::sole()->name)->toBeNull();
    $other = ['supplier' => '000000001LA123', 'supplierName' => 'Comércio'];
    $receipt = ['type' => 'FR', 'number' => 'FR LOJA/3'];
    expect(($this->preview)($receipt)['newSupplier'])->toBeFalse();
    ($this->store)([($this->item)($other), ($this->item)($receipt)])->assertOk();
    ($this->store)([($this->item)(['supplierName' => 'Outro nome', 'number' => 'FT LOJA/4'])])->assertOk();
    $this->assertDatabaseCount('expenses', 4)->assertDatabaseCount('suppliers', 2)
        ->assertDatabaseHas('suppliers', ['tax_identification_number' => '5000000018', 'name' => 'Oficina da Ilha']);
});

test('a conflict never changes the original or leaves any part of a batch behind', function (): void {
    $conflict = ['gross' => 11401, 'net' => 10001];
    $stale = ($this->item)($conflict);
    ($this->store)([($this->item)()])->assertOk();
    expect(($this->preview)($conflict)['state'])->toBe('conflict');
    ($this->store)([($this->item)(['supplier' => '5000000021']), $stale])->assertUnprocessable()->assertJsonValidationErrors('items');
    $this->assertDatabaseCount('expenses', 1)->assertDatabaseCount('suppliers', 1);
    expect(Expense::sole()->gross_total_minor)->toBe(11400);
});

test('only eligible received records carry an expense token', function (array $changes): void {
    $result = ($this->preview)($changes);
    expect($result['state'])->toBe('unavailable')->and($result)->not->toHaveKey('token');
})->with([
    'buyer as supplier' => [['supplier' => '5000000099']],
    'generic' => [['supplier' => '9999999999']],
    'missing supplier' => [['supplier' => '']],
    'invalid issuer' => [['supplier' => 'ABC']],
    'missing tax' => [['tax' => null]],
    'partial' => [['summary' => true]],
    'not normal' => [['status' => 'C']],
    'annulled' => [['status' => 'A']],
    'correction' => [['corrects' => 'FT ABC/1']],
    'rejected' => [['acceptance' => 'R']],
    'settlement' => [['type' => 'RG', 'number' => 'RG ABC/2']],
    'credit' => [['type' => 'NC', 'number' => 'NC ABC/2']],
    'invalid number' => [['number' => 'FT /']],
    'totals' => [['gross' => 10000]],
]);

test('duplicates in a listing are held for review and issued and failed listings have no tokens', function (): void {
    $lists = ['EMITIDAS' => ['rows' => [$this->row]], 'RECEBIDAS' => ['rows' => [$this->row, [...$this->row, 'number' => 'LOJA/3']]]];
    $service = app(ImportReceivedInvoices::class);
    $result = $service->prepare($this->company, $this->owner, ['lists' => $lists]);
    expect($result['lists']['EMITIDAS'])->toBe($lists['EMITIDAS']);
    foreach ($result['lists']['RECEBIDAS']['rows'] as $row) {
        expect($row['expense']['state'])->toBe('unavailable')->and($row['expense'])->not->toHaveKey('token');
    }
    $inbox = ['lists' => ['RECEBIDAS' => ['error' => 'Falhou']]];
    expect($service->prepare($this->company, $this->owner, $inbox))->toBe($inbox);
});

test('a client cannot submit hand-written rows, new values, duplicate tokens or an unconfirmed selection', function (): void {
    $item = ($this->item)();
    $this->postJson(route('expenses.store'), ['items' => [$item]])->assertUnprocessable();
    foreach ([
        [], [$this->row], [$item, $item], [$item, ['token' => 'edited', 'category' => 'other']],
        [[...$item, 'gross' => 50]], [[...$item, 'category' => 'fake']], [[...$item, 'token' => 'X'.$item['token']]],
    ] as $invalid) {
        ($this->store)($invalid)->assertUnprocessable();
    }
    $this->travel(21)->minutes();
    ($this->store)([$item])->assertUnprocessable()->assertJsonValidationErrors('items');
    $this->assertDatabaseCount('expenses', 0)->assertDatabaseCount('suppliers', 0);
});

test('an approval cannot be transferred to another company, changed NIF, user or session', function (string $change): void {
    $item = ($this->item)();
    if ($change === 'company') {
        $next = User::factory()->withWorkspace()->create();
        LegalEntity::factory()->configured()->create(['workspace_id' => $next->current_workspace_id]);
        $this->owner->workspaceMemberships()->create(['workspace_id' => $next->current_workspace_id, 'role' => WorkspaceRole::Owner, 'is_active' => true, 'joined_at' => now()]);
        $this->owner->forceFill(['current_workspace_id' => $next->current_workspace_id])->save();
    } elseif ($change === 'nif') {
        $this->company->update(['tax_identification_number' => '5000000088']);
    } elseif ($change === 'actor') {
        $other = User::factory()->create(['two_factor_secret' => Fortify::currentEncrypter()->encrypt('example'), 'two_factor_confirmed_at' => now()]);
        $other->workspaceMemberships()->create(['workspace_id' => $this->company->workspace_id, 'role' => WorkspaceRole::Administrator, 'is_active' => true, 'joined_at' => now()]);
        $this->actingAs($other->forceFill(['current_workspace_id' => $this->company->workspace_id]));
    } else {
        session()->regenerate();
        $this->withCookie(config('session.cookie'), session()->getId());
    }
    ($this->store)([$item])->assertUnprocessable();
    $this->assertDatabaseCount('expenses', 0)->assertDatabaseCount('suppliers', 0);
})->with(['company', 'nif', 'actor', 'session']);

test('purchase access requires the right role and excludes support impersonation', function (): void {
    $item = ($this->item)();
    $membership = $this->owner->workspaceMemberships()->sole();
    foreach ([WorkspaceRole::Billing, WorkspaceRole::Viewer] as $role) {
        $membership->update(['role' => $role]);
        $this->get(route('expenses.index'))->assertForbidden();
        $this->get(route('suppliers.index'))->assertForbidden();
        ($this->store)([$item])->assertForbidden();
    }
    $membership->update(['role' => WorkspaceRole::Accountant]);
    $this->get(route('suppliers.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('canImport', false));
    ($this->store)([$item])->assertForbidden();
    $membership->update(['role' => WorkspaceRole::Administrator]);
    $this->withSession([(string) config('impersonation.session.impersonator') => $this->owner->id]);
    $this->get(route('expenses.index'))->assertForbidden();
    ($this->store)([$item])->assertForbidden();
    $this->assertDatabaseCount('expenses', 0);
});

test('expense and supplier lists are company-scoped, searchable, filterable and keep currencies apart', function (): void {
    $foreign = Expense::factory()->create();
    ($this->store)([($this->item)(), ($this->item)(['number' => 'FT LOJA/4', 'currency' => 'EUR', 'date' => '2026-09-15'])])->assertOk();
    $supplier = $this->company->suppliers()->sole();
    $this->get(route('suppliers.index', ['search' => 'Ofici']))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('suppliers.total', 1)->where('suppliers.data.0.count', 2)->where('suppliers.data.0.lastDate', '2026-09-15')
        ->has('suppliers.data.0.totals', 2)->where('suppliers.data.0.totals.1.currency', 'EUR'));
    $this->get(route('expenses.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('expenses.total', 2)->where('expenses.data.0.supplier.nif', '5000000018')->has('totals', 2)->where('totals.0.gross', '11400')->where('totals.1.categories.0.category', 'bank')->where('totals.0.tax', '1400')
        ->missing('expenses.data.0.imported_by')->missing('expenses.data.0.supplier.workspace_id'));
    foreach (['Ilha', '50000000', 'LOJA/3'] as $search) {
        $this->get(route('expenses.index', ['search' => $search, 'category' => 'bank', 'from' => '2026-09-10', 'to' => '2026-09-10', 'supplier' => $supplier->public_id]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('expenses.total', 1)->where('expenses.data.0.number', 'FT LOJA/3'));
    }
    $this->get(route('expenses.index', ['supplier' => $foreign->supplier->public_id]))->assertNotFound();
    $this->get(route('expenses.index', ['category' => 'other']))->assertInertia(fn (Assert $page) => $page->where('expenses.total', 0));
    $this->get(route('suppliers.index', ['search' => 'Ausente']))->assertInertia(fn (Assert $page) => $page->where('suppliers.total', 0));
});

test('a confirmation links to exactly the selected purchases and sums only those belonging to the current company', function (): void {
    $old = ($this->item)(['number' => 'FT LOJA/1']);
    ($this->store)([$old])->assertOk();
    $items = [
        ($this->item)(),
        ($this->item)(['number' => 'FT LOJA/4', 'supplier' => '5000000019', 'net' => 13000, 'gross' => 14400]),
    ];
    $selection = ($this->store)($items)->assertOk()->json('expenses.*.id');
    $repeated = ($this->store)($items)->assertOk()->json('expenses.*.id');
    expect($repeated)->toBe($selection)->toHaveCount(2);
    $this->get(route('expenses.index', ['selection' => $selection]))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('filters.selection', $selection)->where('expenses.total', 2)
        ->where('totals.0.gross', '25800')->where('totals.0.tax', '2800')
        ->where('expenses.data.0.number', 'FT LOJA/4')->where('expenses.data.1.number', 'FT LOJA/3'));
    $this->get(route('expenses.index', ['selection' => $selection, 'search' => 'LOJA/4']))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('expenses.total', 1)->where('totals.0.gross', '14400'));
    $foreign = Expense::factory()->create();
    $this->get(route('expenses.index', ['selection' => [$selection[0], $foreign->public_id]]))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('expenses.total', 1)->where('expenses.data.0.id', $selection[0])->where('totals.0.gross', '11400'));
    $this->get(route('expenses.index', ['selection' => [$foreign->public_id]]))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('expenses.total', 0)->has('totals', 0));
    $this->get(route('expenses.index'))->assertInertia(fn (Assert $page) => $page->where('expenses.total', 3));
});

test('a receipt selection is a bounded list of distinct expense identifiers', function (): void {
    $ids = array_map(fn (): string => (string) Str::ulid(), range(1, 11));
    foreach ([$ids, $ids[0], ['one' => $ids[0]], [$ids[0], $ids[0]], ['FT HZ/1'], [$ids[0], '']] as $invalid) {
        $this->getJson(route('expenses.index', ['selection' => $invalid]))->assertUnprocessable();
    }
    foreach (['supplier', 'expense'] as $scope) {
        $this->getJson(route('expenses.index', ['selection' => [$ids[0]], $scope => $ids[1]]))->assertUnprocessable()
            ->assertJsonValidationErrors('selection');
    }
    $this->get(route('expenses.index', ['selection' => array_slice($ids, 0, 10)]))->assertOk();
});

test('edited classifications cannot change a fiscal amount and private notes are encrypted and revision checked', function (): void {
    ($this->store)([($this->item)()])->assertOk();
    $expense = Expense::sole();
    $payload = ['category' => 'technology', 'note' => 'Observação interna', 'gross_total_minor' => 10, 'revision' => 1];
    $this->put(route('expenses.update', $expense), $payload)->assertRedirect();
    expect($expense->refresh()->gross_total_minor)->toBe(11400)->and($expense->category)->toBe(ExpenseCategory::Technology)
        ->and($expense->note)->toBe('Observação interna')->and($expense->toArray())->not->toHaveKey('note')
        ->and(DB::table('expenses')->value('note'))->not->toContain('Observação interna');
    $this->put(route('expenses.update', $expense), $payload)->assertSessionHasNoErrors();
    expect($expense->refresh()->revision)->toBe(2);
    $this->put(route('expenses.update', $expense), [...$payload, 'note' => 'Outra nota'])->assertSessionHasErrors('revision');
    expect($expense->refresh()->note)->toBe('Observação interna');
    $this->put(route('expenses.update', Expense::factory()->create()), $payload)->assertNotFound();
});

test('the database also rejects duplicate suppliers and duplicate supplier documents', function (): void {
    ($this->store)([($this->item)()])->assertOk();
    expect(fn () => DB::transaction(fn () => Supplier::sole()->replicate(['public_id'])->save()))->toThrow(UniqueConstraintViolationException::class);
    expect(fn () => DB::transaction(fn () => Expense::sole()->replicate(['public_id'])->save()))->toThrow(UniqueConstraintViolationException::class);
});

test('an imported invoice subsequently rejected by the buyer links to its original expense for review', function (): void {
    $id = ($this->store)([($this->item)()])->assertOk()->json('expenses.0.id');
    $state = ($this->preview)(['acceptance' => 'R']);
    expect($state['state'])->toBe('conflict')->and($state['id'])->toBe($id)->and($state)->not->toHaveKey('token');
    $this->assertDatabaseCount('expenses', 1)->assertDatabaseCount('suppliers', 1);
});

test('one supplier is reused across a batch even when its BI NIF differs only in case', function (): void {
    $one = ($this->item)(['supplier' => '000000001la123', 'supplierName' => null]);
    $two = ($this->item)(['supplier' => '000000001LA123', 'number' => 'FT LOJA/5', 'supplierName' => 'Serviços de Exemplo']);
    $response = ($this->store)([$one, $two])->assertOk()->assertJsonCount(2, 'expenses')
        ->assertJsonPath('expenses.0.supplier.created', true)
        ->assertJsonPath('expenses.1.supplier.created', false)
        ->assertJsonPath('expenses.0.supplier.name', 'Serviços de Exemplo')
        ->assertJsonPath('expenses.1.supplier.recentCategory', 'bank');
    expect($response->json('expenses.0.supplier.id'))->toBe(Supplier::sole()->public_id)
        ->and($response->json('expenses.1.supplier.id'))->toBe(Supplier::sole()->public_id);
    expect(Supplier::sole()->tax_identification_number)->toBe('000000001LA123')
        ->and(Supplier::sole()->name)->toBe('Serviços de Exemplo');
    ($this->store)([$one, $two])->assertOk()->assertJsonPath('expenses.0.created', false)->assertJsonPath('expenses.1.created', false)
        ->assertJsonPath('expenses.0.supplier.created', false)->assertJsonPath('expenses.1.supplier.created', false);
    $this->assertDatabaseCount('expenses', 2)->assertDatabaseCount('suppliers', 1);
});

test('equivalent supplier references on different pages have a common key and an explicit review deadline', function (): void {
    $this->freezeTime();
    foreach (['FT LOJA/3', 'LOJA/0003', 'loja/3'] as $number) {
        $inbox = ['lists' => ['RECEBIDAS' => ['rows' => [[...$this->row, 'number' => $number]]]]];
        $row = app(ImportReceivedInvoices::class)->prepare($this->company, $this->owner, $inbox)['lists']['RECEBIDAS']['rows'][0];
        expect($row['number'])->toBe($number)
            ->and($row['expenseKey'])->toBe('FT LOJA/3')
            ->and($row['expense']['expiresAt'])->toBe(now()->addMinutes(20)->timestamp);
    }
});

test('an approved preview expires exactly at twenty minutes and a missing second factor stops a fresh import', function (): void {
    $this->freezeTime();
    $item = ($this->item)();
    $this->travel(20)->minutes();
    ($this->store)([$item])->assertUnprocessable()->assertJsonValidationErrors('items');
    $fresh = ($this->item)();
    $this->owner->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();
    ($this->store)([$fresh])->assertRedirect(route('settings.security'))->assertSessionHas('error');
    $this->assertDatabaseCount('expenses', 0)->assertDatabaseCount('suppliers', 0);
});

test('the ten item batch ceiling is enforced before creating suppliers', function (): void {
    $items = array_map(fn (int $number): array => ($this->item)(['number' => 'FT BATCH/'.$number]), range(1, 11));
    ($this->store)($items)->assertUnprocessable()->assertJsonValidationErrors('items');
    $this->assertDatabaseCount('expenses', 0)->assertDatabaseCount('suppliers', 0);
    ($this->store)(array_slice($items, 0, 10))->assertOk()->assertJsonCount(10, 'expenses');
    $this->assertDatabaseCount('expenses', 10)->assertDatabaseCount('suppliers', 1);
});

test('suppliers can be ordered by name, number of expenses or latest invoice while keeping company scope', function (): void {
    $one = ['supplierName' => 'Aurora', 'supplier' => '5000000018'];
    $two = ['supplierName' => 'Beira Mar', 'supplier' => '5000000021', 'date' => '2026-09-11'];
    $three = ['supplierName' => 'Cidade', 'supplier' => '5000000023', 'date' => '2026-09-12'];
    ($this->store)([($this->item)($one), ($this->item)($two), ($this->item)([...$two, 'number' => 'FT LOJA/5']), ($this->item)($three)])->assertOk();
    Expense::factory()->create();
    foreach (['name' => 'Aurora', 'count' => 'Beira Mar', 'recent' => 'Cidade'] as $sort => $name) {
        $this->get(route('suppliers.index', ['sort' => $sort]))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('suppliers.total', 3)->where('sort', $sort)->where('suppliers.data.0.name', $name));
    }
    $this->getJson(route('suppliers.index', ['sort' => 'invalid']))->assertUnprocessable();
});

test('high value purchase summaries reach the browser with every cent intact', function (): void {
    $large = ['net' => 8000000000000000, 'tax' => 1, 'gross' => 8000000000000001];
    ($this->store)([($this->item)($large), ($this->item)([...$large, 'number' => 'FT LOJA/4', 'tax' => 2, 'gross' => 8000000000000002])])->assertOk();
    $this->get(route('expenses.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('totals.0.gross', '16000000000000003')->where('totals.0.tax', '3')->where('totals.0.categories.0.gross', '16000000000000003'));
    $this->get(route('suppliers.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('suppliers.data.0.totals.0.gross', '16000000000000003'));
});

test('the review can reuse just this company’s latest classified purchase from the same NIF without writing or exposing notes', function (): void {
    $foreign = Supplier::factory()->create(['tax_identification_number' => $this->row['supplier']]);
    Expense::factory()->for($foreign)->create(['category' => ExpenseCategory::Other, 'note' => 'Other team note']);
    expect(($this->preview)())->toMatchArray(['newSupplier' => true, 'recentCategory' => null]);
    ($this->store)([($this->item)()])->assertOk();
    $supplier = $this->company->suppliers()->sole();
    Expense::factory()->for($supplier)->create(['document_date' => '2026-09-11', 'category' => ExpenseCategory::Services, 'note' => 'confidential']);
    Expense::factory()->for($supplier)->create(['document_date' => '2026-09-11', 'category' => ExpenseCategory::Technology]);
    Expense::factory()->for($supplier)->create(['document_date' => '2026-09-12']);
    Expense::factory()->for($supplier)->create(['document_date' => '2026-09-08', 'category' => ExpenseCategory::Transport]);
    $next = ['number' => 'FT LOJA/7'];
    $review = ($this->preview)($next);
    expect($review)->toMatchArray(['state' => 'ready', 'newSupplier' => false, 'recentCategory' => 'technology'])
        ->and($review)->not->toHaveKey('note')
        ->and($this->company->expenses()->count())->toBe(5);
    ($this->store)([['token' => $review['token'], 'category' => 'rent']])->assertOk();
    expect($this->company->expenses()->where('document_no', 'FT LOJA/7')->sole()->category)->toBe(ExpenseCategory::Rent);
});

test('quick date filters in purchases use Luanda dates even on the first hour of the year', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-31 23:30:00', 'UTC'));
    $this->get(route('expenses.index'))->assertInertia(fn (Assert $page) => $page->where('today', '2027-01-01'));
});

test('one supplier may reuse a bare series and number for different document types', function (): void {
    $inbox = ['lists' => ['RECEBIDAS' => ['rows' => [
        [...$this->row, 'type' => 'FT', 'number' => 'PORTO/0007'],
        [...$this->row, 'type' => 'FR', 'number' => 'PORTO/0007'],
    ]]]];
    $rows = app(ImportReceivedInvoices::class)->prepare($this->company, $this->owner, $inbox)['lists']['RECEBIDAS']['rows'];
    expect(array_column($rows, 'expenseKey'))->toEqual(['FT PORTO/7', 'FR PORTO/7']);
    ($this->store)(array_map(fn (array $row): array => ['token' => $row['expense']['token'], 'category' => 'services'], $rows))
        ->assertOk()->assertJsonPath('expenses.0.created', true)->assertJsonPath('expenses.1.created', true);
    $this->assertDatabaseCount('suppliers', 1)->assertDatabaseCount('expenses', 2);
    foreach (['FT', 'FR'] as $type) {
        $this->assertDatabaseHas('expenses', ['document_no' => 'PORTO/0007', 'document_type' => $type, 'document_key' => $type.' PORTO/7']);
        expect(($this->preview)(['type' => $type, 'number' => $type.' PORTO/7'])['state'])->toBe('imported');
    }
});

test('the purchase receipt reflects the latest saved classification and the inbox distinguishes local supplier names from directory results', function (): void {
    $one = ($this->item)();
    $two = [...($this->item)(['number' => 'FT LOJA/7', 'date' => '2026-09-11']), 'category' => 'services'];
    $response = ($this->store)([$two, $one])->assertOk()->assertJsonPath('expenses.0.supplier.recentCategory', 'services')
        ->assertJsonPath('expenses.1.supplier.recentCategory', 'services')->assertDontSee('token');
    $supplier = Supplier::sole();
    expect($response->json('expenses.0.supplier.id'))->toBe($supplier->public_id);
    $this->company->expenses()->first()->update(['note' => 'Privado']);
    ($this->store)([$one])->assertOk()->assertJsonPath('expenses.0.created', false)->assertJsonPath('expenses.0.supplier.created', false)
        ->assertDontSee('Privado');
    $first = [...$this->row, 'supplierName' => null];
    $inbox = ['lists' => ['RECEBIDAS' => ['rows' => [$first, [...$first, 'number' => 'FT LOJA/9'], [...$first, 'number' => 'FT LOJA/8', 'status' => 'C']]]]];
    $actual = app(ImportReceivedInvoices::class)->prepare($this->company, $this->owner, $inbox)['lists']['RECEBIDAS']['rows'];
    expect(array_column($actual, 'supplierName'))->toEqual([null, null, null])
        ->and(array_column(array_column($actual, 'expense'), 'supplierLabel'))->toEqual(array_fill(0, 3, $supplier->name))
        ->and($actual[1]['expense']['recentCategory'])->toBe('services');
    $this->assertDatabaseCount('expenses', 2)->assertDatabaseCount('suppliers', 1);
    Http::assertNothingSent();
});

test('reviewing a local invoice records exact purchase prices once and never moves stock', function (string $source): void {
    $payload = [...($this->item)(), 'capture' => [...$this->capture, 'source' => $source]];
    ($this->store)([$payload])->assertOk()->assertJsonPath('expenses.0.created', true)->assertDontSee('Papel');
    ($this->store)([$payload])->assertOk()->assertJsonPath('expenses.0.created', false);
    $expense = Expense::sole();
    expect($expense->item_suggestions)->toBeNull()->and($expense->items_revision)->toBe(2)
        ->and($expense->items()->orderBy('position')->pluck('net_minor')->all())->toBe([3750, 6250])
        ->and($expense->items()->where('position', 1)->sole()->base_milli)->toBe(1125)
        ->and($expense->items()->where('position', 1)->sole()->supplyItem->unit)->toBe('UN')
        ->and($expense->supplier->tax_identification_number)->toBe($this->row['supplier']);
    $payload['capture']['lines'][0]['name'] = 'Outra compra';
    ($this->store)([$payload])->assertUnprocessable();
    $payload['token'] = ($this->item)(['number' => 'FT LOJA/4'])['token'];
    $payload['capture']['lines'][0]['name'] = 'PAPEL  A4';
    ($this->store)([$payload])->assertOk();
    expect(SupplyItem::count())->toBe(2);
    $this->assertDatabaseCount('expense_items', 4)->assertDatabaseCount('stock_movements', 0)
        ->assertDatabaseCount('expense_attachments', 0)->assertDatabaseCount('fiscal_documents', 0);
    Http::assertNothingSent();
})->with(['pdf', 'photo']);

test('invalid local lines roll back the entire selection', function (string $field, mixed $value): void {
    $capture = $this->capture;
    data_set($capture, $field, $value);
    ($this->store)([($this->item)(['number' => 'FT LOJA/4']), [...($this->item)(), 'capture' => $capture]])->assertUnprocessable();
    $this->assertDatabaseCount('expenses', 0)->assertDatabaseCount('expense_items', 0)
        ->assertDatabaseCount('supply_items', 0)->assertDatabaseCount('suppliers', 0);
})->with([
    ['confirmed', false], ['confirmed', 'true'], ['source', 'agt'], ['file', 'raw-data'], ['lines.0.stock', true],
    ['lines.0.quantity', '1.1111'], ['lines.0.quantity', '0'], ['lines.0.quantity', '100000000.001'],
    ['lines.0.name', "ab\0cd"], ['lines.0.unit', '<HTML>'], ['lines.0.type', 'unknown'],
    ['lines.0.net_minor', 3749], ['lines.0.net_minor', 3751], ['lines.0.net_minor', '3750'], ['lines', []],
]);

test('the fallback cannot replace available AGT positions or attach a document', function (): void {
    $item = ($this->item)(['lines' => [['description' => 'Artigo', 'quantity' => '1', 'net' => 10000]]]);
    ($this->store)([[...$item, 'capture' => $this->capture]])->assertUnprocessable();
    ($this->store)([[...($this->item)(), 'capture' => $this->capture, 'lines' => 'untrusted']])->assertUnprocessable();
    $capture = $this->capture;
    unset($capture['confirmed']);
    ($this->store)([[...($this->item)(), 'capture' => $capture]])->assertUnprocessable();
    $this->assertDatabaseCount('expenses', 0)->assertDatabaseCount('supply_items', 0);
});
