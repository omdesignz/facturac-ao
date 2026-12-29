<?php

use App\Billing\DocumentPackSales;
use App\Models\DocumentPack;
use App\Models\Payment;
use App\Models\SubscriptionCharge;
use App\Models\User;
use App\Models\Workspace;
use App\PaymentEnvironment;
use App\PaymentStatus;
use App\SubscriptionChargeStatus;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 09:00', 'Africa/Luanda'));
    $this->staff = User::factory()->supportStaff()->create();
    $this->pack = DocumentPack::sole();
    $this->report = route('support.document-packs.sales', $this->pack);
    $this->download = route('support.document-packs.export-sales', $this->pack);
    $this->allPacks = route('support.document-packs.export-sales');
});

/**
 * @param  array<string, mixed>  $chargeData
 * @param  array<string, mixed>  $paymentData
 */
function recordPackSale(DocumentPack $pack, Workspace $workspace, array $chargeData = [], array $paymentData = []): void
{
    $charge = SubscriptionCharge::factory()->paid()->create([
        'document_pack_id' => $pack->id, 'workspace_id' => $workspace->id,
        'extra_documents' => $pack->quantity, 'amount_minor' => $pack->amount_minor,
        ...$chargeData,
    ]);

    Payment::factory()->create([
        'payable_id' => $charge->id, 'environment' => PaymentEnvironment::Production,
        'status' => PaymentStatus::Paid, 'paid_at' => $charge->paid_at, 'fulfilled_at' => now(),
        ...$paymentData,
    ]);
}

test('only staff can inspect a document pack and its buyers by public ID', function (): void {
    $this->get($this->report)->assertRedirect(route('login'));
    $this->get($this->download)->assertRedirect(route('login'));
    $this->actingAs(User::factory()->withWorkspace()->create())->get($this->report)->assertNotFound();
    $this->get($this->download)->assertNotFound();
    $this->get($this->allPacks)->assertNotFound();
    $this->actingAs($this->staff)->get(route('support.document-packs.sales', $this->pack->id))->assertNotFound();
    $this->get(route('support.document-packs.export-sales', $this->pack->id))->assertNotFound();
    $this->get($this->report)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertInertia(fn (Assert $page) => $page->component('Support/DocumentPackSales')
            ->where('pack.public_id', $this->pack->public_id)->where('pack.sales_count', 0)
            ->where('pack.companies_count', 0)->where('pack.revenue_minor', 0)
            ->missing('pack.id')->has('companies.data', 0)->where('trend', null));
});

test('catalogue and buyer totals use the full confirmation days in Luanda regardless of fulfilment time', function (): void {
    $buyer = Workspace::factory()->create();
    $outside = Workspace::factory()->create();
    recordPackSale($this->pack, $outside, ['paid_at' => '2026-11-30 23:59:59']);
    recordPackSale($this->pack, $buyer, ['paid_at' => '2026-12-01 00:00:00']);
    recordPackSale($this->pack, $buyer, ['paid_at' => '2026-12-01 23:59:59']);
    recordPackSale($this->pack, $buyer, ['paid_at' => '2026-12-02 00:00:00']);
    $period = '?from=2026-12-01&to=2026-12-01';
    $this->actingAs($this->staff)->get(route('support.document-packs.index').$period)
        ->assertInertia(fn (Assert $page) => $page->where('filters.from', '2026-12-01')->where('filters.to', '2026-12-01')
            ->where('packs.0.sales_count', 2)->where('packs.0.companies_count', 1)->where('packs.0.revenue_minor', 300000));
    $this->get($this->report.$period)->assertInertia(fn (Assert $page) => $page
        ->where('filters.from', '2026-12-01')->where('filters.to', '2026-12-01')
        ->where('comparison.from', '2026-11-30')->where('comparison.to', '2026-11-30')
        ->where('comparison.total.sales_change_percent', 100)
        ->where('trend.granularity', 'hour')->has('trend.points', 24)
        ->where('trend.points.0.from', '2026-12-01T00:00:00+01:00')->where('trend.points.0.sales_count', 1)
        ->where('trend.points.1.sales_count', 0)->where('trend.points.1.revenue_minor', 0)
        ->where('trend.points.23.to', '2026-12-01T23:59:59+01:00')->where('trend.points.23.revenue_minor', 150000)
        ->where('pack.sales_count', 2)->where('pack.documents_count', 100)
        ->where('pack.companies_count', 1)->where('pack.revenue_minor', 300000)
        ->has('companies.data', 1)->where('companies.data.0.public_id', $buyer->public_id)
        ->where('companies.data.0.sales_count', 2)->where('companies.data.0.last_paid_at', '2026-12-01T23:59:59+01:00'));
    $this->get($this->report.'?from=2026-12-01')->assertInertia(fn (Assert $page) => $page
        ->where('comparison.from', '2026-11-16')->where('comparison.to', '2026-11-30')
        ->has('trend.points', 15)->where('trend.points.14.sales_count', 0)
        ->where('filters.to', null)->where('pack.sales_count', 3)->where('pack.companies_count', 1));
    $this->get($this->report.'?to=2026-11-30')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('comparison', null)->where('recentPeriod', ['from' => '2026-11-01', 'to' => '2026-11-30'])
        ->where('filters.from', null)->where('pack.sales_count', 1)->where('companies.data.0.public_id', $outside->public_id));
    $this->get($this->report)->assertInertia(fn (Assert $page) => $page
        ->where('comparison', null)->where('recentPeriod', ['from' => '2026-11-16', 'to' => '2026-12-15'])
        ->where('trend.points.0.from', '2026-11-30T00:00:00+01:00')->where('trend.points.15.to', '2026-12-15T23:59:59+01:00')
        ->where('filters', ['from' => null, 'to' => null])->where('pack.sales_count', 4));
});

