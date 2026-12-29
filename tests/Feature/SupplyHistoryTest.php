<?php

use App\Actions\ImportReceivedInvoices;
use App\Actions\RecordStockMovement;
use App\Analytics\ExpenseItems;
use App\Analytics\SupplyHistory;
use App\Models\CatalogueItem;
use App\Models\Establishment;
use App\Models\Expense;
use App\Models\ExpenseItem;
use App\Models\LegalEntity;
use App\Models\StockLevel;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\SupplyItem;
use App\Models\User;
use App\Notifications\StockRanLow;
use App\StockMovementType;
use App\WorkspaceRole;
use Database\Seeders\PurchaseHistorySeeder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Fortify;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Http::fake();
    Notification::fake();
    config(['inertia.ssr.enabled' => false]);
    $this->owner = User::factory()->withWorkspace()->create([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('items-test'), 'two_factor_confirmed_at' => now(),
    ]);
    $this->company = LegalEntity::factory()->configured()->create([
        'workspace_id' => $this->owner->current_workspace_id, 'tax_identification_number' => '5000000099', 'currency_code' => 'AOA',
    ]);
    $this->place = Establishment::factory()->headOffice()->create(['legal_entity_id' => $this->company->id, 'name' => 'Oficina']);
    $this->product = CatalogueItem::factory()->tracked(10000)->create([
        'legal_entity_id' => $this->company->id, 'unit_of_measure' => 'UN', 'name' => 'Filtro de óleo', 'unit_price_minor' => 130000,
    ]);
    $this->vendor = Supplier::factory()->create(['legal_entity_id' => $this->company->id, 'name' => 'Peças Locais', 'tax_identification_number' => '5000000018']);
    $this->expense = Expense::factory()->create([
        'supplier_id' => $this->vendor->id, 'net_total_minor' => 2000000, 'tax_payable_minor' => 280000, 'gross_total_minor' => 2280000,
    ]);
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()]);
    $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
    $this->base = ['company' => $this->company->public_id, 'revision' => 1, 'confirmed' => true];
    $this->entry = ['position' => 1, 'target' => 'catalogue', 'item' => $this->product->public_id,
        'source' => 'manual', 'quantity' => '3', 'pack' => '8', 'net_minor' => 1200000];
    $this->manual = ['position' => 1, 'target' => 'new', 'type' => 'service', 'name' => 'Manutenção', 'unit' => 'h',
        'source' => 'manual', 'quantity' => '2.5', 'pack' => '1', 'net_minor' => 1200000];
    $this->record = fn (array $input = [], ?Expense $expense = null) => $this->postJson(route('supply.record', $expense ?? $this->expense), $input + $this->entry + $this->base);
    $this->receive = fn (ExpenseItem $line, array $input = []) => $this->postJson(route('supply.receive', [$this->expense, $line]), $input + [
        'revision' => 2, 'catalogue' => $this->product->public_id, 'establishment' => $this->place->public_id,
    ] + $this->base);
    $this->row = [
        'supplier' => '5000000018', 'supplierName' => 'Peças Locais', 'number' => 'FT OFI/3', 'type' => 'FT',
        'date' => now('Africa/Luanda')->toDateString(), 'net' => 1200000, 'gross' => 1368000, 'tax' => 168000, 'currency' => 'AOA',
        'summary' => false, 'status' => 'N', 'acceptance' => 'N',
        'lines' => [['description' => 'Caixa privada', 'code' => 'P-01', 'quantity' => '3.000000', 'unit' => 'CX', 'net' => 1200000,
            'raw' => 'not-in-suggestions', 'reference' => 'other-data', 'taxes' => []]],
    ];
    $this->preview = function (array $overrides = []): array {
        return app(ImportReceivedInvoices::class)->prepare($this->company, $this->owner, [
            'lists' => ['RECEBIDAS' => ['rows' => [$overrides + $this->row]]],
        ])['lists']['RECEBIDAS']['rows'][0];
    };
    $this->store = function (array $preview, ?string $lines = null) {
        $item = ['category' => 'other', 'token' => $preview['expense']['token']];

        return $this->postJson(route('expenses.store'), ['confirmed' => true, 'items' => [[...$item, ...($lines ? ['lines' => $lines] : [])]]]);
    };
});

