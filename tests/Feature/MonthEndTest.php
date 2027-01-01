<?php

use App\Analytics\MonthEndReport;
use App\ExpenseCategory;
use App\FiscalDocumentStatus;
use App\FiscalDocumentType;
use App\Models\Establishment;
use App\Models\Expense;
use App\Models\ExpensePayment;
use App\Models\FiscalDocument;
use App\Models\FiscalDocumentLine;
use App\Models\FiscalDocumentLineTax;
use App\Models\LegalEntity;
use App\Models\MonthlyReview;
use App\Models\Supplier;
use App\Models\User;
use App\TaxRegime;
use App\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Fortify;
use PhpOffice\PhpSpreadsheet\IOFactory;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    config(['filesystems.private_disk' => 'local', 'inertia.ssr.enabled' => false]);
    $this->travelTo(CarbonImmutable::parse('2026-10-08 10:00', 'Africa/Luanda'));
    $this->user = User::factory()->withWorkspace()->create([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('monthly-test'), 'two_factor_confirmed_at' => now(),
    ]);
    $this->company = LegalEntity::factory()->configured()->create(['workspace_id' => $this->user->current_workspace_id, 'tax_regime' => TaxRegime::General, 'tax_identification_number' => '5000000001']);
    $this->office = Establishment::factory()->headOffice()->for($this->company)->create(['workspace_id' => $this->company->workspace_id]);
    $this->supplier = Supplier::factory()->for($this->company)->create();
    $this->actingAs($this->user);
    $this->month = ['month' => '2026-09', 'company' => $this->company->public_id];
    $this->snapshot = fn () => app(MonthEndReport::class)->snapshot($this->company, '2026-09');
    $this->doc = function (string $number, array $changes = []): FiscalDocument {
        $type = FiscalDocumentType::from(substr($number, 0, 2));
        $doc = FiscalDocument::factory()->create(['legal_entity_id' => $this->company->id, 'establishment_id' => $this->office->id,
            'environment' => $changes['environment'] ?? 'production', 'document_type' => $type, 'document_date' => '2026-09-30',
            'customer_name' => '=Cliente de teste', 'customer_address' => 'Rua dos Testes, Luanda', 'customer_tax_identification_number' => '5411111111']);
        if ($type->requiresLines()) {
            $line = FiscalDocumentLine::factory()->create(['fiscal_document_id' => $doc->id]);
            FiscalDocumentLineTax::factory()->create(['fiscal_document_line_id' => $line->id]);
        }
        $stamp = CarbonImmutable::parse('2026-09-30 10:00:00');
        $doc->forceFill($changes + ['document_no' => $number, 'status' => FiscalDocumentStatus::Valid, 'agt_document_status' => 'V',
            'system_entry_at' => $stamp, 'issued_at' => $stamp, 'frozen_at' => $stamp, 'document_payload_sha256' => hash('sha256', $number),
            'gross_total_minor' => 11400, 'net_total_minor' => 10000, 'tax_payable_minor' => 1400])->saveQuietly();

        return $doc->fresh();
    };
});

