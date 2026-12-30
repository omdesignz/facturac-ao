<?php

namespace App\Actions;

use App\Billing\Exceptions\PaymentGatewayException;
use App\Billing\WiPay\WiPayClient;
use App\Billing\WiPay\WiPayConfiguration;
use App\Models\WiPaySetting;
use App\PaymentEnvironment;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/** Ask only for fresh tokens. Never cache either token, change settings or create a checkout. */
final readonly class VerifyWiPayCredentials
{
    public function __construct(private WiPayClient $client) {}

    /** @param array{client_id:string,client_secret:string} $credentials */
    public function execute(#[SensitiveParameter] array $credentials): void
    {
        $server = WiPayConfiguration::server();
        if ($server->environment === PaymentEnvironment::Sandbox
            && (hash_equals($server->clientId, $credentials['client_id']) || hash_equals($server->clientSecret(), $credentials['client_secret']))) {
            throw ValidationException::withMessages(['action' => 'Estas credenciais pertencem ao ambiente de testes configurado. Use as de produção.']);
        }

        $this->check(WiPayConfiguration::production($credentials, true));
    }

    public function sandbox(WiPaySetting $setting, int $revision): void
    {
        $configuration = $setting->configuration();
        if ($setting->revision !== $revision || ! $configuration->isConfiguredSandbox()) {
            throw ValidationException::withMessages(['revision' => 'A ligação à sandbox não está disponível nesta configuração. Actualize a página.']);
        }

        $this->check($configuration);
    }

    private function check(#[SensitiveParameter] WiPayConfiguration $configuration): void
    {
        try {
            $this->client->checkFreshCredentials($configuration);
        } catch (PaymentGatewayException $exception) {
            $message = match (true) {
                $configuration->environment !== PaymentEnvironment::Sandbox => 'A WiPay não confirmou os acessos de pagamento e assinatura. Verifique as credenciais e tente novamente. A conta em uso mantém-se.',
                $exception->failureCode === 'wipay_token_unavailable' => 'Não foi possível contactar a sandbox da WiPay. Tente novamente dentro de momentos.',
                default => 'A WiPay não confirmou a ligação à sandbox. Verifique as credenciais de teste no servidor e tente novamente.',
            };

            throw ValidationException::withMessages(['action' => $message]);
        }
    }
}
