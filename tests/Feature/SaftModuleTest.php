<?php

use App\Actions\IssueTransportDocument;
use App\Actions\SaveQuote;
use App\Actions\SaveTransportDocumentDraft;
use App\AgtEnvironment;
use App\Exceptions\BillingActionRefused;
use App\Fiscal\Saft\SaftExporter;
use App\Fiscal\Saft\SaftValidator;
use App\FiscalDocumentStatus;
use App\FiscalDocumentType;
use App\Models\AgtConnection;
use App\Models\Establishment;
use App\Models\FiscalDocument;
use App\Models\FiscalDocumentSettlement;
use App\Models\LegalEntity;
use App\Models\Quote;
use App\Models\TransportDocument;
use App\Models\User;
use App\PaymentMethod;
use App\QuoteStatus;
use App\TransportDocumentType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * @return array{owner: User, legalEntity: LegalEntity, establishment: Establishment}
 */
function saftModuleFixture(): array
{
    config(['inertia.ssr.enabled' => false]);
    configureTestSaftSigning();
    config()->set('agt.software.company_tax_id', '5412345678');
    config()->set('agt.software.product_name', 'facturac.ao');
    config()->set('agt.software.company_name', 'VAP SOLUÇÕES, LDA');

    $owner = User::factory()->withWorkspace('VAP SAF-T')->create();
    $workspace = $owner->currentWorkspace()->firstOrFail();
    $legalEntity = LegalEntity::factory()->configured()->create([
        'workspace_id' => $workspace->id,
        'legal_name' => 'Comercial SAF-T, Lda.',
        'trade_name' => 'Comercial SAF-T',
        'tax_identification_number' => '5000000001',
    ]);
    $establishment = Establishment::factory()->headOffice()->create([
        'workspace_id' => $workspace->id,
        'legal_entity_id' => $legalEntity->id,
        'address_line' => 'Rua Rainha Ginga, 120',
        'municipality' => 'Luanda',
        'province_code' => 'LDA',
    ]);

    return compact('owner', 'legalEntity', 'establishment');
}

/** @param array<string, mixed> $fixture */
function saftModuleInvoice(
    array $fixture,
    FiscalDocumentType $documentType = FiscalDocumentType::Invoice,
    ?string $operationDate = null,
    AgtEnvironment $environment = AgtEnvironment::Production,
): FiscalDocument {
    $invoice = FiscalDocument::factory()->create([
        'environment' => $environment->value,
        'workspace_id' => $fixture['legalEntity']->workspace_id,
        'legal_entity_id' => $fixture['legalEntity']->id,
        'establishment_id' => $fixture['establishment']->id,
        'created_by_user_id' => $fixture['owner']->id,
        'updated_by_user_id' => $fixture['owner']->id,
        'document_type' => $documentType,
        'status' => FiscalDocumentStatus::Draft,
        'document_no' => null,
        'document_date' => '2026-06-10',
        'customer_name' => 'Cliente SAF-T, Lda.',
        'customer_tax_identification_number' => '5411111111',
        'customer_address' => 'Bairro Azul, Luanda',
    ]);
    $line = $invoice->lines()->create([
        'workspace_id' => $invoice->workspace_id,
        'legal_entity_id' => $invoice->legal_entity_id,
        'line_number' => 1,
        'operation_type' => 'SG',
        'operation_date' => $operationDate,
        'product_code' => 'ART-SAFT',
        'product_description' => 'Artigo de auditoria',
        'quantity_units' => 1_000,
        'quantity_scale' => 3,
        'unit_of_measure' => 'UN',
        'unit_price_base_minor' => 100_000,
        'unit_price_micros' => 100_000_000_000,
        'discount_rate_basis_points' => 0,
        'base_amount_minor' => 100_000,
        'settlement_amount_minor' => 0,
        'net_amount_minor' => 100_000,
        'tax_amount_minor' => 14_000,
        'gross_amount_minor' => 114_000,
    ]);
    $line->taxes()->create([
        'workspace_id' => $invoice->workspace_id,
        'legal_entity_id' => $invoice->legal_entity_id,
        'fiscal_document_id' => $invoice->id,
        'tax_type' => 'IVA',
        'tax_country_region' => 'AO',
        'tax_code' => 'NOR',
        'tax_rate_basis_points' => 1400,
        'tax_contribution_minor' => 14_000,
    ]);
    $invoice->forceFill([
        'status' => FiscalDocumentStatus::Valid,
        'agt_document_status' => 'V',
        'document_no' => $documentType->value.($environment === AgtEnvironment::Production ? ' SAFT26/1' : ' TEST26/1'),
        'document_payload_sha256' => hash('sha256', 'invoice-saft-1'),
        'system_entry_at' => CarbonImmutable::parse('2026-06-10 10:00:00'),
        'frozen_at' => CarbonImmutable::parse('2026-06-10 10:00:00'),
        'issued_at' => CarbonImmutable::parse('2026-06-10 10:00:00'),
        'net_total_minor' => 100_000,
        'tax_payable_minor' => 14_000,
        'gross_total_minor' => 114_000,
    ])->saveQuietly();

    return $invoice->fresh();
}

