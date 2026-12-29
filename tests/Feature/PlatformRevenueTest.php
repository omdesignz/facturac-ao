<?php

use App\Billing\SubscriptionPlanSales;
use App\Models\DocumentPack;
use App\Models\Payment;
use App\Models\SubscriptionCharge;
use App\Models\SubscriptionPackage;
use App\Models\SubscriptionPlan;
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
    $this->report = route('support.revenue.index');
    $this->export = route('support.revenue.export-excel');
});

/**
 * @param  array<string, mixed>  $chargeData
 * @param  array<string, mixed>  $paymentData
 */
function recordPlatformPayment(array $chargeData, array $paymentData = []): void
{
    $charge = SubscriptionCharge::factory()->paid()->create($chargeData);
    Payment::factory()->create([
        'payable_id' => $charge->id, 'environment' => PaymentEnvironment::Production,
        'status' => PaymentStatus::Paid, 'paid_at' => $charge->paid_at, 'fulfilled_at' => now(),
        ...$paymentData,
    ]);
}

test('only verified support staff can read the private platform revenue report', function (): void {
    $buyers = route('support.revenue.plan', SubscriptionPlan::factory()->create());
    $this->get($this->report)->assertRedirect(route('login'));
    $this->get($buyers)->assertRedirect(route('login'));
    $this->get($this->export)->assertRedirect(route('login'));
    $this->actingAs(User::factory()->withWorkspace()->create())->get($this->report)->assertNotFound();
    $this->get($buyers)->assertNotFound();
    $this->get($this->export)->assertNotFound();
    $this->actingAs(User::factory()->supportStaff()->unverified()->create())->get($this->report)
        ->assertRedirect(route('verification.notice'));
    $this->get($this->export)->assertRedirect(route('verification.notice'));
    $this->get($buyers)->assertRedirect(route('verification.notice'));
    $this->actingAs($this->staff)->get($this->report)
        ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertInertia(fn (Assert $page) => $page->component('Support/Revenue')
            ->where('total.sales_count', 0)->where('total.revenue_minor', 0)
            ->where('sources.subscriptions.sales_count', 0)->where('sources.document_packs.revenue_minor', 0)
            ->where('subscriptionBreakdown.new', ['sales_count' => 0, 'revenue_minor' => 0])
            ->where('subscriptionBreakdown.renewals', ['sales_count' => 0, 'revenue_minor' => 0])
            ->where('subscriptionBreakdown.comparison', null)
            ->where('subscriptionTrend', null)
            ->where('comparison', null)->where('trend', null)
            ->where('recentPeriod', ['from' => '2026-11-16', 'to' => '2026-12-15'])
            ->missing('payments')->missing('companies'));
    $this->getJson($this->report.'?from=2026-12-14&to=2026-12-12')
        ->assertUnprocessable()->assertJsonValidationErrors('to');
    $this->getJson($this->export.'?from=2026-12-14&to=2026-12-12')
        ->assertUnprocessable()->assertJsonValidationErrors('to');
    $this->getJson($this->export.'?from=2026-02-29')->assertUnprocessable()->assertJsonValidationErrors('from');
    $this->getJson($buyers.'?from=2026-02-29')->assertUnprocessable()->assertJsonValidationErrors('from');
    config(['impersonation.enabled' => false]);
    $this->get($this->report)->assertNotFound();
    $this->get($this->export)->assertNotFound();
    $this->get($buyers)->assertNotFound();
    expect(Activity::inLog('report')->count())->toBe(0);
});

