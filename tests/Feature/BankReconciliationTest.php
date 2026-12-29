<?php

use App\Analytics\BankMatching;
use App\Analytics\MonthEndReport;
use App\FiscalDocumentType;
use App\Models\BankMovement;
use App\Models\Establishment;
use App\Models\Expense;
use App\Models\ExpensePayment;
use App\Models\FiscalDocument;
use App\Models\LegalEntity;
use App\Models\Supplier;
use App\Models\User;
use App\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Fortify;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

beforeEach(function (): void {
    Http::preventStrayRequests();
    config(['inertia.ssr.enabled' => false]);
    $this->travelTo(CarbonImmutable::parse('2026-10-07 10:00', 'Africa/Luanda'));
    $this->owner = User::factory()->withWorkspace()->create([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('bank-test'), 'two_factor_confirmed_at' => now(),
    ]);
    $this->company = LegalEntity::factory()->configured()->create(['workspace_id' => $this->owner->current_workspace_id]);
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()]);
    $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
    $this->scope = ['company' => $this->company->public_id];
    $this->base = $this->scope + ['account' => 'Conta testes', 'currency' => 'AOA'];
    $this->csv = fn (string $body): UploadedFile => UploadedFile::fake()->createWithContent('extrato.csv', $body);
    $this->body = "Extracto em Kz\nData Mov.;Data Valor;Descrição;Referência;Débito (Kz);Crédito (Kz)\n".
        "30/09/2026;01/10/2026;Comissão bancária;B-01;1 250,00;0\n30/09/2026;01/10/2026;Comissão bancária;B-01;1 250,00;0\n".
        "2026-09-28;2026-09-29;Cliente fictício;FT SET/1;-;2.300,05\n";
    $this->input = fn () => ['file' => ($this->csv)($this->body)] + $this->base;
    $this->move = fn (array $data = []) => BankMovement::factory()->create($data + [
        'legal_entity_id' => $this->company->id, 'booked_on' => '2026-09-30',
    ]);
    $this->decision = $this->scope + ['revision' => 1, 'confirmed' => true];
});

test('preview is read only, shows duplicate occurrences, and a reviewed file is committed only once', function (): void {
    $preview = $this->postJson(route('bank.preview'), ($this->input)())->assertOk()->assertHeader('cache-control', 'no-store, private')
        ->assertJsonPath('incoming', '230005')->assertJsonPath('outgoing', '250000')->assertJsonPath('newCount', 3)
        ->assertJsonPath('rows.0.date', '2026-09-30')->assertJsonPath('rows.0.amount', -125000)
        ->assertJsonMissingPath('rows.0.fingerprint')->json('token');
    expect(BankMovement::count())->toBe(0);
    $ok = ['preview' => $preview, 'confirmed' => true];
    $this->postJson(route('bank.store'), ($this->input)() + ['preview' => $preview])->assertJsonValidationErrors('confirmed');
    $this->postJson(route('bank.store'), ($this->input)() + $ok)->assertRedirect();
    $entry = BankMovement::firstOrFail();
    expect(BankMovement::count())->toBe(3)->and(BankMovement::distinct()->count('fingerprint'))->toBe(3)
        ->and($entry->description)->toBe('Comissão bancária')->and($entry->classification)->toBeNull()
        ->and($entry->getRawOriginal('account'))->not->toContain('Conta testes')
        ->and($entry->getRawOriginal('reference'))->not->toContain('B-01')
        ->and($entry->getRawOriginal('description'))->not->toContain('bancária')
        ->and($entry->toArray())->not->toHaveKeys(['description', 'reference', 'account'])
        ->and(DB::table('activity_log')->where('event', 'bank.imported')->value('properties'))->not->toContain('Comissão');
    $this->postJson(route('bank.store'), ($this->input)() + $ok)->assertJsonValidationErrors('preview');
    $this->postJson(route('bank.preview'), ['account' => 'CONTA   Testes'] + ($this->input)())->assertJsonPath('newCount', 0);
    $this->postJson(route('bank.preview'), ['account' => 'Conta diferente'] + ($this->input)())->assertJsonPath('newCount', 3);
    $this->body .= "2026-09-29;2026-09-29;Outro;F-5;;50\n";
    $this->postJson(route('bank.preview'), ($this->input)())->assertJsonPath('newCount', 1)
        ->assertJsonPath('rows.0.duplicate', true)->assertJsonPath('rows.3.duplicate', false);
    expect(FiscalDocument::count())->toBe(0)->and(ExpensePayment::count())->toBe(0);
    Http::assertNothingSent();
});

