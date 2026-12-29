<?php

use App\Actions\SignInMobileDevice;
use App\Models\Customer;
use App\Models\DataImport;
use App\WorkspaceRole;
use Illuminate\Http\Testing\File;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

require_once __DIR__.'/../PosFixtures.php';

beforeEach(function () {
    Storage::fake('local');
    Notification::fake();
    Http::preventStrayRequests();
    $this->company = posCompany();
    $this->user = $this->company['owner'];
    $this->withHeader('X-Company', $this->user->currentWorkspace->public_id);
    $this->withHeader('Accept', 'application/json');
    Sanctum::actingAs($this->user, [SignInMobileDevice::TOKEN_ABILITY]);
    $this->base = route('mobile.v1.company.imports.index');
    $this->key = (string) Str::uuid();
    $this->csv = "Nome;NIF\nCliente Demo;5417000001\nCliente Dois;5417000002\n";
    $this->mapping = ['name' => 'nome', 'tax_identification_number' => 'nif', 'email' => '', 'phone' => '', 'address_line' => '', 'country_code' => '', 'is_active' => ''];
});

function phoneImportFile(string $content, string $key): array
{
    return ['client_key' => $key, 'file' => File::createWithContent('clientes.csv', $content), 'file_sha256' => hash('sha256', $content), 'type' => 'customers', 'source' => 'csv'];
}

test('the import register can find Portuguese filenames', function (): void {
    $file = phoneImportFile($this->csv, $this->key);
    $file['file'] = File::createWithContent('compras-café.csv', $this->csv);
    $batch = $this->post($this->base, $file)->assertOk()->json('data');
    $term = DB::getDriverName() === 'pgsql' ? 'cafe' : 'café';
    $this->getJson($this->base.'?q='.rawurlencode($term))->assertOk()
        ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.public_id', $batch['public_id']);
    $this->getJson($this->base.'?q=missing')->assertJsonPath('meta.total', 0);
});

test('recovered CSVs use the identical private file and only a confirmed mapping can be committed once', function () {
    $this->getJson($this->base.'/setup')->assertOk()->assertJsonPath('data.maximum_rows', 10000)->assertJsonCount(2, 'data.types')->assertJsonPath('data.mfa_enabled', true);
    $first = $this->post($this->base, phoneImportFile($this->csv, $this->key))->assertOk()->assertJsonPath('data.total_rows', 2)
        ->assertJsonMissingPath('data.storage_path')->assertJsonPath('data.permissions.commit', false)->json('data');
    $url = $this->base.'/'.$first['public_id'];
    $this->post($this->base, phoneImportFile($this->csv, $this->key))->assertOk()->assertJsonPath('data.public_id', $first['public_id']);
    $this->getJson($this->base.'/recovery/'.$this->key)->assertOk()->assertJsonPath('data.import.file_sha256', hash('sha256', $this->csv));
    $this->getJson($this->base.'?q=clientes')->assertJsonPath('meta.total', 1)->assertJsonMissingPath('data.0.file_sha256');
    $this->getJson($url.'/rows')->assertOk()->assertJsonPath('data.0.row_number', 2)->assertJsonPath('data.0.source_values.nif', '5417000001');
    $path = DataImport::sole()->storage_path;
    Storage::disk('local')->assertExists($path);
    $edit = ['expected_version' => $first['version'], 'mapping' => $this->mapping];
    $ready = $this->putJson($url.'/mapping', $edit)->assertOk()->assertJsonPath('data.permissions.commit', true)->assertJsonPath('data.valid_rows', 2)->json('data');
    $this->putJson($url.'/mapping', $edit)->assertConflict();
    $this->postJson($url.'/commit', ['password' => 'password', 'expected_version' => $first['version']])->assertConflict();
    $this->postJson($url.'/commit', ['password' => 'wrong', 'expected_version' => $ready['version']])->assertUnprocessable();
    $this->assertDatabaseCount('customers', 0);
    $commit = ['password' => 'password', 'expected_version' => $ready['version']];
    $this->postJson($url.'/commit', $commit)->assertOk()->assertJsonPath('data.created_rows', 2);
    $this->postJson($url.'/commit', $commit)->assertOk()->assertJsonPath('data.status', 'completed');
    Storage::disk('local')->assertMissing($path);
    expect(Customer::count())->toBe(2);
});

test('unreadable rows can be reviewed and cancelled, never partially applied', function () {
    $first = $this->post($this->base, phoneImportFile($this->csv."Inválido;ABC\n", $this->key))->assertOk()->json('data');
    $url = $this->base.'/'.$first['public_id'];
    $review = $this->putJson($url.'/mapping', ['expected_version' => $first['version'], 'mapping' => $this->mapping])->assertOk()->assertJsonPath('data.invalid_rows', 1)->assertJsonPath('data.permissions.commit', false)->json('data');
    $this->getJson($url.'/rows?state=invalid')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.row_number', 4);
    $confirm = ['password' => 'password', 'expected_version' => $review['version']];
    $this->postJson($url.'/commit', $confirm)->assertForbidden();
    $this->postJson($url.'/cancel', $confirm)->assertOk()->assertJsonPath('data.status', 'cancelled');
    $this->postJson($url.'/commit', $confirm)->assertConflict();
    $this->assertDatabaseCount('customers', 0);
});

test('changed contents, duplicate headers and unauthorised uploads fail before importing anything', function () {
    $this->post($this->base, ['file_sha256' => str_repeat('0', 64)] + phoneImportFile($this->csv, $this->key))->assertJsonValidationErrors('file');
    $this->post($this->base, phoneImportFile("Nome;Nome\nUm;Dois\n", $this->key))->assertJsonValidationErrors('file');
    expect(Storage::disk('local')->allFiles())->toBeEmpty();
    Sanctum::actingAs(posMember($this->company, WorkspaceRole::Viewer), [SignInMobileDevice::TOKEN_ABILITY]);
    $this->post($this->base, phoneImportFile($this->csv, $this->key))->assertForbidden();
    $this->assertDatabaseCount('data_imports', 0);
});
