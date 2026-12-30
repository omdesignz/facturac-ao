<?php

use App\LegalEntityStatus;
use App\Models\LegalEntity;
use App\Models\User;
use App\Models\Workspace;
use App\WorkspaceRole;
use Inertia\Testing\AssertableInertia as Assert;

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