test('month end isolates production, applies credit notes and dated settlements, and separates currencies', function (): void {
    $invoice = ($this->doc)('FT SET/1');
    ($this->doc)('FT SET/2', ['document_date' => '2026-08-14', 'gross_total_minor' => 1000]);
    ($this->doc)('FT TESTE/1', ['environment' => 'homologation', 'gross_total_minor' => 800000]);
    ($this->doc)('FT SET/3', ['document_date' => '2026-10-01']);
    ($this->doc)('FT EXT/1', ['currency_code' => 'USD']);
    ($this->doc)('FR SET/1', ['payment_amount_minor' => null]);
    ($this->doc)('NC SET/1', ['references_document_id' => $invoice->id, 'gross_total_minor' => 2400]);
    ($this->doc)('FT SET/4', ['status' => FiscalDocumentStatus::Invalid]);
    FiscalDocument::factory()->for($this->company)->create(['environment' => 'production', 'document_date' => '2026-09-10', 'establishment_id' => $this->office->id]);
    FiscalDocument::factory()->issued()->create(['environment' => 'production', 'document_date' => '2026-09-22']);
    foreach (['2026-09-30', '2026-10-02'] as $i => $date) {
        $receipt = ($this->doc)('RG SET/'.($i + 1), ['payment_amount_minor' => 3000, 'payment_date' => $date, 'document_date' => $date, 'gross_total_minor' => 3000]);
        $receipt->settlements()->create(['workspace_id' => $invoice->workspace_id, 'legal_entity_id' => $invoice->legal_entity_id, 'settled_document_id' => $invoice->id,
            'settled_document_no' => $invoice->document_no, 'amount_minor' => 3000]);
    }
    $purchase = Expense::factory()->for($this->supplier)->create(['document_date' => '2026-09-30', 'due_on' => '2026-10-05', 'paid_minor' => 7000]);
    foreach (['2026-09-30', '2026-10-02'] as $date) {
        ExpensePayment::factory()->for($purchase)->create(['amount_minor' => 3500, 'paid_on' => $date]);
    }
    $snapshot = ($this->snapshot)();
    expect($snapshot['summary']['totals'])->toBe([
        ['currency' => 'AOA', 'sales' => '20400', 'expenses' => '11400', 'receipts' => '14400', 'paid' => '3500', 'receivable' => '7000', 'payable' => '7900', 'vat' => '1400', 'purchaseTax' => '1400'],
        ['currency' => 'USD', 'sales' => '11400', 'expenses' => '0', 'receipts' => '0', 'paid' => '0', 'receivable' => '11400', 'payable' => '0', 'vat' => '1400', 'purchaseTax' => '0'],
    ])->and($snapshot['summary']['counts']['invalid'])->toBe(1)
        ->and($snapshot['summary']['counts']['uncategorised'])->toBe(1);
    $this->get(route('month-end.index', $this->month))->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertInertia(fn (Assert $p) => $p->where('report.totals.0.sales', '20400')->where('report.from', '2026-09-01')
            ->where('report.to', '2026-09-30')->has('report.checks', 8)->missing('details'));
    Http::assertNothingSent();
});

test('a different company closing the same month never changes this review', function (): void {
    $original = ($this->snapshot)()['summary'];
    $other = MonthlyReview::factory()->create(['month' => $this->month['month'], 'completed_at' => now(), 'checks' => MonthEndReport::MANUAL]);
    expect($other->workspace_id)->not->toBe($this->company->workspace_id)
        ->and(($this->snapshot)()['summary'])->toBe($original);
});

test('review checkpoints are deliberate, refuse stale versions and reopen after the ledger changes', function (): void {
    $summary = ($this->snapshot)()['summary'];
    $input = $this->month + ['revision' => 0, 'fingerprint' => $summary['fingerprint'], 'checks' => ['issued'], 'complete' => false];
    $url = route('month-end.review');
    $this->putJson($url, ['complete' => true] + $input)->assertJsonValidationErrors('checks');
    $this->putJson($url, ['checks' => ['rejected']] + $input)->assertJsonValidationErrors('checks.0');
    $this->put($url, $input)->assertSessionHasNoErrors();
    $this->putJson($url, $input)->assertJsonValidationErrors('revision');
    $complete = ['checks' => MonthEndReport::MANUAL, 'complete' => true, 'revision' => 1] + $input;
    $this->put($url, $complete)->assertSessionHasNoErrors();
    expect(MonthlyReview::sole()->completed_at)->not->toBeNull()->and(($this->snapshot)()['summary']['completed'])->not->toBeNull();
    Expense::factory()->for($this->supplier)->create(['document_date' => '2026-09-20']);
    $new = ($this->snapshot)()['summary'];
    expect($new['stale'])->toBeTrue()->and($new['completed'])->toBeNull()->and($new['checks'][0]['done'])->toBeFalse();
    $this->putJson($url, ['revision' => 2] + $complete)->assertJsonValidationErrors('revision');
    $this->putJson($url, ['revision' => 2, 'fingerprint' => $new['fingerprint']] + $complete)->assertJsonValidationErrors('checks');
    $this->getJson(route('month-end.download', ['format' => 'xlsx', 'fingerprint' => $summary['fingerprint']] + $this->month))->assertJsonValidationErrors('export');
    Http::assertNothingSent();
});