test('staff compare the previous equal-length range for all packs and each pack using original amounts', function (): void {
    $company = Workspace::factory()->create();
    $paused = DocumentPack::factory()->inactive()->create(['quantity' => 80, 'amount_minor' => 100000]);
    $new = DocumentPack::factory()->create(['quantity' => 100, 'amount_minor' => 175000]);
    $unused = DocumentPack::factory()->create(['quantity' => 120]);
    recordPackSale($this->pack, $company, ['paid_at' => '2026-11-25 23:59:59']);
    recordPackSale($this->pack, $company, ['paid_at' => '2026-11-26 00:00:00']);
    recordPackSale($this->pack, $company, ['paid_at' => '2026-11-30 23:59:59']);
    recordPackSale($paused, $company, ['paid_at' => '2026-11-28 15:00:00']);
    recordPackSale($this->pack, $company, ['paid_at' => '2026-11-27 00:00:00'], ['environment' => PaymentEnvironment::Sandbox]);
    recordPackSale($this->pack, $company, ['paid_at' => '2026-11-27 01:00:00'], ['status' => PaymentStatus::Pending]);
    $this->pack->update(['amount_minor' => 75000]);
    foreach (['2026-12-01 00:00:00', '2026-12-03 15:00:00', '2026-12-05 23:59:59'] as $date) {
        recordPackSale($this->pack, $company, ['paid_at' => $date]);
    }
    recordPackSale($new, $company, ['paid_at' => '2026-12-02 12:00:00']);

    $dates = '?from=2026-12-01&to=2026-12-05';
    $this->actingAs($this->staff)->get(route('support.document-packs.index').$dates)
        ->assertInertia(fn (Assert $page) => $page
            ->where('comparison.from', '2026-11-26')->where('comparison.to', '2026-11-30')
            ->where('comparison.total.sales_count', 4)->where('comparison.total.previous_sales_count', 3)
            ->where('comparison.total.sales_change_percent', fn (float $change): bool => round($change, 2) === 33.33)
            ->where('comparison.total.revenue_minor', 400000)->where('comparison.total.previous_revenue_minor', 400000)
            ->where('comparison.total.revenue_change_percent', 0)
            ->where("comparison.packs.{$paused->public_id}.sales_change_percent", -100)
            ->where("comparison.packs.{$paused->public_id}.revenue_change_percent", -100)
            ->where("comparison.packs.{$new->public_id}.sales_change_percent", null)
            ->where("comparison.packs.{$new->public_id}.revenue_change_percent", null)
            ->where("comparison.packs.{$unused->public_id}.sales_change_percent", 0));
    $this->get($this->report.$dates)->assertInertia(fn (Assert $page) => $page
        ->where('comparison.total.previous_sales_count', 2)->where('comparison.total.previous_revenue_minor', 300000)
        ->where('comparison.total.sales_change_percent', 50)->where('comparison.total.revenue_change_percent', -25)
        ->has('comparison.packs', 1)->where('companies.data.0.sales_count', 3));
    $this->get(route('support.document-packs.sales', $paused).$dates)->assertInertia(fn (Assert $page) => $page
        ->where('trend', null)->where('comparison.total.sales_change_percent', -100));

    $response = $this->get($this->allPacks.$dates)->assertOk()->assertDownload();
    $path = $response->baseResponse->getFile()->getPathname();
    try {
        $book = IOFactory::load($path);
        $sheet = $book->getSheetByName('Resumo');
        expect($sheet->getCell('A2')->getValue())->toContain('26/11/2026 a 30/11/2026')
            ->and($sheet->getCell('I7')->getValue())->toBe(2)
            ->and($sheet->getCell('J7')->getValue())->toEqual(0.5)
            ->and($sheet->getCell('K7')->getValue())->toEqual(3000)
            ->and($sheet->getCell('L7')->getValue())->toEqual(-0.25)
            ->and($sheet->getCell('L7')->getDataType())->toBe(DataType::TYPE_NUMERIC)
            ->and($sheet->getStyle('L7')->getNumberFormat()->getFormatCode())->toContain('%')
            ->and($sheet->getCell('L8')->getValue())->toEqual(-1)
            ->and($sheet->getCell('L9')->getValue())->toBe('Novo')
            ->and($sheet->getCell('L10')->getValue())->toEqual(0)
            ->and($book->getSheetByName('Vendas')->getHighestDataRow())->toBe(10);
    } finally {
        $book?->disconnectWorksheets();
        @unlink($path);
    }
});

