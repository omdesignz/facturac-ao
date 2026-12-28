<?php

namespace App\Fiscal\Agt\Signing;

use App\AgtConnectionStatus;
use App\AgtEnvironment;
use App\Models\LegalEntity;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Features;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Passkeys;
use Laravel\Passkeys\Support\WebAuthn;
use Throwable;
use Webauthn\PublicKeyCredential;

final readonly class DevicePasskey
{
    public function __construct(private GenerateVerificationOptions $options, private VerifyPasskey $verify) {}

    /** @return array{account:int,company:string,rp:string,credentials:list<string>}|null */
    public static function settings(User $actor, LegalEntity $company): ?array
    {
        if (! Features::enabled(Features::passkeys()) || ! $actor->hasVerifiedEmail()
            || ! $actor->hasEnabledTwoFactorAuthentication() || $actor->current_workspace_id !== $company->workspace_id
            || ! $actor->can('manageAgtConnection', $company)
            || session()->has((string) config('impersonation.session.impersonator'))) {
            return null;
        }

        return [
            'account' => $actor->id, 'company' => $company->public_id,
            'rp' => Passkeys::relyingPartyId(),
            'credentials' => $actor->passkeys()->pluck('credential_id')->all(),
        ];
    }

    /** @return array{credential:string,rp:string,fingerprint:string} */
    public function selected(User $actor, LegalEntity $company, string $id): array
    {
        $settings = self::settings($actor, $company);
        if (! $settings || ! in_array($id, $settings['credentials'], true)) {
            throw ValidationException::withMessages(['passkey_id' => 'A passkey já não está associada à sua conta. Cole a chave da empresa ou configure este dispositivo novamente.']);
        }
        $fingerprint = $company->agtConnections()->where('workspace_id', $company->workspace_id)
            ->where('environment', AgtEnvironment::Production)->where('status', AgtConnectionStatus::Verified)
            ->whereNotNull('device_signing')->whereNotNull('verified_at')
            ->value('taxpayer_key_fingerprint');
        if (! is_string($fingerprint) || strlen($fingerprint) !== 64) {
            throw ValidationException::withMessages(['passkey_id' => 'Confirme a ligação de produção da empresa.']);
        }

        return ['credential' => $id, 'rp' => $settings['rp'], 'fingerprint' => $fingerprint];
    }

    /** @param array{clientDataJSON:string,authenticatorData:string,signature:string,userHandle:?string} $response */
    public function confirm(User $actor, string $message, string $id, #[\SensitiveParameter] array $response): void
    {
        try {
            $credential = WebAuthn::fromJson(json_encode([
                'id' => $id, 'rawId' => $id, 'type' => 'public-key', 'response' => $response,
            ], JSON_THROW_ON_ERROR), PublicKeyCredential::class);
            $options = ($this->options)($actor);
            $options->challenge = hash('sha256', $message, true);
            ($this->verify)($credential, $options, $actor);
        } catch (Throwable) {
            throw ValidationException::withMessages(['passkey_id' => 'O dispositivo não confirmou esta operação. Reveja os dados e tente novamente.']);
        }
    }
}