test('the preview is short lived and sealed to the file, account and current workspace', function (): void {
    $token = $this->postJson(route('bank.preview'), ($this->input)())->assertOk()->json('token');
    $ok = ['confirmed' => true, 'preview' => $token] + ($this->input)();
    foreach ([['account' => 'Outra'], ['file' => ($this->csv)(str_replace('1 250', '125', $this->body))], ['preview' => 'invalid']] as $tampered) {
        $this->postJson(route('bank.store'), $tampered + $ok)->assertJsonValidationErrors('preview');
    }
    $this->postJson(route('bank.store'), ['company' => (string) Str::ulid()] + $ok)->assertForbidden();
    $this->travel(16)->minutes();
    $this->postJson(route('bank.store'), $ok)->assertJsonValidationErrors('preview');
    expect(BankMovement::count())->toBe(0);
});

test('reads CSV with signed Portuguese and English figures and only explicit direction', function (): void {
    $input = "Date,Description,Amount,D/C,Currency\n2026-09-30,Test,\"1,250.32\",D,AOA\n29-09-2026,Outra,(100),,Kz\n2026-09-01,Cliente,200.3,CR,AKZ";
    $this->postJson(route('bank.preview'), ['file' => ($this->csv)("\xEF\xBB\xBF".$input)] + $this->base)
        ->assertOk()->assertJsonPath('rows.0.amount', -125032)->assertJsonPath('rows.1.amount', -10000)
        ->assertJsonPath('rows.2.amount', 20030);
    $this->postJson(route('bank.preview'), ['file' => ($this->csv)(mb_convert_encoding("Data\tDescrição\tValor\n30.09.2026\tCafé\t-12,30", 'Windows-1252', 'UTF-8'))] + $this->base)
        ->assertOk()->assertJsonPath('rows.0.description', 'Café')->assertJsonPath('rows.0.amount', -1230);
});

test('rejects a malformed statement without recording a partial import', function (string $body): void {
    $this->postJson(route('bank.preview'), ['file' => ($this->csv)($body)] + $this->base)->assertJsonValidationErrors('file');
    expect(BankMovement::count())->toBe(0);
})->with([
    "Data;Descrição;Valor\n30/09/2026;Compras;1.234",
    "Data;Descrição;Valor\n30/09/2026;Compras;1 2 3",
    "Data;Descrição;Valor\n30/09/2026;Compras;10USD",
    "Data;Descrição;Valor (EUR)\n30/09/2026;Compras;10",
    "Data;Descrição;Valor;Moeda\n30/09/2026;Compras;10;USD",
    "Data;Descrição;Valor;Valor\n30/09/2026;Compras;10;4",
    "Data;Descrição;Crédito;Débito\n30/09/2026;Compras;10;4",
    "Data;Descrição;Valor\n30/09/2026;Vendas;10\n31/09/2026;Compras;3",
    "Data;Descrição;Valor\n08/10/2026;Compras;10",
    "Data;Descrição;Valor;D/C\n30/09/2026;Compras;-10;C",
    "Data,Descrição,Valor\n30/09/2026,Compras,10,30",
    "Data;Descrição;Valor\n30/09/2026;Compras;=1+1",
    "Data;Descrição;Valor\n".str_repeat("30/09/2026;Compras;45\n", 2001),
]);