afterEach(function (): void {
    Http::assertNothingSent();
    foreach (['fiscal_documents', 'agt_submissions', 'expense_payments', 'agt_inbox_records'] as $table) {
        $this->assertDatabaseCount($table, 0);
    }
});

test('recording a purchase keeps inventory, the sales catalogue price, payment state and tax totals unchanged', function (): void {
    ($this->record)()->assertRedirect()->assertSessionHasNoErrors();
    $entry = ExpenseItem::sole();
    expect($entry->quantity_milli)->toBe(3000)->and($entry->pack_milli)->toBe(8000)
        ->and($entry->base_milli)->toBe(24000)->and($entry->supplyItem->catalogue_item_id)->toBe($this->product->id)
        ->and($entry->supplyItem->unit)->toBe('UN')->and($entry->supplyItem->name)->toBe('Filtro de óleo')
        ->and($this->product->refresh()->unit_price_minor)->toBe(130000)
        ->and($this->expense->refresh()->items_revision)->toBe(2)->and($this->expense->paid_minor)->toBe(0)
        ->and($this->expense->net_total_minor)->toBe(2000000)->and($this->expense->gross_total_minor)->toBe(2280000);

    ($this->record)()->assertJsonValidationErrors('revision');
    ($this->record)(['revision' => 2])->assertJsonValidationErrors('position');
    ($this->record)(['position' => 2, 'revision' => 2])->assertJsonValidationErrors('net_minor');
    ($this->record)(['position' => 2, 'revision' => 2, 'net_minor' => 800000])->assertRedirect();
    $this->assertDatabaseCount('expense_items', 2)->assertDatabaseCount('supply_items', 1)->assertDatabaseCount('stock_movements', 0);
    $this->deleteJson(route('supply.remove', [$this->expense, $entry]), ['revision' => 3] + $this->base)->assertRedirect();
    $this->assertDatabaseCount('expense_items', 1);
    expect($this->expense->refresh()->net_total_minor)->toBe(2000000);
    Notification::assertNothingSent();
});

test('a separately confirmed receipt uses exact converted units at one active location and cannot be replayed or silently removed', function (): void {
    ($this->record)()->assertRedirect();
    $entry = ExpenseItem::sole();
    ($this->receive)($entry, ['confirmed' => false])->assertJsonValidationErrors('confirmed');
    ($this->receive)($entry, ['quantity' => 100])->assertJsonValidationErrors('quantity');
    ($this->receive)($entry, ['unit_cost' => 0])->assertJsonValidationErrors('unit_cost');
    ($this->receive)($entry)->assertRedirect()->assertSessionHasNoErrors();
    $movement = StockMovement::sole();
    expect($movement->type)->toBe(StockMovementType::Purchase)
        ->and($movement->quantity_units)->toBe(24000)->and($movement->unit_cost_micros)->toBe(50000000000)
        ->and($movement->establishment_id)->toBe($this->place->id)
        ->and($entry->refresh()->stock_movement_id)->toBe($movement->id)
        ->and(StockLevel::sole()->valueMinor())->toBe(1200000);
    ($this->receive)($entry)->assertJsonValidationErrors('revision');
    ($this->receive)($entry, ['revision' => 3])->assertJsonValidationErrors('line');
    $this->deleteJson(route('supply.remove', [$this->expense, $entry]), ['revision' => 3] + $this->base)->assertJsonValidationErrors('line');
    $this->assertDatabaseCount('stock_movements', 1)->assertDatabaseCount('expense_items', 1);
    Notification::assertNothingSent();
});

test('manual records require exact positive prices, explicit confirmation and a representable base quantity', function (array $invalid, string $field): void {
    ($this->record)($invalid)->assertJsonValidationErrors($field);
    $this->assertDatabaseCount('expense_items', 0)->assertDatabaseCount('supply_items', 0);
})->with([
    [['confirmed' => false], 'confirmed'], [['quantity' => '0'], 'quantity'], [['quantity' => '1e3'], 'quantity'],
    [['pack' => '0'], 'pack'], [['quantity' => '0.001', 'pack' => '0.1'], 'pack'], [['pack' => '0.0001'], 'pack'],
    [['quantity' => '100000000', 'pack' => '100000000'], 'pack'], [['net_minor' => -5], 'net_minor'],
    [['net_minor' => '19.9'], 'net_minor'], [['net_minor' => 2000001], 'net_minor'], [['stock' => true], 'stock'],
    [['position' => 0], 'position'], [['item' => null], 'item'],
]);