test('plan revenue joins paid renewals and distinct buyers across intervals with the same breakdown in Excel', function (): void {
    $package = SubscriptionPackage::factory()->withPlans()->create(['name' => 'Essencial', 'sort_order' => 1]);
    [$monthly, $annual] = $package->plans;
    $other = SubscriptionPackage::factory()->withPlans(['quarterly' => 750000])->create(['name' => 'Negócio', 'sort_order' => 2]);
    $quarterly = $other->plans->sole();
    $unused = SubscriptionPackage::factory()->withPlans(['monthly' => 1200000])->create(['name' => 'Avançado', 'sort_order' => 3]);
    $first = Workspace::factory()->create(['name' => 'Comércio do Sul']);
    $second = Workspace::factory()->create(['name' => 'Mercado do Norte']);
    $base = ['subscription_plan_id' => $monthly->id, 'workspace_id' => $first->id];
    recordPlatformPayment([...$base, 'paid_at' => '2026-11-28 00:00:00', 'amount_minor' => 300000]);
    recordPlatformPayment([...$base, 'paid_at' => '2026-11-30 23:59:59', 'amount_minor' => 300000]);
    recordPlatformPayment([...$base, 'paid_at' => '2026-12-01 00:00:00', 'amount_minor' => 100000]);
    recordPlatformPayment([...$base, 'paid_at' => '2026-12-01 16:00:00', 'amount_minor' => 150055]);
    recordPlatformPayment([...$base, 'paid_at' => '2026-12-02 18:00:00', 'amount_minor' => 249945, 'workspace_id' => $second->id]);
    recordPlatformPayment([...$base, 'paid_at' => '2026-12-03 23:59:59', 'amount_minor' => 400000, 'subscription_plan_id' => $annual->id]);
    recordPlatformPayment([...$base, 'paid_at' => '2026-12-03 08:00:00', 'amount_minor' => 750000, 'subscription_plan_id' => $quarterly->id]);
    recordPlatformPayment([...$base, 'paid_at' => '2026-12-04 00:00:00']);
    recordPlatformPayment([...$base, 'paid_at' => '2026-12-03', 'amount_minor' => 150000, 'extra_documents' => 50, 'document_pack_id' => DocumentPack::sole()->id]);
    recordPlatformPayment([...$base, 'paid_at' => '2026-12-03'], ['environment' => PaymentEnvironment::Sandbox]);
    recordPlatformPayment([...$base, 'paid_at' => '2026-12-03'], ['fulfilled_at' => null]);
    $package->update(['is_active' => false]);
    $monthly->update(['is_active' => false, 'amount_minor' => 999999]);

    $dates = '?from=2026-12-01&to=2026-12-03';
    $this->actingAs($this->staff)->get($this->report.$dates)->assertOk()->assertDontSee('Comércio do Sul')
        ->assertInertia(fn (Assert $page) => $page->where('sources.subscriptions.sales_count', 5)
            ->where('sources.subscriptions.revenue_minor', 1650000)->where('sources.document_packs.revenue_minor', 150000)
            ->where('subscriptionBreakdown.new', ['sales_count' => 1, 'revenue_minor' => 249945])
            ->where('subscriptionBreakdown.renewals', ['sales_count' => 4, 'revenue_minor' => 1400055])
            ->where('subscriptionTrend.granularity', 'day')->has('subscriptionTrend.points', 3)
            ->where('subscriptionTrend.points.0.from', '2026-12-01T00:00:00+01:00')
            ->where('subscriptionTrend.points.0.new_revenue_minor', 0)->where('subscriptionTrend.points.0.renewal_revenue_minor', 250055)
            ->where('subscriptionTrend.points.1.new_revenue_minor', 249945)->where('subscriptionTrend.points.1.renewal_revenue_minor', 0)
            ->where('subscriptionTrend.points.2.new_revenue_minor', 0)->where('subscriptionTrend.points.2.renewal_revenue_minor', 1150000)
            ->where('subscriptionTrend.points.2.to', '2026-12-03T23:59:59+01:00')
            ->where('subscriptionBreakdown.comparison.new.previous_revenue_minor', 300000)
            ->where('subscriptionBreakdown.comparison.new.revenue_change_percent', fn (float $change): bool => round($change, 3) === -16.685)
            ->where('subscriptionBreakdown.comparison.renewals.previous_revenue_minor', 300000)
            ->where('subscriptionBreakdown.comparison.renewals.revenue_change_percent', fn (float $change): bool => round($change, 3) === 366.685)
            ->has('plans', 3)->where('plans.0.name', 'Essencial')->where('plans.0.public_id', $package->public_id)
            ->where('plans.0.sales_count', 4)->where('plans.0.companies_count', 2)->where('plans.0.revenue_minor', 900000)
            ->where('plans.0.breakdown.new', ['sales_count' => 1, 'revenue_minor' => 249945])
            ->where('plans.0.breakdown.renewals', ['sales_count' => 3, 'revenue_minor' => 650055])
            ->where('plans.0.breakdown.comparison.new.previous_revenue_minor', 300000)
            ->where('plans.0.breakdown.comparison.new.revenue_change_percent', fn (float $change): bool => round($change, 3) === -16.685)
            ->where('plans.0.breakdown.comparison.renewals.previous_revenue_minor', 300000)
            ->where('plans.0.breakdown.comparison.renewals.revenue_change_percent', fn (float $change): bool => round($change, 3) === 116.685)
            ->where('plans.0.comparison.sales_change_percent', 100)->where('plans.0.comparison.revenue_change_percent', 50)
            ->where('plans.0.periods.0.label', 'Mensal')->where('plans.0.periods.0.sales_count', 3)
            ->where('plans.0.periods.0.revenue_minor', 500000)->where('plans.0.periods.1.revenue_minor', 400000)
            ->where('plans.0.trend.points.2.renewal_revenue_minor', 400000)
            ->where('plans.1.trend.points.0.renewal_revenue_minor', 0)->where('plans.1.trend.points.2.renewal_revenue_minor', 750000)
            ->where('plans.2.trend', null)
            ->where('plans.1.revenue_minor', 750000)->where('plans.2.public_id', $unused->public_id)
            ->where('plans.1.breakdown.new.revenue_minor', 0)
            ->where('plans.1.breakdown.renewals', ['sales_count' => 1, 'revenue_minor' => 750000])
            ->where('plans.1.breakdown.comparison.renewals.previous_revenue_minor', 0)
            ->where('plans.1.breakdown.comparison.renewals.revenue_change_percent', null)
            ->where('plans.2.breakdown.comparison.renewals.revenue_change_percent', 0)
            ->where('plans.2.breakdown.new.revenue_minor', 0)->where('plans.2.breakdown.renewals.revenue_minor', 0)
            ->where('plans.2.sales_count', 0)->where('plans.2.companies_count', 0)->where('plans.2.revenue_minor', 0)
            ->missing('plans.0.id')->missing('plans.0.periods.0.id')->missing('companies'));

    $detail = route('support.revenue.plan', $package);
    $this->get($detail.$dates)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertInertia(fn (Assert $page) => $page->component('Support/SubscriptionPlanSales')
            ->where('period', null)->where('plan.sales_count', 4)->has('companies.data', 2)
            ->where('plan.breakdown.renewals.revenue_minor', 650055)
            ->where('plan.trend.points.2.renewal_revenue_minor', 400000)
            ->where('plan.periods.0.trend.points.1.new_revenue_minor', 249945)
            ->where('plan.periods.0.trend.points.2.renewal_revenue_minor', 0)
            ->where('plan.periods.1.trend.points.2.renewal_revenue_minor', 400000)
            ->where('plan.periods.0.breakdown.new', ['sales_count' => 1, 'revenue_minor' => 249945])
            ->where('plan.periods.0.breakdown.renewals', ['sales_count' => 2, 'revenue_minor' => 250055])
            ->where('plan.periods.1.breakdown.renewals', ['sales_count' => 1, 'revenue_minor' => 400000])
            ->where('plan.periods.0.breakdown.comparison.renewals.previous_revenue_minor', 300000)
            ->where('plan.periods.0.breakdown.comparison.renewals.revenue_change_percent', fn (float $change): bool => round($change, 2) === -16.65)
            ->where('plan.periods.1.breakdown.comparison.renewals.revenue_change_percent', null)
            ->where('previousPeriod', ['from' => '2026-11-28', 'to' => '2026-11-30'])
            ->where('companies.data.0.public_id', $first->public_id)->where('companies.data.0.sales_count', 3)
            ->where('companies.data.0.revenue_minor', 650055)->where('companies.data.0.last_paid_at', '2026-12-03T23:59:59+01:00')
            ->where('companies.data.1.public_id', $second->public_id)->missing('companies.data.0.id'));
    $this->get(route('support.revenue.plan', [$package, $monthly]).$dates)
        ->assertInertia(fn (Assert $page) => $page->where('period', $monthly->public_id)
            ->where('companies.data.0.name', 'Mercado do Norte')->where('companies.data.1.sales_count', 2)
            ->where('companies.data.1.revenue_minor', 250055));
    $this->get(route('support.revenue.plan', [$package, $quarterly]))->assertNotFound();
    $this->get(route('support.revenue.plan', $package->id))->assertNotFound();
    $this->get(route('support.revenue.plan', $unused).$dates)->assertInertia(fn (Assert $page) => $page->has('companies.data', 0));

    $response = $this->get($this->export.$dates)->assertOk()->assertDownload();
    $path = $response->baseResponse->getFile()->getPathname();
    try {
        $book = IOFactory::createReader('Xlsx')->setIncludeCharts(true)->load($path);
        $summary = $book->getSheetByName('Resumo');
        $plans = $book->getSheetByName('Planos');
        $periods = $book->getSheetByName('Períodos');
        $buyers = $book->getSheetByName('Empresas');
        expect($summary->rangeToArray('A15:C16', null, false, false))->toEqual([
            ['Novas subscrições', 1, 2499.45], ['Renovações', 4, 14000.55],
        ])
            ->and($summary->getCell('D15')->getValue())->toEqualWithDelta(249945 / 1650000, 0.000001)
            ->and($summary->getCell('D16')->getValue())->toEqualWithDelta(1400055 / 1650000, 0.000001)
            ->and($summary->getStyle('D15')->getNumberFormat()->getFormatCode())->toBe('0.00%')
            ->and($summary->rangeToArray('E15:I16', null, false, false))->toEqual([
                [1, 0, 3000, -0.16685, 0.5], [1, 3, 3000, 3.66685, 0.5],
            ])
            ->and($summary->getCell('H15')->getDataType())->toBe(DataType::TYPE_NUMERIC)
            ->and($summary->getStyle('H15')->getNumberFormat()->getFormatCode())->toContain('0.00#%')
            ->and($summary->getStyle('G16')->getNumberFormat()->getFormatCode())->toBe('#,##0.00')
            ->and($plans->getCell('A2')->getValue())->toContain('01/12/2026 a 03/12/2026', '28/11/2026 a 30/11/2026')
            ->and($plans->getCell('A3')->getValue())->toContain('«Novo» indica que não houve compras no período anterior')
            ->and($plans->rangeToArray('A7:Q7', null, false, false)[0])->toEqual([
                'Essencial', 4, 2, 9000, 2499.45, 3000, -0.16685, 6500.55, 3000, 1.16685, 1, 3, 2, 1, 6000, 0.5, $package->public_id,
            ])
            ->and($plans->rangeToArray('D8:L9', null, false, false))->toEqual([
                [7500, 0, 0, 0, 7500, 0, 'Novo', 0, 1], [0, 0, 0, 0, 0, 0, 0, 0, 0],
            ])
            ->and($plans->getCell('P8')->getValue())->toBe('Novo')
            ->and($plans->getCell('F7')->getDataType())->toBe(DataType::TYPE_NUMERIC)
            ->and($plans->getStyle('E7')->getNumberFormat()->getFormatCode())->toBe('#,##0.00')
            ->and($plans->getStyle('G7')->getNumberFormat()->getFormatCode())->toContain('0.00#%')
            ->and($plans->getStyle('J7')->getNumberFormat()->getFormatCode())->toContain('0.00#%')
            ->and($plans->getStyle('P7')->getNumberFormat()->getFormatCode())->toContain('%')
            ->and($periods->getCell('E7')->getValue())->toEqual(5000)->and($periods->getCell('B7')->getValue())->toBe('Mensal')
            ->and($periods->rangeToArray('F7:J7', null, false, false)[0])->toEqual([2499.45, 3000, -0.16685, 2500.55, 3000])
            ->and($periods->getCell('K7')->getValue())->toEqualWithDelta(-49945 / 300000, 0.000001)
            ->and($periods->rangeToArray('F8:M8', null, false, false)[0])->toEqual([0, 0, 0, 4000, 0, 'Novo', 0, 1])
            ->and($periods->getCell('S8')->getValue())->toBe($annual->public_id)->and($periods->getCell('Q8')->getValue())->toBe('Novo')
            ->and($buyers->getHighestDataRow())->toBe(10)
            ->and($buyers->rangeToArray('A8:E8', null, false, false)[0])->toEqual(['Essencial', 'Mensal', $first->name, 2, 2500.55])
            ->and($buyers->getCell('E8')->getDataType())->toBe(DataType::TYPE_NUMERIC)
            ->and($buyers->getCell('F9')->getValue())->toEqualWithDelta(Date::stringToExcel('2026-12-03 23:59:59'), 0.000001)
            ->and($buyers->getCell('G8')->getValue())->toBe($first->public_id)
            ->and($buyers->getCell('H8')->getValue())->toBe($package->public_id)
            ->and($buyers->getCell('I8')->getValue())->toBe($monthly->public_id);

        $trends = $book->getSheetByName('Subscrições');
        expect($trends->getChartCount())->toBe(4)
            ->and($trends->getCell('A8')->getValue())->toBe('01/12/2026')
            ->and($trends->getCell('B8')->getValue())->toEqual(Date::stringToExcel('2026-12-01 00:00:00'))
            ->and($trends->getCell('C10')->getValue())->toEqualWithDelta(Date::stringToExcel('2026-12-03 23:59:59'), 0.000001)
            ->and($trends->rangeToArray('D8:E10', null, false, false))->toEqual([[0, 2500.55], [2499.45, 0], [0, 11500]])
            ->and($trends->getCell('A25')->getValue())->toContain('Essencial', $package->public_id)
            ->and($trends->rangeToArray('D27:E29', null, false, false))->toEqual([[0, 2500.55], [2499.45, 0], [0, 4000]])
            ->and($trends->getCell('E48')->getValue())->toEqual(7500)
            ->and($trends->rangeToArray('D65:E67', null, false, false))->toEqual([[0, 0], [0, 0], [0, 0]]);
        foreach ([8, 27, 46, 65] as $index => $firstRow) {
            $lastRow = $firstRow + 2;
            $plot = $trends->getChartByIndex($index)->getPlotArea()->getPlotGroupByIndex(0);
            expect($plot->getPlotType())->toBe('barChart')
                ->and($plot->getPlotGrouping())->toBe('clustered')
                ->and($plot->getPlotCategoryByIndex(0)->getDataValues())->toBe(['01/12/2026', '02/12/2026', '03/12/2026']);
            foreach (['D', 'E'] as $series => $column) {
                $values = $plot->getPlotValuesByIndex($series);
                $reference = '$'.$column.'$';
                expect($values->getDataSource())->toBe("'Subscrições'!".$reference.$firstRow.':'.$reference.$lastRow)
                    ->and($values->getDataValues())->toEqual(array_column($trends->rangeToArray("{$column}{$firstRow}:{$column}{$lastRow}", null, false, false), 0));
            }
        }
    } finally {
        $book?->disconnectWorksheets();
        @unlink($path);
    }
});

