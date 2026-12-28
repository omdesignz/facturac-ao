<?php

namespace App\Console\Commands;

use App\Actions\ActivateProductionSigning;
use App\AgtConnectionStatus;
use App\AgtEnvironment;
use App\Fiscal\StrictCommandJson;
use App\Models\Workspace;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Throwable;

#[Signature('agt:device-signing {workspace} {binding : SHA-256 independent receipt and key commitment} {--accept= : One-time sealed ciphertext only} {--status : Inspect an existing activation}')]
#[Description('Verify and activate representative signing for an unused production FT series without enabling issuance')]
class ProvisionDeviceSigning extends Command
{
    public function handle(ActivateProductionSigning $activation): int
    {
        $workspace = (string) $this->argument('workspace');
        $binding = (string) $this->argument('binding');
        $stage = 'environment';
        try {
            if (! app()->environment(['production', 'testing']) || config('app.debug')
                || ! preg_match('/\A[a-zA-Z0-9]{26}\z/', $workspace) || ! preg_match('/\A[a-f0-9]{64}\z/', $binding)
                || ! function_exists('sodium_crypto_box_seal_open') || AgtEnvironment::Production->isEnabled()
                || config('agt.default_environment') !== 'homologation') {
                return self::FAILURE;
            }
            if ($this->option('status')) {
                return $this->status($workspace, $binding);
            }
            $stage = 'company';
            $activation->target($workspace);
            $sealed = $this->option('accept');
            $prefix = 'agt:device:'.$workspace.':'.$binding.':';
            $stage = 'one-time transfer';
            if ($sealed === null) {
                $pair = sodium_crypto_box_keypair();
                $challenge = bin2hex(sodium_crypto_box_publickey($pair));
                $stored = Cache::add($prefix.$challenge, Crypt::encryptString($pair), now()->addMinutes(15));
                sodium_memzero($pair);
                if (! $stored) {
                    return self::FAILURE;
                }
                $this->line('recipient='.$challenge);
                $this->line('Expires in 15 minutes. Only sealed ciphertext is accepted.');

                return self::SUCCESS;
            }

            if (! is_string($sealed) || ! preg_match('/\A([a-f0-9]{64})\.([A-Za-z0-9+\/=]{64,24576})\z/', $sealed, $parts)) {
                return self::FAILURE;
            }
            [, $challenge, $cipher] = $parts;
            $cacheKey = $prefix.$challenge;
            $encrypted = Cache::lock($cacheKey.':lock', 30)->get(fn () => Cache::pull($cacheKey));
            if (! is_string($encrypted)) {
                return self::FAILURE;
            }
            $pair = Crypt::decryptString($encrypted);
            try {
                $plain = sodium_crypto_box_seal_open(base64_decode($cipher, true) ?: '', $pair);
            } finally {
                sodium_memzero($pair);
            }
            if (! is_string($plain)) {
                return self::FAILURE;
            }
            try {
                $packet = StrictCommandJson::object($plain);
            } finally {
                sodium_memzero($plain);
            }
            $stage = 'receipt, representative, AGT or transaction';
            $activation->execute($workspace, $binding, $challenge, $packet);
            $stage = 'read-back';

            return $this->status($workspace, $binding);
        } catch (Throwable) {
            $this->error('Device setup stopped at '.$stage.'. Check status before any retry.');

            return self::FAILURE;
        }
    }

    private function status(string $workspace, string $binding): int
    {
        $company = Workspace::query()->where('public_id', $workspace)->sole()->legalEntities()->sole();
        $connection = $company->agtConnections()->where('environment', AgtEnvironment::Production)->sole();
        $signed = $connection->device_signing;
        $series = $connection->fiscalSeries()->where('series_code', $signed['series'])->sole();
        if ($connection->status !== AgtConnectionStatus::Verified || ! $connection->hasBasicCredentials()
            || ! hash_equals($binding, $signed['binding'] ?? '') || $signed['workspace'] !== $workspace
            || $signed['nif'] !== $company->tax_identification_number || $signed['series'] !== $series->series_code
            || ! hash_equals($connection->taxpayer_key_fingerprint, hash('sha256', $signed['taxpayer_public']))) {
            return self::FAILURE;
        }
        $this->line(json_encode([
            'signing' => 'representative-device', 'verified_at' => $connection->verified_at?->toIso8601String(),
            'series' => $series->series_code, 'year' => $series->series_year, 'next' => $series->next_number, 'last' => $series->last_authorized_number,
            'issued' => $series->last_issued_number, 'documents' => $company->fiscalDocuments()->where('environment', AgtEnvironment::Production)->count(),
            'submissions' => $connection->submissions()->count(), 'issuance_enabled' => AgtEnvironment::Production->isEnabled(),
        ], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