test('a purchased service can be tracked without a sales item or stock and can only be linked to the same unit and type', function (): void {
    $this->postJson(route('supply.record', $this->expense), $this->manual + $this->base)->assertRedirect();
    $service = SupplyItem::sole();
    expect($service->unit)->toBe('H')->and($service->catalogue_item_id)->toBeNull()->and(ExpenseItem::sole()->base_milli)->toBe(2500);
    $this->assertDatabaseCount('catalogue_items', 1);
    $this->putJson(route('supply.link', $service), ['catalogue' => $this->product->public_id] + $this->base)->assertJsonValidationErrors('catalogue');
    $catalogue = CatalogueItem::factory()->create(['legal_entity_id' => $this->company->id, 'type' => 'service', 'unit_of_measure' => 'H']);
    $this->putJson(route('supply.link', $service), ['catalogue' => $catalogue->public_id] + $this->base)->assertRedirect();
    expect($service->refresh()->catalogue_item_id)->toBe($catalogue->id);
    ($this->receive)(ExpenseItem::sole(), ['catalogue' => $catalogue->public_id])->assertJsonValidationErrors('catalogue');
    $this->assertDatabaseCount('stock_movements', 0);
});

test('only an explicit selection keeps encrypted suggestions from the exact approved invoice and only matched lines affect prices', function (): void {
    $preview = ($this->preview)();
    expect($preview['itemSuggestions']['count'])->toBe(1);
    $this->assertDatabaseCount('expenses', 1);
    ($this->store)($preview)->assertOk();
    $expense = Expense::query()->where('document_no', 'FT OFI/3')->sole();
    expect($expense->item_suggestions)->toBeNull();
    $preview = ($this->preview)();
    expect($preview['expense']['state'])->toBe('imported');
    $suggest = ['token' => $preview['itemSuggestions']['token'], 'confirmed' => true, 'company' => $this->company->public_id];
    $this->postJson(route('supply.suggest', $expense), ['confirmed' => false] + $suggest)->assertJsonValidationErrors('confirmed');
    $this->postJson(route('supply.suggest', $this->expense), $suggest)->assertJsonValidationErrors('items');
    $this->postJson(route('supply.suggest', $expense), $suggest + ['extra' => 'no'])->assertUnprocessable();
    $this->post(route('supply.suggest', $expense), $suggest)->assertForbidden();
    $this->postJson(route('supply.suggest', $expense), $suggest)->assertOk()->assertExactJson(['id' => $expense->public_id]);
    $this->postJson(route('supply.suggest', $expense), $suggest)->assertOk();
    $again = ($this->preview)();
    expect($again['expense']['linesSaved'])->toBeTrue()->and($again)->not->toHaveKey('itemSuggestions');
    expect($expense->refresh()->item_suggestions[0]['quantity'])->toBe(3000)
        ->and($expense->items_revision)->toBe(2)->and($expense->toArray())->not->toHaveKey('item_suggestions')
        ->and($expense->item_suggestions[0])->not->toHaveKeys(['reference', 'raw', 'taxes'])
        ->and($expense->getRawOriginal('item_suggestions'))->not->toContain('Caixa privada');
    $this->assertDatabaseCount('expense_items', 0)->assertDatabaseCount('stock_movements', 0);
    $select = ['source' => 'invoice', 'position' => 1, 'pack' => '8', 'target' => 'catalogue', 'item' => $this->product->public_id, 'revision' => 2] + $this->base;
    ($this->record)(['revision' => 2], $expense)->assertJsonValidationErrors('position');
    $this->postJson(route('supply.record', $expense), ['net_minor' => 1] + $select)->assertJsonValidationErrors('net_minor');
    $this->postJson(route('supply.record', $expense), ['quantity' => '7'] + $select)->assertJsonValidationErrors('quantity');
    $this->postJson(route('supply.record', $expense), $select)->assertRedirect();
    expect(ExpenseItem::sole()->base_milli)->toBe(24000)->and(ExpenseItem::sole()->net_minor)->toBe(1200000);
    $data = app(ExpenseItems::class)->forExpense($this->company, $expense->public_id);
    expect($data['suggestions'])->toBeEmpty()->and($data['lines'][0]['receive'])->toBe($this->product->public_id);
    $this->assertDatabaseCount('stock_movements', 0);
});