test('a range across leap day compares consecutive Luanda days without overlaps', function (): void {
    $this->actingAs($this->staff)->get($this->report.'?from=2024-03-01&to=2024-03-02')
        ->assertInertia(fn (Assert $page) => $page->where('comparison.from', '2024-02-28')
            ->where('comparison.to', '2024-02-29')->where('comparison.total.revenue_change_percent', 0));
});

test('the sales chart fills quiet days and counts the original production sales for exactly the selected packs', function (): void {
    $company = Workspace::factory()->create();
    $other = DocumentPack::factory()->create(['quantity' => 80, 'amount_minor' => 200050]);
    $day = ['paid_at' => '2026-12-02 12:00:00'];
    recordPackSale($this->pack, $company, $day);
    recordPackSale($other, $company, $day);
    recordPackSale($this->pack, $company, $day, ['environment' => PaymentEnvironment::Sandbox]);
    recordPackSale($this->pack, $company, $day, ['status' => PaymentStatus::Pending]);
    recordPackSale($this->pack, $company, ['paid_at' => '2026-11-30 23:59:59']);
    $this->pack->update(['amount_minor' => 190055, 'quantity' => 75]);
    recordPackSale($this->pack, $company, ['paid_at' => '2026-12-04 00:00:00']);
    $this->pack->update(['is_active' => false]);
    $dates = '?from=2026-12-01&to=2026-12-05';

    $this->actingAs($this->staff)->get(route('support.document-packs.index').$dates)
        ->assertInertia(fn (Assert $page) => $page->where('trend.granularity', 'day')->has('trend.points', 5)
            ->where('trend.points.0.sales_count', 0)->where('trend.points.1.sales_count', 2)
            ->where('trend.points.1.revenue_minor', 350050)->where('trend.points.2.sales_count', 0)
            ->where('trend.points.3.revenue_minor', 190055)->where('trend.points.4.sales_count', 0));
    $this->get($this->report.$dates)->assertInertia(fn (Assert $page) => $page
        ->where('trend.points.1.sales_count', 1)->where('trend.points.1.revenue_minor', 150000)
        ->where('trend.points.3.revenue_minor', 190055)->where('pack.revenue_minor', 340055));
    $this->get($this->report.'?from=2026-12-05')->assertInertia(fn (Assert $page) => $page->where('trend', null));
});

