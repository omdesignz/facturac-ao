<?php

use App\Fiscal\Agt\Contracts\JwsSigner;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/** @return array{pem: string, fingerprint: string} */
function stagingVaultKey(int $bits = 2048): array
{
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => $bits]);
    openssl_pkey_export($key, $pem);

    return ['pem' => $pem, 'fingerprint' => hash('sha256', openssl_pkey_get_details($key)['key'])];
}

beforeEach(function () {
    $this->vaultDirectory = storage_path('app/private/agt-staging-test-'.Str::uuid());
    $this->softwareKey = stagingVaultKey();
    $this->taxpayerKey = stagingVaultKey();
    config()->set('agt.signing.key_directory', $this->vaultDirectory);
    config()->set('agt.default_environment', 'homologation');
    config()->set('agt.environments.production.enabled', false);
    config()->set('agt.staging_secrets.signing_keys', [
        'software/facturac-ao-hml' => base64_encode($this->softwareKey['pem']),
        'taxpayer/5001050788-hml' => base64_encode($this->taxpayerKey['pem']),
    ]);
    app()->detectEnvironment(fn (): string => 'staging');
});

afterEach(function () {
    File::deleteDirectory($this->vaultDirectory);
});

test('staging key bootstrap restores private files idempotently and the native signer resolves them', function () {
    $previousMask = umask();
    $this->artisan('agt:prepare-staging-key-vault')->assertSuccessful();
    $softwarePath = $this->vaultDirectory.'/software/facturac-ao-hml.pem';
    $taxpayerPath = $this->vaultDirectory.'/taxpayer/5001050788-hml.pem';
    expect(file_get_contents($softwarePath))->toBe($this->softwareKey['pem'])
        ->and(file_get_contents($taxpayerPath))->toBe($this->taxpayerKey['pem'])
        ->and(fileperms($softwarePath) & 0777)->toBe(0600)
        ->and(fileperms($taxpayerPath) & 0777)->toBe(0600)
        ->and(fileperms(dirname($softwarePath)) & 0777)->toBe(0700)
        ->and(fileperms($this->vaultDirectory) & 0777)->toBe(0700)
        ->and(app(JwsSigner::class)->fingerprint('software/facturac-ao-hml'))->toBe($this->softwareKey['fingerprint'])
        ->and(app(JwsSigner::class)->fingerprint('taxpayer/5001050788-hml'))->toBe($this->taxpayerKey['fingerprint'])
        ->and(umask())->toBe($previousMask);
    $inode = fileinode($softwarePath);
    $this->artisan('agt:prepare-staging-key-vault')->assertSuccessful();
    expect(fileinode($softwarePath))->toBe($inode);
});

test('sandbox key bootstrap refuses every non-staging environment and production enablement', function (string $environment, bool $production) {
    app()->detectEnvironment(fn (): string => $environment);
    config()->set('agt.environments.production.enabled', $production);
    $this->artisan('agt:prepare-staging-key-vault')->assertFailed();
    expect(is_dir($this->vaultDirectory))->toBeFalse();
})->with([['production', false], ['local', false], ['testing', false], ['staging', true]]);

test('sandbox key bootstrap validates both secrets before writing either key', function (string $defect) {
    $value = match ($defect) {
        'missing' => null,
        'bad base64' => '%%%invalid',
        'not a private key' => base64_encode('not-a-key'),
        'weak RSA' => base64_encode(stagingVaultKey(1024)['pem']),
    };
    config()->set('agt.staging_secrets.signing_keys.taxpayer/5001050788-hml', $value);
    $this->artisan('agt:prepare-staging-key-vault')->assertFailed();
    expect(is_dir($this->vaultDirectory))->toBeFalse();
})->with(['missing', 'bad base64', 'not a private key', 'weak RSA']);

test('sandbox key bootstrap cannot replace an existing differing key', function () {
    File::ensureDirectoryExists($this->vaultDirectory.'/taxpayer', 0700);
    $existing = stagingVaultKey();
    $path = $this->vaultDirectory.'/taxpayer/5001050788-hml.pem';
    File::put($path, $existing['pem']);
    $this->artisan('agt:prepare-staging-key-vault')->assertFailed();
    expect(file_get_contents($path))->toBe($existing['pem'])
        ->and(is_file($this->vaultDirectory.'/software/facturac-ao-hml.pem'))->toBeFalse();
});

test('sandbox key bootstrap refuses public paths and symlinked key directories', function (string $defect) {
    if ($defect === 'public path') {
        config()->set('agt.signing.key_directory', public_path('agt-keys-test'));
    } else {
        File::ensureDirectoryExists($this->vaultDirectory, 0700);
        symlink(public_path(), $this->vaultDirectory.'/software');
    }
    $this->artisan('agt:prepare-staging-key-vault')->assertFailed();
    expect(is_file(public_path('agt-keys-test/software/facturac-ao-hml.pem')))->toBeFalse()
        ->and(is_file($this->vaultDirectory.'/taxpayer/5001050788-hml.pem'))->toBeFalse();
    if (is_link($this->vaultDirectory.'/software')) {
        unlink($this->vaultDirectory.'/software');
    }
})->with(['public path', 'symlink']);
