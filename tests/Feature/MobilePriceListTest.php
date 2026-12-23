<?php

use App\Actions\SignInMobileDevice;
use App\Models\Customer;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\WorkspaceRole;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

require_once __DIR__.'/../PosFixtures.php';

beforeEach(function () {
    $this->company = posCompany();
    $entity = $this->company['legalEntity'];
    $this->client = Customer::factory()->create(['workspace_id' => $entity->workspace_id, 'legal_entity_id' => $entity->id, 'is_active' => true]);
    $this->item = posItem($this->company, ['is_active' => true]);
    $this->withHeader('X-Company', $entity->workspace->public_id);
    Sanctum::actingAs($this->company['owner'], [SignInMobileDevice::TOKEN_ABILITY]);
    $this->config = ['name' => 'Revenda', 'description' => null, 'is_default' => false, 'is_active' => true, 'client_key' => (string) Str::uuid()];
    $this->base = route('mobile.v1.price-lists.index');
    $this->record = $this->postJson($this->base, $this->config)->assertOk()->json('data');
    $this->detail = $this->base.'/'.$this->record['public_id'];
});

test('the mobile table can be recovered, renamed, made default and removed without resurrection', function () {
    $recovery = $this->base.'/recovery/'.$this->config['client_key'];
    $this->getJson($this->base.'/setup')->assertOk()->assertJsonPath('data.can_manage', true);
    $this->getJson($this->base.'?q=Revenda')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonMissing(['version' => $this->record['version']]);
    $this->getJson($recovery)->assertOk()->assertJsonPath('data.list.public_id', $this->record['public_id']);
    $this->postJson($this->base, $this->config)->assertOk()->assertJsonPath('data.public_id', $this->record['public_id']);
    $this->postJson($this->base, ['client_key' => (string) Str::uuid()] + $this->config)->assertJsonValidationErrors('name');
    $edit = ['expected_version' => $this->record['version'], 'name' => 'Lojas', 'is_default' => true] + $this->config;
    $version = $this->putJson($this->detail, $edit)->assertOk()->assertJsonPath('data.is_default', true)->json('data.version');
    $this->putJson($this->detail, ['name' => 'Outro'] + $edit)->assertConflict();
    $this->putJson($this->detail, ['is_active' => false, 'expected_version' => $version] + $edit)->assertJsonValidationErrors('is_active');
    $this->deleteJson($this->detail, ['expected_version' => $this->record['version']])->assertConflict();
    $this->deleteJson($this->detail, ['expected_version' => $version])->assertOk();
    $this->getJson($recovery)->assertOk()->assertJsonPath('data.state', 'deleted');
    $this->postJson($this->base, $this->config)->assertNotFound();
    expect(PriceList::count())->toBe(0);
});

test('special prices keep a true zero, reject partial writes and notice a simultaneous web edit', function () {
    $prices = $this->detail.'/prices';
    $items = $this->detail.'/items';
    $zero = ['catalogue_item' => $this->item->public_id, 'unit_price' => '0.00', 'note' => 'Incluído'];
    $data = ['expected_version' => $this->record['version'], 'prices' => [$zero]];
    $this->getJson($items)->assertOk()->assertJsonPath('data.0.unit_price_minor', null)->assertJsonPath('data.0.list_price_minor', 10000);
    $this->putJson($prices, ['prices' => [$zero, ['catalogue_item' => (string) Str::ulid()] + $zero]] + $data)->assertUnprocessable();
    $this->putJson($prices, ['prices' => [['unit_price' => '1.004'] + $zero]] + $data)->assertUnprocessable();
    expect(PriceListItem::count())->toBe(0);
    $version = $this->putJson($prices, $data)->assertOk()->assertJsonPath('data.item_count', 1)->json('data.version');
    $this->getJson($items)->assertOk()->assertJsonPath('data.0.unit_price_minor', 0)->assertJsonPath('data.0.note', 'Incluído');
    $this->putJson($prices, $data)->assertOk()->assertJsonPath('data.version', $version);
    PriceListItem::sole()->update(['unit_price_minor' => 12015]);
    $delete = ['expected_version' => $version, 'prices' => [['unit_price' => null, 'note' => null] + $zero]];
    $this->putJson($prices, $delete)->assertConflict();
    expect(PriceListItem::sole()->unit_price_minor)->toBe(12015);
    $delete['expected_version'] = $this->getJson($this->detail)->assertOk()->json('data.version');
    $this->putJson($prices, $delete)->assertOk()->assertJsonPath('data.item_count', 0);
    $this->getJson($items)->assertJsonPath('data.0.note', null);
});

test('mobile assignment respects the previous agreed list and current company', function () {
    $base = $this->detail.'/customers';
    $url = $base.'/'.$this->client->public_id;
    $add = ['assigned' => true, 'expected_price_list_public_id' => null];
    $this->getJson($base)->assertOk()->assertJsonPath('meta.total', 0);
    $this->getJson($base.'?scope=all')->assertOk()->assertJsonPath('meta.total', 1);
    $this->putJson($base.'/'.Customer::factory()->create()->public_id, $add)->assertNotFound();
    $this->putJson($url, $add)->assertOk()->assertJsonPath('data.price_list_name', 'Revenda');
    $this->deleteJson($this->detail, ['expected_version' => $this->record['version']])->assertConflict();
    $this->getJson($base)->assertOk()->assertJsonPath('meta.total', 1);
    $this->putJson($url, ['assigned' => false] + $add)->assertConflict();
    $this->putJson($url, ['assigned' => false, 'expected_price_list_public_id' => $this->record['public_id']])->assertOk()->assertJsonPath('data.price_list_name', null);
    Sanctum::actingAs(posMember($this->company, WorkspaceRole::Viewer), [SignInMobileDevice::TOKEN_ABILITY]);
    $this->putJson($url, $add)->assertForbidden();
    $this->getJson($this->detail)->assertOk()->assertJsonPath('data.can_manage', false);
});

test('mobile items and customers in a table can be searched without leaking other matches', function () {
    $this->item->update(['name' => 'Farinha de milho', 'code' => 'FAR-01']);
    $rice = posItem($this->company, ['name' => 'Arroz agulha', 'code' => 'ARR-02', 'is_active' => true]);
    $this->client->update(['name' => 'Padaria Central']);
    $entity = $this->company['legalEntity'];
    Customer::factory()->create(['workspace_id' => $entity->workspace_id, 'legal_entity_id' => $entity->id, 'name' => 'Mercado Novo']);

    $this->getJson($this->detail.'/items?q=ARROZ')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.catalogue_item', $rice->public_id);
    $this->getJson($this->detail.'/items?q=far-01')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.catalogue_item', $this->item->public_id);
    $this->getJson($this->detail.'/customers?scope=all&q=padaria')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.public_id', $this->client->public_id);
    $this->getJson($this->detail.'/customers?q=padaria')->assertOk()->assertJsonPath('meta.total', 0);
});
