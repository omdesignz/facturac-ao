<?php

use App\AgtSubmissionStatus;
use App\Fiscal\Documents\AgtStatusPresentation;
use App\FiscalDocumentStatus;
use App\FiscalDocumentType;
use App\Models\AgtSubmission;
use App\Models\CatalogueItem;
use App\Models\Customer;
use App\Models\Establishment;
use App\Models\FiscalDocument;
use App\Models\LegalEntity;
use App\Models\StockLevel;
use App\Models\User;
use App\Notifications\DocumentRejectedByAgt;
use App\WorkspaceRole;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * @return array{owner: User, legalEntity: LegalEntity, establishment: Establishment}
 */
function dashboardFixture(): array
{
    $owner = User::factory()->withWorkspace('VAP Painel')->create();
    $workspace = $owner->currentWorkspace()->firstOrFail();

    $legalEntity = LegalEntity::factory()->configured()->create([
        'workspace_id' => $workspace->id,
    ]);

    $establishment = Establishment::factory()->headOffice()->create([
        'workspace_id' => $workspace->id,
        'legal_entity_id' => $legalEntity->id,
    ]);

    return compact('owner', 'legalEntity', 'establishment');
}

/**
 * @param  array{owner: User, legalEntity: LegalEntity, establishment: Establishment}  $fixture
 * @param  array<string, mixed>  $attributes
 */
function dashboardDocument(array $fixture, array $attributes = []): FiscalDocument
{
    return FiscalDocument::factory()->issued()->create([
        'workspace_id' => $fixture['legalEntity']->workspace_id,
        'legal_entity_id' => $fixture['legalEntity']->id,
        'establishment_id' => $fixture['establishment']->id,
        'document_type' => FiscalDocumentType::Invoice,
        // Numbers are unique per workspace, as they are in a real series.
        'document_no' => 'FT TESTE/'.fake()->unique()->numberBetween(1, 99_999),
        'customer_name' => 'Mavinga & Filhos, Lda.',
        'gross_total_minor' => 136_800_000,
        'tax_payable_minor' => 16_800_000,
        'net_total_minor' => 120_000_000,
        ...$attributes,
    ]);
}

test('a workspace that has not set up its company sees the checklist and no figures', function () {
    $owner = User::factory()->withWorkspace('VAP Sem Empresa')->create();

    $this->actingAs($owner)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard')
            ->where('companyReadiness.configured', false)
            ->where('setupGuideUrl', config('user-guide.quick_start'))
            ->where('kpis', null)
            ->where('focus', null)
            ->where('review', null)
            ->has('now')
        );
});

test('a configured company with nothing issued gets zeros and no focus document', function () {
    $fixture = dashboardFixture();

    $this->actingAs($fixture['owner'])
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('setupGuideUrl', config('user-guide.quick_start'))
            ->where('kpis.issued_today', 0)
            ->where('kpis.billed_today_minor', 0)
            ->where('kpis.outstanding_minor', 0)
            ->where('focus', null)
            ->where('review.attention_count', 0)
            ->where('review.overdue_count', 0)
            ->where('documentOverview.issued', 0)
            ->where('documentOverview.total', 0)
        );
});

test('the monthly document overview uses current balances and isolates company currency and dates', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-07 12:00:00', 'Africa/Luanda'));
    $fixture = dashboardFixture();

    dashboardDocument($fixture, ['document_type' => FiscalDocumentType::InvoiceReceipt]);
    dashboardDocument($fixture, ['due_date' => now()->addMonth()->toDateString()]);
    dashboardDocument($fixture, ['due_date' => null]);
    dashboardDocument($fixture, ['document_date' => '2026-11-01', 'due_date' => null]);
    dashboardDocument($fixture, ['due_date' => now()->subDay()->toDateString()]);
    $credited = dashboardDocument($fixture);
    dashboardDocument($fixture, [
        'document_type' => FiscalDocumentType::CreditNote,
        'references_document_id' => $credited->id,
    ]);
    dashboardDocument($fixture, ['document_type' => FiscalDocumentType::Receipt]);
    dashboardDocument($fixture, ['currency_code' => 'USD']);
    dashboardDocument($fixture, ['document_date' => '2026-10-31']);
    dashboardDocument($fixture, ['document_date' => '2026-11-08']);
    dashboardDocument($fixture, ['status' => FiscalDocumentStatus::Draft, 'document_no' => null]);
    dashboardDocument($fixture, ['status' => FiscalDocumentStatus::Draft, 'document_type' => FiscalDocumentType::CreditNote, 'document_no' => null]);
    dashboardDocument(dashboardFixture());

    $this->actingAs($fixture['owner'])
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('documentOverview.from', '2026-11-01')
            ->where('documentOverview.to', '2026-11-07')
            ->where('documentOverview.cleared', 2)
            ->where('documentOverview.current', 3)
            ->where('documentOverview.overdue', 1)
            ->where('documentOverview.drafts', 1)
            ->where('documentOverview.issued', 6)
            ->where('documentOverview.total', 7)
        );
});

