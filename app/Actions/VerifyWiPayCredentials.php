<?php

namespace App\Actions;

use App\Billing\Exceptions\PaymentGatewayException;
use App\Billing\WiPay\WiPayClient;
use App\Billing\WiPay\WiPayConfiguration;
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

        try {
            $this->client->checkFreshCredentials(WiPayConfiguration::production($credentials, true));
        } catch (PaymentGatewayException) {
            throw ValidationException::withMessages(['action' => 'A WiPay não confirmou os acessos de pagamento e assinatura. Verifique as credenciais e tente novamente. A conta em uso mantém-se.']);
        }
    }
}
