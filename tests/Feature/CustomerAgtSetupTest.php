<?php

use App\Actions\SignInMobileDevice;
use App\AgtConnectionStatus;
use App\Models\AgtConnection;
use App\Models\Establishment;
use App\Models\FiscalSeries;
use App\Models\LegalEntity;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Fortify;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    config(['inertia.ssr.enabled' => false]);
    Http::preventStrayRequests();
    $this->owner = User::factory()->withWorkspace()->create([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('synthetic'),
        'two_factor_confirmed_at' => now(),
    ]);
    $this->entity = LegalEntity::factory()->configured()->create(['workspace_id' => $this->owner->current_workspace_id]);
    $this->scope = ['workspace_id' => $this->entity->workspace_id, 'legal_entity_id' => $this->entity->id];
    Establishment::factory()->headOffice()->create($this->scope);
});

test('a verified test workspace cannot expose diagnostics or satisfy production setup', function (): void {
    $testConnection = AgtConnection::factory()->create([...$this->scope, 'environment' => 'homologation', 'status' => AgtConnectionStatus::Verified, 'verified_at' => now()]);
    FiscalSeries::factory()->create([...$this->scope, 'environment' => 'homologation', 'agt_connection_id' => $testConnection->id,
        'establishment_id' => $this->entity->establishments()->sole()->id]);
    $this->actingAs($this->owner)->get(route('agt.connection.show'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Agt/Connection/Show')
            ->where('setupProgress.environment', 'production')->where('setupProgress.production_ready', false)
            ->where('setupProgress.next_step', 'key')->has('setupProgress.items', 5)
            ->where('currentWorkspace.legal_entity.agt.verified', false)
            ->missing('connection')->missing('checks')->missing('readiness')->missing('permissions')
            ->missing('associationAvailable')->missing('guardrails')->missing('seriesRequest')->missing('series'));
    $this->get(route('invoices.create'))->assertInertia(fn (Assert $p) => $p->has('eligibleSeries', 0));
    $this->get(route('dashboard'))->assertInertia(fn (Assert $p) => $p->where('agtReadiness.verified', false));
    $this->get(route('onboarding'))->assertInertia(fn (Assert $p) => $p->where('setupProgress.next_step', 'key')->where('agtConnection.verified', false));
    Http::assertNothingSent();
});

test('only staff can reach homologation reads and writes even with a confirmed owner session', function (): void {
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()]);
    $this->get(route('support.agt.show'))->assertNotFound();
    $this->put(route('agt.connection.update'))->assertNotFound();
    foreach (['agt.connection.associate', 'agt.connection-checks.store', 'agt.series.sync', 'agt.series.store'] as $name) {
        $this->travel(61)->seconds();
        $this->post(route($name))->assertNotFound();
    }
    $this->post('/agt/series')->assertNotFound();
    expect(AgtConnection::count())->toBe(0);
    Http::assertNothingSent();
});

test('mobile customers cannot use the legacy test console', function (): void {
    $this->withHeader('X-Company', $this->owner->currentWorkspace->public_id);
    Sanctum::actingAs($this->owner, [SignInMobileDevice::TOKEN_ABILITY]);
    foreach (['show', 'series'] as $name) {
        $this->getJson(route('mobile.v1.company.agt.'.$name))->assertNotFound();
    }
    foreach (['associate', 'verify', 'sync', 'request'] as $name) {
        $this->postJson(route('mobile.v1.company.agt.'.$name))->assertNotFound();
    }
    Http::assertNothingSent();
});

test('the staff panel is scoped to the current workspace and cannot sync or request against production', function (): void {
    $this->owner->forceFill(['is_support_staff' => true])->save();
    AgtConnection::factory()->create([...$this->scope, 'environment' => 'production', 'status' => AgtConnectionStatus::Verified, 'verified_at' => now()]);
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('support.agt.show'))->assertOk()->assertInertia(fn (Assert $p) => $p->component('Support/Agt')
        ->where('connection.public_id', null)->has('readiness.items', 9)->missing('deviceStorage')->missing('productionSigning'));
    $this->from(route('support.agt.show'))->post(route('agt.series.sync'))->assertSessionHas('error');
    $this->travel(61)->seconds();
    $this->post(route('agt.series.store'), ['document_type' => 'FT', 'series_year' => now('Africa/Luanda')->year])->assertSessionHas('error');
    $this->get(route('agt.connection.show'))->assertInertia(fn (Assert $p) => $p->missing('readiness')->missing('connection'));
    Http::assertNothingSent();
});
