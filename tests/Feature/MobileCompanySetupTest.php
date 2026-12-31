<?php

use App\Actions\SignInMobileDevice;
use App\Models\Establishment;
use App\Models\LegalEntity;
use App\Models\User;
use App\Models\WorkspaceMembership;
use App\WorkspaceRole;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Fortify;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    config()->set('inertia.ssr.enabled', false);
    Http::preventStrayRequests();
});

test('a phone can see the company step before a fiscal profile exists', function () {
    $user = User::factory()->withWorkspace()->create();
    $token = $user->createToken('iPhone', [SignInMobileDevice::TOKEN_ABILITY])->plainTextToken;
    $this->withToken($token)->getJson(route('mobile.v1.company.setup'))->assertOk()
        ->assertJsonPath('data.next_step', 'company')
        ->assertJsonPath('data.workspace_public_id', $user->currentWorkspace->public_id)
        ->assertJsonPath('data.continue_url', route('company-setup.show', $user->currentWorkspace))
        ->assertJsonPath('data.environment', 'production')
        ->assertJsonPath('data.production_ready', false)
        ->assertHeader('Cache-Control', 'no-store, private');
    expect($user->currentWorkspace->legalEntities()->count())->toBe(0);
});

test('setup rejects a stale company pin and requires a mobile session', function () {
    $user = User::factory()->withWorkspace()->create();
    $this->getJson(route('mobile.v1.company.setup'))->assertUnauthorized();
    $token = $user->createToken('iPhone', [SignInMobileDevice::TOKEN_ABILITY])->plainTextToken;
    $this->withToken($token)->withHeader('X-Company', 'other-company')
        ->getJson(route('mobile.v1.company.setup'))->assertConflict()
        ->assertJsonPath('error.code', 'COMPANY_CHANGED')->assertJsonMissingPath('data');
});

test('mobile and web share each setup step and the handoff resolves its current destination', function (string $step) {
    $user = User::factory()->withWorkspace()->create([
        'two_factor_secret' => $step === 'security' ? null : Fortify::currentEncrypter()->encrypt('synthetic-only'),
        'two_factor_confirmed_at' => $step === 'security' ? null : now(),
    ]);
    $entity = LegalEntity::factory()->configured()->create(['workspace_id' => $user->current_workspace_id]);
    $establishment = Establishment::factory()->headOffice()->create(['workspace_id' => $entity->workspace_id, 'legal_entity_id' => $entity->id]);
    if ($step === 'series') {
        $entity->forceFill(['agt_key_confirmed_at' => now()])->save();
    }
    $web = $this->actingAs($user)->get(route('onboarding'))->assertOk()->viewData('page')['props']['setupProgress'];
    Sanctum::actingAs($user, [SignInMobileDevice::TOKEN_ABILITY]);
    $this->getJson(route('mobile.v1.company.setup'))->assertOk()
        ->assertJsonPath('data.next_step', $step)
        ->assertJsonPath('data.items', $web['items'])
        ->assertJsonPath('data.ready_for_draft', false)
        ->assertJsonPath('data.production_ready', false);
    $target = match ($step) {
        'security' => route('settings.security'),
        'key' => route('agt.taxpayer-keys.show'),
        'series' => route('agt.connection.show'),
    };
    $this->get(route('company-setup.show', $user->currentWorkspace))->assertRedirect($target);
})->with(['security', 'key', 'series']);

test('setup explains when an administrator must continue', function () {
    $user = User::factory()->withWorkspace()->create();
    WorkspaceMembership::where('user_id', $user->id)->update(['role' => WorkspaceRole::Viewer]);
    Sanctum::actingAs($user, [SignInMobileDevice::TOKEN_ABILITY]);
    $this->getJson(route('mobile.v1.company.setup'))->assertOk()
        ->assertJsonPath('data.continue_url', null)
        ->assertJsonPath('data.help', 'Peça ao administrador da empresa para concluir este passo.');
});

test('a browser must explicitly switch company and cannot use a revoked handoff', function () {
    $user = User::factory()->withWorkspace('First')->create();
    $original = $user->currentWorkspace;
    $other = User::factory()->withWorkspace('Second')->create()->currentWorkspace;
    WorkspaceMembership::factory()->create(['workspace_id' => $other->id, 'user_id' => $user->id, 'role' => WorkspaceRole::Owner]);
    $this->actingAs($user)->get(route('company-setup.show', $other))->assertInertia(fn (Assert $page) => $page
        ->component('CompanySetupHandoff')->where('company.public_id', $other->public_id));
    expect($user->fresh()->current_workspace_id)->toBe($original->id);
    $this->put(route('company-setup.update', $other))->assertRedirect(route('company-setup.show', $other));
    expect($user->fresh()->current_workspace_id)->toBe($other->id);
    $this->get(route('company-setup.show', $other))->assertRedirect(route('onboarding').'#company-profile');
    WorkspaceMembership::where('workspace_id', $original->id)->where('user_id', $user->id)->update(['is_active' => false]);
    $this->get(route('company-setup.show', $original))->assertForbidden();
    $this->put(route('company-setup.update', $original))->assertForbidden();
    expect($user->fresh()->current_workspace_id)->toBe($other->id);
});