test('longer chart intervals respect both date boundaries and reconcile with the report', function (string $from, string $to, string $granularity, int $points): void {
    $company = Workspace::factory()->create();
    $start = CarbonImmutable::parse($from, 'Africa/Luanda')->startOfDay();
    $end = CarbonImmutable::parse($to, 'Africa/Luanda')->endOfDay();
    foreach ([$start->subSecond(), $start, $end, $end->addSecond()] as $when) {
        recordPackSale($this->pack, $company, ['paid_at' => $when]);
    }

    $this->actingAs($this->staff)->get($this->report."?from={$from}&to={$to}")->assertInertia(fn (Assert $page) => $page
        ->where('trend.granularity', $granularity)->has('trend.points', $points)
        ->where('trend.points.0.from', $start->toIso8601String())
        ->where('trend.points.'.($points - 1).'.to', $end->toIso8601String())
        ->where('trend.points', fn ($rows): bool => $rows->sum('sales_count') === 2 && $rows->sum('revenue_minor') === 300000)
        ->where('pack.sales_count', 2)->where('pack.revenue_minor', 300000));
})->with([
    ['2026-10-28', '2026-12-14', 'week', 8],
    ['2025-11-26', '2026-12-14', 'month', 14],
    ['2021-11-26', '2026-12-14', 'year', 6],
    ['1927-01-01', '2026-12-14', 'year', 34],
]);

test('oversized exports are rejected before creating a partial spreadsheet', function (): void {
    $company = Workspace::factory()->create();
    recordPackSale($this->pack, $company);
    recordPackSale($this->pack, $company);
    $sales = new DocumentPackSales;
    expect($sales->purchasesForExport([$this->pack->id], 2))->toHaveCount(2)
        ->and(fn () => $sales->purchasesForExport([$this->pack->id], 1))
        ->toThrow(ValidationException::class, 'Escolha um período menor');
});

test('the same invalid dates are rejected on both staff screens and both downloads', function (string $query, string $field): void {
    $this->actingAs($this->staff);
    foreach ([route('support.document-packs.index'), $this->report, $this->allPacks, $this->download] as $url) {
        $this->getJson($url.'?'.$query)->assertUnprocessable()->assertJsonValidationErrors($field);
    }
})->with([
    ['from=2026-02-29', 'from'], ['to=tomorrow', 'to'], ['from=2026-12-02&to=2026-12-01', 'to'],
    ['from[]=2026-12-02&to=2026-12-04', 'from'],
]);

test('a filtered Excel download has safe text and numeric historical values for only the chosen pack', function (): void {
    $buyer = Workspace::factory()->create(['name' => '=1+2']);
    $other = DocumentPack::factory()->create(['quantity' => 80]);
    recordPackSale($this->pack, $buyer, ['paid_at' => '2026-12-01 00:00:00']);
    $this->pack->update(['amount_minor' => 190055, 'quantity' => 75]);
    recordPackSale($this->pack, $buyer, ['paid_at' => '2026-12-05 23:59:59']);
    $this->pack->update(['amount_minor' => 210000, 'quantity' => 77, 'is_active' => false]);
    recordPackSale($this->pack, $buyer, ['paid_at' => '2026-12-06 00:00:00']);
    recordPackSale($this->pack, $buyer, ['paid_at' => '2026-11-30 23:59:59']);
    recordPackSale($other, $buyer, ['paid_at' => '2026-12-03 15:00:00']);
    recordPackSale($this->pack, $buyer, ['paid_at' => '2026-12-03 15:00:00'], ['environment' => PaymentEnvironment::Sandbox]);
    recordPackSale($this->pack, $buyer, ['paid_at' => '2026-12-03 15:00:00'], ['status' => PaymentStatus::Pending]);

    $response = $this->actingAs($this->staff)->get($this->download.'?from=2026-12-01&to=2026-12-05');
    $response->assertOk()->assertDownload('vendas-pacotes-'.$this->pack->public_id.'-2026-12-01-2026-12-05.xlsx')
        ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
        ->assertHeader('Cache-Control', 'no-store, private');
    $path = $response->baseResponse->getFile()->getPathname();
    try {
        $book = IOFactory::load($path);
        $summary = $book->getSheetByName('Resumo');
        $buyers = $book->getSheetByName('Empresas');
        $sales = $book->getSheetByName('Vendas');
        expect($book->getSheetNames())->toBe(['Resumo', 'Empresas', 'Vendas'])
            ->and($summary->getCell('A2')->getValue())->toContain('01/12/2026 a 05/12/2026', 'Luanda')
            ->and($summary->getHighestDataRow())->toBe(7)
            ->and($summary->getCell('B7')->getValue())->toBe('Inactivo')
            ->and($summary->getCell('D7')->getValue())->toBe(2)
            ->and($summary->getCell('E7')->getValue())->toBe(1)
            ->and($summary->getCell('F7')->getValue())->toBe(125)
            ->and($summary->getCell('G7')->getValue())->toEqual(3400.55)
            ->and($summary->getCell('H7')->getValue())->toBe($this->pack->public_id)
            ->and($buyers->getHighestDataRow())->toBe(7)
            ->and($buyers->getCell('A7')->getDataType())->toBe(DataType::TYPE_STRING)
            ->and($buyers->getCell('A7')->getValue())->toBe('=1+2')
            ->and($buyers->getCell('D7')->getValue())->toBe(2)
            ->and($buyers->getCell('E7')->getValue())->toBe(125)
            ->and($buyers->getCell('F7')->getValue())->toEqual(3400.55)
            ->and($sales->getHighestDataRow())->toBe(8)
            ->and($sales->getCell('A7')->getDataType())->toBe(DataType::TYPE_NUMERIC)
            ->and($sales->getCell('A7')->getValue())->toEqualWithDelta(Date::stringToExcel('2026-12-05 23:59:59'), 0.000001)
            ->and($sales->getCell('B7')->getDataType())->toBe(DataType::TYPE_STRING)
            ->and($sales->getCell('C7')->getValue())->toBe(75)
            ->and($sales->getCell('D7')->getDataType())->toBe(DataType::TYPE_NUMERIC)
            ->and($sales->getCell('D7')->getValue())->toEqual(1900.55)
            ->and($sales->getCell('C8')->getValue())->toBe(50)
            ->and($sales->getCell('D8')->getValue())->toEqual(1500)
            ->and($sales->getTableCollection())->toHaveCount(1)
            ->and(Activity::inLog('report')->causedBy($this->staff)->sole()->getProperty('pack'))->toBe($this->pack->public_id);
    } finally {
        $book?->disconnectWorksheets();
        @unlink($path);
    }
});