/** @param array<string, mixed> $fixture */
function saftModuleReceipt(array $fixture, FiscalDocument $invoice): FiscalDocument
{
    $receipt = FiscalDocument::factory()->create([
        'environment' => $invoice->environment,
        'workspace_id' => $fixture['legalEntity']->workspace_id,
        'legal_entity_id' => $fixture['legalEntity']->id,
        'establishment_id' => $fixture['establishment']->id,
        'created_by_user_id' => $fixture['owner']->id,
        'updated_by_user_id' => $fixture['owner']->id,
        'document_type' => FiscalDocumentType::IssuedReceipt,
        'status' => FiscalDocumentStatus::Draft,
        'document_no' => null,
        'document_date' => '2026-06-12',
        'payment_date' => '2026-06-12',
        'payment_method' => PaymentMethod::BankTransfer,
        'payment_amount_minor' => 114_000,
        'customer_name' => $invoice->customer_name,
        'customer_tax_identification_number' => $invoice->customer_tax_identification_number,
        'customer_address' => $invoice->customer_address,
        'net_total_minor' => 114_000,
        'gross_total_minor' => 114_000,
    ]);
    FiscalDocumentSettlement::query()->create([
        'workspace_id' => $receipt->workspace_id,
        'legal_entity_id' => $receipt->legal_entity_id,
        'fiscal_document_id' => $receipt->id,
        'settled_document_id' => $invoice->id,
        'settled_document_no' => $invoice->document_no,
        'amount_minor' => 114_000,
    ]);
    $receipt->forceFill([
        'status' => FiscalDocumentStatus::Valid,
        'agt_document_status' => 'V',
        'document_no' => 'RC SAFT26/1',
        'document_payload_sha256' => hash('sha256', 'receipt-saft-1'),
        'system_entry_at' => CarbonImmutable::parse('2026-06-12 12:00:00'),
        'frozen_at' => CarbonImmutable::parse('2026-06-12 12:00:00'),
        'issued_at' => CarbonImmutable::parse('2026-06-12 12:00:00'),
    ])->saveQuietly();

    return $receipt->fresh();
}

/** @param array<string, mixed> $fixture */
function saftModuleQuote(array $fixture): Quote
{
    $quote = Quote::factory()->create([
        'workspace_id' => $fixture['legalEntity']->workspace_id,
        'legal_entity_id' => $fixture['legalEntity']->id,
        'establishment_id' => $fixture['establishment']->id,
        'created_by_user_id' => $fixture['owner']->id,
        'reference' => 'ORC 2026/0001',
        'status' => QuoteStatus::Draft,
        'issue_date' => '2026-06-05',
        'valid_until' => '2026-07-05',
        'customer_name' => 'Cliente Orçamento, Lda.',
        'customer_tax_identification_number' => '5412222222',
        'customer_address' => 'Talatona, Luanda',
        'net_total_minor' => 9_000,
        'tax_total_minor' => 1_260,
        'gross_total_minor' => 10_260,
    ]);
    $quote->lines()->create([
        'line_number' => 1,
        'operation_type' => 'SG',
        'product_code' => 'SERV-ORC',
        'product_description' => 'Serviço com desconto',
        'unit_of_measure' => 'UN',
        'quantity_units' => 1_000,
        'quantity_scale' => 3,
        'unit_price_minor' => 10_000,
        'discount_rate_basis_points' => 1000,
        'tax_type' => 'IVA',
        'tax_code' => 'NOR',
        'tax_percentage' => '14.00',
        'tax_exemption_code' => null,
        'net_amount_minor' => 9_000,
        'tax_amount_minor' => 1_260,
        'gross_amount_minor' => 10_260,
    ]);
    $quote->forceFill([
        'status' => QuoteStatus::Sent,
        'sent_at' => CarbonImmutable::parse('2026-06-05 15:00:00'),
    ])->save();

    return $quote->fresh('lines');
}

