<?php

use App\Analytics\AgingQuery;
use App\Analytics\AnalyticsPeriod;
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
use Inertia\Testing\AssertableInertia as Assert;

/**
 * @return array{owner: User, legalEntity: LegalEntity, establishment: Establishment, customer: Customer}
 */
function analyticsFixture(): array
{
    $owner = User::factory()->withWorkspace('VAP Análises')->create();
    $workspace = $owner->currentWorkspace()->firstOrFail();

    $legalEntity = LegalEntity::factory()->configured()->create([
        'workspace_id' => $workspace->id,
        'tax_identification_number' => '5000000123',
    ]);

    $establishment = Establishment::factory()->headOffice()->create([
        'workspace_id' => $workspace->id,
        'legal_entity_id' => $legalEntity->id,
    ]);

    $customer = Customer::factory()->create([
        'workspace_id' => $workspace->id,
        'legal_entity_id' => $legalEntity->id,
        'name' => 'Kwanza Mercantil, Lda.',
        'tax_identification_number' => '5411111111',
    ]);

    return compact('owner', 'legalEntity', 'establishment', 'customer');
}

/**
 * @param  array<string, mixed>  $fixture
 */
function issueDocument(
    array $fixture,
    FiscalDocumentType $type,
    int $grossMinor,
    ?string $date = null,
    ?string $dueDate = null,
    int $taxMinor = 0,
    ?FiscalDocument $references = null,
): FiscalDocument {
    return FiscalDocument::factory()->create([
        'workspace_id' => $fixture['legalEntity']->workspace_id,
        'legal_entity_id' => $fixture['legalEntity']->id,
        'establishment_id' => $fixture['establishment']->id,
        'customer_id' => $fixture['customer']->id,
        'customer_name' => $fixture['customer']->name,
        'document_type' => $type,
        'status' => FiscalDocumentStatus::Valid,
        'document_no' => $type->value.' 2026/'.fake()->unique()->numberBetween(1, 9999),
        'document_date' => $date ?? now()->toDateString(),
        'due_date' => $dueDate,
        'gross_total_minor' => $grossMinor,
        'net_total_minor' => $grossMinor - $taxMinor,
        'tax_payable_minor' => $taxMinor,
        // Set here rather than after the fact: an issued document is immutable,
        // which is exactly the behaviour being relied on elsewhere.
        'references_document_id' => $references?->id,
        'references_document_no' => $references?->document_no,
    ]);
}

function settle(FiscalDocument $receipt, FiscalDocument $invoice, int $amountMinor): void
{
    FiscalDocumentSettlement::query()->create([
        'workspace_id' => $invoice->workspace_id,
        'legal_entity_id' => $invoice->legal_entity_id,
        'fiscal_document_id' => $receipt->id,
        'settled_document_id' => $invoice->id,
        'settled_document_no' => $invoice->document_no,
        'amount_minor' => $amountMinor,
    ]);
}

/** Reloads a document with the balance subqueries attached. */
function withBalances(FiscalDocument $document): FiscalDocument
{
    return app(ReceivablesQuery::class)
        ->withBalances(FiscalDocument::query()->whereKey($document->id))
        ->sole();
}

// ------------------------------------------------------- receivable arithmetic

test('an unpaid invoice is outstanding in full', function () {
    $fixture = analyticsFixture();
    $invoice = issueDocument($fixture, FiscalDocumentType::Invoice, 500_000);

    $receivables = app(ReceivablesQuery::class);

    expect($receivables->outstandingMinor(withBalances($invoice)))->toBe(500_000)
        ->and($receivables->paidMinor(withBalances($invoice)))->toBe(0);
});

test('a receipt reduces what the invoice still owes', function () {
    $fixture = analyticsFixture();
    $invoice = issueDocument($fixture, FiscalDocumentType::Invoice, 500_000);
    $receipt = issueDocument($fixture, FiscalDocumentType::IssuedReceipt, 0);

    settle($receipt, $invoice, 200_000);

    $receivables = app(ReceivablesQuery::class);

    expect($receivables->outstandingMinor(withBalances($invoice)))->toBe(300_000)
        ->and($receivables->paidMinor(withBalances($invoice)))->toBe(200_000);
});

