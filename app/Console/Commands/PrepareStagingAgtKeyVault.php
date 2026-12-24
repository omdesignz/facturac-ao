<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Throwable;

#[Signature('agt:prepare-staging-key-vault')]
#[Description('Restore approved sandbox signing keys from staging-only deployment secrets')]
class PrepareStagingAgtKeyVault extends Command
{
    private const array REFERENCES = ['software/facturac-ao-hml', 'taxpayer/5001050788-hml'];

    public function handle(): int
    {
        if (! app()->environment('staging') || config('agt.environments.production.enabled') !== false
            || config('agt.default_environment') !== 'homologation') {
            $this->components->error('O cofre de testes só pode ser preparado em staging com produção AGT desactivada.');

            return self::FAILURE;
        }

        $previousMask = umask(0077);
        try {
            $keys = $this->validatedKeys();
            $directory = $this->privateDirectory();
            foreach ($keys as $reference => $pem) {
                $path = $directory.'/'.$reference.'.pem';
                if (is_link($path) || (file_exists($path) && (! is_file($path) || ! hash_equals(hash('sha256', $pem), (string) hash_file('sha256', $path))))) {
                    throw new RuntimeException('An existing signing key cannot be replaced.');
                }
            }
            foreach ($keys as $reference => $pem) {
                $path = $directory.'/'.$reference.'.pem';
                File::ensureDirectoryExists(dirname($path), 0700);
                if (! chmod(dirname($path), 0700)) {
                    throw new RuntimeException('Private directory permissions could not be set.');
                }
                if (is_file($path)) {
                    if (! chmod($path, 0600)) {
                        throw new RuntimeException('Private key permissions could not be set.');
                    }

                    continue;
                }
                $temporary = tempnam(dirname($path), '.agt-staging-');
                if ($temporary === false || dirname($temporary) !== dirname($path)) {
                    throw new RuntimeException('Private key staging failed.');
                }
                try {
                    if (file_put_contents($temporary, $pem, LOCK_EX) !== strlen($pem)
                        || ! chmod($temporary, 0600) || ! rename($temporary, $path)) {
                        throw new RuntimeException('Private key restoration failed.');
                    }
                } finally {
                    if (is_file($temporary)) {
                        unlink($temporary);
                    }
                }
            }
        } catch (Throwable) {
            $this->components->error('Cofre de testes não preparado. Verifique os segredos, o directório privado e as permissões.');

            return self::FAILURE;
        } finally {
            umask($previousMask);
        }
        $this->components->info('Cofre de homologação pronto (2 chaves).');

        return self::SUCCESS;
    }

    /** @return array<string, string> */
    private function validatedKeys(): array
    {
        $secrets = config('agt.staging_secrets.signing_keys');
        if (! is_array($secrets)) {
            throw new RuntimeException('Sandbox key secrets are missing.');
        }
        $keys = [];
        foreach (self::REFERENCES as $reference) {
            $encoded = $secrets[$reference] ?? null;
            $pem = is_string($encoded) ? base64_decode($encoded, true) : false;
            $key = is_string($pem) && $pem !== '' ? openssl_pkey_get_private($pem) : false;
            $details = $key !== false ? openssl_pkey_get_details($key) : false;
            if (! is_string($pem) || ! is_array($details) || $details['type'] !== OPENSSL_KEYTYPE_RSA
                || $details['bits'] < max(2048, (int) config('agt.signing.minimum_rsa_bits', 2048))) {
                throw new RuntimeException('Sandbox key material is invalid.');
            }
            $keys[$reference] = $pem;
        }

        return $keys;
    }

    private function privateDirectory(): string
    {
        $directory = config('agt.signing.key_directory');
        $privateRoot = storage_path('app/private');
        if (! is_string($directory) || ! str_starts_with($directory, $privateRoot.'/')) {
            throw new RuntimeException('A private storage directory is required.');
        }
        $cursor = $privateRoot;
        if (is_link($cursor)) {
            throw new RuntimeException('Symlinked signing directories are refused.');
        }
        foreach (explode('/', substr($directory, strlen($privateRoot) + 1)) as $part) {
            if (preg_match('/\A[A-Za-z0-9._-]+\z/', $part) !== 1 || in_array($part, ['.', '..'], true)) {
                throw new RuntimeException('Signing directory is invalid.');
            }
            $cursor .= '/'.$part;
            if (is_link($cursor)) {
                throw new RuntimeException('Symlinked signing directories are refused.');
            }
        }
        foreach (['software', 'taxpayer'] as $child) {
            if (is_link($directory.'/'.$child)) {
                throw new RuntimeException('Symlinked key directories are refused.');
            }
        }
        File::ensureDirectoryExists($directory, 0700);
        if (! chmod($directory, 0700)) {
            throw new RuntimeException('Signing directory cannot be protected.');
        }

        return $directory;
    }
}
