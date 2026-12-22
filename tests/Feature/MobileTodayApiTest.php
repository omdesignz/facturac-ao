<?php

use App\Actions\SignInMobileDevice;
use App\Analytics\AgingQuery;
use App\Analytics\DashboardQuery;
use App\Analytics\ReceivablesQuery;
use App\FiscalDocumentStatus;
use App\FiscalDocumentType;
use App\Models\Customer;
use App\Models\Establishment;
use App\Models\FiscalDocument;
use App\Models\FiscalDocumentSettlement;
use App\Models\LegalEntity;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * @return array{owner: User, token: string, legalEntity: LegalEntity, establishment: Establishment, customer: Customer}
 */
function mobileCompany(string $workspaceName = 'Kwanza Mercantil'): array
{
    $owner = User::factory()->withWorkspace($workspaceName)->create();
    $workspace = $owner->currentWorkspace()->firstOrFail();

    $legalEntity = LegalEntity::factory()->configured()->create(['workspace_id' => $workspace->id]);
    $establishment = Establishment::factory()->headOffice()->create([
        'workspace_id' => $workspace->id,
        'legal_entity_id' => $legalEntity->id,
    ]);
    $customer = Customer::factory()->create([
        'workspace_id' => $workspace->id,
        'legal_entity_id' => $legalEntity->id,
        'name' => 'Mavinga & Filhos',
    ]);

    return [
        'owner' => $owner,
        'token' => $owner->createToken('iPhone', [SignInMobileDevice::TOKEN_ABILITY])->plainTextToken,
        'legalEntity' => $legalEntity,
        'establishment' => $establishment,
        'customer' => $customer,
    ];
}

/**
 * @param  array<string, mixed>  $company
 * @param  array<string, mixed>  $overrides
 */
function mobileInvoice(array $company, int $daysLate, int $grossMinor, array $overrides = []): FiscalDocument
{
    return FiscalDocument::factory()->create([
        'workspace_id' => $company['legalEntity']->workspace_id,
        'legal_entity_id' => $company['legalEntity']->id,
        'establishment_id' => $company['establishment']->id,
        'customer_id' => $company['customer']->id,
        'customer_name' => $company['customer']->name,
        'document_type' => FiscalDocumentType::Invoice,
        'status' => FiscalDocumentStatus::Valid,
        'document_date' => now()->subDays($daysLate + 30)->toDateString(),
        'due_date' => now()->subDays($daysLate)->toDateString(),
        'gross_total_minor' => $grossMinor,
        ...$overrides,
    ]);
}

test('hoje gives the money owed and the decision to make', function () {
    $company = mobileCompany();
    mobileInvoice($company, 49, 37_800_000);

    $this->withToken($company['token'])->getJson(route('mobile.v1.today'))
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('data.currency_code', $company['legalEntity']->currency_code)
        ->assertJsonPath('data.receivables.outstanding_minor', 37_800_000)
        ->assertJsonPath('data.receivables.overdue_minor', 37_800_000)
        ->assertJsonPath('data.debtors.0.name', 'Mavinga & Filhos')
        ->assertJsonPath('data.decisions.0.key', 'collection')
        ->assertJsonPath('data.decisions.0.amount_minor', 37_800_000)
        ->assertJsonPath('data.decisions.0.customer.public_id', $company['customer']->public_id);
});

test('hoje agrees with the web dashboard', function () {
    $company = mobileCompany();
    mobileInvoice($company, 10, 500_000);
    mobileInvoice($company, -5, 200_000);

    $web = $this->actingAs($company['owner'])->get(route('dashboard'))
        ->viewData('page')['props']['kpis'];

    $this->app['auth']->forgetGuards();

    $this->withToken($company['token'])->getJson(route('mobile.v1.today'))
        ->assertJsonPath('data.receivables.outstanding_minor', $web['outstanding_minor'])
        ->assertJsonPath('data.receivables.overdue_minor', $web['overdue_minor']);
});