test('an invoice-receipt is paid the moment it is issued', function () {
    $fixture = analyticsFixture();
    $document = issueDocument($fixture, FiscalDocumentType::InvoiceReceipt, 750_000);

    $receivables = app(ReceivablesQuery::class);

    expect($receivables->outstandingMinor(withBalances($document)))->toBe(0)
        ->and($receivables->paidMinor(withBalances($document)))->toBe(750_000);
});

test('sales paid on issue stay on the statement without increasing the running balance', function (): void {
    $fixture = analyticsFixture();
    $invoice = issueDocument($fixture, FiscalDocumentType::Invoice, 500_000);
    $invoiceReceipt = issueDocument($fixture, FiscalDocumentType::InvoiceReceipt, 150_000);
    $ticket = issueDocument($fixture, FiscalDocumentType::SalesTicket, 25_000);
    $receipt = issueDocument($fixture, FiscalDocumentType::Receipt, 200_000);
    settle($receipt, $invoice, 200_000);

    $this->actingAs($fixture['owner'])
        ->get(route('customers.show', $fixture['customer']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('summary.paid_minor', 375_000)
            ->where('summary.outstanding_minor', 300_000)
            ->has('statement', 4)
            ->where('statement.0.balance_minor', 500_000)
            ->where('statement.1.public_id', $invoiceReceipt->public_id)
            ->where('statement.1.movement_minor', 0)
            ->where('statement.1.balance_minor', 500_000)
            ->where('statement.2.public_id', $ticket->public_id)
            ->where('statement.2.movement_minor', 0)
            ->where('statement.2.balance_minor', 500_000)
            ->where('statement.3.movement_minor', -200_000)
            ->where('statement.3.balance_minor', 300_000)
        );
});

test('crediting a sale paid on issue is listed without lowering what the customer owes', function (FiscalDocumentType $paidOnIssue): void {
    $fixture = analyticsFixture();
    $invoice = issueDocument($fixture, FiscalDocumentType::Invoice, 500_000);
    $paid = issueDocument($fixture, $paidOnIssue, 150_000);
    $paidCredit = issueDocument($fixture, FiscalDocumentType::CreditNote, 150_000, references: $paid);
    issueDocument($fixture, FiscalDocumentType::CreditNote, 100_000, references: $invoice);
    issueDocument($fixture, FiscalDocumentType::CreditNote, 50_000);

    $this->actingAs($fixture['owner'])
        ->get(route('customers.show', $fixture['customer']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('summary.outstanding_minor', 350_000)
            ->has('statement', 5)
            ->where('statement.1.balance_minor', 500_000)
            ->where('statement.2.public_id', $paidCredit->public_id)
            ->where('statement.2.movement_minor', 0)
            ->where('statement.2.balance_minor', 500_000)
            ->where('statement.3.movement_minor', -100_000)
            ->where('statement.3.balance_minor', 400_000)
            ->where('statement.4.movement_minor', -50_000)
            ->where('statement.4.balance_minor', 350_000)
        );
})->with([FiscalDocumentType::InvoiceReceipt, FiscalDocumentType::SalesTicket]);

test('a credit note reduces the invoice it references', function () {
    $fixture = analyticsFixture();
    $invoice = issueDocument($fixture, FiscalDocumentType::Invoice, 500_000);

    issueDocument($fixture, FiscalDocumentType::CreditNote, 150_000, references: $invoice);

    expect(app(ReceivablesQuery::class)->outstandingMinor(withBalances($invoice)))
        ->toBe(350_000);
});

test('an invoice paid and credited to zero is not left owing a negative', function () {
    $fixture = analyticsFixture();
    $invoice = issueDocument($fixture, FiscalDocumentType::Invoice, 500_000);
    $receipt = issueDocument($fixture, FiscalDocumentType::IssuedReceipt, 0);

    settle($receipt, $invoice, 400_000);
    issueDocument($fixture, FiscalDocumentType::CreditNote, 200_000, references: $invoice);

    expect(app(ReceivablesQuery::class)->outstandingMinor(withBalances($invoice)))
        ->toBe(0);
});

test('a standalone receipt is not itself a receivable', function () {
    $fixture = analyticsFixture();
    $receipt = issueDocument($fixture, FiscalDocumentType::IssuedReceipt, 300_000);

    expect(app(ReceivablesQuery::class)->outstandingMinor(withBalances($receipt)))
        ->toBe(0);
});

test('a draft is neither billed nor owed', function () {
    $fixture = analyticsFixture();

    FiscalDocument::factory()->create([
        'workspace_id' => $fixture['legalEntity']->workspace_id,
        'legal_entity_id' => $fixture['legalEntity']->id,
        'establishment_id' => $fixture['establishment']->id,
        'customer_id' => $fixture['customer']->id,
        'status' => FiscalDocumentStatus::Draft,
        'gross_total_minor' => 999_999,
    ]);

    $this->actingAs($fixture['owner'])
        ->get(route('customers.show', $fixture['customer']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('summary.billed_minor', 0)
            ->where('summary.document_count', 0)
        );
});

test('an overdue invoice is counted only while money remains on it', function () {
    $fixture = analyticsFixture();

    $overdue = issueDocument(
        $fixture,
        FiscalDocumentType::Invoice,
        400_000,
        date: now()->subMonthsNoOverflow(2)->toDateString(),
        dueDate: now()->subMonthNoOverflow()->toDateString(),
    );

    $receivables = app(ReceivablesQuery::class);

    expect($receivables->isOverdue(withBalances($overdue)))->toBeTrue();

    $receipt = issueDocument($fixture, FiscalDocumentType::IssuedReceipt, 0);
    settle($receipt, $overdue, 400_000);

    expect($receivables->isOverdue(withBalances($overdue)))->toBeFalse();
});

test('an invoice with no due date is never overdue', function () {
    $fixture = analyticsFixture();

    $invoice = issueDocument(
        $fixture,
        FiscalDocumentType::Invoice,
        400_000,
        date: now()->subYear()->toDateString(),
        dueDate: null,
    );

    expect(app(ReceivablesQuery::class)->isOverdue(withBalances($invoice)))
        ->toBeFalse();
});

test('a credit note reverses tax as well as value', function () {
    $fixture = analyticsFixture();

    issueDocument($fixture, FiscalDocumentType::Invoice, 1_140_000, taxMinor: 140_000);
    issueDocument($fixture, FiscalDocumentType::CreditNote, 114_000, taxMinor: 14_000);

    $this->actingAs($fixture['owner'])
        ->get(route('customers.show', $fixture['customer']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('summary.billed_minor', 1_140_000)
            ->where('summary.credited_minor', 114_000)
            // Leaving the tax un-reversed would overstate what is owed to the AGT.
            ->where('summary.tax_minor', 126_000)
            ->where('summary.outstanding_minor', 1_026_000)
        );
});

// ------------------------------------------------------------ customer profile

test('the profile shows every document issued to that customer', function () {
    $fixture = analyticsFixture();

    issueDocument($fixture, FiscalDocumentType::Invoice, 500_000);
    issueDocument($fixture, FiscalDocumentType::InvoiceReceipt, 250_000);

    $this->actingAs($fixture['owner'])
        ->get(route('customers.show', $fixture['customer']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Customers/Show')
            ->where('customer.name', 'Kwanza Mercantil, Lda.')
            ->where('summary.billed_minor', 750_000)
            ->where('summary.paid_minor', 250_000)
            ->where('summary.outstanding_minor', 500_000)
            ->has('documents.data', 2)
            ->has('trend', 12)
        );
});

test('another customer documents never leak onto this profile', function () {
    $fixture = analyticsFixture();
    $other = Customer::factory()->create([
        'workspace_id' => $fixture['legalEntity']->workspace_id,
        'legal_entity_id' => $fixture['legalEntity']->id,
        'name' => 'Outro Cliente',
    ]);

    issueDocument($fixture, FiscalDocumentType::Invoice, 500_000);

    FiscalDocument::factory()->create([
        'workspace_id' => $fixture['legalEntity']->workspace_id,
        'legal_entity_id' => $fixture['legalEntity']->id,
        'establishment_id' => $fixture['establishment']->id,
        'customer_id' => $other->id,
        'status' => FiscalDocumentStatus::Valid,
        'gross_total_minor' => 999_999,
    ]);

    $this->actingAs($fixture['owner'])
        ->get(route('customers.show', $fixture['customer']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('documents.data', 1)
            ->where('summary.billed_minor', 500_000)
        );
});

test('a customer from another workspace cannot be opened', function () {
    $fixture = analyticsFixture();
    $intruder = User::factory()->withWorkspace('Intruso')->create();
    LegalEntity::factory()->configured()->create([
        'workspace_id' => $intruder->currentWorkspace()->firstOrFail()->id,
        'tax_identification_number' => '5000000999',
    ]);

    $this->actingAs($intruder)
        ->get(route('customers.show', $fixture['customer']))
        ->assertForbidden();
});

test('the twelve-month trend compares against the same month a year earlier', function () {
    $fixture = analyticsFixture();
    $now = CarbonImmutable::now('Africa/Luanda');

    issueDocument($fixture, FiscalDocumentType::Invoice, 300_000, date: $now->toDateString());
    issueDocument(
        $fixture,
        FiscalDocumentType::Invoice,
        100_000,
        date: $now->subYear()->toDateString(),
    );

    $this->actingAs($fixture['owner'])
        ->get(route('customers.show', $fixture['customer']))
        ->assertInertia(function (Assert $page) {
            $trend = $page->toArray()['props']['trend'];
            $lastMonth = $trend[count($trend) - 1];

            expect($lastMonth['value'])->toBe(300_000)
                ->and($lastMonth['comparison'])->toBe(100_000);
        });
});

// ----------------------------------------------------------------- analytics

test('the analytics page reports the period against the one before it', function () {
    $fixture = analyticsFixture();
    $now = CarbonImmutable::now('Africa/Luanda');

    issueDocument($fixture, FiscalDocumentType::Invoice, 800_000, date: $now->toDateString());
    issueDocument(
        $fixture,
        FiscalDocumentType::Invoice,
        400_000,
        date: $now->subMonthNoOverflow()->startOfMonth()->toDateString(),
    );

    $this->actingAs($fixture['owner'])
        ->get(route('analytics.index', ['period' => 'this_month']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Analytics/Index')
            ->where('summary.billed_minor', 800_000)
            ->where('previousSummary.billed_minor', 400_000)
            ->where('period.key', 'this_month')
        );
});

test('a period still running is compared with the same stretch of the one before', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-10 12:00', 'Africa/Luanda'));

    try {
        $month = AnalyticsPeriod::fromKey('this_month');
        $quarter = AnalyticsPeriod::fromKey('this_quarter');
        $year = AnalyticsPeriod::fromKey('this_year');
        $rolling = AnalyticsPeriod::fromKey('last_12_months');
        $closed = AnalyticsPeriod::fromKey('last_month');
    } finally {
        CarbonImmutable::setTestNow();
    }

    expect($month->end->toDateString())->toBe('2026-11-10')
        ->and($month->previousStart->toDateString())->toBe('2026-10-01')
        ->and($month->previousEnd->toDateString())->toBe('2026-10-10')
        ->and($month->comparisonLabel)->toBe('Os mesmos dias do mês anterior')
        ->and($quarter->previousStart->toDateString())->toBe('2026-07-01')
        ->and($quarter->previousEnd->toDateString())->toBe('2026-08-10')
        ->and($year->previousStart->toDateString())->toBe('2025-01-01')
        ->and($year->previousEnd->toDateString())->toBe('2025-11-10')
        ->and($rolling->previousEnd->toDateString())->toBe('2025-11-10')
        ->and($closed->previousStart->toDateString())->toBe('2026-09-01')
        ->and($closed->previousEnd->toDateString())->toBe('2026-09-30')
        ->and($closed->comparisonLabel)->toBe('Mês anterior');
});

test('the last day of a long month is compared with the whole shorter month before it', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-03-31 09:00', 'Africa/Luanda'));

    try {
        $month = AnalyticsPeriod::fromKey('this_month');
    } finally {
        CarbonImmutable::setTestNow();
    }

    expect($month->previousStart->toDateString())->toBe('2026-02-01')
        ->and($month->previousEnd->toDateString())->toBe('2026-02-28');
});

test('an unknown period falls back to this month rather than erroring', function () {
    $fixture = analyticsFixture();

    $this->actingAs($fixture['owner'])
        ->get(route('analytics.index', ['period' => 'since-the-dawn-of-time']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('period.key', 'this_month'));
});

test('every calendar bucket is plotted, including the empty ones', function () {
    $fixture = analyticsFixture();

    $this->actingAs($fixture['owner'])
        ->get(route('analytics.index', ['period' => 'last_12_months']))
        ->assertOk()
        ->assertInertia(function (Assert $page) {
            // A month with no invoices must show as zero, not vanish and let
            // the line pretend the gap was never there.
            expect($page->toArray()['props']['trend'])->toHaveCount(12);
        });
});

test('top customers are ranked by what they were billed', function () {
    $fixture = analyticsFixture();
    $small = Customer::factory()->create([
        'workspace_id' => $fixture['legalEntity']->workspace_id,
        'legal_entity_id' => $fixture['legalEntity']->id,
        'name' => 'Cliente Pequeno',
    ]);

    issueDocument($fixture, FiscalDocumentType::Invoice, 900_000);
    issueDocument(
        [...$fixture, 'customer' => $small],
        FiscalDocumentType::Invoice,
        100_000,
    );

    $this->actingAs($fixture['owner'])
        ->get(route('analytics.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('topCustomers.0.label', 'Kwanza Mercantil, Lda.')
            ->where('topCustomers.0.value', 900_000)
            ->where('topCustomers.1.label', 'Cliente Pequeno')
        );
});

test('receipts are excluded from billed revenue so payment is not double counted', function () {
    $fixture = analyticsFixture();

    $invoice = issueDocument($fixture, FiscalDocumentType::Invoice, 500_000);
    $receipt = issueDocument($fixture, FiscalDocumentType::IssuedReceipt, 500_000);
    settle($receipt, $invoice, 500_000);

    $this->actingAs($fixture['owner'])
        ->get(route('analytics.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('summary.billed_minor', 500_000)
            ->where('summary.paid_minor', 500_000)
            ->where('summary.outstanding_minor', 0)
        );
});

test('the period options are offered to the interface', function () {
    $fixture = analyticsFixture();

    $this->actingAs($fixture['owner'])
        ->get(route('analytics.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('periods', count(AnalyticsPeriod::options()))
            ->has('operations.acceptance_rate')
            ->has('operations.drafts_open')
        );
});

test('a company without a fiscal identity is sent to onboarding first', function () {
    $owner = User::factory()->withWorkspace('Sem identidade')->create();

    $this->actingAs($owner)
        ->get(route('analytics.index'))
        ->assertRedirect(route('onboarding'));
});

test('a receipt is not shown with a due date it cannot have', function () {
    $fixture = analyticsFixture();

    issueDocument(
        $fixture,
        FiscalDocumentType::IssuedReceipt,
        0,
        dueDate: now()->addDays(30)->toDateString(),
    );

    $this->actingAs($fixture['owner'])
        ->get(route('customers.show', $fixture['customer']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('documents.data.0.due_date', null)
            ->where('documents.data.0.is_billable', false)
        );
});

test('the value mix leaves out types that carry no value of their own', function () {
    $fixture = analyticsFixture();

    issueDocument($fixture, FiscalDocumentType::Invoice, 500_000);
    issueDocument($fixture, FiscalDocumentType::IssuedReceipt, 0);

    $this->actingAs($fixture['owner'])
        ->get(route('customers.show', $fixture['customer']))
        ->assertInertia(function (Assert $page) {
            $labels = collect($page->toArray()['props']['typeMix'])->pluck('label');

            // A zero-length bar on a value chart reads as "worth nothing"
            // rather than "not measured here".
            expect($labels)->toContain('Factura')
                ->and($labels)->not->toContain('Recibo emitido');
        });
});

test('a credit note applied to an invoice is not subtracted twice', function () {
    $fixture = analyticsFixture();
    $invoice = issueDocument($fixture, FiscalDocumentType::Invoice, 500_000);

    issueDocument($fixture, FiscalDocumentType::CreditNote, 100_000, references: $invoice);

    $this->actingAs($fixture['owner'])
        ->get(route('customers.show', $fixture['customer']))
        // The credit is already netted off the invoice it names. Taking it off
        // the total again would report 300 000 and understate the debt.
        ->assertInertia(fn (Assert $page) => $page
            ->where('summary.outstanding_minor', 400_000)
            ->where('summary.credited_minor', 100_000)
        );
});

test('a credit note tied to no invoice still comes off the total', function () {
    $fixture = analyticsFixture();

    issueDocument($fixture, FiscalDocumentType::Invoice, 500_000);
    issueDocument($fixture, FiscalDocumentType::CreditNote, 100_000);

    $this->actingAs($fixture['owner'])
        ->get(route('customers.show', $fixture['customer']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('summary.outstanding_minor', 400_000)
        );
});

test('receipt allocations are totalled with the statement even for a customer with many receipts', function (): void {
    $fixture = analyticsFixture();
    $first = issueDocument($fixture, FiscalDocumentType::Invoice, 400_000);
    $last = issueDocument($fixture, FiscalDocumentType::Invoice, 200_000);
    foreach (range(1, 10) as $ignored) {
        $receipt = issueDocument($fixture, FiscalDocumentType::Receipt, 45_000);
        settle($receipt, $first, 30_000);
        settle($receipt, $last, 15_000);
    }

    $query = ReceivablesQuery::issued($fixture['customer']->fiscalDocuments()->getQuery());
    DB::enableQueryLog();
    $rows = app(AgingQuery::class)->statement($query);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($queries)->toHaveCount(1)
        ->and($rows)->toHaveCount(12)
        ->and($rows[2]['movement_minor'])->toBe(-45_000)
        ->and($rows[11]['balance_minor'])->toBe(150_000);
});

test('the summary is one grouped query however many documents there are', function () {
    $fixture = analyticsFixture();

    foreach (range(1, 30) as $ignored) {
        issueDocument($fixture, FiscalDocumentType::Invoice, 10_000);
    }

    DB::enableQueryLog();
    app(ReceivablesQuery::class)->summarise(
        ReceivablesQuery::issued($fixture['customer']->fiscalDocuments()->getQuery()),
    );
    $queries = DB::getRawQueryLog();
    DB::disableQueryLog();

    // Aggregating in PHP would have meant loading all thirty rows; this must
    // stay a single round trip whatever the volume.
    expect($queries)->toHaveCount(1)
        ->and($queries[0]['raw_query'])->toContain('sum(');
});

test('the document table is paged rather than loaded whole', function () {
    $fixture = analyticsFixture();

    foreach (range(1, 30) as $ignored) {
        issueDocument($fixture, FiscalDocumentType::Invoice, 10_000);
    }

    $this->actingAs($fixture['owner'])
        ->get(route('customers.show', $fixture['customer']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('documents.data', 25)
            ->where('documents.total', 30)
            // The summary still covers all thirty, not just the page.
            ->where('summary.billed_minor', 300_000)
        );
});

test('starting a blank invoice from the customer profile includes the active buyer even outside the first page without writing', function () {
    $fixture = analyticsFixture();
    $customer = $fixture['customer'];
    $customer->update(['payment_terms_days' => 14, 'name' => 'Zumbi']);
    Customer::factory()->count(250)->sequence(fn ($row) => [
        'name' => 'A '.$row->index,
        'tax_identification_number' => (string) (5110000000 + $row->index),
    ])->create(['workspace_id' => $customer->workspace_id, 'legal_entity_id' => $customer->legal_entity_id]);

    $this->actingAs($fixture['owner'])->get(route('invoices.create', ['cliente' => $customer->public_id]))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Invoices/Create')
        ->where('initialCustomerId', $customer->public_id)
        ->where('customers.250.public_id', $customer->public_id)
        ->where('customers.250.payment_terms_days', 14)
        ->where('document.document_type', 'FT')
        ->where('document.public_id', null)
        ->where('document.document_no', null));
    expect(FiscalDocument::query()->count())->toBe(0);
});

test('a profile shortcut never seeds a disabled, unrelated or ambiguous invoice recipient', function () {
    $fixture = analyticsFixture();
    $customer = $fixture['customer'];
    $other = analyticsFixture()['customer'];

    $this->actingAs($fixture['owner'])
        ->get(route('invoices.create', ['cliente' => $other->public_id]))->assertNotFound();
    $this->get(route('invoices.create', ['cliente' => $customer->public_id, 'type' => 'NC']))->assertNotFound();
    foreach (['repeat', 'corrigir'] as $key) {
        $this->get(route('invoices.create', ['cliente' => $customer->public_id, $key => $other->public_id]))
            ->assertSessionHasErrors('cliente');
    }
    $customer->update(['is_active' => false]);
    $this->get(route('invoices.create', ['cliente' => $customer->public_id]))->assertNotFound();
    expect(FiscalDocument::query()->count())->toBe(0);
});