test('a handoff requires browser authentication and rejects another company', function () {
    $user = User::factory()->withWorkspace()->create();
    $foreign = User::factory()->withWorkspace()->create()->currentWorkspace;
    $this->get(route('company-setup.show', $foreign))->assertRedirect(route('login'));
    $this->actingAs($user)->get(route('company-setup.show', $foreign))->assertForbidden();
    $this->put(route('company-setup.update', $foreign))->assertForbidden();
});

test('a previously opened handoff advances after setup changes and ignores supplied destinations', function () {
    $user = User::factory()->withWorkspace()->create();
    $url = route('company-setup.show', $user->currentWorkspace).'?redirect=https://unrelated.example';
    $this->actingAs($user)->get($url)->assertRedirect(route('onboarding').'#company-profile');
    $entity = LegalEntity::factory()->configured()->create(['workspace_id' => $user->current_workspace_id]);
    Establishment::factory()->headOffice()->create(['workspace_id' => $entity->workspace_id, 'legal_entity_id' => $entity->id]);
    $this->get($url)->assertRedirect(route('settings.security'));
});

test('a token without mobile ability cannot read setup', function () {
    $user = User::factory()->withWorkspace()->create();
    $token = $user->createToken('Other integration', ['unrelated'])->plainTextToken;
    $this->withToken($token)->getJson(route('mobile.v1.company.setup'))->assertForbidden();
});

test('mobile series link keeps the selected workspace and requires an explicit switch', function (): void {
    $user = User::factory()->withWorkspace()->create();
    $other = User::factory()->withWorkspace()->create()->currentWorkspace;
    WorkspaceMembership::factory()->create(['workspace_id' => $other->id, 'user_id' => $user->id, 'role' => WorkspaceRole::Owner]);
    $url = route('company-setup.show', ['workspace' => $other, 'section' => 'series']);
    $this->actingAs($user)->get($url)->assertInertia(fn (Assert $p) => $p->where('section', 'series'));
    expect($user->fresh()->current_workspace_id)->not->toBe($other->id);
    $this->put(route('company-setup.update', $other), ['section' => 'series'])->assertRedirect($url);
    $this->get($url)->assertRedirect(route('agt.connection.show'));
});
test('a representative handoff preserves the exact branch through an explicit company change', function (): void {
    $actor = User::factory()->withWorkspace()->create(['two_factor_secret' => 'example', 'two_factor_confirmed_at' => now()]);
    $original = $actor->current_workspace_id;
    $target = User::factory()->withWorkspace()->create()->currentWorkspace;
    $membership = WorkspaceMembership::factory()->for($actor)->for($target)->create(['role' => WorkspaceRole::Administrator]);
    $entity = LegalEntity::factory()->configured()->for($target)->create();
    $site = Establishment::factory()->for($target)->for($entity)->create();
    $selection = ['section' => 'representatives', 'estabelecimento' => $site->public_id];
    $url = route('company-setup.show', ['workspace' => $target, ...$selection]);
    $update = route('company-setup.update', $target);
    $this->actingAs($actor)->withSession(['auth.password_confirmed_at' => time()])
        ->get($url)->assertInertia(fn (Assert $p) => $p->where('section', 'representatives')
        ->where('establishment', $site->public_id)->missing('members'));
    foreach ([null, ['incorrect'], '../out', Establishment::factory()->create()->public_id] as $wrong) {
        $this->put($update, [...$selection, 'estabelecimento' => $wrong])->assertNotFound();
    }
    expect($actor->refresh()->current_workspace_id)->toBe($original);
    $this->put($update, $selection)->assertRedirect($url);
    expect($actor->refresh()->current_workspace_id)->toBe($target->id);
    $this->get($url)->assertRedirect(route('representatives.index', ['estabelecimento' => $site->public_id]));
    $membership->update(['role' => WorkspaceRole::Accountant]);
    $this->get($url)->assertForbidden();
    $this->put($update, $selection)->assertForbidden();
    $membership->update(['is_active' => false]);
    $this->get($url)->assertForbidden();
    Http::assertNothingSent();
});
