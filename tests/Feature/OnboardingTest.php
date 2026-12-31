<?php

use App\Actions\SaveCompanyProfile;
use App\LegalEntityStatus;
use App\Models\LegalEntity;
use App\Models\User;
use App\Models\WorkspaceMembership;
use App\Province;
use App\TaxRegime;
use App\WorkspaceRole;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;

require_once __DIR__.'/../TaxpayerLookupFixtures.php';

beforeEach(function (): void {
    config()->set('inertia.ssr.enabled', false);
    fakeActiveTaxpayer();
});

function validCompanyProfile(array $overrides = []): array
{
    return [
        'legal_name' => 'Kwanza Comércio, Lda.',
        'trade_name' => 'Kwanza Comércio',
        'tax_identification_number' => '541.234.567-8',
        'tax_regime' => TaxRegime::General->value,
        'tax_regime_confirmed' => true,
        'main_cae_code' => '46 900',
        'establishment_code' => 'sede-01',
        'establishment_name' => 'Sede',
        'address_line' => 'Rua Rei Katyavala, número 20',
        'municipality' => 'Luanda',
        'province_code' => 'lua',
        ...$overrides,
    ];
}

test('a direct profile save also rejects the final consumer NIF without touching the directory', function (): void {
    $workspace = User::factory()->withWorkspace()->create()->currentWorkspace;
    $data = validCompanyProfile(['tax_identification_number' => '999999999']);

    expect(fn () => app(SaveCompanyProfile::class)->execute($workspace, $data))
        ->toThrow(ValidationException::class)
        ->and($workspace->legalEntities()->doesntExist())->toBeTrue();
    Http::assertNothingSent();
});

test('an owner persists a normalized company and head office atomically', function () {
    $user = User::factory()->withWorkspace('Kwanza Workspace')->create();
    $workspace = $user->currentWorkspace()->firstOrFail();

    $this->actingAs($user)
        ->put(route('onboarding.update'), validCompanyProfile())
        ->assertRedirect(route('onboarding'))
        ->assertSessionHas('success');

    $legalEntity = $workspace->legalEntities()->firstOrFail();
    $establishment = $legalEntity->establishments()->firstOrFail();

    expect($legalEntity->tax_identification_number)->toBe('5412345678')
        ->and($legalEntity->main_cae_code)->toBe('46900')
        ->and($legalEntity->status)->toBe(LegalEntityStatus::Configured)
        ->and($legalEntity->onboarding_completed_at)->not->toBeNull()
        ->and($establishment->workspace_id)->toBe($workspace->id)
        ->and($establishment->code)->toBe('SEDE-01')
        ->and($establishment->province_code)->toBe(Province::Luanda->value)
        ->and($establishment->is_head_office)->toBeTrue();

    expect(Activity::query()
        ->where('log_name', 'legal-entity')
        ->where('subject_id', $legalEntity->id)
        ->where('properties->workspace_id', $workspace->id)
        ->exists())->toBeTrue();
});

test('repeating company setup cannot add a second free location when a legacy record has no designated head office', function (): void {
    $user = User::factory()->withWorkspace()->create();
    $this->actingAs($user)->put(route('onboarding.update'), validCompanyProfile())->assertSessionHasNoErrors();
    $entity = $user->currentWorkspace->legalEntities()->sole();
    $entity->establishments()->sole()->update(['is_head_office' => false]);
    $this->put(route('onboarding.update'), validCompanyProfile(['establishment_code' => 'OUTRA']))
        ->assertSessionHasErrors('is_active');
    expect($entity->establishments()->sole()->code)->toBe('SEDE-01');
});

test('an owner can clear the CAE without losing the configured profile', function () {
    $user = User::factory()->withWorkspace()->create();
    $this->actingAs($user)->put(route('onboarding.update'), validCompanyProfile())->assertSessionHasNoErrors();

    $this->put(route('onboarding.update'), validCompanyProfile(['main_cae_code' => '']))
        ->assertSessionHasNoErrors();

    $entity = $user->currentWorkspace->legalEntities()->sole();
    expect($entity->main_cae_code)->toBeNull()
        ->and($entity->status)->toBe(LegalEntityStatus::Configured);
});

test('the AGT homologation NIF is accepted without losing its alphanumeric suffix', function () {
    $user = User::factory()->withWorkspace('Homologação AGT')->create();
    $workspace = $user->currentWorkspace()->firstOrFail();

    $this->actingAs($user)
        ->put(route('onboarding.update'), validCompanyProfile([
            'legal_name' => 'Pedro Fernandes Kiculo',
            'trade_name' => null,
            'tax_identification_number' => '003043408LA033',
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('onboarding'));

    expect($workspace->legalEntities()->firstOrFail()->tax_identification_number)
        ->toBe('003043408LA033');
});

test('an unfinished company profile returns errors for its fields without saving partial data', function (): void {
    $user = User::factory()->withWorkspace('Empresa de exemplo')->create();
    $this->actingAs($user)
        ->from(route('onboarding'))
        ->put(route('onboarding.update'), [
            'legal_name' => 'Empresa de exemplo',
            'main_cae_code' => '46',
        ])
        ->assertRedirect(route('onboarding'))
        ->assertSessionHasErrors([
            'tax_identification_number', 'tax_regime', 'tax_regime_confirmed', 'main_cae_code',
            'establishment_code', 'establishment_name', 'address_line', 'municipality', 'province_code',
        ])
        ->assertSessionDoesntHaveErrors('legal_name');

    expect($user->currentWorkspace->legalEntities()->doesntExist())->toBeTrue();
});

test('a viewer can inspect but cannot alter the company profile', function () {
    $owner = User::factory()->withWorkspace()->create();
    $workspace = $owner->currentWorkspace()->firstOrFail();
    $viewer = User::factory()->create(['current_workspace_id' => $workspace->id]);
    WorkspaceMembership::factory()->create([
        'workspace_id' => $workspace->id,
        'user_id' => $viewer->id,
        'role' => WorkspaceRole::Viewer,
    ]);

    $this->actingAs($viewer)->get(route('onboarding'))->assertOk();
    $this->actingAs($viewer)
        ->put(route('onboarding.update'), validCompanyProfile())
        ->assertForbidden();

    expect($workspace->legalEntities()->doesntExist())->toBeTrue();
});

test('a legal profile becomes immutable when homologation begins', function () {
    $user = User::factory()->withWorkspace()->create();
    $workspace = $user->currentWorkspace()->firstOrFail();
    $legalEntity = LegalEntity::factory()->create([
        'workspace_id' => $workspace->id,
        'status' => LegalEntityStatus::Homologation,
    ]);

    $this->actingAs($user)
        ->put(route('onboarding.update'), validCompanyProfile([
            'tax_identification_number' => $legalEntity->tax_identification_number,
        ]))
        ->assertForbidden();

    expect($legalEntity->refresh()->legal_name)->not->toBe('Kwanza Comércio, Lda.');
});

test('the same NIF may represent a company in separate isolated workspaces', function () {
    $firstUser = User::factory()->withWorkspace('Primeiro')->create();
    $secondUser = User::factory()->withWorkspace('Segundo')->create();

    $this->actingAs($firstUser)
        ->put(route('onboarding.update'), validCompanyProfile())
        ->assertRedirect(route('onboarding'));

    $this->actingAs($secondUser)
        ->put(route('onboarding.update'), validCompanyProfile())
        ->assertRedirect(route('onboarding'));

    expect(LegalEntity::query()
        ->where('tax_identification_number', '5412345678')
        ->count())->toBe(2);
});