test('the same supplier and description can suggest an earlier conversion but ambiguous mappings never guess', function (): void {
    $items = app(ExpenseItems::class);
    foreach (['4', '5', '6'] as $i) {
        $preview = ($this->preview)(['number' => 'FT OFI/'.$i]);
        $stored = ($this->store)($preview, $preview['itemSuggestions']['token'])->assertOk();
        $id = $stored->json('expenses.0.id');
        $data = $items->forExpense($this->company, $id);
        $match = $data['suggestions'][0]['match'];
        if ($i === '5') {
            expect($match['pack'])->toBe(8000)->and($match['id'])->toBe(SupplyItem::sole()->public_id);
        } else {
            expect($match)->toBeNull();
        }
        $this->postJson(route('supply.record', $id), [
            'source' => 'invoice', 'position' => 1, 'pack' => $i === '4' ? '8' : '12', 'target' => 'catalogue',
            'item' => $this->product->public_id, 'revision' => 2,
        ] + $this->base)->assertRedirect();
    }
    $foreign = ($this->preview)(['supplier' => '5000000098']);
    $stored = ($this->store)($foreign, $foreign['itemSuggestions']['token'])->assertOk();
    expect($items->forExpense($this->company, $stored->json('expenses.0.id'))['suggestions'][0]['match'])->toBeNull();
    $this->assertDatabaseCount('supply_items', 1)->assertDatabaseCount('expense_items', 3);
});

test('tampering or swapping item suggestions rolls back the full purchase while incomplete breakdowns leave manual review available', function (): void {
    $one = ($this->preview)();
    $two = ($this->preview)(['number' => 'FT OFI/4']);
    $hint = $one['itemSuggestions']['token'];
    ($this->store)($one, 'wrong')->assertJsonValidationErrors('items');
    ($this->store)($two, $hint)->assertJsonValidationErrors('items');
    foreach ([
        ['lines' => [['description' => 'Missing', 'net' => 10]]],
        ['lines' => [['description' => 'Excess', 'quantity' => '1', 'net' => 1400000]]],
        ['lines' => [['description' => 'Precision', 'quantity' => '1.0001', 'net' => 1200000]]],
        ['lines' => []],
    ] as $invalid) {
        $preview = ($this->preview)($invalid);
        expect($preview['expense']['state'])->toBe('ready')->and($preview)->not->toHaveKey('itemSuggestions');
    }
    expect(($this->preview)(['acceptance' => 'R']))->not->toHaveKey('itemSuggestions');
    $this->travel(21)->minutes();
    $fresh = ($this->preview)();
    ($this->store)($fresh, $hint)->assertJsonValidationErrors('items');
    $this->assertDatabaseCount('expenses', 1)->assertDatabaseCount('expense_items', 0);
});

test('receipt permissions and location, currency, unit and plan guards cannot be bypassed', function (): void {
    ($this->record)()->assertRedirect();
    $line = ExpenseItem::sole();
    $other = Establishment::factory()->create();
    ($this->receive)($line, ['establishment' => $other->public_id])->assertNotFound();
    $this->place->update(['is_active' => false]);
    ($this->receive)($line)->assertNotFound();
    $this->place->update(['is_active' => true]);
    $this->expense->update(['currency_code' => 'EUR']);
    ($this->receive)($line)->assertJsonValidationErrors('catalogue');
    $this->expense->update(['currency_code' => 'AOA']);
    $this->product->update(['unit_of_measure' => 'KG']);
    ($this->receive)($line)->assertJsonValidationErrors('catalogue');
    $this->product->update(['unit_of_measure' => 'UN']);
    $this->company->workspace->forceFill(['created_at' => now()->subDays(16)])->save();
    ($this->receive)($line)->assertForbidden()->assertJsonPath('code', 'SUBSCRIPTION_REQUIRED');
    $this->assertDatabaseCount('stock_movements', 0);
});

