<?php

use App\Actions\SignInMobileDevice;
use App\Analytics\TransactionWorkbook;
use App\FiscalDocumentStatus;
use App\FiscalDocumentType;
use App\Jobs\GenerateTransactionExport;
use App\Models\FiscalDocument;
use App\Models\TransactionExport;
use App\Models\User;
use App\Models\WorkspaceSubscription;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;

require_once __DIR__.'/../PosFixtures.php';

beforeEach(function () {
    Queue::fake();
    $scope = posCompany();
    $this->user = $scope['owner'];
    $this->workspace = $this->user->currentWorkspace;
    $this->withHeader('X-Company', $this->workspace->public_id);
    Sanctum::actingAs($this->user, [SignInMobileDevice::TOKEN_ABILITY]);
    $this->values = [
        'workspace_id' => $this->workspace->id, 'legal_entity_id' => $scope['legalEntity']->id, 'establishment_id' => $scope['establishment']->id,
        'document_type' => FiscalDocumentType::Invoice, 'status' => FiscalDocumentStatus::Valid, 'document_date' => '2026-03-01', 'currency_code' => 'AOA',
        'document_no' => 'FT TEST/'.Str::ulid(), 'customer_name' => 'Loja', 'net_total_minor' => 10001, 'tax_payable_minor' => 1400, 'gross_total_minor' => 11401, 'payment_amount_minor' => null,
    ];
    $this->base = route('mobile.v1.analytics.show');
    $this->filters = ['from' => '2026-02-28', 'to' => '2026-03-01', 'columns' => ['document_no', 'document_date', 'currency_code', 'gross']];
});

test('the mobile dashboard compares equal days across month boundaries and keeps currencies separate', function () {
    FiscalDocument::factory()->create($this->values);
    FiscalDocument::factory()->create(['currency_code' => 'USD', 'document_no' => 'FT USD/1'] + $this->values);
    FiscalDocument::factory()->create(['document_date' => '2026-02-26', 'document_no' => 'FT OLD/1', 'gross_total_minor' => 34000] + $this->values);
    $this->getJson($this->base.'?period=custom&from=2026-02-28&to=2026-03-01')->assertOk()
        ->assertJsonPath('data.summary.billed_minor', 11401)->assertJsonPath('data.previousSummary.billed_minor', 34000)
        ->assertJsonPath('data.balance_basis', 'current')->assertJsonCount(2, 'data.trend')
        ->assertJsonPath('data.trend.0.comparison', 34000)->assertJsonPath('data.trend.1.value', 11401)
        ->assertJsonPath('data.operations.stock_value_minor', 0);
    $this->getJson($this->base.'?period=custom&from=2025-01-01&to=2026-03-01')->assertJsonValidationErrors('to');
    $this->getJson($this->base.'?period=custom&from=2026-02-28&to=2026-02-29')->assertJsonValidationErrors('to');
    $this->getJson($this->base)->assertOk()->assertJsonPath('data.period.key', 'this_month');
});

test('the preview returns just requested fields in minor units and direct download returns a workbook', function () {
    FiscalDocument::factory()->create($this->values);
    $this->getJson($this->base.'/exports/setup')->assertOk()->assertJsonPath('data.max_documents', 5000)
        ->assertJsonPath('data.currencies.0', 'AOA')->assertJsonPath('data.columns.gross.format', 'money');
    $this->postJson($this->base.'/exports/preview', $this->filters)->assertOk()->assertJsonPath('data.money_format', 'minor_units')
        ->assertJsonMissingPath('data.rows.0.customer_nif')->assertJsonPath('data.rows.0.gross', 11401);
    $this->postJson($this->base.'/exports', $this->filters)->assertOk()->assertDownload()
        ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    WorkspaceSubscription::factory()->create(['workspace_id' => $this->workspace->id, 'current_period_started_at' => now()->subMonths(2), 'current_period_ends_at' => now()->subMonth()]);
    $this->postJson($this->base.'/exports/preview', $this->filters)->assertForbidden();
    $this->postJson($this->base.'/exports', $this->filters)->assertForbidden();
});

test('large workbooks return only this user’s job summary, and files are scoped to that user', function () {
    $base = FiscalDocument::factory()->create($this->values)->getRawOriginal();
    unset($base['id']);
    $rows = [];
    for ($i = 0; $i < 200; $i++) {
        $rows[] = ['public_id' => (string) Str::ulid(), 'document_no' => 'FT OTHER/'.$i] + $base;
    }
    DB::table('fiscal_documents')->insert($rows);
    $export = $this->postJson($this->base.'/exports', $this->filters)->assertStatus(202)->assertJsonPath('data.total', 201)
        ->assertJsonPath('data.status', 'queued')->json('data');
    $foreign = TransactionExport::factory()->create(['workspace_id' => $this->workspace->id, 'legal_entity_id' => $this->values['legal_entity_id'], 'user_id' => User::factory()->create()->id]);
    $this->getJson($this->base.'/exports')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $export['id'])->assertJsonMissingPath('data.0.document_ids');
    $this->getJson($this->base.'/exports/'.$foreign->public_id.'/file')->assertNotFound();
    $url = $this->base.'/exports/'.$export['id'].'/file';
    $this->getJson($url)->assertConflict();
    Storage::fake('local');
    $record = TransactionExport::where('public_id', $export['id'])->firstOrFail();
    (new GenerateTransactionExport($record->id))->handle(app(TransactionWorkbook::class));
    $file = $this->getJson($url)->assertOk()->assertDownload();
    expect(substr($file->streamedContent(), 0, 2))->toBe('PK');
    $workbook = IOFactory::load(Storage::disk('local')->path($record->storagePath()));
    expect($workbook->getSheetByName('Transacções')->getHighestRow())->toBeGreaterThan(201);
    $workbook->disconnectWorksheets();
    $this->travel(2)->days();
    $this->getJson($url)->assertGone();
});