test('reads scalar Excel dates and values but rejects formulas, hidden rows and additional worksheets', function (): void {
    $book = new Spreadsheet;
    $sheet = $book->getActiveSheet();
    $sheet->fromArray([['Data do movimento', 'Descrição', 'Crédito', 'Débito'],
        [Date::PHPToExcel(CarbonImmutable::parse('2026-09-30')), 'Fornecedor', null, 234.56],
        ['30/09/2026', 'Cliente', 1500, null]]);
    $check = function () use ($book) {
        $writer = new Xlsx($book);
        $writer->setPreCalculateFormulas(false);
        $stream = fopen('php://memory', 'w+');
        $writer->save($stream);
        rewind($stream);
        $file = UploadedFile::fake()->createWithContent('teste.xlsx', stream_get_contents($stream));
        fclose($stream);

        return $this->postJson(route('bank.preview'), ['file' => $file] + $this->base);
    };
    $check()->assertOk()->assertJsonPath('rows.0.amount', -23456)->assertJsonPath('rows.0.date', '2026-09-30')->assertJsonPath('newCount', 2);
    $sheet->getRowDimension(2)->setVisible(false);
    $check()->assertJsonValidationErrors('file');
    $sheet->getRowDimension(2)->setVisible(true);
    $sheet->setCellValue('D2', '=1+1');
    $check()->assertJsonValidationErrors('file');
    $sheet->setCellValue('D2', 10);
    $book->createSheet();
    $check()->assertJsonValidationErrors('file');
    $book->disconnectWorksheets();
});

test('a different session cannot confirm another preview', function (): void {
    $proof = $this->postJson(route('bank.preview'), ($this->input)())->assertOk()->json('token');
    $this->withCookie(config('session.cookie'), Str::random(40));
    $this->postJson(route('bank.store'), ['confirmed' => true, 'preview' => $proof] + ($this->input)())->assertJsonValidationErrors('preview');
    expect(BankMovement::count())->toBe(0);
});

test('ranks an exact invoice reference and filters by sign, effective balance, company, currency and period', function (): void {
    $office = Establishment::factory()->headOffice()->for($this->company)->create(['workspace_id' => $this->company->workspace_id]);
    $sale = fn (array $attrs = []) => FiscalDocument::factory()->issued()->create($attrs + [
        'establishment_id' => $office->id, 'document_date' => '2026-09-30', 'environment' => 'production', 'legal_entity_id' => $this->company->id, 'gross_total_minor' => 11400,
    ]);
    $first = $sale(['document_no' => 'FT EX/12', 'document_date' => '2026-08-31']);
    $second = $sale(['document_no' => 'FT EX/2']);
    $sale(['document_no' => 'FT EX/3', 'environment' => 'homologation']);
    $sale(['document_no' => 'FT EX/4', 'currency_code' => 'USD']);
    $sale(['document_no' => 'FT EX/5', 'agt_document_status' => 'R']);
    $sale(['document_no' => 'FT EX/6', 'document_date' => '2025-01-01']);
    $third = $sale(['document_no' => 'FT EX/7']);
    $sale(['document_no' => 'NC C/1', 'document_type' => FiscalDocumentType::CreditNote, 'references_document_id' => $third->id, 'gross_total_minor' => 4000]);
    $receipt = $sale(['document_no' => 'FR APP/1', 'document_type' => FiscalDocumentType::InvoiceReceipt]);
    $other = FiscalDocument::factory()->issued()->create(['document_date' => '2026-09-30', 'environment' => 'production', 'gross_total_minor' => 11400]);
    $row = ($this->move)(['reference' => 'FT EX/12', 'amount_minor' => 11400]);
    $debit = ($this->move)();
    $smaller = ($this->move)(['amount_minor' => 7400]);
    $list = app(BankMatching::class)->suggestions($this->company, [$row, $debit, $smaller]);
    expect($list[$row->public_id][0]['target'])->toBe($first->public_id)
        ->and($list[$row->public_id][0]['reason'])->toBe('Valor e referência')
        ->and(array_column($list[$row->public_id], 'target'))->toEqualCanonicalizing([$first->public_id, $second->public_id, $receipt->public_id])
        ->and($list[$smaller->public_id][0]['target'])->toBe($third->public_id)
        ->and($list)->not->toHaveKey($debit->public_id);
    $prior = FiscalDocument::count();
    $decide = route('bank.decide', $row->public_id);
    $input = $this->decision + ['classification' => 'document', 'target' => $first->public_id];
    $this->putJson($decide, ['target' => $other->public_id] + $input)->assertNotFound();
    $this->putJson($decide, ['target' => $third->public_id] + $input)->assertJsonValidationErrors('target');
    $this->putJson($decide, ['confirmed' => false] + $input)->assertJsonValidationErrors('confirmed');
    $this->putJson($decide, $input)->assertRedirect();
    $this->putJson($decide, $input)->assertJsonValidationErrors('revision');
    $also = ($this->move)(['amount_minor' => 11400]);
    $this->putJson(route('bank.decide', $also->public_id), $input)->assertJsonValidationErrors('target');
    expect($row->fresh()->target)->toBe($first->public_id)->and(FiscalDocument::count())->toBe($prior)
        ->and($first->settledBy()->count())->toBe(0);
    $this->putJson($decide, ['revision' => 2, 'classification' => 'reopen'] + $this->decision)->assertRedirect();
    expect($row->fresh()->classification)->toBeNull()->and($row->fresh()->revision)->toBe(3);
    Http::assertNothingSent();
});