test('today is billed from issued documents only and compared with the same weekday last week', function () {
    $fixture = dashboardFixture();
    $today = CarbonImmutable::now();

    dashboardDocument($fixture, ['document_date' => $today->toDateString(), 'gross_total_minor' => 50_000_000]);
    dashboardDocument($fixture, ['document_date' => $today->subWeek()->toDateString(), 'gross_total_minor' => 40_000_000]);

    // A draft is not revenue: nobody has been asked for that money yet.
    FiscalDocument::factory()->create([
        'workspace_id' => $fixture['legalEntity']->workspace_id,
        'legal_entity_id' => $fixture['legalEntity']->id,
        'establishment_id' => $fixture['establishment']->id,
        'document_date' => $today->toDateString(),
        'gross_total_minor' => 99_000_000,
    ]);

    $this->actingAs($fixture['owner'])
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('kpis.billed_today_minor', 50_000_000)
            ->where('kpis.billed_last_week_minor', 40_000_000)
            ->where('kpis.issued_today', 1)
            ->where('review.drafts_open', 1)
        );
});

test('a document the AGT marked invalid leads the page with the AGT explanation', function () {
    $fixture = dashboardFixture();

    // An overdue invoice is urgent too, but an invalid document comes first.
    dashboardDocument($fixture, [
        'document_no' => 'FT 2026/90',
        'document_date' => now()->subDays(40)->toDateString(),
        'due_date' => now()->subDays(10)->toDateString(),
    ]);

    $invalid = dashboardDocument($fixture, [
        'document_no' => 'FT 2026/148',
        'status' => FiscalDocumentStatus::Invalid,
    ]);

    AgtSubmission::factory()->create([
        'fiscal_document_id' => $invalid->id,
        'status' => AgtSubmissionStatus::Invalid,
        'safe_message' => 'O NIF do adquirente não foi reconhecido.',
        'last_error_codes' => ['E-104'],
        'submitted_at' => now()->subMinutes(3),
        'failed_at' => now()->subMinutes(2),
    ]);
    recordAuthoritativeAgtAcceptance($invalid, 'I');

    $this->actingAs($fixture['owner'])
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('focus.reason', 'invalid')
            ->where('focus.document_no', 'FT 2026/148')
            ->where('focus.agt_message', 'A AGT reportou o documento inválido na data indicada.')
            ->where('focus.agt_error_codes', [])
            ->where('focus.steps.3.key', 'agt')
            ->where('focus.steps.3.state', 'error')
            ->where('kpis.attention_count', 2)
            ->where('review.attention_count', 2)
        );
});

test('without an AGT problem the most overdue invoice leads, with how late it is', function () {
    $fixture = dashboardFixture();

    dashboardDocument($fixture, [
        'document_no' => 'FT 2026/90',
        'status' => FiscalDocumentStatus::Valid,
        'document_date' => now()->subDays(40)->toDateString(),
        'due_date' => now()->subDays(10)->toDateString(),
    ]);

    $this->actingAs($fixture['owner'])
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('focus.reason', 'overdue')
            ->where('focus.document_no', 'FT 2026/90')
            ->where('focus.days_past_due', 10)
            ->where('focus.outstanding_minor', 136_800_000)
            ->where('focus.steps.4.key', 'paid')
            ->where('focus.steps.4.state', 'error')
            ->where('kpis.overdue_count', 1)
        );
});

