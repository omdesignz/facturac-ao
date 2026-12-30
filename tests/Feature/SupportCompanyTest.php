<?php

use App\CompanyNifStatus;
use App\LegalEntityStatus;
use App\Models\LegalEntity;
use App\Models\User;
use App\Models\Workspace;
use App\WorkspaceRole;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    $this->staff = User::factory()->supportStaff()->create();
    $this->directory = route('support.companies.index');
});

test('only verified platform staff can browse company registrations', function (): void {
    $this->get($this->directory)->assertRedirect(route('login'));
    $owner = User::factory()->withWorkspace()->create();
    $this->actingAs($owner)->get($this->directory)->assertNotFound();
    $owner->workspaceMemberships()->update(['role' => WorkspaceRole::Administrator]);
    $this->get($this->directory)->assertNotFound();
    $this->actingAs(User::factory()->supportStaff()->unverified()->create())
        ->get($this->directory)->assertRedirect(route('verification.notice'));
    config(['impersonation.enabled' => false]);
    $this->actingAs($this->staff)->get($this->directory)->assertNotFound();
});

test('the private directory includes unfinished registrations and every fiscal profile without sensitive fields', function (): void {
    $workspace = Workspace::factory()->create(['name' => 'Kianda', 'created_at' => now()->subDay()]);
    $first = LegalEntity::factory()->configured()->for($workspace)->create([
        'legal_name' => 'Kianda Comércio', 'tax_identification_number' => '5000000099',
        'bank_account_number' => 'bank-secret',
    ]);
    $second = LegalEntity::factory()->for($workspace)->create(['status' => LegalEntityStatus::Suspended]);
    $pending = Workspace::factory()->create(['name' => 'Novo negócio']);

    $this->actingAs($this->staff)->get($this->directory)
        ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertDontSee('bank-secret')
        ->assertInertia(fn (Assert $page) => $page->component('Support/Companies')
            ->where('companies.total', 3)
            ->where('companies.data.0.public_id', $pending->public_id)
            ->where('companies.data.0.name', 'Novo negócio')
            ->where('companies.data.0.status', 'pending')
            ->where('companies.data.0.nif', null)
            ->where('companies.data.1.public_id', $second->public_id)
            ->where('companies.data.1.status', 'suspended')
            ->where('companies.data.2.public_id', $first->public_id)
            ->where('companies.data.2.nif', '5000000099')
            ->missing('companies.data.2.bank_account_number')
            ->missing('companies.data.2.agt_taxpayer_public_key')
            ->missing('companies.data.2.created_by_user_id'));
});

test('staff see only the original registrant name and email even before a fiscal profile is completed', function (): void {
    $registrant = User::factory()->create();
    $workspace = Workspace::factory()->for($registrant, 'creator')->create();
    $contact = ['name' => $registrant->name, 'email' => $registrant->email];

    $this->actingAs($this->staff)->get($this->directory)
        ->assertInertia(fn (Assert $page) => $page
            ->where('companies.data.0.status', 'pending')
            ->where('companies.data.0.registrant', $contact));

    LegalEntity::factory()->configured()->for($workspace)->create();
    $withoutCreator = Workspace::factory()->create(['created_by_user_id' => null]);

    $this->get($this->directory)->assertInertia(fn (Assert $page) => $page
        ->where('companies.total', 2)
        ->where('companies.data.0.public_id', $withoutCreator->public_id)
        ->where('companies.data.0.registrant', null)
        ->where('companies.data.1.status', 'configured')
        ->where('companies.data.1.registrant', $contact)
        ->missing('companies.data.1.created_by_user_id'));
});

test('staff can combine company searches with profile status and find unfinished registrations', function (): void {
    $workspace = Workspace::factory()->create(['name' => 'Oficina']);
    $company = LegalEntity::factory()->configured()->for($workspace)->create([
        'legal_name' => 'Kwanza Comercial', 'trade_name' => 'Girassol', 'tax_identification_number' => '5412345678',
    ]);
    Workspace::factory()->create(['name' => 'Oficina nova']);
    $this->actingAs($this->staff);
    foreach (['kwanza', 'Girassol', '5412345678', 'Oficina'] as $search) {
        $this->get(route('support.companies.index', ['search' => $search, 'status' => 'configured']))
            ->assertInertia(fn (Assert $page) => $page->where('companies.total', 1)
                ->where('companies.data.0.public_id', $company->public_id));
    }

    $this->get(route('support.companies.index', ['status' => 'pending']))
        ->assertInertia(fn (Assert $page) => $page->where('companies.total', 1)
            ->where('companies.data.0.name', 'Oficina nova'));
    $this->get(route('support.companies.index', ['search' => 'Girassol', 'status' => 'active']))
        ->assertInertia(fn (Assert $page) => $page->where('companies.total', 0));
});

