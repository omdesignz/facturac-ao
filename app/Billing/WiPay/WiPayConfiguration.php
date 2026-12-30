<?php

namespace App\Billing\WiPay;

use App\Billing\Exceptions\PaymentGatewayException;
use App\PaymentEnvironment;
use SensitiveParameter;

final readonly class WiPayConfiguration
{
    public function __construct(
        public ?PaymentEnvironment $environment,
        #[SensitiveParameter] public string $clientId,
        #[SensitiveParameter] private string $clientSecret,
        public bool $productionEnabled = false,
        public int $connectTimeoutSeconds = 3,
        public int $timeoutSeconds = 15,
    ) {}

    public static function server(): self
    {
        return new self(
            environment: PaymentEnvironment::tryFrom((string) config('billing.wipay.environment')),
            clientId: (string) config('billing.wipay.client_id'),
            clientSecret: (string) config('billing.wipay.client_secret'),
            productionEnabled: (bool) config('billing.wipay.production_enabled'),
            connectTimeoutSeconds: (int) config('billing.wipay.connect_timeout_seconds'),
            timeoutSeconds: (int) config('billing.wipay.timeout_seconds'),
        );
    }

    /** @param array{client_id:string,client_secret:string} $credentials */
    public static function production(#[SensitiveParameter] array $credentials, bool $enabled): self
    {
        return new self(
            environment: PaymentEnvironment::Production,
            clientId: $credentials['client_id'],
            clientSecret: $credentials['client_secret'],
            productionEnabled: $enabled && app()->isProduction(),
            connectTimeoutSeconds: (int) config('billing.wipay.connect_timeout_seconds'),
            timeoutSeconds: (int) config('billing.wipay.timeout_seconds'),
        );
    }

    public function isAvailable(): bool
    {
        return $this->environment !== null && str_starts_with($this->clientId, 'wp_')
            && str_starts_with($this->clientSecret, 'WPS_')
            && ($this->environment !== PaymentEnvironment::Production || $this->productionEnabled);
    }

    public function isConfiguredSandbox(): bool
    {
        return $this->environment === PaymentEnvironment::Sandbox && $this->isAvailable();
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