test('a large legal inbound line and its weighted balance never multiply through a float', function (): void {
    $this->expense->update(['net_total_minor' => 100000000000000, 'gross_total_minor' => 100000000000000, 'tax_payable_minor' => 0]);
    ($this->record)(['net_minor' => 100000000000000, 'quantity' => '1000000', 'pack' => '1'])->assertRedirect();
    ($this->receive)(ExpenseItem::sole())->assertRedirect();
    $level = StockLevel::sole();
    expect($level->valueMinor())->toBe(100000000000000)->and($level->average_cost_micros)->toBe(100000000000000);
    app(RecordStockMovement::class)->execute($this->product, $this->place, StockMovementType::Purchase, 1000000000, $this->owner, 50000000000000);
    expect($level->refresh()->average_cost_micros)->toBe(75000000000000)->and($level->valueMinor())->toBe(150000000000000);
});

test('low stock points to the exact establishment and supplier comparison once per crossing, with no price in the message', function (): void {
    $inactive = User::factory()->create();
    $this->company->workspace->memberships()->create(['user_id' => $inactive->id, 'role' => WorkspaceRole::Owner, 'is_active' => false, 'joined_at' => now()]);
    ($this->record)()->assertRedirect();
    ($this->receive)(ExpenseItem::sole())->assertRedirect();
    $ledger = app(RecordStockMovement::class);
    $ledger->execute($this->product, $this->place, StockMovementType::WriteOff, 14000, $this->owner);
    $ledger->execute($this->product, $this->place, StockMovementType::WriteOff, 500, $this->owner);
    Notification::assertSentToTimes($this->owner, StockRanLow::class, 1);
    Notification::assertNotSentTo($inactive, StockRanLow::class);
    $notice = Notification::sent($this->owner, StockRanLow::class)->first();
    expect($notice->url())->toContain('establishment='.$this->place->public_id)
        ->and($notice->body())->not->toContain('Peças Locais', '5000000018', 'Kz')
        ->and($notice->shouldSend($this->owner, 'database'))->toBeTrue()
        ->and($notice->shouldSend($inactive, 'database'))->toBeFalse()
        ->and($notice->shouldSend($this->owner, 'mail'))->toBeFalse();
    $this->owner->forceFill(['notification_preferences' => ['stock_low' => ['mail' => true]]])->save();
    expect($notice->shouldSend($this->owner, 'mail'))->toBeTrue()->and($notice->toMail($this->owner)->actionUrl)->toBe($notice->url());
    $supply = SupplyItem::sole();
    $this->get(route('dashboard'))->assertInertia(fn (Assert $p) => $p
        ->where('lowStock.quantity', 9500)->where('lowStock.scale', 3)->where('lowStock.place', $this->place->public_id)
        ->where('lowStock.supply', $supply->public_id)->where('lowStock.suppliers', 1));
    $this->get($notice->url())->assertInertia(fn (Assert $p) => $p
        ->where('canCompare', true)->where('levels.0.supply', $supply->public_id)->where('levels.0.suppliers', 1));
    $ledger->execute($this->product, $this->place, StockMovementType::Purchase, 10000, $this->owner, 1);
    expect($notice->shouldSend($this->owner, 'database'))->toBeFalse();
    $ledger->execute($this->product, $this->place, StockMovementType::WriteOff, 10000, $this->owner);
    Notification::assertSentToTimes($this->owner, StockRanLow::class, 2);
});

