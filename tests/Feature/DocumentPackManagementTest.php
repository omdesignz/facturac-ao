<?php

use App\Models\DocumentPack;
use App\Models\SubscriptionCharge;
use App\Models\User;
use Database\Seeders\DocumentPackSeeder;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    $this->staff = User::factory()->supportStaff()->create();
    $this->pack = DocumentPack::sole();
    $this->payload = ['quantity' => '25', 'amount' => '920.05', 'is_active' => true];
    $this->confirmed = ['auth.password_confirmed_at' => time()];
});

test('only platform staff may see or change document packs and each mutation requires recent password confirmation', function (): void {
    $index = route('support.document-packs.index');
    $create = route('support.document-packs.store');
    $update = route('support.document-packs.update', $this->pack);
    $delete = route('support.document-packs.destroy', $this->pack);
    $this->actingAs(User::factory()->withWorkspace()->create())->get($index)->assertNotFound();
    $this->post($create, $this->payload)->assertNotFound();
    $this->put($update, $this->payload)->assertNotFound();
    $this->delete($delete)->assertNotFound();
    $this->actingAs($this->staff)->post($create, $this->payload)->assertRedirect(route('password.confirm'));
    $this->put($update, $this->payload)->assertRedirect(route('password.confirm'));
    $this->delete($delete)->assertRedirect(route('password.confirm'));
    expect(DocumentPack::sole()->quantity)->toBe(50);
});

test('staff manage multiple packs in kwanzas, including inactive ones, and the original offer is installed only once', function (): void {
    $index = route('support.document-packs.index');
    $this->actingAs($this->staff)->withSession($this->confirmed)->from($index)
        ->post(route('support.document-packs.store'), $this->payload)->assertRedirect($index)->assertSessionHasNoErrors();
    $pack = DocumentPack::where('quantity', 25)->sole();
    expect($pack->amount_minor)->toBe(92005);
    $this->put(route('support.document-packs.update', $this->pack), [
        'revision' => 1, 'quantity' => '80', 'amount' => '2000.5', 'is_active' => false,
    ])->assertSessionHasNoErrors();
    $this->seed(DocumentPackSeeder::class);
    $this->get($index)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertInertia(fn (Assert $page) => $page->component('Support/DocumentPacks')
            ->has('packs', 2)->where('packs.0.public_id', $pack->public_id)
            ->where('packs.0.can_delete', true)->where('packs.1.quantity', 80)
            ->where('packs.1.amount_minor', 200050)->where('packs.1.revision', 2)
            ->where('packs.1.is_active', false)->missing('packs.1.id'));
    $this->put(route('support.document-packs.update', $this->pack), [...$this->payload, 'revision' => 1])
        ->assertSessionHasErrors('revision');
    expect($this->pack->refresh()->is_active)->toBeFalse();
    $this->put(route('support.document-packs.update', $this->pack), [
        'revision' => 2, 'quantity' => '1', 'amount' => '1', 'is_active' => true,
    ])->assertSessionHasNoErrors();
    expect($this->pack->refresh()->is_active)->toBeTrue()
        ->and($this->pack->amount_minor)->toBe(100)
        ->and(Activity::inLog('document-pack')->forSubject($this->pack)->causedBy($this->staff)->count())->toBe(2);
    $this->delete(route('support.document-packs.destroy', $pack))->assertSessionHas('success');
    expect(DocumentPack::sole()->id)->toBe($this->pack->id);
});

test('a pack on a previous charge stays in staff history and can only be taken off sale', function (): void {
    $charge = SubscriptionCharge::factory()->paid()->create([
        'extra_documents' => 50, 'amount_minor' => 150000, 'document_pack_id' => $this->pack->id,
    ]);
    $this->actingAs($this->staff)->withSession($this->confirmed)->get(route('support.document-packs.index'))
        ->assertInertia(fn (Assert $page) => $page->where('packs.0.can_delete', false));
    $this->delete(route('support.document-packs.destroy', $this->pack))->assertSessionHas('error');
    $this->put(route('support.document-packs.update', $this->pack), [...$this->payload, 'revision' => 1, 'is_active' => false])
        ->assertSessionHasNoErrors();
    expect($charge->refresh()->amount_minor)->toBe(150000)->and($charge->extra_documents)->toBe(50)
        ->and($charge->documentPack->is_active)->toBeFalse();
});

test('pack sizes and prices must be valid and payable through WiPay', function (string $field, mixed $value): void {
    config(['billing.wipay.maximum_amount_minor' => 200_000]);
    $this->actingAs($this->staff)->withSession($this->confirmed)
        ->postJson(route('support.document-packs.store'), [...$this->payload, $field => $value])
        ->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(DocumentPack::count())->toBe(1);
})->with([
    ['quantity', 0], ['quantity', -2], ['quantity', '1.2'], ['quantity', '1e2'], ['quantity', '1000000000'],
    ['amount', '0'], ['amount', '0.99'], ['amount', '123.456'], ['amount', '2000.01'], ['amount', '-1'],
    ['amount', 1.99], ['is_active', 'on'],
]);

test('staff can take all packs off sale', function (): void {
    $this->actingAs($this->staff)->withSession($this->confirmed)
        ->delete(route('support.document-packs.destroy', $this->pack))->assertSessionHas('success');
    $this->get(route('support.document-packs.index'))->assertInertia(fn (Assert $page) => $page->has('packs', 0));
    expect(DocumentPack::available()->exists())->toBeFalse();
});
