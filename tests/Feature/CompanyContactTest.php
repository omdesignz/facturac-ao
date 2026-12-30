<?php

use App\Models\AgtConnection;
use App\Models\LegalEntity;
use App\Models\User;
use App\Models\WorkspaceMembership;
use App\WorkspaceRole;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;

require_once __DIR__.'/../TaxpayerLookupFixtures.php';

beforeEach(function (): void {
    fakeActiveTaxpayer('simplified');
    $this->owner = User::factory()->withWorkspace()->create();
    $this->workspace = $this->owner->currentWorkspace;
    $this->actingAs($this->owner);
    $this->profile = directoryProfile('5000000001');
    $this->url = route('onboarding.contact');
});

test('a contact can be saved, omitted by older clients or removed without appearing in model output or logs', function (): void {
    $this->put(route('onboarding.update'), [...$this->profile, 'contact_phone' => '923 123 456'])->assertSessionHasNoErrors();
    $entity = $this->workspace->legalEntities()->sole();
    expect($entity->contact_phone)->toBe('+244923123456')
        ->and($entity->toArray())->not->toHaveKeys(['contact_phone', 'nif_lookup_status'])
        ->and(Activity::forSubject($entity)->get()->toJson())->not->toContain('923123456');

    $this->get(route('onboarding'))->assertInertia(fn (Assert $page) => $page
        ->where('companyContact.phone', '+244923123456')->where('companyContact.company', $entity->public_id)
        ->where('nifLookupStatus', 'active'));
    $this->put(route('onboarding.update'), $this->profile)->assertSessionHasNoErrors();
    expect($entity->refresh()->contact_phone)->toBe('+244923123456');
    $this->put(route('onboarding.update'), [...$this->profile, 'contact_phone' => ''])->assertSessionHasNoErrors();
    expect($entity->refresh()->contact_phone)->toBeNull();
    Http::assertSentCount(1);
});

test('malformed phone values never reach AGT or save partial data', function (mixed $phone): void {
    $this->put(route('onboarding.update'), [...$this->profile, 'contact_phone' => $phone])
        ->assertSessionHasErrors('contact_phone');
    expect($this->workspace->legalEntities()->count())->toBe(0);
    Http::assertNothingSent();
})->with(['1234', '999', '+24492312345', '000000000', '+2449000000000', '923xyz456', '----', '+1234567891234567', '=2+2', [['924000000']]]);

test('the phone is independently editable for an associated company and cannot change its fiscal identity', function (): void {
    $entity = LegalEntity::factory()->configured()->for($this->workspace)->create();
    AgtConnection::factory()->for($this->workspace)->for($entity)->create();
    $this->get(route('onboarding'))->assertInertia(fn (Assert $page) => $page
        ->where('canUpdate', false)->where('companyContact.company', $entity->public_id));
    $this->put(route('onboarding.update'), $this->profile)->assertForbidden();
    $this->put($this->url, ['company' => $entity->public_id, 'contact_phone' => '00244 (222) 123-456',
        'legal_name' => 'Untrusted', 'tax_identification_number' => '999999999', 'is_test_account' => true])
        ->assertRedirect(route('onboarding'))->assertSessionHasNoErrors();
    expect($entity->fresh()->contact_phone)->toBe('+244222123456')
        ->and($entity->fresh()->tax_identification_number)->toBe($entity->tax_identification_number)
        ->and($entity->fresh()->legal_name)->toBe($entity->legal_name)
        ->and($this->workspace->fresh()->is_test_account)->toBeNull();

    $this->put($this->url, ['company' => $entity->public_id])->assertSessionHasErrors('contact_phone');
    $this->put($this->url, ['company' => $entity->public_id, 'contact_phone' => 'letters'])->assertSessionHasErrors('contact_phone');
    $this->put($this->url, ['company' => $entity->public_id, 'contact_phone' => '+351 212 345 678'])->assertSessionHasNoErrors();
    expect($entity->refresh()->contact_phone)->toBe('+351212345678');
    $this->put($this->url, ['company' => $entity->public_id, 'contact_phone' => null])->assertSessionHasNoErrors();
    expect($entity->refresh()->contact_phone)->toBeNull();
    Http::assertNothingSent();
});

test('a stale company tab and a viewer cannot expose or change the support contact', function (): void {
    $entity = LegalEntity::factory()->configured()->for($this->workspace)->create(['contact_phone' => '+244923123456']);
    $other = LegalEntity::factory()->configured()->create();
    $this->put($this->url, ['company' => $other->public_id, 'contact_phone' => null])->assertSessionHasErrors('company');
    $viewer = User::factory()->create(['current_workspace_id' => $this->workspace->id]);
    WorkspaceMembership::factory()->create(['workspace_id' => $this->workspace->id, 'user_id' => $viewer->id, 'role' => WorkspaceRole::Viewer]);
    $this->actingAs($viewer)->get(route('onboarding'))->assertInertia(fn (Assert $page) => $page->where('companyContact', null));
    $this->put($this->url, ['company' => $entity->public_id, 'contact_phone' => null])->assertForbidden();
    expect($entity->refresh()->contact_phone)->toBe('+244923123456');
    Http::assertNothingSent();
});