test('subscription trends clip Luanda calendar intervals, retain quiet periods and reconcile to paid totals', function (string $from, string $unit, int $firstSale, int $nextSale): void {
    $base = ['workspace_id' => Workspace::factory()->create()->id, 'subscription_plan_id' => SubscriptionPlan::factory()->create()->id];
    recordPlatformPayment([...$base, 'paid_at' => '2026-11-29 23:59:59', 'amount_minor' => 93001]);
    recordPlatformPayment([...$base, 'paid_at' => '2026-12-01 00:00:00', 'amount_minor' => 120002]);
    recordPlatformPayment([...$base, 'paid_at' => '2026-12-03 23:59:59', 'amount_minor' => 300003]);
    recordPlatformPayment([...$base, 'paid_at' => '2026-12-04 00:00:00', 'amount_minor' => 999999]);

    $plan = (new SubscriptionPlanSales($from, '2026-12-03'))->plans()[0];
    $points = $plan['trend']['points'];
    expect($plan['trend']['granularity'])->toBe($unit)
        ->and($points[0]['from'])->toBe($from.'T00:00:00+01:00')
        ->and($points[array_key_last($points)]['to'])->toBe('2026-12-03T23:59:59+01:00')
        ->and($points[0]['new_revenue_minor'])->toBe(0)->and($points[0]['renewal_revenue_minor'])->toBe(0)
        ->and($points[$firstSale]['new_revenue_minor'])->toBe(93001)
        ->and($points[$nextSale]['renewal_revenue_minor'])->toBe(420005)
        ->and(array_sum(array_column($points, 'new_revenue_minor')))->toBe($plan['breakdown']['new']['revenue_minor'])
        ->and(array_sum(array_column($points, 'renewal_revenue_minor')))->toBe($plan['breakdown']['renewals']['revenue_minor']);
})->with([
    'Sunday to Monday' => ['2026-10-15', 'week', 6, 7],
    'November to December' => ['2026-05-18', 'month', 6, 7],
    'same calendar year' => ['2022-11-29', 'year', 4, 4],
]);