test('price history compares the same item per supplier, currency and pack without averaging unrelated units', function (): void {
    ($this->record)()->assertRedirect();
    $item = SupplyItem::sole();
    $other = Supplier::factory()->create(['legal_entity_id' => $this->company->id, 'name' => 'Fornecedor do Sul', 'tax_identification_number' => '5000000091']);
    foreach ([
        [$this->vendor, 'AOA', 1, 1500000, 3, 8],
        [$this->vendor, 'AOA', 3, 1250000, 2, 8],
        [$this->vendor, 'EUR', 6, 2400, 1, 8],
        [$other, 'AOA', 1, 620000, 1, 10],
        [$other, 'AOA', 8, 320000, 2, 3],
    ] as [$supplier, $currency, $age, $net, $quantity, $pack]) {
        $purchase = Expense::factory()->create(['supplier_id' => $supplier->id, 'currency_code' => $currency,
            'document_date' => today()->subDays($age), 'net_total_minor' => $net, 'tax_payable_minor' => 0, 'gross_total_minor' => $net]);
        ($this->record)(['item' => $item->public_id, 'target' => 'supply', 'net_minor' => $net,
            'quantity' => (string) $quantity, 'pack' => (string) $pack], $purchase)->assertRedirect();
    }
    $history = app(SupplyHistory::class);
    $report = $history->detail($this->company, $item, null);
    expect($report['offers'])->toHaveCount(4)->and($report['history']->total())->toBe(6);
    $first = $report['offers'][0];
    expect($first['currency'])->toBe('AOA')->and($first['net'])->toBe('3950000')->and($first['base'])->toBe('64000')
        ->and($first['count'])->toBe(3)->and($first['last']['net'])->toBe(1200000)->and($first['previous']['net'])->toBe(1500000);
    $rows = $history->index($this->company, ['search' => 'Sul'])['rows'];
    expect($rows->total())->toBe(1)->and($rows->items()[0]['last'])->toHaveCount(2)
        ->and($rows->items()[0]['invoices'])->toBe(6)->and($rows->items()[0]['suppliers'])->toBe(2);
    $filtered = $history->index($this->company, ['supplier' => $other->public_id])['rows']->items()[0];
    expect($filtered['last'])->toHaveCount(1)->and($filtered['last'][0]['net'])->toBe(620000)
        ->and($filtered['suppliers'])->toBe(1)->and($filtered['invoices'])->toBe(2);
    $this->get(route('suppliers.index', ['search' => $other->tax_identification_number]))->assertInertia(fn (Assert $p) => $p->where('suppliers.data.0.items', 1));
    expect($history->index($this->company, ['filter' => 'service'])['rows']->total())->toBe(0);
    $this->getJson(route('supply.options', ['company' => $this->company->public_id, 'search' => $this->product->code]))
        ->assertOk()->assertJsonCount(1, 'options')->assertJsonPath('options.0.unit', 'UN')->assertJsonPath('options.0.target', 'supply');
});

test('same-pack lines on one expense count as a single priced purchase and low stock stays specific to a place', function (): void {
    ($this->record)()->assertRedirect();
    ($this->record)(['revision' => 2, 'position' => 2, 'net_minor' => 800000, 'quantity' => '2'])->assertRedirect();
    $item = SupplyItem::sole();
    $site = Establishment::factory()->create(['legal_entity_id' => $this->company->id, 'is_active' => true]);
    $book = app(RecordStockMovement::class);
    $book->execute($this->product, $site, StockMovementType::Opening, 45000, $this->owner, 1);
    $book->execute($this->product, $this->place, StockMovementType::Opening, 2500, $this->owner, 1);
    $history = app(SupplyHistory::class);
    $report = $history->detail($this->company, $item, $this->place->public_id);
    expect($report['offers'][0]['last']['net'])->toBe(2000000)->and($report['offers'][0]['last']['base'])->toBe(40000)
        ->and($report['offers'][0]['count'])->toBe(1)->and($report['history']->total())->toBe(2)
        ->and($report['levels'][0]['units'])->toBe('2500')->and($report['levels'][0]['low'])->toBeTrue();
    $this->get(route('supply.items', $this->expense))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->component('Purchases/Items')->where('expense.remaining', 0)->where('expense.revision', 3)
        ->where('expense.supplier.id', $this->vendor->public_id)->has('lines', 2)->where('lines.0.item', $item->public_id)
        ->missing('lines.0.stock_movement_id')->missing('expense.item_suggestions'));
    $this->get(route('supply.index', ['filter' => 'low', 'place' => $this->place->public_id]))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Purchases/Prices')->where('filter', 'low')
            ->where('rows.data.0.last.0.net', 2000000)->where('rows.data.0.last.0.base', 40000)->where('rows.data.0.low', 1)
            ->where('rows.data.0.invoices', 1)->where('rows.data.0.suppliers', 1));
    $this->get(route('supply.show', [$item, 'place' => $this->place->public_id]))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Purchases/Compare')->where('item.id', $item->public_id)
            ->where('place', $this->place->public_id)->where('levels.0.low', true)->where('levels.0.units', '2500')
            ->has('history.data', 2)->has('offers', 1)->where('offers.0.last.net', 2000000));
    expect($history->index($this->company, ['filter' => 'low', 'place' => $site->public_id])['rows']->total())->toBe(0)
        ->and($history->index($this->company, ['filter' => 'low', 'place' => $this->place->public_id])['rows']->total())->toBe(1);
});

