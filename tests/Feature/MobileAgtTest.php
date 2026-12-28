<?php

use App\Actions\SignInMobileDevice;
use App\AgtConnectionStatus;
use App\Fiscal\Agt\Contracts\AgtGateway;
use App\Fiscal\Agt\Contracts\JwsSigner;
use App\Fiscal\Agt\Contracts\SigningKeyResolver;
use App\Fiscal\Agt\Data\AgtProbeResult;
use App\Fiscal\Agt\Data\AgtSeriesListResult;
use App\Fiscal\Agt\Data\AgtSeriesRequestResult;
use App\Fiscal\Agt\Data\ResolvedSigningKey;
use App\Models\AgtConnection;
use App\Models\Establishment;
use App\Models\FiscalSeries;
use App\Models\LegalEntity;
use App\Models\MobileRequestReceipt;
use App\Models\User;
use App\Models\WorkspaceMembership;
use App\WorkspaceRole;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Fortify\Fortify;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Http::preventStrayRequests();
    $this->user = User::factory()->supportStaff()->withWorkspace()->create([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('synthetic'),
        'two_factor_confirmed_at' => now(),
    ]);
    $this->entity = LegalEntity::factory()->configured()->create(['workspace_id' => $this->user->current_workspace_id]);
    $this->scope = ['workspace_id' => $this->entity->workspace_id, 'legal_entity_id' => $this->entity->id];
    $this->office = Establishment::factory()->headOffice()->create($this->scope);
    $this->mock(SigningKeyResolver::class)->shouldReceive('resolve')->andReturn(new ResolvedSigningKey('synthetic', 'synthetic', 2048));
    $this->gateway = $this->mock(AgtGateway::class);
    $this->withHeader('X-Company', $this->entity->workspace->public_id);
    Sanctum::actingAs($this->user, [SignInMobileDevice::TOKEN_ABILITY]);
});

test('a phone may only associate explicitly confirmed server-prepared test access for the current taxpayer', function () {
    $show = route('mobile.v1.company.agt.show');
    $this->getJson($show)->assertOk()->assertJsonPath('data.environment', 'homologation')
        ->assertJsonPath('data.production_ready', false)->assertJsonPath('data.permissions.associate', false)
        ->assertJsonPath('data.connection.public_id', null);
    $fields = ['workspace_public_id' => $this->entity->workspace->public_id, 'legal_entity_public_id' => $this->entity->public_id,
        'tax_identification_number' => $this->entity->tax_identification_number, 'environment' => 'homologation',
        'basic_auth_username' => 'synthetic-producer', 'basic_auth_password' => 'synthetic-only',
        'product_id' => 'Product', 'product_version' => '1.0', 'software_validation_number' => 'SYNTHETIC', 'establishment_number' => 'SEDE',
        'software_key_reference' => 'synthetic/software', 'taxpayer_key_reference' => 'synthetic/taxpayer',
        'software_key_fingerprint' => hash('sha256', 'synthetic/software'), 'taxpayer_key_fingerprint' => hash('sha256', 'synthetic/taxpayer')];
    config(['agt.prepared_associations' => [$fields]]);
    $this->mock(JwsSigner::class)->shouldReceive('fingerprint')->andReturnUsing(fn (string $key): string => hash('sha256', $key));
    $version = $this->getJson($show)->assertJsonPath('data.permissions.associate', true)->json('data.version');
    $payload = ['password' => 'password', 'expected_version' => $version, 'tax_identification_number' => $this->entity->tax_identification_number, 'association_confirmed' => true];
    $url = route('mobile.v1.company.agt.associate');
    $this->postJson($url, [...$payload, 'association_confirmed' => false])->assertUnprocessable();
    $this->postJson($url, [...$payload, 'environment' => 'production', 'software_key_reference' => 'wrong'])->assertJsonValidationErrors(['environment', 'software_key_reference']);
    $this->postJson($url, $payload)->assertOk()->assertJsonPath('data.successful', true);
    $result = $this->getJson($show)->assertJsonPath('data.permissions.verify', true)
        ->assertJsonPath('data.permissions.associate', false)->assertDontSee('synthetic-only')->assertDontSee('synthetic/software')
        ->assertDontSee('synthetic-producer')->assertJsonMissingPath('data.connection.software_key_reference')->json('data');
    $this->gateway->shouldReceive('probeListSeries')->once()->andReturn(new AgtProbeResult(true, '/example', 200, null, null, '0', [], 'Ligação testada.', 20));
    $this->postJson(route('mobile.v1.company.agt.verify'), ['password' => 'password', 'expected_version' => $result['version']])
        ->assertOk()->assertJsonPath('data.successful', true);
    $snapshot = $this->getJson($show)->assertJsonPath('data.permissions.sync', true)->assertJsonPath('data.checks.0.message', 'Ligação testada.')->json('data');
    $this->gateway->shouldReceive('listSeries')->once()->andReturn(new AgtSeriesListResult(true, '/example', 200, null, null, '0', [], [], 'Sem séries.', 20));
    $this->postJson(route('mobile.v1.company.agt.sync'), ['password' => 'password', 'expected_version' => $snapshot['version']])
        ->assertOk()->assertJsonPath('data.outcome', 'completed');
    Http::assertNothingSent();
});

