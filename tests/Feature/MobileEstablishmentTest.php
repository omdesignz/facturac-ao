<?php

use App\Actions\SignInMobileDevice;
use App\Models\AgtConnection;
use App\Models\Establishment;
use App\Models\FiscalSeries;
use App\Models\LegalEntity;
use App\Models\User;
use App\Models\WorkspaceMembership;
use App\WorkspaceRole;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

require_once __DIR__.'/../HostedBillingFixtures.php';

beforeEach(function () {
    $this->user = User::factory()->withWorkspace()->create();
    prepaidSites($this->user->current_workspace_id, 2);
    $this->entity = LegalEntity::factory()->configured()->create(['workspace_id' => $this->user->current_workspace_id]);
    $this->scope = ['workspace_id' => $this->entity->workspace_id, 'legal_entity_id' => $this->entity->id];
    $this->office = Establishment::factory()->headOffice()->create($this->scope + ['code' => 'SEDE']);
    $this->withHeader('X-Company', $this->entity->workspace->public_id);
    Sanctum::actingAs($this->user, [SignInMobileDevice::TOKEN_ABILITY]);
    $this->fields = ['code' => 'loj2', 'name' => 'Loja II', 'address_line' => 'Rua das Flores', 'municipality' => 'Luanda', 'province_code' => 'LUA', 'is_head_office' => false, 'is_active' => true,
        'client_key' => (string) Str::uuid(), 'password' => 'password'];
    $this->url = route('mobile.v1.company.establishments.index');
});

test('a retried branch creation returns the original and a removed branch stays removed', function () {
    $recover = route('mobile.v1.company.establishments.recover', $this->fields['client_key']);
    $this->getJson($recover)->assertJsonPath('data.state', 'not_visible');
    $place = $this->postJson($this->url, $this->fields)->assertOk()->assertJsonPath('data.code', 'LOJ2')
        ->assertJsonPath('data.can_delete', true)->json('data');
    $this->postJson($this->url, $this->fields)->assertOk()->assertJsonPath('data.public_id', $place['public_id']);
    $this->getJson($recover)->assertJsonPath('data.state', 'found')->assertJsonPath('data.establishment.public_id', $place['public_id']);
    $this->postJson($this->url, [...$this->fields, 'name' => 'Another'])->assertUnprocessable();
    $this->postJson($this->url, [...$this->fields, 'client_key' => (string) Str::uuid()])->assertJsonValidationErrors('code');
    $this->getJson($this->url.'?q=loj2')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.has_references', false);
    $this->deleteJson($this->url.'/'.$place['public_id'], ['password' => 'password', 'expected_version' => $place['version']])
        ->assertOk()->assertJsonPath('data.state', 'deleted');
    $this->postJson($this->url, $this->fields)->assertGone();
    $this->getJson($recover)->assertJsonPath('data.state', 'deleted');
    expect($this->entity->establishments()->count())->toBe(1);
});

test('the only head office cannot be removed and a promoted place cannot be overwritten with a stale version', function () {
    $original = $this->getJson($this->url.'/'.$this->office->public_id)->assertOk()->json('data');
    $this->deleteJson($this->url.'/'.$this->office->public_id, ['password' => 'password', 'expected_version' => $original['version']])->assertUnprocessable();
    $place = $this->postJson($this->url, $this->fields)->assertOk()->json('data');
    $update = [...$this->fields, 'expected_version' => $place['version'], 'is_head_office' => true];
    unset($update['client_key']);
    $this->putJson($this->url.'/'.$place['public_id'], $update)->assertOk()->assertJsonPath('data.is_head_office', true);
    $this->putJson($this->url.'/'.$place['public_id'], $update)->assertConflict();
    expect($this->office->fresh()->is_head_office)->toBeFalse();
    $connection = AgtConnection::factory()->create($this->scope);
    FiscalSeries::factory()->create($this->scope + ['establishment_id' => $this->office->id, 'agt_connection_id' => $connection->id]);
    $row = $this->getJson($this->url.'?q=SEDE')->assertJsonPath('data.0.has_references', true)->json('data.0');
    $this->deleteJson($this->url.'/'.$this->office->public_id, ['password' => 'password', 'expected_version' => $row['version']])
        ->assertOk()->assertJsonPath('data.state', 'deactivated')->assertJsonPath('data.establishment.is_active', false);
    expect($this->office->fresh()->fiscalSeries()->count())->toBe(1);
});

test('another workspace and a read-only membership can never write or recover another user’s branch request', function () {
    $other = Establishment::factory()->create();
    $this->getJson($this->url.'/'.$other->public_id)->assertNotFound();
    $this->postJson($this->url, [...$this->fields, 'password' => 'wrong'])->assertUnprocessable();
    WorkspaceMembership::query()->where('user_id', $this->user->id)->update(['role' => WorkspaceRole::Viewer]);
    $this->postJson($this->url, $this->fields)->assertForbidden();
    $this->getJson(route('mobile.v1.company.establishments.recover', $this->fields['client_key']))->assertForbidden();
    $this->withHeader('X-Company', 'elsewhere')->getJson($this->url)->assertConflict();
});
test('mobile shows the site restriction and manager shortcut without returning the team or accepting permissions through profile edits', function (): void {
    $this->office->forceFill(['representatives_restricted' => true])->save();
    $url = $this->url.'/'.$this->office->public_id;
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.0.can_manage_representatives', true)
        ->assertJsonPath('data.0.representatives_restricted', true)->assertJsonMissingPath('data.0.representatives');
    $row = $this->getJson($url)->assertOk()->assertJsonPath('data.can_manage_representatives', true)
        ->assertJsonMissingPath('data.members')->json('data');
    $fields = [...$this->fields, 'expected_version' => $row['version'], 'is_head_office' => true,
        'representatives_restricted' => false, 'representatives' => [], 'representatives_version' => 999];
    unset($fields['client_key']);
    $this->putJson($url, $fields)->assertOk()->assertJsonPath('data.representatives_restricted', true);
    expect($this->office->refresh()->representatives_restricted)->toBeTrue()
        ->and($this->office->representatives_version)->toBe(0);
    $member = $this->user->workspaceMemberships()->sole();
    $member->update(['role' => WorkspaceRole::Administrator]);
    $this->getJson($url)->assertOk()->assertJsonPath('data.can_manage_representatives', true);
    $member->update(['role' => WorkspaceRole::Accountant]);
    $this->getJson($url)->assertOk()->assertJsonPath('data.can_manage_representatives', false)
        ->assertJsonMissingPath('data.representatives');
});
