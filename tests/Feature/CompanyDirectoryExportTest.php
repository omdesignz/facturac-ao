<?php

use App\Models\Customer;
use App\Models\LegalEntity;
use App\Models\User;
use App\Models\Workspace;
use App\Support\CompanyDirectoryWorkbook;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    $this->staff = User::factory()->supportStaff()->create();
    $this->url = route('support.companies.export-excel');
});

function readDirectoryDownload(TestResponse $response): Spreadsheet
{
    $response->assertOk()->assertDownload()
        ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    $file = tmpfile();
    try {
        $contents = $response->streamedContent();
        expect(substr($contents, 0, 2))->toBe('PK');
        fwrite($file, $contents);

        return IOFactory::load(stream_get_meta_data($file)['uri']);
    } finally {
        fclose($file);
    }
}

test('directory summaries, exports and review actions are private to verified staff, even for company administrators', function (): void {
    $owner = User::factory()->withWorkspace()->create();
    $url = route('support.companies.review', $owner->currentWorkspace);
    $summary = route('support.companies.index', ['resumo' => 1]);
    $data = ['expected' => 'unreviewed', 'decision' => 'test'];
    $this->get($this->url)->assertRedirect(route('login'));
    $this->patch($url, $data)->assertRedirect(route('login'));
    $this->actingAs($owner)->get($summary)->assertNotFound();
    $this->get($this->url)->assertNotFound();
    $this->patch($url, $data)->assertNotFound();
    $this->actingAs(User::factory()->supportStaff()->unverified()->create())->get($this->url)
        ->assertRedirect(route('verification.notice'));
    $this->patch($url, $data)->assertRedirect(route('verification.notice'));
    $this->actingAs($this->staff);
    config(['impersonation.enabled' => false]);
    $this->get($this->url)->assertNotFound();
    $this->patch($url, $data)->assertNotFound();
    expect($owner->currentWorkspace->fresh()->is_test_account)->toBeNull();
    expect(Activity::inLog('report')->count())->toBe(0);
});

test('the spreadsheet is a complete filtered selection with literal contact text, dates in Luanda and no financial or buyer data', function (): void {
    $this->travelTo('2026-12-30 20:05:00');
    $owner = User::factory()->create(['email' => 'contabilidade@loja.ao', 'name' => '=2+2']);
    $account = Workspace::factory()->for($owner, 'creator')->create(['name' => 'Oficina nº 1', 'created_at' => '2026-12-29 23:30:00']);
    $entity = LegalEntity::factory()->configured()->for($account)->create([
        'legal_name' => '=HYPERLINK("https://example.invalid","Empresa")',
        'trade_name' => '@Nome <A & B>', 'tax_identification_number' => '003043408LA033',
        'contact_phone' => '+244923123456', 'bank_account_number' => 'sensitive-bank-data',
        'agt_taxpayer_public_key' => 'sensitive-key',
    ]);
    Customer::factory()->for($account)->for($entity)->create(['name' => 'Buyer only', 'email' => 'buyer@private.invalid', 'phone' => '222999888']);
    for ($i = 1; $i <= 26; $i++) {
        $business = Workspace::factory()->for($owner, 'creator')->create(['name' => 'Oficina '.$i]);
        LegalEntity::factory()->configured()->for($business)->create([
            'legal_name' => 'Oficina '.$i, 'trade_name' => null, 'tax_identification_number' => str_pad((string) $i, 10, '0', STR_PAD_LEFT),
        ]);
    }
    Workspace::factory()->for($owner, 'creator')->create(['name' => 'Oficina pendente']);
    $test = Workspace::factory()->for($owner, 'creator')->create(['name' => 'Oficina reservada', 'is_test_account' => true]);
    LegalEntity::factory()->configured()->for($test)->create(['legal_name' => 'Hidden test']);
    $different = Workspace::factory()->for($owner, 'creator')->create(['name' => 'Outra']);
    LegalEntity::factory()->configured()->for($different)->create(['legal_name' => 'Outra', 'trade_name' => null]);
    $filters = ['search' => 'Oficina', 'status' => 'configured', 'review' => 'customers', 'page' => 2];
    $this->actingAs($this->staff)->get(route('support.companies.index', $filters))
        ->assertInertia(fn ($page) => $page->where('companies.total', 27)->has('companies.data', 2));

    $book = readDirectoryDownload($this->get(route('support.companies.export-excel', $filters)));
    $sheet = $book->getActiveSheet();
    expect($book->getSheetNames())->toBe(['Empresas'])
        ->and($sheet->getFreezePane())->toBe('B5')
        ->and($sheet->getAutoFilter()->getRange())->toBe('A4:L31')
        ->and($sheet->getHighestDataRow())->toBe(31)
        ->and($sheet->getCell('A2')->getValue())->toContain('27 registos', 'filtrada')
        ->and((string) $sheet->getCell('A31')->getValue())->toBe($entity->legal_name)
        ->and((string) $sheet->getCell('B31')->getValue())->toBe('=2+2')
        ->and((string) $sheet->getCell('C31')->getValue())->toBe($owner->email)
        ->and((string) $sheet->getCell('D31')->getValue())->toBe('+244923123456')
        ->and((string) $sheet->getCell('E31')->getValue())->toBe('003043408LA033')
        ->and((string) $sheet->getCell('E5')->getValue())->toBe('0000000026')
        ->and((string) $sheet->getCell('F31')->getValue())->toBe('Perfil configurado')
        ->and((string) $sheet->getCell('J31')->getValue())->toBe('@Nome <A & B>')
        ->and((string) $sheet->getCell('L31')->getValue())->toBe('Sim')
        ->and($sheet->getStyle('I31')->getNumberFormat()->getFormatCode())->toBe('dd/mm/yyyy hh:mm')
        ->and(Date::excelToDateTimeObject($sheet->getCell('I31')->getValue())->format('d/m/Y H:i'))
        ->toBe($account->created_at->copy()->setTimezone('Africa/Luanda')->format('d/m/Y H:i'));
    foreach (['A31', 'B31', 'C31', 'D31', 'E31', 'E5', 'J31'] as $cell) {
        expect($sheet->getCell($cell)->getDataType())->toBe(DataType::TYPE_INLINE);
    }
    expect($sheet->getHyperlinkCollection())->toBeEmpty();
    expect(json_encode($sheet->toArray(null, false, false)))->not->toContain(
        'sensitive-bank-data', 'sensitive-key', 'Buyer only', '222999888', 'buyer@private.invalid', 'Hidden test', 'Oficina pendente',
    );
    $book->disconnectWorksheets();
    $audit = Activity::inLog('report')->causedBy($this->staff)->where('description', 'support.companies.exported')->sole();
    expect($audit->properties->toArray())->toMatchArray(['rows' => 27, 'filtered' => true])
        ->and($audit->properties->toJson())->not->toContain($owner->email, '923123456', 'Oficina', '003043408LA033');
});

