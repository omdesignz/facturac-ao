<?php

use App\Actions\SignInMobileDevice;
use App\Models\AgtConnection;
use App\Models\LegalEntity;
use App\Models\User;
use App\Models\WorkspaceMembership;
use App\WorkspaceRole;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

function mobileCompanyFields(string $version): array
{
    return [
        'password' => 'password',
        'expected_version' => $version,
        'legal_name' => 'Kianda Comercial, Lda.',
        'trade_name' => null,
        'tax_identification_number' => '541.234.567-8',
        'tax_regime' => 'general',
        'tax_regime_confirmed' => true,
        'main_cae_code' => '46 900',
        'establishment_code' => 'sede-01',
        'establishment_name' => 'Sede',
        'address_line' => 'Rua Rei Katyavala, número 20',
        'municipality' => 'Luanda',
        'province_code' => 'lua',
    ];
}

require_once __DIR__.'/../TaxpayerLookupFixtures.php';

beforeEach(function () {
    fakeActiveTaxpayer();
    $this->owner = User::factory()->withWorkspace('Kianda Comercial')->create();
    $this->company = $this->owner->currentWorkspace;
    $this->withHeader('X-Company', $this->company->public_id);
});

test('registration can progress from an empty workspace to a protected company and head office', function () {
    $this->getJson(route('mobile.v1.company.settings'))->assertUnauthorized();
    $this->withToken($this->owner->createToken('Android', [SignInMobileDevice::TOKEN_ABILITY])->plainTextToken);
    $first = $this->getJson(route('mobile.v1.company.settings'))->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('data.profile.province_code', '')
        ->assertJsonPath('data.profile.tax_regime', '')
        ->assertJsonPath('data.setup.next_step', 'company')
        ->assertJsonPath('data.permissions.profile', true)
        ->assertJsonPath('data.permissions.bank', false)
        ->assertJsonPath('data.company_public_id', null)
        ->assertJsonCount(21, 'data.provinces')->json('data');
    $fields = mobileCompanyFields($first['profile_version']);
    $saved = $this->putJson(route('mobile.v1.company.profile'), $fields)->assertOk()
        ->assertJsonPath('data.profile.tax_identification_number', '5412345678')
        ->assertJsonPath('data.profile.establishment_code', 'SEDE-01')
        ->assertJsonPath('data.profile.main_cae_code', '46900')
        ->assertJsonPath('data.profile.province_code', 'LUA')
        ->assertJsonPath('data.permissions.bank', true)
        ->assertJsonPath('data.setup.next_step', 'security')
        ->assertJsonMissingPath('data.password')->json('data');
    expect($saved['profile_version'])->not->toBe($first['profile_version'])->toHaveLength(64)
        ->and($saved['company_public_id'])->toBe($this->company->legalEntities()->sole()->public_id);
    $this->putJson(route('mobile.v1.company.profile'), [...$fields, 'legal_name' => 'Stale'])
        ->assertConflict()->assertJsonPath('error.code', 'COMPANY_SETTINGS_CHANGED');
    expect($this->company->legalEntities()->sole()->legal_name)->toBe($fields['legal_name'])
        ->and($this->company->establishments()->sole()->is_head_office)->toBeTrue();
});

test('mobile setup accepts an omitted CAE and bank account number', function () {
    Sanctum::actingAs($this->owner, [SignInMobileDevice::TOKEN_ABILITY]);
    $fields = mobileCompanyFields($this->getJson(route('mobile.v1.company.settings'))->json('data.profile_version'));
    unset($fields['main_cae_code']);

    $profile = $this->putJson(route('mobile.v1.company.profile'), $fields)
        ->assertOk()->assertJsonPath('data.profile.main_cae_code', '');

    $this->putJson(route('mobile.v1.company.bank'), [
        'password' => 'password',
        'expected_version' => $profile->json('data.bank_version'),
        'bank_name' => 'Banco Exemplo',
        'bank_account_holder' => 'Kianda',
    ])->assertOk()->assertJsonPath('data.bank.bank_name', 'Banco Exemplo')
        ->assertJsonPath('data.bank.bank_account_number', null);

    expect($this->company->legalEntities()->sole()->main_cae_code)->toBeNull();
});

