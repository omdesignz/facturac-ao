<?php

use App\Actions\SignInMobileDevice;
use App\Models\AgtConnection;
use App\Models\Establishment;
use App\Models\FiscalDocument;
use App\Models\LegalEntity;
use App\Models\SubscriptionCharge;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\WorkspaceSubscription;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Http::preventStrayRequests();
    $this->user = User::factory()->withWorkspace()->create();
    $this->workspace = $this->user->currentWorkspace;
    $this->entity = LegalEntity::factory()->configured()->create(['workspace_id' => $this->workspace->id, 'tax_identification_number' => '5000000001']);
    $this->office = Establishment::factory()->headOffice()->create(['workspace_id' => $this->workspace->id, 'legal_entity_id' => $this->entity->id, 'province_code' => 'LUA']);
    $this->withHeader('X-Company', $this->workspace->public_id);
    Sanctum::actingAs($this->user, [SignInMobileDevice::TOKEN_ABILITY]);
    $this->period = ['from' => '2026-01-01', 'to' => '2026-12-31'];
});

test('the mobile billing report distinguishes a trial, subscription and expired term without renewal', function () {
    $url = route('mobile.v1.company.subscription');
    $this->getJson($url)->assertOk()->assertJsonPath('data.access_status', 'trial')->assertJsonPath('data.plan', null)
        ->assertJsonPath('data.workspace_public_id', $this->workspace->public_id)
        ->assertJsonPath('data.features.0.included', true);
    $sub = WorkspaceSubscription::factory()->create(['workspace_id' => $this->workspace->id]);
    $this->getJson($url)->assertOk()->assertJsonPath('data.access_status', 'active')
        ->assertJsonPath('data.plan.amount_minor', $sub->plan->amount_minor);
    $sub->update(['current_period_started_at' => now()->subMonths(2), 'current_period_ends_at' => now()->subMonth()]);
    $this->getJson($url)->assertOk()->assertJsonPath('data.access_status', 'expired')->assertJsonPath('data.features.0.included', false);
    expect($this->workspace->subscriptionCharges()->count())->toBe(0);
});

test('mobile billing shows the production allowance separately from test documents by issue time', function () {
    $plan = SubscriptionPlan::factory()->create(['limits' => ['entitlement_version' => 1, 'feature_invoicing' => true, 'monthly_document_limit' => 5]]);
    WorkspaceSubscription::factory()->create(['workspace_id' => $this->workspace->id, 'subscription_plan_id' => $plan->id]);
    foreach (['production', 'homologation'] as $environment) {
        FiscalDocument::factory()->issued()->create([
            'legal_entity_id' => $this->entity->id, 'establishment_id' => $this->office->id,
            'environment' => $environment, 'document_date' => now()->subMonths(2)->toDateString(),
        ]);
    }

    $this->getJson(route('mobile.v1.company.subscription'))->assertOk()
        ->assertJsonPath('data.document_usage.limit', 5)->assertJsonPath('data.document_usage.remaining', 4)
        ->assertJsonPath('data.document_usage.used', 1)->assertJsonPath('data.usage.0.count', 1)->assertJsonPath('data.usage.1.count', 1);
});

test('mobile billing includes paid extra documents in the allowance and names the purchase in history', function (): void {
    $plan = SubscriptionPlan::factory()->create(['limits' => ['monthly_document_limit' => 100]]);
    $subscription = WorkspaceSubscription::factory()->create(['workspace_id' => $this->workspace->id, 'subscription_plan_id' => $plan->id]);
    SubscriptionCharge::factory()->paid()->create([
        'workspace_id' => $this->workspace->id, 'workspace_subscription_id' => $subscription->id,
        'subscription_plan_id' => $plan->id, 'extra_documents' => 50, 'documents_already_issued' => 100,
        'amount_minor' => 150000, 'period_ends_at' => now()->startOfMonth()->addMonth(),
    ]);

    $this->getJson(route('mobile.v1.company.subscription'))->assertOk()
        ->assertJsonPath('data.document_usage.limit', 150)->assertJsonPath('data.document_usage.extra_documents', 50);
    $this->getJson(route('mobile.v1.company.subscription.charges'))->assertOk()
        ->assertJsonPath('data.0.plan_name', '50 documentos extra')
        ->assertJsonPath('data.0.extra_documents', 50)->assertJsonPath('data.0.amount_minor', 150000);
});