test('catalogue exports include every pack and buyer regardless of pagination and handle empty periods', function (): void {
    $buyers = Workspace::factory()->count(21)->create();
    $buyers->last()->update(['name' => 'Casa da Palmeira']);
    foreach ($buyers as $buyer) {
        recordPackSale($this->pack, $buyer);
    }
    $other = DocumentPack::factory()->create(['quantity' => 100, 'amount_minor' => 260050]);
    recordPackSale($other, $buyers->first());
    DocumentPack::factory()->inactive()->create(['quantity' => 200]);
    $this->actingAs($this->staff);
    foreach (['?page=2' => 22, '?to=2026-12-01' => 0] as $query => $count) {
        $response = $this->get($this->allPacks.$query)->assertOk()->assertDownload();
        $path = $response->baseResponse->getFile()->getPathname();
        try {
            $book = IOFactory::load($path);
            $summary = $book->getSheetByName('Resumo');
            expect($summary->getHighestDataRow())->toBe(9)
                ->and($summary->getCell('D7')->getValue())->toBe($count ? 21 : 0)
                ->and($summary->getCell('G8')->getValue())->toEqual($count ? 2600.50 : 0)
                ->and($summary->getCell('D9')->getValue())->toBe(0);
            foreach (['Empresas', 'Vendas'] as $name) {
                $sheet = $book->getSheetByName($name);
                if ($count === 0) {
                    expect($sheet->getCell('A7')->getValue())->toContain('Sem vendas');
                } else {
                    expect($sheet->getHighestDataRow())->toBe(6 + $count);
                }
            }
        } finally {
            $book?->disconnectWorksheets();
            @unlink($path);
        }
    }
});