test('pagination retains filters and reaches every registration even with tied dates', function (): void {
    $this->freezeTime();
    $workspaces = Workspace::factory()->count(26)->create(['name' => 'Oficina']);
    $next = $this->actingAs($this->staff)
        ->get(route('support.companies.index', ['search' => 'Oficina', 'status' => 'pending']))
        ->assertInertia(fn (Assert $page) => $page->where('companies.total', 26)->has('companies.data', 25))
        ->inertiaProps('companies.next_page_url');

    $this->get($next)->assertInertia(fn (Assert $page) => $page
        ->where('filters.search', 'Oficina')->where('filters.status', 'pending')
        ->has('companies.data', 1)->where('companies.data.0.public_id', $workspaces->first()->public_id));
});

test('the private aggregate view exposes only counts and distinguishes legacy placeholders from test signals', function (): void {
    $owner = User::factory()->create(['email' => 'contacto@loja.ao', 'name' => 'Nome confidencial']);
    $account = Workspace::factory()->for($owner, 'creator')->create(['name' => 'Oficina']);
    LegalEntity::factory()->configured()->for($account)->create([
        'legal_name' => 'Empresa confidencial', 'trade_name' => null, 'tax_identification_number' => '999999999',
        'contact_phone' => '+244923123456',
    ]);
    LegalEntity::factory()->configured()->for($account)->create(['tax_identification_number' => '003043408LA033', 'nif_lookup_status' => CompanyNifStatus::Pending]);
    $possible = Workspace::factory()->for($owner, 'creator')->create(['name' => 'Empresa-TESTE, SA']);
    LegalEntity::factory()->count(2)->configured()->for($possible)->create();
    Workspace::factory()->for($owner, 'creator')->create(['name' => 'Conta normal', 'is_test_account' => true]);
    $this->actingAs($this->staff)->get($this->directory.'?resumo=1')
        ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertDontSee('confidencial')->assertDontSee('contacto@loja.ao')->assertDontSee('923123456')
        ->assertDontSee('003043408LA033')->assertDontSee('999999999')
        ->assertInertia(fn (Assert $page) => $page->where('companies', null)
            ->where('counts.accounts', 3)->where('counts.registrations', 5)
            ->where('counts.possible', 1)->where('counts.test', 1)
            ->where('counts.invalid', 1)->where('counts.generic', 1)->where('counts.pending', 1));

    foreach (['nif=invalid' => 1, 'nif=generic' => 1, 'nif=pending' => 1, 'review=possible' => 2, 'review=test' => 1, 'review=customers' => 2] as $filter => $total) {
        $this->get($this->directory.'?'.$filter)->assertInertia(fn (Assert $page) => $page->where('companies.total', $total));
    }
    $this->get($this->directory.'?nif=invalid')->assertInertia(fn (Assert $page) => $page
        ->where('companies.data.0.invalid_nif', true)->where('companies.data.0.signal', null)
        ->where('companies.data.0.phone', '+244923123456'));
    expect($account->refresh()->is_test_account)->toBeNull()->and($possible->refresh()->is_test_account)->toBeNull();
});