test('on a quiet day the latest document leads and an invoice-receipt counts as paid', function () {
    $fixture = dashboardFixture();

    $document = dashboardDocument($fixture, [
        'document_no' => 'FR 2026/22',
        'document_type' => FiscalDocumentType::InvoiceReceipt,
        'status' => FiscalDocumentStatus::Valid,
    ]);

    recordAuthoritativeAgtAcceptance($document);

    $this->actingAs($fixture['owner'])
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('focus.reason', 'latest')
            ->where('focus.document_no', 'FR 2026/22')
            ->where('focus.agt_message', 'A AGT reportou validação na data indicada.')
            ->where('focus.steps.4.state', 'done')
            ->where('kpis.valid_today', 1)
        );
});

test('a validated document reads "Validada" however old the observation and says nothing to the bell', function () {
    $fixture = dashboardFixture();

    $document = dashboardDocument($fixture, [
        'document_no' => 'FR 2026/23',
        'document_type' => FiscalDocumentType::InvoiceReceipt,
        'status' => FiscalDocumentStatus::Valid,
    ]);

    recordAuthoritativeAgtAcceptance($document);

    $nextDay = CarbonImmutable::now()->addDay();

    expect(AgtStatusPresentation::label($document->refresh(), CarbonImmutable::now()))->toBe('Validada')
        ->and(AgtStatusPresentation::label($document, $nextDay))->toBe('Validada')
        // The age of the observation is still there for the detail panel.
        ->and(AgtStatusPresentation::describe($document, $nextDay)['freshness'])->toBe('stale')
        // Acceptance is the ordinary outcome: nobody is told unless they asked.
        ->and($fixture['owner']->notifications()->count())->toBe(0);
});

test('a document the AGT refuses still reaches the bell', function () {
    $fixture = dashboardFixture();

    $document = dashboardDocument($fixture, [
        'document_no' => 'FT 2026/24',
        'status' => FiscalDocumentStatus::Valid,
    ]);

    recordAuthoritativeAgtAcceptance($document, 'I');

    expect(AgtStatusPresentation::label($document->refresh(), CarbonImmutable::now()->addDay()))->toBe('Inválida')
        ->and($fixture['owner']->notifications()->pluck('type')->all())->toBe([DocumentRejectedByAgt::class]);
});

test('collections arrive after first paint, oldest debt first', function () {
    $fixture = dashboardFixture();

    $customer = fn (string $name): int => Customer::factory()->create([
        'workspace_id' => $fixture['legalEntity']->workspace_id,
        'legal_entity_id' => $fixture['legalEntity']->id,
        'name' => $name,
    ])->id;

    dashboardDocument($fixture, [
        'customer_id' => $customer('Hotel Baía Azul'),
        'customer_name' => 'Hotel Baía Azul',
        'document_date' => now()->subDays(60)->toDateString(),
        'due_date' => now()->subDays(30)->toDateString(),
        'gross_total_minor' => 98_000_000,
    ]);
    dashboardDocument($fixture, [
        'customer_id' => $customer('Escola Ngola Kiluanje'),
        'customer_name' => 'Escola Ngola Kiluanje',
        'due_date' => now()->addDays(20)->toDateString(),
        'gross_total_minor' => 121_000_000,
    ]);

    $this->actingAs($fixture['owner'])
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->missing('collections')
            ->loadDeferredProps(fn (Assert $reload) => $reload
                ->where('collections.customer_count', 2)
                ->where('collections.outstanding_minor', 219_000_000)
                ->where('collections.customers.0.name', 'Hotel Baía Azul')
                ->where('collections.customers.0.oldest_days_past_due', 30)
            )
        );
});