test('test series requests survive a lost reply and are never dispatched again for the same key', function (bool $uncertain) {
    $connection = AgtConnection::factory()->create($this->scope + ['status' => AgtConnectionStatus::Verified, 'verified_at' => now()]);
    $series = FiscalSeries::factory()->create($this->scope + ['agt_connection_id' => $connection->id, 'establishment_id' => $this->office->id]);
    $this->getJson(route('mobile.v1.company.agt.series', ['q' => $series->series_code]))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.public_id', $series->public_id);
    $version = $this->getJson(route('mobile.v1.company.agt.show'))->assertJsonPath('data.permissions.series', true)->json('data.version');
    $payload = ['password' => 'password', 'expected_version' => $version, 'client_key' => (string) Str::uuid(), 'series_year' => now('UTC')->year, 'document_type' => 'FT'];
    $url = route('mobile.v1.company.agt.request');
    $recover = route('mobile.v1.company.agt.recover', $payload['client_key']);
    $this->getJson($recover)->assertJsonPath('data.outcome', 'not_visible');
    $this->gateway->shouldReceive('requestSeries')->once()->andReturn(new AgtSeriesRequestResult(
        ! $uncertain, '/example', $uncertain ? null : 200, null, null, $uncertain ? null : '0', [], 'FT26TEST', 100, null, null, 'Teste.', 10,
    ));
    $outcome = $uncertain ? 'unknown' : 'completed';
    $this->postJson($url, $payload)->assertOk()->assertJsonPath('data.outcome', $outcome);
    $this->getJson($recover)->assertOk()->assertJsonPath('data.outcome', $outcome)->assertHeader('Cache-Control', 'no-store, private');
    $this->travel(61)->seconds();
    $this->postJson($url, $payload)->assertOk()->assertJsonPath('data.outcome', $outcome);
    expect(MobileRequestReceipt::query()->count())->toBe(1);
    $this->travel(61)->seconds();
    $this->postJson($url, [...$payload, 'document_type' => 'FR'])->assertUnprocessable();
    Http::assertNothingSent();
})->with([false, true]);

test('stale workspaces, viewers, missing MFA and wrong account proofs cannot make AGT calls', function () {
    $verify = route('mobile.v1.company.agt.verify');
    $payload = ['expected_version' => str_repeat('f', 64), 'password' => 'password'];
    $this->postJson($verify, [...$payload, 'password' => 'wrong'])->assertUnprocessable()->assertJsonPath('error.code', 'PASSWORD_INCORRECT');
    $this->postJson($verify, $payload)->assertUnprocessable();
    WorkspaceMembership::query()->where('user_id', $this->user->id)->update(['role' => WorkspaceRole::Viewer]);
    $this->postJson($verify, $payload)->assertForbidden();
    $this->user->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();
    $this->postJson(route('mobile.v1.company.agt.sync'), $payload)->assertForbidden()->assertJsonPath('error.code', 'TWO_FACTOR_REQUIRED');
    $this->withHeader('X-Company', 'another')->getJson(route('mobile.v1.company.agt.show'))->assertConflict();
    Http::assertNothingSent();
});
