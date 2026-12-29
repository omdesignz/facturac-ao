<?php

namespace App\Billing\WiPay;

use App\Billing\Exceptions\PaymentGatewayException;
use App\PaymentEnvironment;
use SensitiveParameter;

final readonly class WiPayConfiguration
{
    public function __construct(
        public ?PaymentEnvironment $environment,
        public string $clientId,
        #[SensitiveParameter] private string $clientSecret,
        public bool $productionEnabled = false,
        public int $connectTimeoutSeconds = 3,
        public int $timeoutSeconds = 15,
    ) {}

    public function isAvailable(): bool
    {
        if (app()->environment('staging') && ($this->environment !== PaymentEnvironment::Sandbox || $this->productionEnabled)) {
            return false;
        }

        return $this->environment !== null && str_starts_with($this->clientId, 'wp_')
            && str_starts_with($this->clientSecret, 'WPS_')
            && ($this->environment !== PaymentEnvironment::Production || $this->productionEnabled);
    }

    /** @return list<array{phone: string, label: string}> */
    public function sandboxScenarios(): array
    {
        if (! app()->environment('staging') || ! $this->isAvailable()) {
            return [];
        }

        return [
            ['phone' => '900000000', 'label' => 'Pagamento aceite'],
            ['phone' => '900003000', 'label' => 'Pagamento recusado'],
            ['phone' => '900002004', 'label' => 'Tempo esgotado'],
        ];
    }

    public function allowsCustomer(string $phone): bool
    {
        return ! app()->environment('staging') || in_array($phone, array_column($this->sandboxScenarios(), 'phone'), true);
    }

    public function billingReturnUrl(string $reference): string
    {
        return route('billing.show', $this->sandboxScenarios() === [] ? [] : ['pagamento' => $reference]);
    }

    public function assertAvailable(): void
    {
        if (! $this->isAvailable()) {
            throw new PaymentGatewayException('wipay_not_configured');
        }
    }

    public function clientSecret(): string
    {
        return $this->clientSecret;
    }

    public function fingerprint(): string
    {
        return hash('sha256', ($this->environment->value ?? 'invalid').'|'.$this->clientId.'|'.$this->clientSecret);
    }
}