test('new and renewal changes use combined amounts even when a plan loses all its buyers', function (): void {
    $monthly = SubscriptionPlan::factory()->create(['sort_order' => 1]);
    $retired = SubscriptionPlan::factory()->inactive()->create(['sort_order' => 2]);
    $returning = Workspace::factory()->create();
    $repeat = ['workspace_id' => $returning->id, 'subscription_plan_id' => $retired->id];
    recordPlatformPayment([...$repeat, 'paid_at' => '2025-11-30', 'amount_minor' => 250000]);
    recordPlatformPayment([...$repeat, 'paid_at' => '2026-11-30 00:00:00', 'amount_minor' => 100000]);
    recordPlatformPayment(['subscription_plan_id' => $retired->id, 'paid_at' => '2026-11-30', 'amount_minor' => 300000]);
    recordPlatformPayment(['subscription_plan_id' => $monthly->id, 'paid_at' => '2026-11-30 23:59:59', 'amount_minor' => 100000]);
    recordPlatformPayment(['subscription_plan_id' => $monthly->id, 'paid_at' => '2026-12-01 00:00:00', 'amount_minor' => 200000]);
    recordPlatformPayment([...$repeat, 'subscription_plan_id' => $monthly->id, 'paid_at' => '2026-12-01 23:59:59', 'amount_minor' => 100000]);

    $this->actingAs($this->staff)->get($this->report.'?from=2026-12-01&to=2026-12-01')
        ->assertInertia(fn (Assert $page) => $page
            ->where('subscriptionTrend.granularity', 'hour')->has('subscriptionTrend.points', 24)
            ->where('subscriptionTrend.points.0.new_revenue_minor', 200000)
            ->where('subscriptionTrend.points.1.renewal_revenue_minor', 0)
            ->where('subscriptionTrend.points.23.renewal_revenue_minor', 100000)
            ->where('plans.0.breakdown.comparison.new.revenue_change_percent', 100)
            ->where('plans.0.breakdown.comparison.renewals.revenue_change_percent', null)
            ->where('plans.1.companies_count', 0)
            ->where('plans.1.breakdown.comparison.new.revenue_change_percent', -100)
            ->where('plans.1.breakdown.comparison.renewals.revenue_change_percent', -100)
            ->where('subscriptionBreakdown.comparison.new.previous_revenue_minor', 400000)
            ->where('subscriptionBreakdown.comparison.new.revenue_change_percent', -50)
            ->where('subscriptionBreakdown.comparison.renewals.previous_revenue_minor', 100000)
            ->where('subscriptionBreakdown.comparison.renewals.revenue_change_percent', 0));
});