test('accountant archive reopens with validated production SAF-T and only the selected private proofs', function (): void {
    configureTestSaftSigning();
    config(['agt.software.company_tax_id' => '5412345678', 'agt.software.product_name' => 'facturac.ao', 'agt.software.company_name' => 'EMPRESA DE TESTE']);
    ($this->doc)('FT SERIE/1', ['customer_name' => 'Cliente de teste']);
    ($this->doc)('FT FICTICIA/1', ['environment' => 'homologation']);
    $purchase = Expense::factory()->for($this->supplier)->create(['document_date' => '2026-09-20', 'category' => ExpenseCategory::Bank]);
    $other = Expense::factory()->for($this->supplier)->create(['document_date' => '2026-06-20']);
    $pdf = "%PDF-1.4\nproof-private-43\n%%EOF";
    foreach ([$purchase, $other] as $entry) {
        $this->post(route('payables.attach', $entry->public_id), ['company' => $this->company->public_id, 'file' => UploadedFile::fake()->createWithContent('secret.pdf', $pdf)])->assertSessionHasNoErrors();
    }
    $plain = $this->get(route('month-end.download', ['format' => 'xlsx'] + $this->month))->assertDownload();
    $zip = new ZipArchive;
    foreach ([0, 1] as $include) {
        $archive = $this->get(route('month-end.download', ['format' => 'zip', 'proofs' => $include, 'saft' => $include] + $this->month))->assertOk()->assertDownload();
        $path = $archive->baseResponse->getFile()->getPathname();
        $tmp = tempnam(sys_get_temp_dir(), 'check-');
        try {
            expect($zip->open($path))->toBeTrue()->and($zip->numFiles)->toBe($include ? 4 : 2);
            if ($include) {
                expect($zip->getFromName('SAF-T-2026-09.xml'))->toContain('FT SERIE/1',
                    '<ProductCompanyTaxID>5412345678</ProductCompanyTaxID>')->not->toContain('FICTICIA', '5001050788');
                expect($zip->getFromName('Comprovativos/'.$purchase->attachments()->sole()->public_id.'.pdf'))->toBe($pdf);
            }
            file_put_contents($tmp, $include ? $zip->getFromName('Fecho-2026-09.xlsx') : $plain->getContent());
            $book = IOFactory::load($tmp);
            expect($book->getActiveSheet()->getTitle())->toBe('Resumo')
                ->and($book->getActiveSheet()->getCell('B6')->getValue())->toEqual(114)
                ->and($book->getSheetByName('Impostos')->getCell('B6')->getValue())->toEqual(14)
                ->and($book->getSheetByName('Vendas')->getCell('B6')->getValue())->toBe('FT SERIE/1')
                ->and($book->getSheetByName('Comprovativos')->getCell('A6')->getValue())->toBe($purchase->attachments()->sole()->public_id);
            $book->disconnectWorksheets();
        } finally {
            $zip->close();
            unlink($tmp);
            unlink($path);
        }
    }
    Http::assertNothingSent();
});

test('the accountant archive uses the same electronic certification rules as the reviewed SAF-T', function (): void {
    config(['agt.software.company_tax_id' => '']);
    ($this->doc)('FT EXEMPLO/1', [
        'document_date' => '2026-12-04',
        'software_product_id' => 'facturac.ao', 'software_product_version' => '1.1.0',
        'software_validation_number' => 'FE/419/AGT/2026',
    ]);
    $this->travelTo(CarbonImmutable::parse('2027-01-03 10:00', 'Africa/Luanda'));
    $this->withSession(['auth.password_confirmed_at' => now()->timestamp]);
    $query = ['format' => 'zip', 'month' => '2026-12', 'saft' => 1, 'proofs' => 0] + $this->month;
    $result = $this->get(route('month-end.download', $query))->assertOk()->assertDownload();
    $path = $result->baseResponse->getFile()->getPathname();
    $archive = new ZipArchive;
    try {
        expect($archive->open($path))->toBeTrue();
        $xml = $archive->getFromName('SAF-T-2026-12.xml');
        expect($xml)->toContain('<ProductCompanyTaxID>5001050788</ProductCompanyTaxID>',
            '<SoftwareValidationNumber>0</SoftwareValidationNumber>', 'FT EXEMPLO/1')
            ->not->toContain('419/AGT/2026');
    } finally {
        $archive->close();
        unlink($path);
    }
    Http::assertNothingSent();
});

test('month controls respect Luanda, enforce finance access and reject cross-company writes', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-30 23:10:00', 'UTC'));
    $this->get(route('month-end.index'))->assertInertia(fn (Assert $p) => $p->where('report.month', '2026-10')->where('report.to', '2026-10-01'));
    $this->getJson(route('month-end.index', ['month' => '2026-11']))->assertJsonValidationErrors('month');
    $other = LegalEntity::factory()->configured()->create();
    $this->get(route('month-end.index', ['company' => $other->public_id]))->assertForbidden();
    $this->user->workspaceMemberships()->sole()->update(['role' => WorkspaceRole::Billing]);
    $this->get(route('month-end.index'))->assertForbidden();
    $this->get(route('month-end.download', 'zip'))->assertForbidden();
    $this->assertDatabaseCount('monthly_reviews', 0);
});
