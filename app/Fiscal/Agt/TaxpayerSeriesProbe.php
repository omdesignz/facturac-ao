<?php

namespace App\Fiscal\Agt;

use App\AgtEnvironment;
use App\AgtOperation;
use App\Fiscal\Agt\Exceptions\SigningKeyUnavailable;
use App\Fiscal\Agt\Signing\OpenSslJwsSigner;
use App\Models\AgtConnection;
use App\Models\LegalEntity;
use Illuminate\Validation\ValidationException;

final readonly class TaxpayerSeriesProbe
{
    public function __construct(private OpenSslJwsSigner $signer, private RestAgtGateway $gateway, private DeviceProducer $producer) {}

    /** @return array<string, string>|null */
    private function profile(): ?array
    {
        if (config('agt.taxpayer_verification.enabled') !== true
            || rtrim((string) config('agt.environments.production.base_url'), '/') !== 'https://sifp.minfin.gov.ao/sigt/fe/v1'
            || AgtOperation::ListSeriesProbe->endpointPath() !== '/listarSeries') {
            return null;
        }

        $profile = [];
        foreach (['basic_auth_username', 'basic_auth_password', 'product_id', 'product_version',
            'software_validation_number', 'software_key_reference', 'software_key_fingerprint'] as $name) {
            $value = config('agt.taxpayer_verification.'.$name);
            if (! is_string($value) || blank($value)) {
                return null;
            }
            $profile[$name] = $value;
        }

        try {
            return hash_equals($profile['software_key_fingerprint'], $this->signer->fingerprint($profile['software_key_reference']))
                ? $profile : null;
        } catch (SigningKeyUnavailable) {
            return null;
        }
    }

    public function available(): bool
    {
        return DeviceProducer::enabled() || $this->profile() !== null;
    }

    public function signingInput(LegalEntity $company): string
    {
        return $this->signer->signingInput(['taxRegistrationNumber' => (string) $company->tax_identification_number]);
    }

    public function confirm(LegalEntity $company, string $signature): void
    {
        $profile = $this->profile();
        $establishment = $company->establishments()->where('workspace_id', $company->workspace_id)
            ->where('is_active', true)->orderByDesc('is_head_office')->oldest('id')->first();
        if (DeviceProducer::enabled() && $establishment !== null) {
            try {
                $this->producer->listing($company, $establishment->code, now('Africa/Luanda')->year, $this->signingInput($company).'.'.$this->signer->base64Url($signature));

                return;
            } catch (\Throwable) {
                throw ValidationException::withMessages(['check_agt' => 'Não foi possível confirmar esta chave com a AGT. Confira o NIF e a adesão.']);
            }
        }
        if ($profile === null || $establishment === null) {
            throw ValidationException::withMessages(['check_agt' => 'A consulta à AGT está indisponível. Actualize a página.']);
        }

        // This connection is only in memory. It never grants access to issue or to request a series.
        $connection = new AgtConnection([
            ...$profile,
            'workspace_id' => $company->workspace_id,
            'legal_entity_id' => $company->id,
            'environment' => AgtEnvironment::Production,
            'schema_version' => '2.0',
            'establishment_number' => $establishment->code,
        ]);
        $jws = $this->signingInput($company).'.'.$this->signer->base64Url($signature);
        $result = $this->gateway->listSeries($connection, $company, $jws);
        if (! $result->successful) {
            throw ValidationException::withMessages(['check_agt' => 'A AGT não confirmou a consulta. Confira o NIF e as chaves de produção e tente novamente.']);
        }
    }
}