test('only the first paid subscription is new even with a pack, backfilled payments and tied confirmations', function (): void {
    $company = Workspace::factory()->create();
    $first = SubscriptionPlan::factory()->inactive()->create(['sort_order' => 1]);
    $second = SubscriptionPlan::factory()->create(['sort_order' => 2]);
    $base = ['workspace_id' => $company->id, 'subscription_plan_id' => $second->id];
    recordPlatformPayment([...$base, 'paid_at' => '2026-10-01', 'amount_minor' => 150000, 'extra_documents' => 50, 'document_pack_id' => DocumentPack::sole()->id]);
    recordPlatformPayment([...$base, 'paid_at' => '2026-12-01', 'amount_minor' => 99500]);
    recordPlatformPayment([...$base, 'paid_at' => '2026-10-07', 'amount_minor' => 80055, 'subscription_plan_id' => $first->id]);
    recordPlatformPayment([...$base, 'paid_at' => '2026-10-07', 'amount_minor' => 90000]);

    $this->actingAs($this->staff)->get($this->report.'?to=2026-10-07')->assertInertia(fn (Assert $page) => $page
        ->where('subscriptionBreakdown.comparison', null)->where('plans.1.breakdown.comparison', null)
        ->where('sources.document_packs.revenue_minor', 150000)
        ->has('subscriptionTrend.points', 1)
        ->where('subscriptionTrend.points.0.from', '2026-10-07T00:00:00+01:00')
        ->where('subscriptionTrend.points.0.new_revenue_minor', 80055)
        ->where('subscriptionTrend.points.0.renewal_revenue_minor', 90000)
        ->where('subscriptionBreakdown.new', ['sales_count' => 1, 'revenue_minor' => 80055])
        ->where('subscriptionBreakdown.renewals', ['sales_count' => 1, 'revenue_minor' => 90000])
        ->where('plans.0.breakdown.new.revenue_minor', 80055)->where('plans.1.breakdown.renewals.revenue_minor', 90000));
    $this->get($this->report.'?from=2026-12-01')->assertInertia(fn (Assert $page) => $page
        ->where('comparison.sources.subscriptions.previous_sales_count', 0)
        ->where('subscriptionBreakdown.new.sales_count', 0)
        ->where('subscriptionBreakdown.renewals', ['sales_count' => 1, 'revenue_minor' => 99500])
        ->has('subscriptionTrend.points', 15)->where('subscriptionTrend.points.0.renewal_revenue_minor', 99500)
        ->where('subscriptionTrend.points.14.to', '2026-12-15T23:59:59+01:00')
        ->where('plans.1.breakdown.renewals.revenue_minor', 99500));
});

