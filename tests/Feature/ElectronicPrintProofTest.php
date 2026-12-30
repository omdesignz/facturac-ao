<?php

use App\AgtConnectionStatus;
use App\AgtEnvironment;
use App\Exceptions\FiscalFinalizationBlocked;
use App\Fiscal\Agt\Contracts\SigningKeyResolver;
use App\Fiscal\Agt\Data\ResolvedSigningKey;
use App\Fiscal\Agt\Signing\DocumentSignatureReference;
use App\Fiscal\Agt\Signing\OpenSslJwsSigner;
use App\Fiscal\Agt\Support\CanonicalJson;
use App\Fiscal\Documents\V2_0\FiscalDocumentPayloadBuilder;
use App\Models\AgtConnection;
use App\Models\FiscalDocument;
use App\Models\LegalEntity;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    $public = openssl_pkey_get_details($key)['key'];
    $company = LegalEntity::factory()->configured()->make([
        'id' => 22, 'workspace_id' => 17, 'tax_identification_number' => '5000000001',
    ]);
    $this->connection = AgtConnection::factory()->make([
        'id' => 54, 'workspace_id' => 17, 'legal_entity_id' => 22,
        'environment' => AgtEnvironment::Production, 'status' => AgtConnectionStatus::Verified,
        'verified_at' => now(), 'taxpayer_key_fingerprint' => hash('sha256', $public),
        'device_signing' => ['taxpayer_public' => $public],
    ]);
    $this->document = FiscalDocument::factory()->issued()->make([
        'environment' => 'production', 'workspace_id' => 17, 'legal_entity_id' => 22,
        'establishment_id' => 41, 'agt_connection_id' => 54, 'created_by_user_id' => 1,
        'updated_by_user_id' => 1, 'taxpayer_key_fingerprint' => hash('sha256', $public),
        'base_currency_code' => 'AOA', 'exchange_rate_micro' => 1_000_000,
    ]);
    $this->document->setRelation('legalEntity', $company);
    foreach (['lines', 'settlements', 'withholdings'] as $name) {
        $this->document->setRelation($name, new Collection);
    }
    $builder = app(FiscalDocumentPayloadBuilder::class);
    $signer = app(OpenSslJwsSigner::class);
    $canonical = app(CanonicalJson::class);
    $fields = $builder->signableObject($this->document);
    $input = $signer->signingInput($fields);
    expect(openssl_sign($input, $bytes, $key, OPENSSL_ALGO_SHA256))->toBeTrue();
    $this->document->document_jws = $input.'.'.$signer->base64Url($bytes);
    $this->document->signable_payload_sha256 = hash('sha256', $canonical->encode($fields));
    $this->document->document_payload_sha256 = hash('sha256', $canonical->encode($builder->document($this->document)));
});

test('the device reference is derived only after verifying the exact JWS and both hashes with the bound public key', function (): void {
    $this->mock(SigningKeyResolver::class)->shouldNotReceive('resolve');
    $expected = strtoupper(substr(hash('sha256', $this->document->document_jws), 0, 16));
    $reference = app(DocumentSignatureReference::class)->verified($this->document, $this->connection);
    expect($reference)->toMatch('/^FE-(?:[0-9A-F]{4}-){3}[0-9A-F]{4}$/')
        ->and(str_replace('-', '', substr($reference, 3)))->toBe($expected);
    Http::assertNothingSent();
});

test('a configured server signer must also supply a matching public key', function (): void {
    $public = $this->connection->device_signing['taxpayer_public'];
    $this->connection->device_signing = null;
    $this->mock(SigningKeyResolver::class)->shouldReceive('resolve')->twice()
        ->with($this->connection->taxpayer_key_reference)->andReturn(
            new ResolvedSigningKey('', hash('sha256', $public), 2048, $public),
            new ResolvedSigningKey('', hash('sha256', $public), 2048),
        );
    $proof = app(DocumentSignatureReference::class);
    expect($proof->verified($this->document, $this->connection))->toStartWith('FE-');
    expect(fn () => $proof->verified($this->document, $this->connection))->toThrow(FiscalFinalizationBlocked::class);
    Http::assertNothingSent();
});

test('an untrusted signature cannot acquire a print reference', function (string $mutation): void {
    $document = $this->document;
    $connection = $this->connection;
    match ($mutation) {
        'altered signature' => $document->document_jws = substr($document->document_jws, 0, -6).'AAAAAA',
        'missing signature' => $document->document_jws = null,
        'different document' => $document->document_no = 'FT TESTE/2',
        'different NIF' => $document->legalEntity->tax_identification_number = '5000000002',
        'unverified' => $connection->verified_at = null,
        'stale key' => $connection->taxpayer_key_fingerprint = hash('sha256', 'other'),
        'unbound key' => $connection->device_signing = [],
        'changed digest' => $document->document_payload_sha256 = hash('sha256', 'other'),
        'changed signable digest' => $document->signable_payload_sha256 = hash('sha256', 'other'),
        'other workspace' => $document->workspace_id = 88,
        'other company' => $connection->legal_entity_id = 99,
        'other connection' => $document->agt_connection_id = 99,
        'test environment' => $document->environment = 'homologation',
        'different contract' => $document->payload_schema_version = '1.0',
    };

    expect(fn () => app(DocumentSignatureReference::class)->verified($document, $connection))
        ->toThrow(FiscalFinalizationBlocked::class);
    Http::assertNothingSent();
})->with([
    'altered signature', 'missing signature', 'different document', 'different NIF', 'unverified',
    'stale key', 'unbound key', 'changed digest', 'changed signable digest', 'other workspace',
    'other company', 'other connection', 'test environment', 'different contract',
]);