test('only charges of the pinned company are paginated and payment credentials stay private', function () {
    $url = route('mobile.v1.company.subscription.charges');
    SubscriptionCharge::factory()->count(26)->paid()->create(['workspace_id' => $this->workspace->id]);
    $foreign = SubscriptionCharge::factory()->paid()->create();
    $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 26)->assertJsonCount(25, 'data')
        ->assertJsonPath('data.0.recorded_payment', null)->assertJsonMissingPath('data.0.provider_reference')
        ->assertJsonMissing(['public_id' => $foreign->public_id]);
    $this->getJson($url.'?page=2')->assertOk()->assertJsonCount(1, 'data');
    $this->withHeader('X-Company', $foreign->workspace->public_id)->getJson($url)->assertConflict();
});

test('the mobile SAF-T summary and XML use exactly the same requested period and site', function () {
    configureTestSaftSigning();
    config(['agt.software.company_tax_id' => '5412345678', 'agt.software.product_name' => 'facturac.ao', 'agt.software.company_name' => 'VAP SOLUÇÕES, LDA']);
    $test = FiscalDocument::factory()->issued()->create([
        'workspace_id' => $this->workspace->id, 'legal_entity_id' => $this->entity->id,
        'establishment_id' => $this->office->id, 'document_date' => '2026-12-31',
        'document_no' => 'FT TESTE26/1', 'environment' => 'homologation',
    ]);
    $scope = $this->period + ['establishment' => $this->office->public_id];
    $this->getJson(route('mobile.v1.company.saft', $scope))->assertOk()
        ->assertJsonPath('data.summary.period.from', $scope['from'])->assertJsonPath('data.summary.period.to', $scope['to'])
        ->assertJsonPath('data.summary.period.establishment', $this->office->public_id)
        ->assertJsonPath('data.summary.counts.sales_invoices', 0)->assertJsonPath('data.summary.exportable', true)
        ->assertJsonPath('data.summary.period.environment', 'production');
    $file = $this->getJson(route('mobile.v1.company.saft.file', $scope))->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
    expect($file->getContent())->toStartWith('<?xml')->toContain('5000000001')->toContain('2026-01-01')->toContain('2026-12-31');
    expect($file->getContent())->not->toContain($test->document_no);
    $this->getJson(route('mobile.v1.company.saft', $scope + ['environment' => 'homologation']))->assertOk()
        ->assertJsonPath('data.summary.period.environment', 'homologation')
        ->assertJsonPath('data.summary.counts.sales_invoices', 1)->assertJsonPath('data.summary.exportable', false);
    $this->getJson(route('mobile.v1.company.saft.file', $scope + ['environment' => 'homologation']))
        ->assertConflict()->assertJsonPath('error.code', 'SAFT_VALIDATION');
    $testFile = $this->getJson(route('mobile.v1.company.saft.file', ['environment' => 'homologation', 'to' => '2026-12-30'] + $scope))->assertOk();
    expect($testFile->headers->get('Content-Disposition'))->toContain('TESTE_SAFT_AO_');
});

test('mobile distinguishes the certified producer from the customer in an empty billing SAF-T', function (): void {
    config(['agt.software.company_tax_id' => null]);
    AgtConnection::factory()->create([
        'legal_entity_id' => $this->entity->id,
        'environment' => 'production',
        'product_id' => 'facturac.ao',
        'product_version' => '1.1.0',
        'software_validation_number' => 'FE/419/AGT/2026',
    ]);

    $summary = $this->getJson(route('mobile.v1.company.saft', $this->period))->assertOk()
        ->assertJsonPath('data.summary.readiness.2.ready', true)
        ->assertJsonPath('data.summary.readiness.3.ready', true)
        ->assertJsonPath('data.summary.counts.sales_invoices', 0);
    expect($summary->json('data.summary.readiness.2.detail'))->toContain('5001050788')
        ->and($summary->json('data.summary.readiness.3.detail'))->toContain('FE/419/AGT/2026', '1.15');
    $xml = $this->getJson(route('mobile.v1.company.saft.file', $this->period))->assertOk()->getContent();
    expect($xml)->toContain('<ProductCompanyTaxID>5001050788</ProductCompanyTaxID>',
        '<TaxRegistrationNumber>5000000001</TaxRegistrationNumber>',
        '<SoftwareValidationNumber>0</SoftwareValidationNumber>')
        ->not->toContain('419/AGT/2026');
    Http::assertNothingSent();
});

test('the mobile SAF-T refuses mixed exercises and foreign establishments', function () {
    $other = Establishment::factory()->create();
    foreach (['company.saft', 'company.saft.file'] as $name) {
        $this->getJson(route('mobile.v1.'.$name, ['environment' => 'all'] + $this->period))->assertJsonValidationErrors('environment');
        $this->getJson(route('mobile.v1.'.$name, ['to' => '2027-01-01'] + $this->period))->assertJsonValidationErrors('to');
        $this->getJson(route('mobile.v1.'.$name, ['establishment' => $other->public_id] + $this->period))->assertJsonValidationErrors('establishment');
    }
});