test('matches existing payments separately and forces a reviewed link to be opened before reversal', function (): void {
    $vendor = Supplier::factory()->for($this->company)->create();
    $expense = Expense::factory()->for($vendor)->create(['document_date' => '2026-09-23']);
    $settled = Expense::factory()->for($vendor)->create(['document_date' => '2026-09-24', 'paid_minor' => 3200]);
    $payment = ExpensePayment::factory()->for($settled)->create(['paid_on' => '2026-09-29', 'amount_minor' => 3200]);
    ExpensePayment::factory()->for($settled)->create(['paid_on' => '2026-09-30', 'amount_minor' => 3200, 'voided_at' => now()]);
    $full = ($this->move)();
    $partial = ($this->move)(['amount_minor' => -3200]);
    $fee = ($this->move)(['amount_minor' => -2000, 'description' => 'COBRANÇA DE COMISSÕES']);
    $list = app(BankMatching::class)->suggestions($this->company, [$full, $partial, $fee]);
    expect(array_column($list[$full->public_id], 'target'))->toBe([$expense->public_id])
        ->and(array_column($list[$partial->public_id], 'target'))->toBe([$payment->public_id])
        ->and($list[$fee->public_id][0]['classification'])->toBe('fee');
    $this->putJson(route('bank.decide', $full->public_id), ['classification' => 'expense', 'target' => $expense->public_id] + $this->decision)->assertRedirect();
    expect($expense->fresh()->paid_minor)->toBe(0);
    $this->putJson(route('bank.decide', $partial->public_id), ['classification' => 'payment', 'target' => $payment->public_id] + $this->decision)->assertRedirect();
    $void = route('payables.reverse', [$settled->public_id, $payment->public_id]);
    $this->postJson($void, ['reason' => 'Valor errado'] + $this->decision)->assertJsonValidationErrors('reason');
    $this->putJson(route('bank.decide', $partial->public_id), ['classification' => 'reopen', 'revision' => 2] + $this->decision)->assertRedirect();
    $this->postJson($void, ['reason' => 'Valor errado'] + $this->decision)->assertRedirect();
    expect($settled->fresh()->paid_minor)->toBe(0);
});