test('export handles incomplete registrations, missing creators, unverified emails and an empty selection', function (): void {
    Workspace::factory()->create(['name' => 'Sem titular', 'created_by_user_id' => null]);
    $creator = User::factory()->unverified()->create(['email' => 'exemplo@example.org']);
    Workspace::factory()->for($creator, 'creator')->create(['name' => 'Por confirmar']);
    $book = readDirectoryDownload($this->actingAs($this->staff)->get($this->url.'?status=pending'));
    $sheet = $book->getActiveSheet();
    expect((string) $sheet->getCell('C5')->getValue())->toBe('exemplo@example.org')
        ->and($sheet->getCell('D5')->getValue())->toBeNull()
        ->and((string) $sheet->getCell('F5')->getValue())->toBe('Perfil por preencher')
        ->and((string) $sheet->getCell('G5')->getValue())->toBe('Possível teste')
        ->and((string) $sheet->getCell('L5')->getValue())->toBe('Não')
        ->and((string) $sheet->getCell('A6')->getValue())->toBe('Sem titular')
        ->and($sheet->getCell('C6')->getValue())->toBeNull();
    $book->disconnectWorksheets();
    $empty = readDirectoryDownload($this->get($this->url.'?status=active'));
    expect($empty->getActiveSheet()->getHighestDataRow())->toBe(4)
        ->and($empty->getActiveSheet()->getCell('A2')->getValue())->toContain('0 registos');
    $empty->disconnectWorksheets();
});

test('unknown filters are rejected rather than widening a contact export', function (): void {
    $this->actingAs($this->staff);
    foreach (['status', 'review', 'nif', 'resumo'] as $field) {
        $this->getJson($this->url.'?'.$field.'=bogus')->assertUnprocessable()->assertJsonValidationErrors($field);
    }
    expect(Activity::inLog('report')->count())->toBe(0);
});

test('a large list streams a complete sheet including the last contact', function (): void {
    $this->actingAs($this->staff);
    $rows = (static function (): Generator {
        for ($i = 1; $i <= 5000; $i++) {
            yield [
                'name' => 'Empresa '.$i, 'registrant' => ['name' => 'Titular '.$i, 'email' => 'titular'.$i.'@example.test'],
                'phone' => '+244923123456', 'nif' => str_pad((string) $i, 10, '0', STR_PAD_LEFT),
                'status' => 'configured', 'review_label' => 'Possível teste', 'nif_label' => 'Por confirmar na AGT',
                'trade_name' => 'Loja '.$i, 'workspace' => 'Espaço '.$i, 'email_verified' => true,
                'registered_at' => '2026-12-30T09:00:00+01:00',
            ];
        }
    })();
    $response = app(CompanyDirectoryWorkbook::class)->download($rows, false);
    $file = tmpfile();
    try {
        ob_start();
        $response->sendContent();
        fwrite($file, ob_get_clean());
        $archive = new ZipArchive;
        expect($archive->open(stream_get_meta_data($file)['uri']))->toBeTrue();
        $sheet = $archive->getFromName('xl/worksheets/sheet1.xml');
        expect(substr_count($sheet, '<row '))->toBeGreaterThanOrEqual(5000)
            ->and(str_contains($sheet, 'r="C5004"'))->toBeTrue()
            ->and(str_contains($sheet, 'titular5000@example.test'))->toBeTrue()
            ->and(str_contains($sheet, 'A4:L5004'))->toBeTrue()
            ->and(str_contains($sheet, 'A1:L5004'))->toBeTrue();
        $archive->close();
    } finally {
        fclose($file);
    }
});