test('one optional home read matches the separate endpoints and bounds recent records', function () {
    $company = mobileCompany();
    $stranger = mobileCompany('Outra empresa');
    mobileInvoice($stranger, 0, 29_000, ['customer_name' => 'Outro cliente']);
    foreach (range(1, 8) as $day) {
        mobileInvoice($company, $day, $day * 100);
    }

    $this->withToken($company['token']);
    $companySetup = $this->getJson(route('mobile.v1.company.setup'))->assertOk()->json('data');
    $invoice = $this->getJson(route('mobile.v1.invoices.setup'))->assertOk()->json('data');
    $recent = $this->getJson(route('mobile.v1.documents.index'))->assertOk()->json('data');
    $unread = $this->getJson(route('mobile.v1.notifications.unread'))->assertOk()->json('data.unread');
    $this->getJson(route('mobile.v1.today'))->assertOk()->assertJsonMissingPath('home')->assertJsonMissingPath('recent');

    $path = route('mobile.v1.today', ['include' => 'home']);
    $this->getJson($path)
        ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('data.receivables.outstanding_minor', 3_600)
        ->assertJsonPath('home.company', $companySetup)
        ->assertJsonPath('home.invoice.can_create', $invoice['can_create'])
        ->assertJsonPath('home.invoice.can_issue', $invoice['can_issue'])
        ->assertJsonPath('home.invoice.reason', $invoice['reason'])
        ->assertJsonPath('home.unread', $unread)
        ->assertJsonMissingPath('home.invoice.recovery_scope')
        ->assertJsonCount(5, 'recent')
        ->assertJsonPath('recent', array_slice($recent, 0, 5))
        ->assertJsonMissingPath('recent.0.delivery_email');

    $this->withHeader('X-Company', $stranger['owner']->currentWorkspace->public_id)
        ->getJson($path)->assertConflict()->assertJsonPath('error.code', 'COMPANY_CHANGED')
        ->assertJsonMissingPath('data')->assertJsonMissingPath('recent')->assertJsonMissingPath('home');
});

test('a quiet company has no decisions', function () {
    $company = mobileCompany();

    $this->withToken($company['token'])->getJson(route('mobile.v1.today'))
        ->assertOk()
        ->assertJsonPath('data.receivables.outstanding_minor', 0)
        ->assertJsonPath('data.debtors', [])
        ->assertJsonPath('data.decisions', []);
});

