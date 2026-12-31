<?php

use App\Fiscal\Agt\EstablishmentRepresentatives;
use App\Models\Establishment;
use App\Models\LegalEntity;
use App\Models\User;
use App\Models\WorkspaceMembership;
use App\WorkspaceRole;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    config(['inertia.ssr.enabled' => false]);
    Http::preventStrayRequests();
    $this->owner = User::factory()->withWorkspace()->create(['two_factor_secret' => 'example', 'two_factor_confirmed_at' => now()]);
    $this->workspace = $this->owner->currentWorkspace;
    $this->company = LegalEntity::factory()->configured()->for($this->workspace)->create();
    $this->head = Establishment::factory()->headOffice()->for($this->workspace)->for($this->company)->create();
    $this->branch = Establishment::factory()->for($this->workspace)->for($this->company)->create(['code' => 'LOJA', 'is_head_office' => false]);
    $this->admin = User::factory()->create(['current_workspace_id' => $this->workspace->id, 'two_factor_secret' => 'example', 'two_factor_confirmed_at' => now()]);
    $this->membership = WorkspaceMembership::factory()->for($this->workspace)->for($this->admin)->create(['role' => WorkspaceRole::Administrator]);
    $this->payload = ['mode' => 'selected', 'members' => [$this->membership->teamReference()], 'version' => 0];
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()]);
});

test('each site inherits by default and can independently select several eligible people or restore inheritance', function (): void {
    $owner = $this->owner->workspaceMemberships()->sole()->teamReference();
    expect(EstablishmentRepresentatives::blocked($this->owner, $this->company))->toBe([]);
    $url = route('representatives.update', $this->branch);
    $this->put($url, $this->payload)->assertSessionHasNoErrors();
    $this->get(route('representatives.index', ['estabelecimento' => $this->branch->public_id]))
        ->assertOk()->assertInertia(fn (Assert $page) => $page->component('Establishments/Representatives')
        ->where('selectedSite', $this->branch->public_id)->has('members', 2)->where('canInvite', true)
        ->where('sites.0.restricted', false)->where('sites.1.restricted', true)
        ->where('sites.1.members', $this->payload['members'])->where('sites.1.version', 1)
        ->missing('members.0.two_factor_secret')->missing('members.0.user_id'));
    expect(EstablishmentRepresentatives::blocked($this->owner, $this->company))->toBe([$this->branch->public_id => $this->branch->id])
        ->and(EstablishmentRepresentatives::blocked($this->admin, $this->company))->toBe([]);
    $this->actingAs($this->admin)->get(route('representatives.index'))->assertInertia(fn (Assert $page) => $page
        ->where('canInvite', false)->where('invitations', [])->where('members.1.removable', false));
    $this->put($url, ['mode' => 'selected', 'members' => [$owner, ...$this->payload['members']], 'version' => 1])->assertSessionHasNoErrors();
    expect($this->branch->representatives()->count())->toBe(2);
    $this->put($url, ['mode' => 'company', 'members' => [], 'version' => 2])->assertSessionHasNoErrors();
    expect($this->branch->refresh()->representatives_restricted)->toBeFalse()
        ->and($this->branch->representatives()->count())->toBe(0)
        ->and($this->head->refresh()->representatives_version)->toBe(0)
        ->and(Activity::query()->where('event', 'representatives-updated')->count())->toBe(3)
        ->and($this->company->fiscalSeries()->count())->toBe(0);
    Http::assertNothingSent();
});

test('changing representatives rolls back the list and its version if the audit cannot be saved', function (): void {
    $this->withoutExceptionHandling();
    config(['activitylog.buffer.enabled' => true]);
    expect(fn () => $this->put(route('representatives.update', $this->branch), $this->payload))
        ->toThrow(RuntimeException::class, 'Required audit cannot be deferred.');
    expect($this->branch->refresh()->representatives_version)->toBe(0)
        ->and($this->branch->representatives_restricted)->toBeFalse()
        ->and($this->branch->representatives()->exists())->toBeFalse();
    Http::assertNothingSent();
});