test('standalone plans and same-named buyers remain distinct with all buyer pages exported safely', function (): void {
    $plan = SubscriptionPlan::factory()->inactive()->create(['name' => '=2+2']);
    $other = SubscriptionPlan::factory()->create(['name' => $plan->name]);
    $companies = Workspace::factory()->count(21)->create(['name' => '=1+1']);
    foreach ($companies as $company) {
        recordPlatformPayment(['subscription_plan_id' => $plan->id, 'workspace_id' => $company->id, 'amount_minor' => 100055]);
    }
    recordPlatformPayment(['subscription_plan_id' => $other->id, 'amount_minor' => 99999]);
    $url = route('support.revenue.plan', $plan);
    $this->actingAs($this->staff)->get($url)->assertInertia(fn (Assert $page) => $page
        ->where('plan.public_id', $plan->public_id)->where('plan.comparison', null)->where('plan.companies_count', 21)
        ->where('plan.revenue_minor', 2101155)->has('companies.data', 20)->where('companies.last_page', 2));
    $this->get($url.'?page=2')->assertInertia(fn (Assert $page) => $page->has('companies.data', 1)
        ->where('companies.data.0.public_id', $companies->last()->public_id));
    $this->get($url.'?empresa='.$companies->last()->public_id)->assertInertia(fn (Assert $page) => $page
        ->where('plan.revenue_minor', 2101155)->where('plan.companies_count', 21)
        ->where('companies.search', $companies->last()->public_id)->where('companies.total', 1)
        ->where('companies.last_page', 1)->where('companies.data.0.public_id', $companies->last()->public_id));
    $this->get($url.'?empresa=ausente')->assertInertia(fn (Assert $page) => $page
        ->where('companies.total', 0)->has('companies.data', 0)->where('plan.sales_count', 21));
    $this->getJson($url.'?empresa[]=0')->assertUnprocessable()->assertJsonValidationErrors('empresa');
    $response = $this->get($this->export.'?page=2')->assertOk()->assertDownload();
    $path = $response->baseResponse->getFile()->getPathname();
    try {
        $book = IOFactory::load($path);
        $plans = $book->getSheetByName('Planos');
        $buyers = $book->getSheetByName('Empresas');
        expect($plans->getHighestDataColumn(6))->toBe('I')->and($plans->getHighestDataRow())->toBe(8)
            ->and($plans->getCell('A3')->getValue())->not->toContain('«Novo»')
            ->and($plans->rangeToArray('E7:H7', null, false, false)[0])->toEqual([21011.55, 0, 21, 0])
            ->and($plans->getCell('I7')->getValue())->toBe($plan->public_id)
            ->and($plans->getCell('A7')->getDataType())->toBe(DataType::TYPE_STRING)
            ->and($plans->getCell('A7')->getValue())->toBe('=2+2')
            ->and($buyers->getHighestDataRow())->toBe(28)
            ->and($buyers->getCell('C7')->getDataType())->toBe(DataType::TYPE_STRING)
            ->and($buyers->getCell('C7')->getValue())->toBe('=1+1')
            ->and($buyers->getCell('G27')->getValue())->toBe($companies->last()->public_id);
    } finally {
        $book?->disconnectWorksheets();
        @unlink($path);
    }
    expect(fn () => (new SubscriptionPlanSales)->companiesForExport(21))->toThrow(ValidationException::class, '21 linhas');
});

test('the private revenue workbook matches the dashboard by source, combined change and Luanda interval', function (): void {
    $pack = DocumentPack::sole();
    $extra = ['document_pack_id' => $pack->id, 'extra_documents' => 50];
    recordPlatformPayment(['paid_at' => '2026-11-27 23:59:59', 'amount_minor' => 777000]);
    recordPlatformPayment(['paid_at' => '2026-11-28 00:00:00', 'amount_minor' => 450000]);
    recordPlatformPayment([...$extra, 'paid_at' => '2026-11-30 23:59:59', 'amount_minor' => 150000]);
    recordPlatformPayment(['paid_at' => '2026-12-01 00:00:00', 'amount_minor' => 375000]);
    recordPlatformPayment([...$extra, 'paid_at' => '2026-12-03 14:15:00', 'amount_minor' => 150055]);
    recordPlatformPayment([...$extra, 'paid_at' => '2026-12-03 23:59:59', 'amount_minor' => 224945]);
    recordPlatformPayment(['paid_at' => '2026-12-04 00:00:00', 'amount_minor' => 900000]);
    recordPlatformPayment(['paid_at' => '2026-12-02'], ['environment' => PaymentEnvironment::Sandbox]);
    recordPlatformPayment([...$extra, 'paid_at' => '2026-12-02'], ['fulfilled_at' => null]);
    $pack->update(['is_active' => false, 'amount_minor' => 900000]);

    $dates = '?from=2026-12-01&to=2026-12-03';
    $this->actingAs($this->staff)->get($this->report.$dates)
        ->assertInertia(fn (Assert $page) => $page->where('total.revenue_minor', 750000)
            ->where('comparison.total.revenue_change_percent', 25)->where('trend.points.1.sales_count', 0));
    $response = $this->get($this->export.$dates)
        ->assertOk()->assertDownload('receita-facturac-2026-12-01-2026-12-03.xlsx')
        ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
        ->assertHeader('Cache-Control', 'no-store, private');
    $path = $response->baseResponse->getFile()->getPathname();
    try {
        $book = IOFactory::load($path);
        $summary = $book->getSheetByName('Resumo');
        $history = $book->getSheetByName('Evolução');
        expect($book->getSheetNames())->toBe(['Resumo', 'Evolução', 'Planos', 'Períodos', 'Empresas', 'Subscrições'])
            ->and($summary->getCell('A2')->getValue())->toContain('01/12/2026 a 03/12/2026', '28/11/2026 a 30/11/2026', 'Luanda')
            ->and($summary->rangeToArray('A7:E7', null, false, false)[0])->toEqual(['Subscrições', 1, 3750, 0.5, 1])
            ->and($summary->getCell('F7')->getValue())->toEqual(0)
            ->and($summary->getCell('H7')->getValue())->toEqualWithDelta(-1 / 6, 0.000001)
            ->and($summary->getCell('I7')->getValue())->toEqual(0.75)
            ->and($summary->rangeToArray('A8:I8', null, false, false)[0])->toEqual(['Documentos extra', 2, 3750, 0.5, 1, 1, 1500, 1.5, 0.25])
            ->and($summary->rangeToArray('A9:I9', null, false, false)[0])->toEqual(['Total', 3, 7500, 1, 2, 0.5, 6000, 0.25, 1])
            ->and($summary->getCell('H9')->getDataType())->toBe(DataType::TYPE_NUMERIC)
            ->and($summary->getStyle('H9')->getNumberFormat()->getFormatCode())->toContain('%')
            ->and($summary->getStyle('D8')->getNumberFormat()->getFormatCode())->toBe('0.00%')
            ->and($summary->getTableCollection()[0]->getRange())->toBe('A6:I8')
            ->and($history->getHighestDataRow())->toBe(9)
            ->and($history->getCell('A7')->getValue())->toEqual(Date::stringToExcel('2026-12-01 00:00:00'))
            ->and($history->getCell('B9')->getValue())->toEqualWithDelta(Date::stringToExcel('2026-12-03 23:59:59'), 0.000001)
            ->and($history->rangeToArray('C7:D9', null, false, false))->toEqual([[1, 3750], [0, 0], [2, 3750]]);
        $activity = Activity::inLog('report')->causedBy($this->staff)->sole();
        expect($activity->description)->toBe('platform revenue exported to Excel')
            ->and($activity->getProperty('from'))->toBe('2026-12-01')
            ->and($activity->getProperty('to'))->toBe('2026-12-03')
            ->and($activity->getProperty('sha256'))->toBe(hash_file('sha256', $path));
    } finally {
        $book?->disconnectWorksheets();
        @unlink($path);
    }
});

