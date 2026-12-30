<?php

namespace App\Actions;

use App\Billing\Exceptions\PaymentGatewayException;
use App\Billing\WiPay\WiPayClient;
use App\Billing\WiPay\WiPayConfiguration;
use App\Models\Payment;
use App\Models\User;
use App\Models\WiPaySetting;
use App\PaymentEnvironment;
use App\PaymentStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

final readonly class ManageWiPaySettings
{
    public function __construct(private WiPayClient $client) {}

    /** @param array{revision:int,action:string,confirmed:bool,client_id?:string,client_secret?:string} $data */
    public function execute(User $actor, #[SensitiveParameter] array $data): WiPaySetting
    {
        abort_unless(app()->isProduction() && $actor->can('manage-wipay') && $actor->hasEnabledTwoFactorAuthentication(), 403);
        $setting = WiPaySetting::query()->findOrFail(WiPaySetting::PLATFORM);
        $this->assertRevision($setting, $data['revision']);
        $action = $data['action'];
        if ($action !== 'stage' && ! $data['confirmed']) {
            throw ValidationException::withMessages(['confirmed' => 'Confirme a operação antes de continuar.']);
        }

        $credentials = match ($action) {
            'stage' => ['client_id' => $data['client_id'] ?? '', 'client_secret' => $data['client_secret'] ?? ''],
            'activate', 'discard' => $setting->pending_credentials,
            'pause', 'resume' => $setting->active_credentials,
            default => null,
        };
        if ($credentials === null || ($action === 'resume' && $setting->paused_at === null)
            || ($action === 'pause' && $setting->paused_at !== null)) {
            throw ValidationException::withMessages(['action' => 'A operação já não está disponível. Actualize a página.']);
        }

        if (in_array($action, ['stage', 'activate', 'resume'], true)) {
            $this->verify($credentials);
        }

        return DB::transaction(function () use ($actor, $setting, $action, $credentials): WiPaySetting {
            $currentActor = User::query()->sharedLock()->findOrFail($actor->id);
            abort_unless($currentActor->can('manage-wipay') && $currentActor->hasEnabledTwoFactorAuthentication(), 403);
            $locked = WiPaySetting::query()->lockForUpdate()->findOrFail(WiPaySetting::PLATFORM);
            $this->assertRevision($locked, $setting->revision);

            if ($action === 'activate' && Payment::query()->where('provider', 'wipay')
                ->where('environment', PaymentEnvironment::Production)
                ->where('client_fingerprint', $locked->configuration()->fingerprint())
                ->whereIn('status', [PaymentStatus::Created, PaymentStatus::Creating])->exists()) {
                throw ValidationException::withMessages(['action' => 'Há pagamentos em preparação com a conta actual. Conclua-os antes de trocar as credenciais.']);
            }

            $change = match ($action) {
                'stage' => ['pending_credentials' => $credentials, 'pending_checked_at' => now()],
                'discard' => ['pending_credentials' => null, 'pending_checked_at' => null],
                'activate' => [
                    'active_credentials' => $credentials, 'activated_at' => now(), 'paused_at' => null,
                    'pending_credentials' => null, 'pending_checked_at' => null,
                ],
                'pause' => ['paused_at' => now()],
                'resume' => ['paused_at' => null, 'activated_at' => now()],
                default => throw ValidationException::withMessages(['action' => 'Operação inválida.']),
            };
            $locked->forceFill([...$change, 'revision' => $locked->revision + 1])->save();

            activity('security')
                ->causedBy($currentActor)
                ->performedOn($locked)
                ->event('wipay-'.$action)
                ->withProperties(['revision' => $locked->revision])
                ->log('WiPay production configuration updated');

            return $locked;
        }, 3);
    }

    private function assertRevision(WiPaySetting $setting, int $revision): void
    {
        if ($setting->revision !== $revision) {
            throw ValidationException::withMessages(['revision' => 'As definições mudaram. Actualize a página e reveja a conta antes de continuar.']);
        }
    }

    /** @param array{client_id:string,client_secret:string} $credentials */
    private function verify(#[SensitiveParameter] array $credentials): void
    {
        $server = WiPayConfiguration::server();
        if ($server->environment === PaymentEnvironment::Sandbox
            && (hash_equals($server->clientId, $credentials['client_id']) || hash_equals($server->clientSecret(), $credentials['client_secret']))) {
            throw ValidationException::withMessages(['action' => 'Estas credenciais pertencem ao ambiente de testes configurado. Use as de produção.']);
        }

        try {
            $this->client->checkFreshCredentials(WiPayConfiguration::production($credentials, true));
        } catch (PaymentGatewayException) {
            throw ValidationException::withMessages(['action' => 'A WiPay não confirmou os acessos de pagamento e assinatura. Verifique as credenciais e tente novamente. A conta em uso mantém-se.']);
        }
    }
}