/** @param array<string, mixed> $fixture */
function saftModuleTransport(
    array $fixture,
    TransportDocumentType $documentType = TransportDocumentType::TransportGuide,
): TransportDocument {
    $draft = app(SaveTransportDocumentDraft::class)->execute(
        $fixture['legalEntity'],
        $fixture['owner'],
        [
            'document_type' => $documentType->value,
            'establishment_public_id' => $fixture['establishment']->public_id,
            'customer_public_id' => null,
            'movement_date' => '2026-06-11',
            'movement_start_at' => '2026-06-11 08:00',
            'movement_end_at' => '2026-06-11 10:00',
            'recipient' => [
                'name' => 'Armazém Destino, Lda.',
                'tax_identification_number' => '5413333333',
                'country_code' => 'AO',
                'address' => 'Estrada de Catete, Km 12',
                'city' => 'Viana',
                'province' => 'Luanda',
            ],
            'origin' => [
                'address' => 'Rua Rainha Ginga, 120',
                'city' => 'Luanda',
                'province' => 'Luanda',
                'country_code' => 'AO',
            ],
            'destination' => [
                'address' => 'Estrada de Catete, Km 12',
                'city' => 'Viana',
                'province' => 'Luanda',
                'country_code' => 'AO',
            ],
            'transporter' => [
                'name' => 'Transportes SAF-T',
                'tax_identification_number' => '5412345678',
                'vehicle_registration' => 'LD-10-20-AA',
            ],
            'gross_weight_grams' => 50_000,
            'package_count' => 2,
            'notes' => null,
            'lines' => [[
                'catalogue_item_public_id' => null,
                'product_code' => 'ART-SAFT',
                'product_description' => 'Artigo de auditoria',
                'quantity_units' => 2_000,
                'quantity_scale' => 3,
                'unit_of_measure' => 'UN',
                'unit_price_minor' => 100_000,
            ]],
        ],
    );

    return app(IssueTransportDocument::class)->execute($draft, $fixture['owner'], 1);
}

/** @param array<string, mixed> $fixture */
function saftModuleMixedRecords(array $fixture): array
{
    $invoice = saftModuleInvoice($fixture);

    return [
        'invoice' => $invoice,
        'receipt' => saftModuleReceipt($fixture, $invoice),
        'transport' => saftModuleTransport($fixture),
        'quote' => saftModuleQuote($fixture),
    ];
}

test('the control centre previews every billing ledger in the selected period', function () {
    $fixture = saftModuleFixture();
    saftModuleMixedRecords($fixture);

    $this->actingAs($fixture['owner'])
        ->get(route('saft.index', ['from' => '2026-01-01', 'to' => '2026-12-31']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Saft/Index')
            ->where('summary.counts.sales_invoices', 1)
            ->missing('summary.counts.movement_of_goods')
            ->where('summary.counts.working_documents', 1)
            ->where('summary.counts.payments', 1)
            ->where('summary.counts.customers', 3)
            ->missing('summary.counts.suppliers')
            ->where('summary.counts.products', 2)
            ->where('summary.exportable', true)
            ->where('schema.version', '1.01_01')
        );
});

test('a certified electronic billing profile has a producer and no applicable legacy number even in an empty month', function (?string $configuredNif): void {
    Http::fake();
    $fixture = saftModuleFixture();
    config(['agt.software.company_tax_id' => $configuredNif]);
    $connection = AgtConnection::factory()->create([
        'legal_entity_id' => $fixture['legalEntity']->id,
        'environment' => AgtEnvironment::Production,
        'product_id' => 'facturac.ao',
        'product_version' => '1.1.0',
        'software_validation_number' => 'FE/419/AGT/2026',
    ]);
    $period = ['from' => '2027-01-01', 'to' => '2027-01-01'];

    $this->actingAs($fixture['owner'])->get(route('saft.index', $period))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('summary.ready', true)
        ->where('summary.counts.sales_invoices', 0)
        ->where('summary.readiness.2.ready', true)
        ->where('summary.readiness.2.detail', fn (string $detail): bool => str_contains($detail, '5001050788'))
        ->where('summary.readiness.3.ready', true)
        ->where('summary.readiness.3.detail', fn (string $detail): bool => str_contains($detail, 'FE/419/AGT/2026')
            && str_contains($detail, 'campo 1.15 do XML contém 0')));
    $xml = $this->get(route('saft.export', $period))->assertOk()->assertDownload()->getContent();
    app(SaftValidator::class)->assertValid($xml);
    $header = (new SimpleXMLElement($xml))->Header;
    expect((string) $header->CompanyID)->toBe('5000000001')
        ->and((string) $header->TaxRegistrationNumber)->toBe('5000000001')
        ->and((string) $header->ProductCompanyTaxID)->toBe('5001050788')
        ->and((string) $header->SoftwareValidationNumber)->toBe('0')
        ->and((string) $header->ProductID)->toBe('facturac.ao/VAP SOLUÇÕES, LDA')
        ->and((string) $header->ProductVersion)->toBe('1.1.0')
        ->and($xml)->not->toContain('419/AGT/2026', '4192/AGT/2026')
        ->and($connection->fresh()->software_validation_number)->toBe('FE/419/AGT/2026')
        ->and($fixture['legalEntity']->fiscalDocuments()->count())->toBe(0);
    Http::assertNothingSent();
})->with([null, '   ', '5001050788']);

