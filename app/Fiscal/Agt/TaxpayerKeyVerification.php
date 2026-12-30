<?php

namespace App\Fiscal\Agt;

use App\Models\LegalEntity;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use OpenSSLAsymmetricKey;

final readonly class TaxpayerKeyVerification
{
    public function __construct(private TaxpayerSeriesProbe $probe) {}

    public static function onboardingState(?LegalEntity $company, User $user): ?string
    {
        if ($company === null || ! TaxpayerLookup::eligible($company->tax_identification_number)
            || ! $user->can('manageAgtConnection', $company)
            || session()->has((string) config('impersonation.session.impersonator'))) {
            return null;
        }

        if ($company->agtConnections()->where('environment', 'production')->whereNotNull('device_signing')->exists()) {
            return 'connected';
        }

        return match (true) {
            $company->agt_key_confirmed_at !== null => 'confirmed',
            $company->agt_key_proved_at !== null => 'proved',
            default => 'new',
        };
    }

    /** @return array{fingerprint: ?string, proved_at: ?string, confirmed_at: ?string} */
    public static function status(LegalEntity $company): array
    {
        $key = $company->agt_taxpayer_public_key;

        return [
            'fingerprint' => $key === null ? null : hash('sha256', $key),
            'proved_at' => $company->agt_key_proved_at?->toIso8601String(),
            'confirmed_at' => $company->agt_key_confirmed_at?->toIso8601String(),
        ];
    }

    /** @return array{nonce: string, signing_input: ?string} */
    public function challenge(LegalEntity $company, User $user, string $session, ?string $previous, bool $checkAgt): array
    {
        $this->checkCurrent($company, $previous);
        if ($checkAgt && ! $this->probe->available()) {
            throw ValidationException::withMessages(['check_agt' => 'A consulta à AGT está indisponível. Actualize a página.']);
        }

        $nonce = bin2hex(random_bytes(32));
        $key = $this->cacheKey($company, $user, $session, $nonce, $checkAgt);
        abort_unless(Cache::put($key, true, 120), 503);

        return ['nonce' => $nonce, 'signing_input' => $checkAgt ? $this->probe->signingInput($company) : null];
    }

    private function cacheKey(LegalEntity $company, User $user, string $session, string $nonce, bool $checkAgt): string
    {
        return 'agt:key:'.hash('sha256', implode('|', [
            $user->id, $session, $company->workspace_id, $company->id, $company->tax_identification_number,
            self::status($company)['fingerprint'], $checkAgt ? 'production' : 'local', $nonce,
        ]));
    }

    private function checkCurrent(LegalEntity $company, ?string $previous): void
    {
        if (self::status($company)['fingerprint'] !== $previous) {
            throw ValidationException::withMessages(['previous' => 'A chave registada mudou. Actualize a página.']);
        }
    }

    /**
     * @param  array{previous: ?string, check_agt: bool, public_key: ?string, nonce: string, proof: string, agt_signature?: string}  $data
     */
    public function verify(LegalEntity $company, User $user, string $session, array $data): LegalEntity
    {
        $this->checkCurrent($company, $data['previous']);
        $cacheKey = $this->cacheKey($company, $user, $session, $data['nonce'], $data['check_agt']);
        if (Cache::lock($cacheKey.':consume', 5)->get(fn (): mixed => Cache::pull($cacheKey)) !== true) {
            throw ValidationException::withMessages(['nonce' => 'O pedido expirou. Volte a verificar as chaves.']);
        }

        $pem = $data['public_key'] === null ? $company->agt_taxpayer_public_key ?? ''
            : "-----BEGIN PUBLIC KEY-----\n".chunk_split($data['public_key'], 64, "\n")."-----END PUBLIC KEY-----\n";
        $public = $this->publicKey($pem);
        $message = 'facturac.ao/agt/taxpayer-key/v1:'.$company->public_id.':'.$company->tax_identification_number.':'.$data['nonce'];
        $this->verifySignature($message, $data['proof'], $public);
        if ($company->agt_key_confirmed_at !== null && $company->agt_taxpayer_public_key !== $pem) {
            throw ValidationException::withMessages(['public_key' => 'Esta empresa já tem outra chave confirmada pela AGT. Contacte o apoio para alterar a chave.']);
        }

        if ($data['check_agt']) {
            $signature = $this->verifySignature($this->probe->signingInput($company), $data['agt_signature'] ?? '', $public);
            $this->probe->confirm($company, $signature);
        }

        return DB::transaction(function () use ($company, $user, $data, $pem): LegalEntity {
            $locked = LegalEntity::query()->where('workspace_id', $company->workspace_id)
                ->where('tax_identification_number', $company->tax_identification_number)
                ->lockForUpdate()->findOrFail($company->id);
            Gate::forUser($user)->authorize('manageAgtConnection', $locked);
            $this->checkCurrent($locked, $data['previous']);
            if ($locked->agtConnections()->where('environment', 'production')->whereNotNull('device_signing')->exists()
                || $company->agt_key_confirmed_at?->getTimestamp() !== $locked->agt_key_confirmed_at?->getTimestamp()) {
                throw ValidationException::withMessages(['previous' => 'A confirmação mudou. Actualize a página.']);
            }

            $locked->agt_taxpayer_public_key = $pem;
            $locked->agt_key_proved_at = now();
            if ($data['check_agt']) {
                $locked->agt_key_confirmed_at = now();
            }
            $locked->save();
            activity('agt-connection')->causedBy($user)->performedOn($locked)
                ->event($data['check_agt'] ? 'taxpayer-key-confirmed' : 'taxpayer-key-proved')
                ->withProperties(['workspace_id' => $locked->workspace_id, 'fingerprint' => hash('sha256', $pem)])
                ->log('Verificação da chave pública do contribuinte.');

            return $locked;
        });
    }

    private function publicKey(string $pem): OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_get_public($pem);
        $details = $key instanceof OpenSSLAsymmetricKey ? openssl_pkey_get_details($key) : false;
        if (! $key instanceof OpenSSLAsymmetricKey || ! is_array($details)
            || $details['key'] !== $pem || $details['type'] !== OPENSSL_KEYTYPE_RSA
            || $details['bits'] < max(2048, (int) config('agt.signing.minimum_rsa_bits')) || $details['bits'] > 8192) {
            throw ValidationException::withMessages(['public_key' => 'A chave pública RSA é inválida. Copie a chave completa do Portal.']);
        }

        return $key;
    }

    private function verifySignature(string $input, string $encoded, OpenSSLAsymmetricKey $key): string
    {
        $signature = base64_decode($encoded, true);
        if ($signature === false || openssl_verify($input, $signature, $key, OPENSSL_ALGO_SHA256) !== 1) {
            throw ValidationException::withMessages(['proof' => 'Não foi possível comprovar a assinatura com a chave pública indicada.']);
        }

        return $signature;
    }
}