test('mobile setup supports the company phone without clearing it for older clients', function (): void {
    Sanctum::actingAs($this->owner, [SignInMobileDevice::TOKEN_ABILITY]);
    $version = $this->getJson(route('mobile.v1.company.settings'))->json('data.profile_version');
    $saved = $this->putJson(route('mobile.v1.company.profile'), [
        ...mobileCompanyFields($version), 'contact_phone' => '923 123 456',
    ])->assertOk()->assertJsonPath('data.profile.contact_phone', '+244923123456');
    $this->putJson(route('mobile.v1.company.profile'), mobileCompanyFields($saved->json('data.profile_version')))
        ->assertOk()->assertJsonPath('data.profile.contact_phone', '+244923123456');
    Http::assertSentCount(1);
});

test('profile requires a pinned mobile session, fresh proof and explicit regime confirmation', function () {
    Sanctum::actingAs($this->owner, [SignInMobileDevice::TOKEN_ABILITY]);
    $url = route('mobile.v1.company.profile');
    $fields = mobileCompanyFields($this->getJson(route('mobile.v1.company.settings'))->json('data.profile_version'));
    $this->putJson($url, [...$fields, 'password' => null, 'passkey' => null])->assertUnprocessable();
    $this->putJson($url, [...$fields, 'password' => 'incorrect'])->assertUnprocessable()->assertJsonPath('error.code', 'PASSWORD_INCORRECT');
    $this->putJson($url, [...$fields, 'tax_regime_confirmed' => false])->assertUnprocessable()->assertJsonValidationErrors('tax_regime_confirmed');
    $this->putJson($url, [...$fields, 'tax_identification_number' => 'bad', 'main_cae_code' => '0'])->assertJsonValidationErrors(['main_cae_code', 'tax_identification_number']);
    $this->withoutHeader('X-Company')->putJson($url, $fields)->assertConflict();
    $this->withHeader('X-Company', 'stale')->putJson($url, $fields)->assertConflict();
    expect(LegalEntity::query()->count())->toBe(0);
});

test('association locks the fiscal profile separately from payment instructions that only managers can change', function () {
    Sanctum::actingAs($this->owner, [SignInMobileDevice::TOKEN_ABILITY]);
    $entity = LegalEntity::factory()->configured()->create(['workspace_id' => $this->company->id]);
    AgtConnection::factory()->create(['workspace_id' => $this->company->id, 'legal_entity_id' => $entity->id]);
    $before = $this->getJson(route('mobile.v1.company.settings'))->assertOk()
        ->assertJsonPath('data.permissions.profile', false)->assertJsonPath('data.fiscal_identity_locked', true)
        ->assertJsonPath('data.permissions.bank', true)->json('data');
    $this->putJson(route('mobile.v1.company.profile'), mobileCompanyFields($before['profile_version']))->assertForbidden();
    $fields = [
        'password' => 'password', 'expected_version' => $before['bank_version'],
        'bank_name' => 'Banco Exemplo', 'bank_account_holder' => 'Kianda', 'bank_account_number' => null, 'bank_iban' => 'GB82 WEST 1234 5698 7654 32',
        'legal_name' => 'changed',
    ];
    $url = route('mobile.v1.company.bank');
    $this->putJson($url, [...$fields, 'bank_iban' => 'invalid'])->assertJsonValidationErrors('bank_iban');
    $this->putJson($url, $fields)->assertOk()->assertJsonPath('data.bank.bank_iban', 'GB82WEST12345698765432')
        ->assertJsonPath('data.profile_version', $before['profile_version']);
    $this->putJson($url, [...$fields, 'bank_name' => 'Outra'])->assertConflict();
    expect($entity->fresh()->legal_name)->toBe($entity->legal_name)->and($entity->fresh()->bank_name)->toBe('Banco Exemplo');
    WorkspaceMembership::query()->where('user_id', $this->owner->id)->update(['role' => WorkspaceRole::Viewer]);
    $this->getJson(route('mobile.v1.company.settings'))->assertOk()->assertJsonPath('data.bank.bank_iban', null)->assertJsonPath('data.permissions.bank', false);
    $this->putJson($url, $fields)->assertForbidden();
});