test('an electronic reference frozen on a document survives a later profile change without enabling legacy hash control', function (): void {
    Http::fake();
    $fixture = saftModuleFixture();
    config(['agt.software.company_tax_id' => null]);
    $document = saftModuleInvoice($fixture);
    $document->forceFill([
        'document_date' => '2026-12-10',
        'system_entry_at' => '2026-12-10 10:00:00',
        'frozen_at' => '2026-12-10 10:00:00',
        'issued_at' => '2026-12-10 10:00:00',
        'software_product_id' => 'facturac.ao',
        'software_product_version' => '1.1.0',
        'software_validation_number' => 'FE/419/AGT/2026',
    ])->saveQuietly();
    $before = $document->fresh()->getAttributes();
    AgtConnection::factory()->create([
        'legal_entity_id' => $fixture['legalEntity']->id,
        'environment' => 'production',
        'software_validation_number' => '009/AGT/2024',
    ]);
    $period = ['from' => '2026-12-01', 'to' => '2026-12-31'];
    $this->actingAs($fixture['owner'])->get(route('saft.index', $period))
        ->assertInertia(fn (Assert $page) => $page
            ->where('summary.readiness.3.ready', true)
            ->where('summary.readiness.3.detail', fn (string $s): bool => str_contains($s, 'FE/419/AGT/2026')));
    $xml = $this->get(route('saft.export', $period))->assertOk()->getContent();
    app(SaftValidator::class)->assertValid($xml);
    expect($xml)->toContain('<SoftwareValidationNumber>0</SoftwareValidationNumber>', '<HashControl>0</HashControl>')
        ->not->toContain('009/AGT/2024', '419/AGT/2026')
        ->and($document->fresh()->getAttributes())->toBe($before);
    Http::assertNothingSent();
});