test('empty selections, duplicates, invalid modes and stale updates cannot open a restricted site', function (): void {
    $url = route('representatives.update', $this->branch);
    $this->put($url, $this->payload)->assertSessionHasNoErrors();
    foreach ([
        ['mode' => 'company', 'members' => [], 'version' => 0],
        ['mode' => 'selected', 'members' => [], 'version' => 1],
        ['mode' => 'selected', 'members' => [...$this->payload['members'], ...$this->payload['members']], 'version' => 1],
        [...$this->payload, 'mode' => 'office', 'version' => 1],
        [...$this->payload, 'mode' => 'company', 'version' => 1],
    ] as $unsafe) {
        $this->put($url, $unsafe)->assertSessionHasErrors();
    }
    expect($this->branch->refresh()->representatives_restricted)->toBeTrue()
        ->and($this->branch->representatives_version)->toBe(1)
        ->and($this->branch->representatives()->sole()->id)->toBe($this->membership->id);
});

test('only active verified managers using two steps can be chosen and loss of eligibility closes access immediately', function (string $change): void {
    $this->put(route('representatives.update', $this->branch), $this->payload)->assertSessionHasNoErrors();
    match ($change) {
        'inactive' => $this->membership->update(['is_active' => false]),
        'email' => $this->admin->forceFill(['email_verified_at' => null])->save(),
        'mfa' => $this->admin->forceFill(['two_factor_confirmed_at' => null])->save(),
        'secret' => $this->admin->forceFill(['two_factor_secret' => null])->save(),
        default => $this->membership->update(['role' => WorkspaceRole::from($change)]),
    };
    $this->put(route('representatives.update', $this->head), $this->payload)->assertSessionHasErrors('members');
    expect(EstablishmentRepresentatives::blocked($this->admin, $this->company))->toHaveKey($this->branch->public_id)
        ->and(EstablishmentRepresentatives::blocked($this->owner, $this->company))->toHaveKey($this->branch->public_id);
})->with(['inactive', 'email', 'mfa', 'secret', 'viewer', 'billing', 'accountant']);

test('site and member references cannot cross companies even at database level', function (): void {
    $stranger = User::factory()->withWorkspace()->create(['two_factor_secret' => 'example', 'two_factor_confirmed_at' => now()]);
    $member = $stranger->workspaceMemberships()->sole();
    $outside = Establishment::factory()->create();
    $this->put(route('representatives.update', $outside), $this->payload)->assertNotFound();
    $this->put(route('representatives.update', $this->head), [...$this->payload, 'members' => [$member->teamReference()]])->assertSessionHasErrors('members');
    expect(fn () => DB::transaction(fn () => $this->head->representatives()->attach($member->id, [
        'workspace_id' => $this->workspace->id, 'legal_entity_id' => $this->company->id,
    ])))->toThrow(QueryException::class);
});

test('site management refuses accounting, impersonation, missing MFA and stale passwords', function (): void {
    $url = route('representatives.index');
    $this->membership->update(['role' => WorkspaceRole::Accountant]);
    $this->actingAs($this->admin)->get($url)->assertForbidden();
    $this->put(route('representatives.update', $this->head), $this->payload)->assertForbidden();
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time() - 330])->get($url)->assertRedirect(route('password.confirm'));
    $this->owner->forceFill(['two_factor_confirmed_at' => null])->save();
    $this->get($url)->assertRedirect(route('settings.security'));
    $this->owner->forceFill(['two_factor_confirmed_at' => now()])->save();
    $this->withSession(['auth.password_confirmed_at' => time(), config('impersonation.session.impersonator') => $this->admin->id])
        ->put(route('representatives.update', $this->head), $this->payload)->assertForbidden();
});