test('revenue downloads handle periods without a positive baseline or current revenue', function (string $dates, float $revenue, int|string|null $change): void {
    recordPlatformPayment(['paid_at' => '2026-12-10 23:59:59', 'amount_minor' => 190055]);
    $response = $this->actingAs($this->staff)->get($this->export.$dates)->assertOk()->assertDownload();
    $path = $response->baseResponse->getFile()->getPathname();
    try {
        $book = IOFactory::createReader('Xlsx')->setIncludeCharts(true)->load($path);
        $summary = $book->getSheetByName('Resumo');
        $history = $book->getSheetByName('Evolução');
        $trends = $book->getSheetByName('Subscrições');
        expect($summary->getCell('C9')->getValue())->toEqual($revenue)
            ->and($summary->getCell('C15')->getValue())->toEqual($revenue)
            ->and($summary->getCell('C16')->getValue())->toEqual(0)
            ->and($summary->getCell('D15')->getValue())->toEqual($revenue ? 1 : '—')
            ->and($summary->getCell('D16')->getValue())->toEqual($revenue ? 0 : '—');
        if ($change === null) {
            expect($summary->getHighestDataColumn(6))->toBe('D')
                ->and($summary->getHighestDataColumn(14))->toBe('D')
                ->and($summary->getCell('H15')->getValue())->toBeNull()
                ->and($summary->getCell('A2')->getValue())->not->toContain('Período anterior')
                ->and($summary->getCell('A11')->getValue())->toContain('Sem período anterior');
        } else {
            expect($summary->getCell('H9')->getValue())->toEqual($change)
                ->and($summary->getCell('F7')->getValue())->toEqual($change)
                ->and($summary->getCell('H8')->getValue())->toEqual(0)
                ->and($summary->getCell('G15')->getValue())->toEqual($revenue ? 0 : 1900.55)
                ->and($summary->getCell('H15')->getValue())->toEqual($change)
                ->and($summary->getCell('H16')->getValue())->toEqual(0)
                ->and($summary->getCell('I15')->getValue())->toEqual($revenue ? '—' : 1)
                ->and($book->getSheetByName('Planos')->getCell('G7')->getValue())->toEqual($change);
        }
        if ($revenue === 0.0) {
            expect($summary->getCell('D9')->getValue())->toBe('—')
                ->and($trends->getChartCount())->toBe(0)
                ->and($trends->getCell('A7')->getValue())->toContain('Sem subscrições pagas')
                ->and($history->getCell('A7')->getValue())->toContain('Sem vendas');
        } elseif ($change === 'Novo') {
            expect($summary->getCell('I9')->getValue())->toBe('—')
                ->and($trends->getCell('A8')->getValue())->toBe('00:00')
                ->and($trends->getCell('A31')->getValue())->toBe('23:00')
                ->and($trends->rangeToArray('D31:E31', null, false, false)[0])->toEqual([1900.55, 0])
                ->and($history->getHighestDataRow())->toBe(30)
                ->and($history->getCell('D30')->getValue())->toEqual(1900.55);
        }
    } finally {
        $book?->disconnectWorksheets();
        @unlink($path);
    }
})->with([
    'new sales and hourly intervals' => ['?from=2026-12-10&to=2026-12-10', 1900.55, 'Novo'],
    'full decline' => ['?from=2026-12-11&to=2026-12-11', 0.0, -1],
    'from a date through today' => ['?from=2026-12-11', 0.0, -1],
    'all history' => ['', 1900.55, null],
    'only an end date' => ['?to=2026-12-09', 0.0, null],
]);