test('staff see lifetime sales by pack and company at the quantities and prices actually paid', function (): void {
    $first = Workspace::factory()->create(['name' => 'Comércio do Sul']);
    $second = Workspace::factory()->create(['name' => $first->name]);
    $other = DocumentPack::factory()->create(['quantity' => 100, 'amount_minor' => 200000]);
    $unused = DocumentPack::factory()->create(['quantity' => 200]);
    recordPackSale($this->pack, $first, [
        'paid_at' => now()->subMonth(), 'period_starts_at' => now()->subMonth(), 'period_ends_at' => now()->startOfMonth(),
    ]);
    recordPackSale($this->pack, $second, ['paid_at' => now()->subDay()]);
    $this->pack->update(['quantity' => 75, 'amount_minor' => 190055]);
    recordPackSale($this->pack, $first);
    recordPackSale($other, $first);
    $this->pack->update(['quantity' => 80, 'amount_minor' => 220000, 'is_active' => false]);

    $this->actingAs($this->staff)->get(route('support.document-packs.index'))
        ->assertInertia(fn (Assert $page) => $page->has('packs', 3)
            ->where('packs.0.public_id', $this->pack->public_id)->where('packs.0.is_active', false)
            ->where('packs.0.sales_count', 3)->where('packs.0.companies_count', 2)
            ->where('packs.0.revenue_minor', 490055)->missing('packs.0.companies')
            ->where('packs.1.public_id', $other->public_id)->where('packs.1.sales_count', 1)
            ->where('packs.1.companies_count', 1)->where('packs.1.revenue_minor', 200000)
            ->where('packs.2.public_id', $unused->public_id)->where('packs.2.sales_count', 0)
            ->where('packs.2.companies_count', 0)->where('packs.2.revenue_minor', 0));
    $this->get($this->report)->assertInertia(fn (Assert $page) => $page
        ->where('pack.sales_count', 3)->where('pack.companies_count', 2)
        ->where('pack.documents_count', 175)->where('pack.revenue_minor', 490055)
        ->has('companies.data', 2)->where('companies.data.0', [
            'public_id' => $first->public_id, 'name' => $first->name,
            'sales_count' => 2, 'documents_count' => 125, 'revenue_minor' => 340055,
            'last_paid_at' => '2026-12-15T09:00:00+01:00',
        ])->where('companies.data.1.public_id', $second->public_id)
        ->where('companies.data.1.sales_count', 1)->where('companies.data.1.revenue_minor', 150000));
});

test('only fulfilled production payments matching a paid pack charge count as sales', function (): void {
    $company = Workspace::factory()->create();
    foreach ([PaymentStatus::Pending, PaymentStatus::Rejected, PaymentStatus::Review] as $status) {
        recordPackSale($this->pack, $company, paymentData: ['status' => $status]);
    }
    recordPackSale($this->pack, $company, paymentData: ['environment' => PaymentEnvironment::Sandbox]);
    recordPackSale($this->pack, $company, paymentData: ['fulfilled_at' => null]);
    recordPackSale($this->pack, $company, paymentData: ['amount_minor' => 90000]);
    recordPackSale($this->pack, $company, paymentData: ['workspace_id' => Workspace::factory()->create()->id]);
    recordPackSale($this->pack, $company, ['status' => SubscriptionChargeStatus::Failed]);
    recordPackSale($this->pack, $company, ['extra_documents' => null, 'document_pack_id' => null]);
    SubscriptionCharge::factory()->paid()->create(['document_pack_id' => $this->pack->id, 'extra_documents' => 50]);

    $this->actingAs($this->staff)->get(route('support.document-packs.index'))->assertInertia(fn (Assert $page) => $page
        ->where('packs.0.can_delete', false)->where('packs.0.sales_count', 0)
        ->where('packs.0.companies_count', 0)->where('packs.0.revenue_minor', 0));
    $this->get($this->report)->assertInertia(fn (Assert $page) => $page->has('companies.data', 0));
});

test('buyers are paginated in stable order without limiting the totals to the visible page', function (): void {
    $buyers = Workspace::factory()->count(21)->create();
    $buyers->last()->update(['name' => 'Casa da Palmeira']);
    foreach ($buyers as $buyer) {
        recordPackSale($this->pack, $buyer);
    }
    $this->actingAs($this->staff)->get($this->report)->assertInertia(fn (Assert $page) => $page
        ->has('companies.data', 20)->where('companies.last_page', 2)->where('companies.current_page', 1)
        ->where('companies.data.0.public_id', $buyers->first()->public_id));
    $this->get($this->report.'?page=2')->assertInertia(fn (Assert $page) => $page
        ->where('pack.companies_count', 21)->where('pack.sales_count', 21)->where('pack.revenue_minor', 3150000)
        ->where('trend.points.0.sales_count', 21)->where('trend.points.0.revenue_minor', 3150000)
        ->where('companies.current_page', 2)->has('companies.data', 1)
        ->where('companies.data.0.public_id', $buyers->last()->public_id));
    $this->get($this->report.'?empresa=da%20palmeira')->assertInertia(fn (Assert $page) => $page
        ->where('pack.revenue_minor', 3150000)->where('pack.sales_count', 21)
        ->where('companies.total', 1)->where('companies.last_page', 1)
        ->where('companies.data.0.public_id', $buyers->last()->public_id));
    $this->get($this->report.'?empresa='.$buyers->last()->public_id.'&to=2025-01-01')
        ->assertInertia(fn (Assert $page) => $page->where('companies.total', 0)->has('companies.data', 0));
});