test('the mobile ledger keeps every due date boundary and computes one row per debtor', function () {
    $company = mobileCompany();
    $company['customer']->update(['credit_limit_minor' => 999, 'payment_terms_days' => 45]);
    $this->travelTo(CarbonImmutable::parse('2026-03-01 00:05:00', 'Africa/Luanda'));
    foreach ([-1, 0, 1, 30, 31, 60, 61, 90, 91] as $days) {
        mobileInvoice($company, $days, 100);
    }
    mobileInvoice($company, 0, 100, ['due_date' => null]);
    mobileInvoice($company, 150, 100, ['status' => FiscalDocumentStatus::Draft]);
    mobileInvoice($company, 160, 100, ['document_type' => FiscalDocumentType::InvoiceReceipt]);
    mobileInvoice($company, 170, 100, ['currency_code' => 'USD']);

    $hydrated = 0;
    FiscalDocument::retrieved(function () use (&$hydrated): void {
        $hydrated++;
    });
    DB::enableQueryLog();
    $rows = app(AgingQuery::class)->byCustomer($company['legalEntity']);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($queries)->toHaveCount(1)
        ->and($hydrated)->toBe(0)
        ->and($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray([
            'payment_terms_days' => 45, 'credit_limit_minor' => 999, 'over_limit' => true,
            'document_count' => 10, 'overdue_count' => 7, 'oldest_days_past_due' => 91,
            'outstanding_minor' => 1_000, 'overdue_minor' => 700,
            'buckets' => ['current' => 300, 'd1_30' => 200, 'd31_60' => 200, 'd61_90' => 200, 'd90_plus' => 100],
        ]);
});

test('a short debtor list keeps the order and totals of the full company ledger', function () {
    $company = mobileCompany();
    $entity = $company['legalEntity'];
    foreach ([0, 60, 30, 91, 61, 60, 1, -3, 0, 31, 90, 60] as $i => $daysLate) {
        $customer = Customer::factory()->create([
            'workspace_id' => $entity->workspace_id,
            'legal_entity_id' => $entity->id,
            'name' => 'Cliente '.$i,
        ]);
        mobileInvoice([...$company, 'customer' => $customer], $daysLate, ($i + 1) * 1000);
    }
    mobileInvoice($company, 0, 2_000_000, ['due_date' => null]);
    mobileInvoice($company, 0, 15_000);

    $aging = app(AgingQuery::class);
    $all = $aging->byCustomer($entity);
    expect($all)->toHaveCount(13);

    foreach ([0, 4, 5, 11, 20] as $limit) {
        $summary = $aging->overview($entity, $limit);
        expect($summary['customers'])->toBe(array_slice($all, 0, $limit))
            ->and($summary['customer_count'])->toBe(count($all))
            ->and($summary['totals'])->toBe($aging->totals($all))
            ->and($summary['outstanding_minor'])->toBe(array_sum(array_column($all, 'outstanding_minor')))
            ->and($summary['overdue_minor'])->toBe(array_sum(array_column($all, 'overdue_minor')))
            ->and($summary['overdue_count'])->toBe(array_sum(array_column($all, 'overdue_count')));
    }
});

test('Hoje reconciles partial settlements, standalone credits and receipts posted on a different day', function () {
    $company = mobileCompany();
    $invoice = mobileInvoice($company, 31, 10_000, ['document_no' => 'FT TESTE/1']);
    mobileInvoice($company, 30, 2_500, [
        'document_type' => FiscalDocumentType::CreditNote,
        'references_document_id' => $invoice->id,
        'references_document_no' => $invoice->document_no,
    ]);
    mobileInvoice($company, 20, 1_000, ['document_type' => FiscalDocumentType::CreditNote]);
    $receipt = mobileInvoice($company, 10, 4_000, [
        'document_type' => FiscalDocumentType::Receipt,
        'payment_date' => now()->toDateString(),
    ]);
    FiscalDocumentSettlement::query()->create([
        'workspace_id' => $invoice->workspace_id,
        'legal_entity_id' => $invoice->legal_entity_id,
        'fiscal_document_id' => $receipt->id,
        'settled_document_id' => $invoice->id,
        'settled_document_no' => $invoice->document_no,
        'amount_minor' => 4_000,
    ]);
    mobileInvoice($company, -30, 700, ['document_type' => FiscalDocumentType::InvoiceReceipt]);
    $web = app(DashboardQuery::class)->kpis($company['legalEntity'], CarbonImmutable::now());

    $response = $this->withToken($company['token'])->getJson(route('mobile.v1.today'))
        ->assertOk()
        ->assertJsonPath('data.receivables.outstanding_minor', 2_500)
        ->assertJsonPath('data.receivables.overdue_minor', 3_500)
        ->assertJsonPath('data.receivables.overdue_count', 1)
        ->assertJsonPath('data.sales_today.billed_minor', 700)
        ->assertJsonPath('data.sales_today.issued_count', 1)
        ->assertJsonPath('data.sales_today.received_minor', 4_700);

    expect($response->json('data.receivables'))->toBe([
        'outstanding_minor' => $web['outstanding_minor'],
        'overdue_minor' => $web['overdue_minor'],
        'overdue_count' => $web['overdue_count'],
    ]);
    $this->withToken($company['token'])->getJson(route('mobile.v1.customers.index'))
        ->assertOk()->assertJsonPath('data.0.outstanding_minor', 3_500);
});

test('page balances only include requested customers in the current company', function () {
    $company = mobileCompany();
    $other = mobileCompany('Outra empresa');
    $entity = $company['legalEntity'];
    $customer = $company['customer'];
    $offPage = Customer::factory()->create(['workspace_id' => $entity->workspace_id, 'legal_entity_id' => $entity->id]);
    mobileInvoice($company, 30, 10_000);
    mobileInvoice($company, 15, 20_000, ['customer_id' => $offPage->id]);
    mobileInvoice($other, 45, 50_000);

    $receivables = app(ReceivablesQuery::class);
    expect($receivables->outstandingByCustomer($entity, [$customer->id, $other['customer']->id]))
        ->toBe([$customer->id => 10_000]);
    DB::enableQueryLog();
    expect($receivables->outstandingByCustomer($entity, []))->toBe([])
        ->and(DB::getQueryLog())->toBeEmpty();
    DB::disableQueryLog();
});

test('aging keeps the first still-open invoice name and ignores openings on cleared documents', function () {
    $company = mobileCompany();
    $cleared = mobileInvoice($company, 120, 10_000, [
        'customer_name' => 'Nome antigo', 'last_opened_by_customer_at' => now(), 'document_no' => 'FT TESTE/1',
    ]);
    mobileInvoice($company, 120, 10_000, [
        'document_type' => FiscalDocumentType::CreditNote,
        'references_document_id' => $cleared->id,
        'references_document_no' => $cleared->document_no,
    ]);
    mobileInvoice($company, 2, 1_000, ['customer_name' => 'Primeiro em aberto']);
    mobileInvoice($company, 3, 500, ['customer_name' => 'Novo nome']);
    mobileInvoice($company, 1, 1_500, ['customer_id' => null, 'customer_name' => 'Consumidor final']);

    $this->withToken($company['token'])->getJson(route('mobile.v1.collections'))
        ->assertOk()->assertJsonCount(2, 'data.customers')
        ->assertJsonPath('data.customers.0.name', 'Primeiro em aberto')
        ->assertJsonPath('data.customers.0.last_opened_by_customer_at', null)
        ->assertJsonPath('data.customers.0.oldest_days_past_due', 3)
        ->assertJsonPath('data.customers.1.customer_public_id', null)
        ->assertJsonPath('data.outstanding_minor', 3_000);
});

test('cobrar lists who owes, oldest debt first, and when they opened it', function () {
    $company = mobileCompany();
    mobileInvoice($company, 49, 24_800_000, ['last_opened_by_customer_at' => '2026-10-20 09:14:00']);
    mobileInvoice($company, 21, 13_000_000, ['last_opened_by_customer_at' => '2026-10-30 09:14:00']);

    $younger = Customer::factory()->create([
        'workspace_id' => $company['legalEntity']->workspace_id,
        'legal_entity_id' => $company['legalEntity']->id,
        'name' => 'Cooperativa Kizomba',
    ]);
    mobileInvoice($company, 34, 13_110_000, ['customer_id' => $younger->id, 'customer_name' => $younger->name]);

    $response = $this->withToken($company['token'])->getJson(route('mobile.v1.collections'))
        ->assertOk()
        ->assertJsonPath('data.outstanding_minor', 50_910_000)
        ->assertJsonPath('data.overdue_minor', 50_910_000)
        ->assertJsonPath('data.customers.0.name', 'Mavinga & Filhos')
        ->assertJsonPath('data.customers.0.document_count', 2)
        ->assertJsonPath('data.customers.0.oldest_days_past_due', 49)
        ->assertJsonPath('data.customers.1.name', 'Cooperativa Kizomba')
        ->assertJsonPath('data.customers.1.last_opened_by_customer_at', null);

    expect($response->json('data.customers.0.last_opened_by_customer_at'))->toStartWith('2026-10-30');
});

test('another company\'s figures never reach the token', function () {
    $company = mobileCompany();
    mobileInvoice($company, 49, 37_800_000);
    $stranger = mobileCompany('Outra Empresa');

    $this->withToken($stranger['token'])->getJson(route('mobile.v1.today'))
        ->assertOk()
        ->assertJsonPath('data.receivables.outstanding_minor', 0)
        ->assertJsonPath('data.debtors', []);

    $this->withToken($stranger['token'])->getJson(route('mobile.v1.collections'))
        ->assertOk()
        ->assertJsonPath('data.customers', []);
});

test('a membership that has ended closes the figures', function () {
    $company = mobileCompany();
    $company['owner']->workspaceMemberships()->update(['is_active' => false]);

    $this->withToken($company['token'])->getJson(route('mobile.v1.today'))
        ->assertConflict()
        ->assertJsonPath('error.code', 'NO_WORKSPACE');
});

test('a workspace with no company set up gets a code, not a redirect', function () {
    $owner = User::factory()->withWorkspace()->create();
    $token = $owner->createToken('iPhone', [SignInMobileDevice::TOKEN_ABILITY])->plainTextToken;

    $this->withToken($token)->getJson(route('mobile.v1.collections'))
        ->assertConflict()
        ->assertJsonPath('error.code', 'COMPANY_NOT_CONFIGURED');
});

test('the figures need a token', function () {
    $this->getJson(route('mobile.v1.today'))->assertUnauthorized();
    $this->getJson(route('mobile.v1.collections'))->assertUnauthorized();
});

test('hoje gives sixty days of billing, oldest first, with quiet days at zero', function () {
    $company = mobileCompany();
    mobileInvoice($company, 0, 1_000_000, ['document_date' => now()->toDateString()]);
    mobileInvoice($company, 0, 500_000, ['document_date' => now()->subDays(3)->toDateString()]);
    mobileInvoice($company, 0, 900_000, ['document_date' => now()->subDays(60)->toDateString()]);

    $trend = $this->withToken($company['token'])->getJson(route('mobile.v1.today'))
        ->assertOk()
        ->json('data.billing_trend');

    expect($trend)->toHaveCount(60)
        ->and($trend[59])->toBe(['date' => now()->toDateString(), 'billed_minor' => 1_000_000])
        ->and($trend[56])->toBe(['date' => now()->subDays(3)->toDateString(), 'billed_minor' => 500_000])
        ->and($trend[58]['billed_minor'])->toBe(0)
        ->and($trend[0]['date'])->toBe(now()->subDays(59)->toDateString())
        ->and(array_sum(array_column($trend, 'billed_minor')))->toBe(1_500_000);
});

test('the billing trend never shows another company', function () {
    $company = mobileCompany();
    mobileInvoice($company, 0, 1_000_000, ['document_date' => now()->toDateString()]);
    $stranger = mobileCompany('Outra Empresa');

    $trend = $this->withToken($stranger['token'])->getJson(route('mobile.v1.today'))->json('data.billing_trend');

    expect(array_sum(array_column($trend, 'billed_minor')))->toBe(0);
});

test('cobrar gives the age of the debt, and each customer\'s share of it', function () {
    $company = mobileCompany();
    mobileInvoice($company, 10, 1_000_000);
    mobileInvoice($company, 45, 500_000);

    $response = $this->withToken($company['token'])->getJson(route('mobile.v1.collections'))->assertOk();
    $aging = collect($response->json('data.aging'))->keyBy('key');

    expect($aging->keys()->all())->toBe(['current', 'd1_30', 'd31_60', 'd61_90', 'd90_plus'])
        ->and($aging['d1_30']['total_minor'])->toBe(1_000_000)
        ->and($aging['d1_30']['label'])->toBe('1–30 dias')
        ->and($aging['d31_60']['total_minor'])->toBe(500_000)
        ->and($aging['current']['total_minor'])->toBe(0)
        ->and($response->json('data.customers.0.buckets.d1_30'))->toBe(1_000_000)
        ->and($response->json('data.customers.0.buckets.d31_60'))->toBe(500_000);
});