test('the suggestions use whole words, test domains and configured sample identifiers across the entire account', function (): void {
    $owner = User::factory()->create(['email' => 'rita@comercio.ao']);
    $real = Workspace::factory()->for($owner, 'creator')->create(['name' => 'Atestado Contest Demonstrativo']);
    $other = Workspace::factory()->for($owner, 'creator')->create(['name' => 'Outro negócio']);
    $email = User::factory()->create(['email' => 'hello@fictional.test']);
    Workspace::factory()->for($email, 'creator')->create(['name' => 'Conta nova']);
    $sample = Workspace::factory()->for($owner, 'creator')->create(['name' => 'Exemplo']);
    LegalEntity::factory()->configured()->for($sample)->create(['tax_identification_number' => config('agt.homologation_test_identities.HML-T01.tax_identification_number')]);
    LegalEntity::factory()->configured()->for($other)->create(['legal_name' => 'Filial Norte', 'trade_name' => 'Demo - Loja']);
    LegalEntity::factory()->configured()->for($other)->create(['legal_name' => 'Filial Sul', 'trade_name' => null]);

    $this->actingAs($this->staff)->get($this->directory.'?review=possible')
        ->assertInertia(fn (Assert $page) => $page->where('companies.total', 4)
            ->where('counts.possible', 3)->where('companies.data.0.signal', 'NIF de homologação da AGT')
            ->where('companies.data.1.signal', 'Domínio de email de exemplo'));
    $this->get($this->directory.'?review=customers')->assertInertia(fn (Assert $page) => $page
        ->where('companies.total', 1)->where('companies.data.0.public_id', $real->public_id));
    $this->get($this->directory.'?review=possible&search=Sul')->assertInertia(fn (Assert $page) => $page
        ->where('companies.total', 1)->where('companies.data.0.workspace_public_id', $other->public_id));
});

test('staff classification is reversible, audited, safe on stale edits and has no customer or fiscal side effects', function (): void {
    $account = Workspace::factory()->create(['name' => 'Empresa de Teste']);
    $entity = LegalEntity::factory()->configured()->for($account)->create(['tax_identification_number' => '999999999']);
    $url = route('support.companies.review', $account);
    $this->actingAs($this->staff)->from($this->directory);
    $this->patch($url, ['expected' => 'unreviewed', 'decision' => 'suspend'])->assertSessionHasErrors('decision');
    $this->patch($url, ['decision' => 'test'])->assertSessionHasErrors('expected');
    $this->patch($url, ['expected' => 'unreviewed', 'decision' => 'test'])->assertSessionHasNoErrors();
    $this->patch($url, ['expected' => 'unreviewed', 'decision' => 'test'])->assertSessionHasNoErrors();
    $this->patch($url, ['expected' => 'unreviewed', 'decision' => 'regular'])->assertSessionHasErrors('review');
    expect($account->fresh()->is_test_account)->toBeTrue()
        ->and($account->fresh()->updated_at->equalTo($account->updated_at))->toBeTrue()
        ->and($account->fresh()->toArray())->not->toHaveKey('is_test_account');
    $this->get($this->directory)->assertInertia(fn (Assert $page) => $page
        ->where('counts.test', 1)->where('counts.possible', 0)->where('companies.data.0.review', 'test'));
    $this->patch($url, ['expected' => 'test', 'decision' => 'regular'])->assertSessionHasNoErrors();
    $this->get($this->directory.'?review=regular&nif=invalid')->assertInertia(fn (Assert $page) => $page
        ->where('counts.possible', 0)->where('counts.test', 0)->where('counts.invalid', 1)->where('companies.total', 1));
    $this->patch($url, ['expected' => 'regular', 'decision' => 'unreviewed'])->assertSessionHasNoErrors();
    $this->get($this->directory)->assertInertia(fn (Assert $page) => $page->where('counts.possible', 1));
    expect($entity->refresh()->tax_identification_number)->toBe('999999999')
        ->and($entity->status)->toBe(LegalEntityStatus::Configured)
        ->and($account->refresh()->is_test_account)->toBeNull();
    $log = Activity::inLog('support')->forSubject($account)->causedBy($this->staff)->get();
    expect($log)->toHaveCount(3)->and($log->first()->properties->toArray())
        ->toMatchArray(['from' => 'unreviewed', 'to' => 'test'])
        ->not->toHaveKeys(['email', 'contact_phone', 'nif', 'name']);
});

test('invalid historical NIFs are flagged without ever changing a stored profile', function (?string $value, bool $invalid): void {
    $company = LegalEntity::factory()->configured()->create(['tax_identification_number' => $value]);
    $this->actingAs($this->staff)->get($this->directory)->assertInertia(fn (Assert $page) => $page
        ->where('companies.data.0.invalid_nif', $invalid)->where('counts.invalid', $invalid ? 1 : 0));
    expect($company->refresh()->tax_identification_number)->toBe($value);
})->with([[null, true], ['999999999', true], ['0000000000', true], ['9999999999', true], ['5011111111', false],
    ['AAAAAAA111', true], ['003043408LA033', false], ['003043408L0033', true], ['003043408LA0331', true]]);