test('manual classifications are explicit, private, reversible and cannot attach unrelated targets', function (): void {
    $row = ($this->move)(['amount_minor' => 2000]);
    $decide = route('bank.decide', $row->public_id);
    $this->putJson($decide, ['classification' => 'fee'] + $this->decision)->assertJsonValidationErrors('classification');
    $this->putJson($decide, ['classification' => 'other'] + $this->decision)->assertJsonValidationErrors('note');
    $this->putJson($decide, ['classification' => 'transfer', 'target' => (string) Str::ulid()] + $this->decision)->assertJsonValidationErrors('classification');
    $this->putJson($decide, ['classification' => 'other', 'note' => 'A conferir depois'] + $this->decision)->assertRedirect();
    expect($row->fresh()->getRawOriginal('note'))->not->toContain('A conferir depois')
        ->and($row->fresh()->note)->toBe('A conferir depois');
    $this->putJson($decide, ['revision' => 2, 'classification' => 'transfer'] + $this->decision)->assertJsonValidationErrors('revision');
});

test('bank review is tenant scoped, hides invalid matches and restricts financial access', function (): void {
    $entry = ($this->move)();
    ($this->move)(['booked_on' => '2026-08-30']);
    $other = BankMovement::factory()->create(['booked_on' => '2026-09-30', 'description' => 'Outside private']);
    $this->get(route('bank.index', ['month' => '2026-09']))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Purchases/Reconciliation')->where('total', 1)->where('pending', 1)
        ->where('movements.data.0.id', $entry->public_id)->missing('movements.data.0.fingerprint')->has('accounts', 1));
    $this->putJson(route('bank.decide', $other->public_id), ['classification' => 'fee'] + $this->decision)->assertNotFound();
    $this->owner->workspaceMemberships()->sole()->update(['role' => WorkspaceRole::Viewer]);
    $this->get(route('bank.index'))->assertForbidden();
    $this->postJson(route('bank.preview'), ($this->input)())->assertForbidden();
    $this->putJson(route('bank.decide', $entry->public_id), ['classification' => 'fee'] + $this->decision)->assertForbidden();
});

test('unreviewed bank rows block month end and reconciliation updates the accountant package only in that month', function (): void {
    $row = ($this->move)(['amount_minor' => -4300, 'account' => '=2+2']);
    $summary = fn () => app(MonthEndReport::class)->snapshot($this->company, '2026-09')['summary'];
    $start = $summary();
    $input = ['fingerprint' => $start['fingerprint'], 'checks' => MonthEndReport::MANUAL, 'complete' => true, 'month' => '2026-09', 'revision' => 0] + $this->scope;
    expect($start['counts']['pendingBank'])->toBe(1);
    $this->putJson(route('month-end.review'), $input)->assertJsonValidationErrors('checks');
    $this->putJson(route('bank.decide', $row->public_id), ['classification' => 'fee'] + $this->decision)->assertRedirect();
    $end = $summary();
    expect($end['fingerprint'])->not->toBe($start['fingerprint'])->and($end['counts']['pendingBank'])->toBe(0);
    $this->putJson(route('month-end.review'), ['fingerprint' => $end['fingerprint']] + $input)->assertRedirect();
    $export = $this->get(route('month-end.download', ['format' => 'xlsx', 'month' => '2026-09']))->assertOk();
    $path = tempnam(sys_get_temp_dir(), 'bank-');
    try {
        file_put_contents($path, $export->getContent());
        $book = IOFactory::load($path);
        $sheet = $book->getSheetByName('Banco');
        expect($sheet)->not->toBeNull();
        $rowNum = $sheet->getHighestDataRow();
        expect($sheet->getCell("B{$rowNum}")->isFormula())->toBeFalse()
            ->and($sheet->getCell("E{$rowNum}")->getValue())->toBe('Comissão bancária');
        $book->disconnectWorksheets();
    } finally {
        unlink($path);
    }
    $this->putJson(route('bank.decide', $row->public_id), ['revision' => 2, 'classification' => 'reopen'] + $this->decision)->assertRedirect();
    expect($summary()['stale'])->toBeTrue();
});