test('supplier prices stay inside one legal entity even for stock users and impersonation', function (): void {
    ($this->record)()->assertRedirect();
    $supply = SupplyItem::sole();
    $line = ExpenseItem::sole();
    $foreign = ExpenseItem::factory()->create();
    $catalogue = CatalogueItem::factory()->tracked(1000)->create(['unit_of_measure' => 'UN']);
    $this->get(route('supply.items', $foreign->expense))->assertNotFound();
    $this->get(route('supply.show', $foreign->supplyItem))->assertNotFound();
    $this->get(route('supply.index', ['supplier' => $foreign->expense->supplier->public_id]))->assertNotFound();
    $this->getJson(route('supply.options', ['company' => $foreign->expense->legalEntity->public_id]))->assertForbidden();
    ($this->record)(['company' => $foreign->expense->legalEntity->public_id])->assertForbidden();
    ($this->record)(['item' => $catalogue->public_id, 'position' => 2, 'revision' => 2, 'net_minor' => 10])->assertNotFound();
    ($this->record)(['target' => 'supply', 'item' => $foreign->supplyItem->public_id, 'position' => 2, 'revision' => 2, 'net_minor' => 10])->assertNotFound();
    ($this->receive)($foreign)->assertNotFound();

    app(RecordStockMovement::class)->execute($this->product, $this->place, StockMovementType::Opening, 2000, $this->owner, 1);
    $membership = $this->owner->workspaceMemberships()->sole();
    foreach ([WorkspaceRole::Viewer, WorkspaceRole::Billing] as $role) {
        $membership->update(['role' => $role]);
        foreach ([route('supply.items', $this->expense), route('supply.index'), route('supply.show', $supply)] as $url) {
            $this->get($url)->assertForbidden();
        }
        ($this->receive)($line)->assertForbidden();
        $this->get(route('stock.index'))->assertInertia(fn (Assert $p) => $p->where('canCompare', false)->where('levels.0.supply', null));
        $this->get(route('dashboard'))->assertInertia(fn (Assert $p) => $p->where('lowStock.supply', null));
    }
    $membership->update(['role' => WorkspaceRole::Owner]);
    $this->withSession([(string) config('impersonation.session.impersonator') => $this->owner->id]);
    $this->get(route('supply.index'))->assertForbidden();
    ($this->receive)($line)->assertForbidden();
    $this->assertDatabaseCount('stock_movements', 1);
});

test('the optional demo seeder stays confined to the fictional workspace and is repeatable', function (): void {
    $demo = LegalEntity::factory()->configured()->create(['tax_identification_number' => '5499000017']);
    $demo->workspace->update(['slug' => 'kianda-comercial-demo']);
    Establishment::factory()->headOffice()->create(['legal_entity_id' => $demo->id]);
    $this->seed(PurchaseHistorySeeder::class);
    $this->seed(PurchaseHistorySeeder::class);
    expect($demo->expenses()->count())->toBe(6)->and($demo->supplyItems()->count())->toBe(2)
        ->and($this->company->expenses()->count())->toBe(1)->and($this->company->supplyItems()->count())->toBe(0);
    Notification::assertNothingSent();
});