test('one known number cannot mark a period with different frozen software identities as ready', function (): void {
    Http::fake();
    $fixture = saftModuleFixture();
    config(['agt.software.company_tax_id' => null]);
    $invoice = saftModuleInvoice($fixture);
    $receipt = saftModuleReceipt($fixture, $invoice);
    $invoice->forceFill(['software_validation_number' => '090/AGT/2026'])->saveQuietly();
    $receipt->forceFill(['software_validation_number' => 'FE/UNKNOWN'])->saveQuietly();

    $this->actingAs($fixture['owner'])->get(route('saft.index', ['from' => '2026-06-01', 'to' => '2026-06-30']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('summary.ready', false)
            ->where('summary.exportable', true)
            ->where('summary.readiness.3.ready', false)
            ->where('summary.readiness.3.detail', fn (string $detail): bool => str_contains($detail, 'identificações de software diferentes')
                && ! str_contains($detail, 'FE/UNKNOWN')));
    $this->get(route('saft.index', ['from' => '2026-06-01', 'to' => '2026-06-10']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('summary.ready', true)
            ->where('summary.readiness.3.detail', 'Validação 090/AGT/2026.'));
    Http::assertNothingSent();
});

test('a configured producer NIF is preserved for a legacy export and cannot validate the electronic certificate of another producer', function (): void {
    $fixture = saftModuleFixture();
    $connection = AgtConnection::factory()->create([
        'legal_entity_id' => $fixture['legalEntity']->id,
        'environment' => 'production',
        'product_id' => 'facturac.ao',
        'product_version' => '1.1.0',
        'software_validation_number' => '090/AGT/2026',
    ]);
    $period = ['from' => '2026-06-01', 'to' => '2026-06-30'];
    $xml = $this->actingAs($fixture['owner'])->get(route('saft.export', $period))->assertOk()->getContent();
    expect($xml)->toContain('<ProductCompanyTaxID>5412345678</ProductCompanyTaxID>', '<SoftwareValidationNumber>090/AGT/2026</SoftwareValidationNumber>');
    $connection->forceFill(['software_validation_number' => 'FE/419/AGT/2026'])->saveQuietly();
    $this->get(route('saft.index', $period))
        ->assertInertia(fn (Assert $page) => $page
            ->where('summary.ready', false)
            ->where('summary.readiness.3.ready', false));
});

test('only the registered electronic product can explain a non-applicable SAF-T validation number', function (?string $number, string $product, string $version, string $environment): void {
    $fixture = saftModuleFixture();
    config(['agt.software.company_tax_id' => '5001050788']);
    AgtConnection::factory()->create([
        'legal_entity_id' => $fixture['legalEntity']->id,
        'environment' => $environment,
        'product_id' => $product,
        'product_version' => $version,
        'software_validation_number' => $number,
    ]);
    $this->actingAs($fixture['owner'])->get(route('saft.index', ['environment' => $environment]))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('summary.ready', false)
        ->where('summary.readiness.3.ready', false)
        ->where('summary.readiness.3.detail', fn (string $s): bool => ! str_contains($s, 'FE/')));
})->with([
    'missing number' => [null, 'facturac.ao', '1.1.0', 'production'],
    'unexplained zero' => ['0', 'facturac.ao', '1.1.0', 'production'],
    'unknown certificate' => ['FE/999/AGT/2026', 'facturac.ao', '1.1.0', 'production'],
    'different software' => ['FE/419/AGT/2026', 'outro', '1.1.0', 'production'],
    'different version' => ['FE/419/AGT/2026', 'facturac.ao', '1.0.0', 'production'],
    'test profile' => ['FE/419/AGT/2026', 'facturac.ao', '1.1.0', 'homologation'],
]);

test('a different software producer cannot inherit the Facturac NIF or certificate', function (?string $nif): void {
    $fixture = saftModuleFixture();
    config(['agt.software.company_tax_id' => $nif, 'agt.software.company_name' => 'Outra empresa']);
    AgtConnection::factory()->create([
        'legal_entity_id' => $fixture['legalEntity']->id,
        'environment' => 'production',
        'product_id' => 'facturac.ao',
        'product_version' => '1.1.0',
        'software_validation_number' => 'FE/419/AGT/2026',
    ]);
    $this->actingAs($fixture['owner'])->get(route('saft.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('summary.readiness.2.ready', false)
            ->where('summary.readiness.3.ready', false));
})->with([null, '999999999', '0000000000', 'not-a-nif']);

test('the billing preview and XML isolate each environment and its validation profile', function () {
    $fixture = saftModuleFixture();
    $live = saftModuleInvoice($fixture);
    $test = saftModuleInvoice($fixture, environment: AgtEnvironment::Homologation);
    $receipt = saftModuleReceipt($fixture, $live);
    $quote = saftModuleQuote($fixture);
    $productionXml = app(SaftExporter::class)->export(
        $fixture['legalEntity'],
        CarbonImmutable::parse('2026-06-01'),
        CarbonImmutable::parse('2026-06-30'),
    );
    expect(str_contains($productionXml, $test->document_no))->toBeFalse();
    foreach (['production' => '111/AGT/2026', 'homologation' => '222/AGT/2026'] as $scope => $number) {
        AgtConnection::factory()->create([
            'legal_entity_id' => $fixture['legalEntity']->id,
            'environment' => $scope,
            'software_validation_number' => $number,
        ]);
    }

    $this->actingAs($fixture['owner']);
    foreach ([[[], $live, $test, '111/AGT/2026'], [['environment' => 'homologation'], $test, $live, '222/AGT/2026']] as [$scope, $included, $excluded, $number]) {
        $query = $scope + ['from' => '2026-06-01', 'to' => '2026-06-30'];
        $this->get(route('saft.index', $query))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('hasTestDocuments', true)
            ->where('summary.period.environment', $scope['environment'] ?? 'production')
            ->where('summary.counts.sales_invoices', 1)
            ->where('summary.counts.payments', $scope ? 0 : 1)
            ->where('summary.counts.working_documents', $scope ? 0 : 1)
            ->where('summary.readiness', fn ($checks) => collect($checks)->firstWhere('key', 'validation')['detail'] === "Validação {$number}."));
        $file = $this->get(route('saft.export', $query))->assertOk()->assertDownload();
        expect($file->getContent())->toContain($included->document_no, "<SoftwareValidationNumber>{$number}</SoftwareValidationNumber>")
            ->not->toContain($excluded->document_no);
        expect($file->headers->get('Content-Disposition'))->toContain($scope ? 'TESTE_SAFT_AO_' : 'SAFT_AO_');
        if ($scope) {
            expect($file->getContent())->not->toContain($receipt->document_no, $quote->reference);
        } else {
            expect($file->getContent())->toContain($receipt->document_no, $quote->reference);
        }
    }
});

test('only the selected environment can block the export or supply the validation number', function () {
    $fixture = saftModuleFixture();
    $document = saftModuleInvoice($fixture);
    $document->forceFill(['software_validation_number' => '090/AGT/2026'])->saveQuietly();
    AgtConnection::factory()->create([
        'legal_entity_id' => $fixture['legalEntity']->id,
        'environment' => 'production',
        'software_validation_number' => '091/AGT/2026',
    ]);
    $scope = ['from' => '2026-06-10', 'to' => '2026-06-10'];
    $this->actingAs($fixture['owner']);
    $this->get(route('saft.index', $scope))->assertInertia(fn (Assert $page) => $page->where('hasTestDocuments', false));
    foreach (['production', 'homologation'] as $environment) {
        FiscalDocument::factory()->create([
            'workspace_id' => $document->workspace_id,
            'legal_entity_id' => $document->legal_entity_id,
            'establishment_id' => $document->establishment_id,
            'document_date' => '2026-06-10',
            'document_no' => $environment === 'production' ? 'FT DRAFT/1' : 'FT INCOMPLETE/1',
            'status' => $environment === 'production' ? FiscalDocumentStatus::Draft : FiscalDocumentStatus::Issued,
            'environment' => $environment,
        ]);
    }

    $this->get(route('saft.index', $scope))->assertInertia(fn (Assert $page) => $page
        ->where('summary.counts.sales_invoices', 1)
        ->where('summary.exportable', true)
        ->where('summary.readiness.3.detail', 'Validação 090/AGT/2026.'));
    $this->get(route('saft.index', $scope + ['environment' => 'homologation']))->assertInertia(fn (Assert $page) => $page
        ->where('summary.exportable', false)
        ->where('summary.readiness.3.ready', false));
    $xml = $this->get(route('saft.export', $scope))->assertOk()->getContent();
    expect($xml)->toContain($document->document_no, '<SoftwareValidationNumber>090/AGT/2026</SoftwareValidationNumber>')
        ->not->toContain('091/AGT/2026', 'FT INCOMPLETE/1', 'FT DRAFT/1');
    foreach (['saft.index', 'saft.export'] as $route) {
        $this->getJson(route($route, $scope + ['environment' => 'both']))->assertJsonValidationErrors('environment');
    }
});

test('a year-end export includes the last day for the reviewed site and stops before January', function () {
    $fixture = saftModuleFixture();
    $document = saftModuleInvoice($fixture);
    $document->forceFill(['document_date' => '2026-12-31'])->saveQuietly();
    $next = saftModuleInvoice($fixture, FiscalDocumentType::GenericInvoice, '2027-01-01');
    $next->forceFill(['document_date' => '2027-01-01'])->saveQuietly();
    $other = Establishment::factory()->create([
        'workspace_id' => $document->workspace_id,
        'legal_entity_id' => $document->legal_entity_id,
    ]);
    $otherInvoice = saftModuleInvoice(['establishment' => $other] + $fixture, FiscalDocumentType::InvoiceReceipt);
    $otherInvoice->forceFill(['document_date' => '2026-12-31'])->saveQuietly();
    $query = ['from' => '2026-12-31', 'to' => '2026-12-31', 'establishment' => $fixture['establishment']->public_id];
    $this->actingAs($fixture['owner'])->get(route('saft.index', $query))->assertInertia(fn (Assert $page) => $page
        ->where('summary.counts.sales_invoices', 1)
        ->where('summary.period.environment', 'production'));
    $file = $this->get(route('saft.export', $query))->assertDownload();
    expect($file->getContent())->toContain($document->document_no)
        ->not->toContain($next->document_no, $otherInvoice->document_no);
    $this->get(route('saft.index', ['from' => '2027-01-01', 'to' => '2027-01-01']))
        ->assertInertia(fn (Assert $page) => $page->where('summary.counts.sales_invoices', 1));
});

test('the control centre blocks incomplete numbered records and the download fails safely', function () {
    $fixture = saftModuleFixture();
    FiscalDocument::factory()->create([
        'workspace_id' => $fixture['legalEntity']->workspace_id,
        'legal_entity_id' => $fixture['legalEntity']->id,
        'establishment_id' => $fixture['establishment']->id,
        'created_by_user_id' => $fixture['owner']->id,
        'updated_by_user_id' => $fixture['owner']->id,
        'document_type' => FiscalDocumentType::Invoice,
        'status' => FiscalDocumentStatus::Valid,
        'environment' => 'production',
        'document_no' => 'FT LEGACY26/1',
        'document_date' => '2026-06-10',
        'system_entry_at' => '2026-06-10 10:00:00',
        'issued_at' => '2026-06-10 10:00:00',
    ]);

    $this->actingAs($fixture['owner'])
        ->get(route('saft.index', ['from' => '2026-01-01', 'to' => '2026-12-31']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('summary.exportable', false)
            ->where('summary.readiness.0.key', 'records')
            ->where('summary.readiness.0.ready', false)
            ->where('summary.readiness.0.blocking', true)
            ->where('today', now()->toDateString())
            ->where('summary.readiness.2.detail', fn (string $message): bool => ! str_contains($message, 'AGT_SOFTWARE_'))
            ->where('summary.readiness.3.detail', fn (string $message): bool => ! str_contains($message, 'n.º/AGT/ano'))
        );

    $this->get(route('saft.export', ['from' => '2026-01-01', 'to' => '2026-12-31']))
        ->assertRedirect(route('saft.index', ['from' => '2026-01-01', 'to' => '2026-12-31']))
        ->assertSessionHas('error');
});

test('a mixed billing export passes the pinned official AGT schema', function () {
    $fixture = saftModuleFixture();
    saftModuleMixedRecords($fixture);
    $xml = app(SaftExporter::class)->export(
        $fixture['legalEntity'],
        CarbonImmutable::parse('2026-01-01'),
        CarbonImmutable::parse('2026-12-31'),
    );

    app(SaftValidator::class)->assertValid($xml);

    $root = new SimpleXMLElement($xml);
    $root->registerXPathNamespace('s', (string) config('fiscal.saft.namespace'));

    expect($root->xpath('//s:SalesInvoices/s:Invoice'))->toHaveCount(1)
        ->and((string) $root->xpath('//s:TaxAccountingBasis')[0])->toBe('F')
        ->and($root->xpath('//s:MovementOfGoods'))->toHaveCount(0)
        ->and($root->xpath('//s:WorkingDocuments/s:WorkDocument'))->toHaveCount(1)
        ->and($root->xpath('//s:Payments/s:Payment'))->toHaveCount(1)
        ->and((string) $root->xpath('//s:WorkingDocuments/s:WorkDocument/s:WorkType')[0])
        ->toBe('OR')
        ->and((string) $root->xpath('//s:WorkingDocuments/s:WorkDocument/s:Line/s:SettlementAmount')[0])
        ->toBe('10.00')
        ->and((string) $root->xpath('//s:Payments/s:Payment/s:PaymentType')[0])
        ->toBe('RC');
});

test('a GF document carries its operation date into a schema-valid SAF-T invoice', function () {
    $fixture = saftModuleFixture();
    saftModuleInvoice(
        $fixture,
        FiscalDocumentType::GenericInvoice,
        '2026-06-09',
    );

    $xml = app(SaftExporter::class)->export(
        $fixture['legalEntity'],
        CarbonImmutable::parse('2026-01-01'),
        CarbonImmutable::parse('2026-12-31'),
    );
    app(SaftValidator::class)->assertValid($xml);

    $root = new SimpleXMLElement($xml);
    $root->registerXPathNamespace('s', (string) config('fiscal.saft.namespace'));

    expect((string) $root->xpath('//s:Invoice/s:InvoiceType')[0])->toBe('GF')
        ->and((string) $root->xpath('//s:Invoice/s:Line/s:TaxPointDate')[0])
        ->toBe('2026-06-09');
});

test('billing exports exclude all supported transport types and their standalone master records', function () {
    $fixture = saftModuleFixture();

    foreach (array_filter(TransportDocumentType::cases(), fn ($type) => $type !== TransportDocumentType::Consignment) as $documentType) {
        saftModuleTransport($fixture, $documentType);
    }

    $xml = app(SaftExporter::class)->export(
        $fixture['legalEntity'],
        CarbonImmutable::parse('2026-01-01'),
        CarbonImmutable::parse('2026-12-31'),
    );
    app(SaftValidator::class)->assertValid($xml);

    $root = new SimpleXMLElement($xml);
    $root->registerXPathNamespace('s', (string) config('fiscal.saft.namespace'));

    expect((string) $root->xpath('//s:TaxAccountingBasis')[0])->toBe('F')
        ->and($root->xpath('//s:MovementOfGoods'))->toHaveCount(0)
        ->and($root->xpath('//s:MasterFiles/s:Supplier'))->toHaveCount(0)
        ->and($root->xpath('//s:MasterFiles/s:Customer'))->toHaveCount(0)
        ->and($root->xpath('//s:MasterFiles/s:Product'))->toHaveCount(0)
        ->and(TransportDocument::query()->whereNotNull('document_no')->count())->toBe(4);
});

test('an empty billing period still produces a schema-valid SAF-T file', function () {
    $fixture = saftModuleFixture();
    $xml = app(SaftExporter::class)->export(
        $fixture['legalEntity'],
        CarbonImmutable::parse('2026-01-01'),
        CarbonImmutable::parse('2026-12-31'),
    );

    app(SaftValidator::class)->assertValid($xml);

    $root = new SimpleXMLElement($xml);
    $root->registerXPathNamespace('s', (string) config('fiscal.saft.namespace'));

    expect((string) $root->xpath('//s:SalesInvoices/s:NumberOfEntries')[0])->toBe('0')
        ->and($root->xpath('//s:MovementOfGoods'))->toHaveCount(0)
        ->and((string) $root->xpath('//s:WorkingDocuments/s:NumberOfEntries')[0])->toBe('0')
        ->and((string) $root->xpath('//s:Payments/s:NumberOfEntries')[0])->toBe('0');
});

test('a rejected quote is exported as annulled and excluded from working document totals', function () {
    $fixture = saftModuleFixture();
    $quote = saftModuleQuote($fixture);
    $quote->forceFill([
        'status' => QuoteStatus::Rejected,
        'decided_at' => CarbonImmutable::parse('2026-06-07 09:00:00'),
    ])->save();

    $xml = app(SaftExporter::class)->export(
        $fixture['legalEntity'],
        CarbonImmutable::parse('2026-01-01'),
        CarbonImmutable::parse('2026-12-31'),
    );

    app(SaftValidator::class)->assertValid($xml);

    $root = new SimpleXMLElement($xml);
    $root->registerXPathNamespace('s', (string) config('fiscal.saft.namespace'));

    expect((string) $root->xpath('//s:WorkingDocuments/s:TotalDebit')[0])->toBe('0.00')
        ->and((string) $root->xpath('//s:WorkDocument/s:DocumentStatus/s:WorkStatus')[0])->toBe('A')
        ->and((string) $root->xpath('//s:WorkDocument/s:DocumentStatus/s:Reason')[0])
        ->toBe('Orçamento recusado pelo cliente');
});

test('the download is validated and a cross-year file is refused', function () {
    $fixture = saftModuleFixture();
    saftModuleMixedRecords($fixture);

    $this->actingAs($fixture['owner'])
        ->get(route('saft.export', ['from' => '2026-01-01', 'to' => '2026-12-31']))
        ->assertOk()
        ->assertDownload();

    $this->get(route('saft.export', ['from' => '2025-12-01', 'to' => '2026-01-31']))
        ->assertSessionHasErrors('to');
});

test('schema validation fails closed when the generated XML is changed incompatibly', function () {
    $fixture = saftModuleFixture();
    $xml = app(SaftExporter::class)->export(
        $fixture['legalEntity'],
        CarbonImmutable::parse('2026-01-01'),
        CarbonImmutable::parse('2026-12-31'),
    );
    $invalid = str_replace(
        '<AuditFileVersion>1.01_01</AuditFileVersion>',
        '<AuditFileVersion>INVALID</AuditFileVersion>',
        $xml,
    );

    expect(fn () => app(SaftValidator::class)->assertValid($invalid))
        ->toThrow(RuntimeException::class, 'não cumpre o esquema AGT');
});

test('a quote freezes when sent because it is now a SAF-T working document', function () {
    $fixture = saftModuleFixture();
    $quote = saftModuleQuote($fixture);

    expect($quote->status)->toBe(QuoteStatus::Sent)
        ->and($quote->status->isEditable())->toBeFalse();

    expect(fn () => $quote->lines->first()->update(['quantity_units' => 2_000]))
        ->toThrow(DomainException::class);

    expect(fn () => app(SaveQuote::class)->execute(
        $fixture['legalEntity'],
        $fixture['owner'],
        [],
        $quote,
    ))->toThrow(BillingActionRefused::class, 'já foi enviado');
});

test('incomplete legacy guides do not block billing previews or downloads without a transport key', function () {
    $fixture = saftModuleFixture();
    $invoice = saftModuleInvoice($fixture);
    $guide = TransportDocument::factory()->issued()->create([
        'workspace_id' => $fixture['legalEntity']->workspace_id,
        'legal_entity_id' => $fixture['legalEntity']->id,
        'establishment_id' => $fixture['establishment']->id,
        'movement_date' => '2026-06-11',
        'movement_direction' => null,
        'software_validation_number' => '987/AGT/2020',
    ]);
    $original = $guide->fresh()->getAttributes();
    config()->set('agt.saft_signing.key_path', null);
    config()->set('agt.saft_signing.key_version', null);

    $this->actingAs($fixture['owner'])
        ->get(route('saft.index', ['from' => '2026-01-01', 'to' => '2026-12-31']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('summary.exportable', true)
            ->where('summary.readiness.0.ready', true)
            ->where('summary.readiness', fn ($checks) => ! collect($checks)->contains('key', 'transport-signatures'))
            ->where('summary.counts.sales_invoices', 1)
            ->where('summary.counts.customers', 1)
            ->where('summary.counts.products', 1)
        );

    $response = $this->get(route('saft.export', ['from' => '2026-01-01', 'to' => '2026-12-31']))
        ->assertOk()
        ->assertDownload();
    $xml = $response->getContent();
    app(SaftValidator::class)->assertValid($xml);
    $root = new SimpleXMLElement($xml);
    $root->registerXPathNamespace('s', (string) config('fiscal.saft.namespace'));
    expect($root->xpath('//s:MovementOfGoods'))->toHaveCount(0)
        ->and((string) $root->xpath('//s:Invoice/s:InvoiceNo')[0])->toBe($invoice->document_no)
        ->and((string) $root->xpath('//s:SoftwareValidationNumber')[0])->not->toBe('987/AGT/2020')
        ->and($guide->fresh()->getAttributes())->toBe($original);
});