test('platform income adds original subscription and pack payments across companies on their Luanda confirmation dates', function (): void {
    $company = Workspace::factory()->create(['name' => 'Private Buyer']);
    $pack = DocumentPack::sole();
    $subscription = ['workspace_id' => $company->id, 'amount_minor' => 450000];
    $extra = ['document_pack_id' => $pack->id, 'extra_documents' => 50, 'amount_minor' => 150000];
    recordPlatformPayment([...$subscription, 'paid_at' => '2026-11-28 23:59:59']);
    recordPlatformPayment([...$subscription, 'paid_at' => '2026-11-29 00:00:00']);
    recordPlatformPayment([...$extra, 'paid_at' => '2026-11-30 23:59:59']);
    recordPlatformPayment([...$subscription, 'paid_at' => '2026-12-01 00:00:00', 'amount_minor' => 375000]);
    recordPlatformPayment([...$extra, 'paid_at' => '2026-12-02 12:00:00']);
    recordPlatformPayment([...$extra, 'paid_at' => '2026-12-02 23:59:59', 'amount_minor' => 225000]);
    recordPlatformPayment([...$subscription, 'paid_at' => '2026-12-03 00:00:00']);
    $pack->update(['amount_minor' => 250000, 'is_active' => false]);

    $dates = '?from=2026-12-01&to=2026-12-02';
    $this->actingAs($this->staff)->get($this->report.$dates)
        ->assertDontSee('Private Buyer')
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters', ['from' => '2026-12-01', 'to' => '2026-12-02'])
            ->where('total.sales_count', 3)->where('total.revenue_minor', 750000)
            ->where('sources.subscriptions.sales_count', 1)->where('sources.subscriptions.revenue_minor', 375000)
            ->where('subscriptionBreakdown.new.revenue_minor', 0)->where('subscriptionBreakdown.renewals.revenue_minor', 375000)
            ->where('subscriptionBreakdown.comparison.new.previous_revenue_minor', 0)
            ->where('subscriptionBreakdown.comparison.new.revenue_change_percent', 0)
            ->where('subscriptionBreakdown.comparison.renewals.previous_revenue_minor', 450000)
            ->where('subscriptionBreakdown.comparison.renewals.revenue_change_percent', fn (float $change): bool => round($change, 2) === -16.67)
            ->where('sources.document_packs.sales_count', 2)->where('sources.document_packs.revenue_minor', 375000)
            ->where('comparison.from', '2026-11-29')->where('comparison.to', '2026-11-30')
            ->where('comparison.total.previous_sales_count', 2)->where('comparison.total.previous_revenue_minor', 600000)
            ->where('comparison.total.sales_change_percent', 50)->where('comparison.total.revenue_change_percent', 25)
            ->where('comparison.sources.subscriptions.sales_change_percent', 0)
            ->where('comparison.sources.document_packs.revenue_change_percent', 150)
            ->where('trend.granularity', 'day')->has('trend.points', 2)
            ->where('trend.points.0.sales_count', 1)->where('trend.points.0.revenue_minor', 375000)
            ->where('trend.points.1.sales_count', 2)->where('trend.points.1.revenue_minor', 375000));
    $this->get(route('support.document-packs.index').$dates)->assertInertia(fn (Assert $page) => $page
        ->where('comparison.total.revenue_change_percent', 150)->where('comparison.total.revenue_minor', 375000));
    $this->get($this->report)->assertInertia(fn (Assert $page) => $page
        ->where('subscriptionBreakdown.new', ['sales_count' => 1, 'revenue_minor' => 450000])
        ->where('subscriptionBreakdown.renewals', ['sales_count' => 3, 'revenue_minor' => 1275000])
        ->where('subscriptionBreakdown.comparison', null)
        ->where('total.sales_count', 7)->where('total.revenue_minor', 2250000)->where('comparison', null));
    $this->get($this->report.'?from=2026-12-04&to=2026-12-04')->assertInertia(fn (Assert $page) => $page
        ->where('total.sales_count', 0)->where('trend', null)->where('comparison.total.revenue_change_percent', -100)
        ->where('subscriptionBreakdown.comparison.renewals.revenue_change_percent', -100)
        ->where('comparison.sources.document_packs.revenue_change_percent', 0));
});

test('free grants, unfulfilled, unmatched, test and non-production payments never contribute to app revenue', function (): void {
    $charge = ['amount_minor' => 190055, 'workspace_id' => Workspace::factory()->create()->id];
    SubscriptionCharge::factory()->paid()->create(['amount_minor' => 0]);
    SubscriptionCharge::factory()->paid()->create($charge);
    recordPlatformPayment([...$charge, 'amount_minor' => 0]);
    recordPlatformPayment($charge, ['environment' => PaymentEnvironment::Sandbox]);
    recordPlatformPayment($charge, ['provider' => 'other']);
    recordPlatformPayment($charge, ['amount_minor' => 1000]);
    recordPlatformPayment($charge, ['workspace_id' => Workspace::factory()->create()->id]);
    recordPlatformPayment($charge, ['status' => PaymentStatus::Review]);
    recordPlatformPayment($charge, ['fulfilled_at' => null]);
    recordPlatformPayment($charge, ['paid_at' => null]);
    recordPlatformPayment([...$charge, 'currency_code' => 'USD'], ['currency_code' => 'USD']);
    recordPlatformPayment([...$charge, 'status' => SubscriptionChargeStatus::Pending]);
    recordPlatformPayment($charge);
    $this->actingAs($this->staff)->get($this->report.'?from=2026-12-15')
        ->assertInertia(fn (Assert $page) => $page->where('total.sales_count', 1)
            ->where('subscriptionBreakdown.new', ['sales_count' => 1, 'revenue_minor' => 190055])
            ->where('subscriptionBreakdown.renewals.sales_count', 0)
            ->where('total.revenue_minor', 190055)->where('comparison.total.revenue_change_percent', null)
            ->where('sources.document_packs.sales_count', 0)->where('trend.points.0.revenue_minor', 190055));
});
