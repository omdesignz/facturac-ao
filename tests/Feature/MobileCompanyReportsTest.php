<?php

use App\Actions\SignInMobileDevice;
use App\Models\Establishment;
use App\Models\LegalEntity;
use App\Models\SubscriptionCharge;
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
    $scope = $this->period + ['establishment' => $this->office->public_id];
    $this->getJson(route('mobile.v1.company.saft', $scope))->assertOk()
        ->assertJsonPath('data.summary.period.from', $scope['from'])->assertJsonPath('data.summary.period.to', $scope['to'])
        ->assertJsonPath('data.summary.period.establishment', $this->office->public_id)
        ->assertJsonPath('data.summary.counts.sales_invoices', 0)->assertJsonPath('data.summary.exportable', true);
    $file = $this->getJson(route('mobile.v1.company.saft.file', $scope))->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
    expect($file->getContent())->toStartWith('<?xml')->toContain('5000000001')->toContain('2026-01-01')->toContain('2026-12-31');
});

test('the mobile SAF-T refuses mixed exercises and foreign establishments', function () {
    $other = Establishment::factory()->create();
    foreach (['company.saft', 'company.saft.file'] as $name) {
        $this->getJson(route('mobile.v1.'.$name, ['to' => '2027-01-01'] + $this->period))->assertJsonValidationErrors('to');
        $this->getJson(route('mobile.v1.'.$name, ['establishment' => $other->public_id] + $this->period))->assertJsonValidationErrors('establishment');
    }
});