test('the daily billing for the last sixty days arrives after first paint, issued documents only', function () {
    $fixture = dashboardFixture();

    dashboardDocument($fixture, [
        'document_date' => now()->toDateString(),
        'gross_total_minor' => 50_000_000,
    ]);
    dashboardDocument($fixture, [
        'document_date' => now()->subDays(3)->toDateString(),
        'gross_total_minor' => 12_000_000,
    ]);
    dashboardDocument($fixture, [
        'status' => 'draft',
        'document_no' => null,
        'document_date' => now()->toDateString(),
        'gross_total_minor' => 99_000_000,
    ]);

    $this->actingAs($fixture['owner'])
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->missing('trend')
            ->loadDeferredProps(fn (Assert $reload) => $reload
                ->has('trend', 60)
                ->where('trend.59.date', now()->toDateString())
                ->where('trend.59.billed_minor', 50_000_000)
                ->where('trend.56.billed_minor', 12_000_000)
            )
        );
});

test('the dashboard names the one item that has run furthest below its reorder level', function () {
    $fixture = dashboardFixture();

    foreach ([['Rolo térmico 80 mm', 3, 20], ['Arroz agulha 1 kg', 12, 40], ['Saco kraft', 90, 20]] as [$name, $quantity, $reorder]) {
        $item = CatalogueItem::factory()->tracked($reorder)->create([
            'workspace_id' => $fixture['legalEntity']->workspace_id,
            'legal_entity_id' => $fixture['legalEntity']->id,
            'name' => $name,
        ]);

        StockLevel::query()->create([
            'workspace_id' => $fixture['legalEntity']->workspace_id,
            'legal_entity_id' => $fixture['legalEntity']->id,
            'catalogue_item_id' => $item->id,
            'establishment_id' => $fixture['establishment']->id,
            'quantity_units' => $quantity,
            'quantity_scale' => 3,
            'average_cost_micros' => 0,
        ]);
    }

    $this->actingAs($fixture['owner'])
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('lowStock.name', 'Rolo térmico 80 mm')
            ->where('lowStock.quantity', 3)
            ->where('lowStock.reorder_level', 20));
});

test('with no stock below its level the dashboard has no stock decision', function () {
    $fixture = dashboardFixture();

    $this->actingAs($fixture['owner'])
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('lowStock', null));
});

test('reminders are offered only to those who may prepare them', function () {
    $fixture = dashboardFixture();

    $this->actingAs($fixture['owner'])
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('canRemindCustomers', true));

    $fixture['owner']->workspaceMemberships()
        ->where('workspace_id', $fixture['legalEntity']->workspace_id)
        ->update(['role' => WorkspaceRole::Viewer->value]);

    $this->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('canRemindCustomers', false));
});

test('simplified VAT follows production cash receipts by payment month and isolates tenants', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-28 21:15', 'Africa/Luanda'));
    $fixture = dashboardFixture();
    $this->actingAs($fixture['owner'])->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('simplifiedVat', null));
    $fixture['legalEntity']->update(['tax_regime' => 'simplified']);
    $payment = ['environment' => 'production', 'document_type' => FiscalDocumentType::InvoiceReceipt,
        'payment_date' => '2026-11-30', 'payment_amount_minor' => 10001, 'tax_payable_minor' => 0, 'currency_code' => 'AOA'];
    dashboardDocument($fixture, $payment);
    dashboardDocument($fixture, [...$payment, 'document_type' => FiscalDocumentType::Receipt, 'payment_amount_minor' => 2500]);
    dashboardDocument($fixture, [...$payment, 'payment_date' => '2026-12-01']);
    dashboardDocument($fixture, [...$payment, 'document_type' => FiscalDocumentType::SalesTicket, 'payment_amount_minor' => null, 'gross_total_minor' => 20000]);
    dashboardDocument($fixture, [...$payment, 'document_type' => FiscalDocumentType::Invoice]);
    dashboardDocument($fixture, [...$payment, 'environment' => 'homologation']);
    dashboardDocument($fixture, [...$payment, 'agt_document_status' => 'A']);
    dashboardDocument($fixture, [...$payment, 'tax_payable_minor' => 200]);
    dashboardDocument(dashboardFixture(), $payment);
    $this->get(route('dashboard', ['vat_month' => '2026-11']))->assertInertia(fn (Assert $page) => $page
        ->where('simplifiedVat.month', '2026-11')->where('simplifiedVat.count', 4)
        ->where('simplifiedVat.received', 42502)->where('simplifiedVat.review', 10001)->where('simplifiedVat.estimate', 2275));
    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('simplifiedVat.received', 10001)->where('simplifiedVat.next',null));
});
