<?php

namespace App\Actions;

use App\AgtConnectionStatus;
use App\AgtEnvironment;
use App\Fiscal\Agt\AgtConnectionReadiness;
use App\Fiscal\Agt\PreparedTaxpayerAssociation;
use App\Fiscal\Documents\FiscalSeriesYearWindow;
use App\FiscalDocumentType;
use App\Models\AgtConnection;
use App\Models\AgtConnectionCheck;
use App\Models\Establishment;
use App\Models\LegalEntity;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Support\MobileRevision;
use Illuminate\Validation\ValidationException;

final readonly class MobileAgtSettings
{
    public function __construct(
        private MobileRevision $revision,
        private AgtConnectionReadiness $readiness,
        private FiscalSeriesYearWindow $yearWindow,
        private PreparedTaxpayerAssociation $association,
    ) {}

    public function connection(LegalEntity $entity): ?AgtConnection
    {
        return $entity->agtConnections()->where('workspace_id', $entity->workspace_id)
            ->where('environment', AgtEnvironment::Homologation)->first();
    }

    public function office(LegalEntity $entity): ?Establishment
    {
        return $entity->establishments()->where('workspace_id', $entity->workspace_id)
            ->where('is_active', true)->orderByDesc('is_head_office')->oldest('id')->first();
    }

    private function version(LegalEntity $entity, ?AgtConnection $connection, ?Establishment $office): string
    {
        return $this->revision->for('agt-homologation', [
            $entity->public_id, $entity->tax_identification_number, $entity->legal_name, $office?->public_id,
            $connection?->public_id, $connection?->status->value, $connection?->updated_at,
            $connection?->taxpayer_key_fingerprint, $connection?->software_key_fingerprint,
        ]);
    }

    /** @return array<string,mixed> */
    public function snapshot(LegalEntity $entity, User $user): array
    {
        $connection = $this->connection($entity);
        $office = $this->office($entity);
        $mfa = $user->hasEnabledTwoFactorAuthentication();
        $manager = $user->can('manageAgtConnection', $entity);
        $readiness = $this->readiness->evaluate($connection, $entity, $office, $user);
        $test = $mfa && $user->can('testAgtConnection', $entity) && $connection !== null && $office !== null && $readiness['complete'];
        $series = $test && $connection->status === AgtConnectionStatus::Verified;
        $checks = $connection?->checks()->where('workspace_id', $entity->workspace_id)->where('legal_entity_id', $entity->id)
            ->where('environment', AgtEnvironment::Homologation)->latest('started_at')->limit(20)->get();

        return [
            'workspace_public_id' => $entity->workspace->public_id,
            'company_public_id' => $entity->public_id,
            'company_name' => $entity->legal_name,
            'tax_identification_number' => $entity->tax_identification_number ?? '',
            'version' => $this->version($entity, $connection, $office),
            'recovery_scope' => $this->revision->for('agt-recovery', [$entity->workspace_id, $entity->id, $user->id]),
            'environment' => AgtEnvironment::Homologation->value,
            'production_ready' => false,
            'mfa_enabled' => $mfa,
            'can_manage' => $manager,
            'support_email' => PlatformSetting::get('support_email') ?: null,
            'permissions' => [
                'associate' => $mfa && $manager && $connection === null && $this->association->available($entity),
                'verify' => $test,
                'series' => $series,
                'sync' => $series,
            ],
            'connection' => [
                'public_id' => $connection?->public_id,
                'status' => $connection->status->value ?? 'draft',
                'status_label' => $connection?->status->label() ?? 'Configuração incompleta',
                'verified_at' => $connection?->verified_at?->toIso8601String(),
            ],
            'readiness' => $readiness,
            'checks' => $checks?->map(fn (AgtConnectionCheck $check): array => [
                'operation_label' => $check->operation->label(),
                'status_label' => $check->status->label(),
                'message' => $check->safe_message,
                'started_at' => $check->started_at->toIso8601String(),
            ])->all() ?? [],
            'series_request' => [
                'years' => $this->yearWindow->allowedYears(now('UTC')),
                'document_types' => array_map(fn (FiscalDocumentType $type): array => [
                    'value' => $type->value, 'label' => $type->label(),
                ], FiscalDocumentType::issuable()),
            ],
        ];
    }

    public function assertCurrent(LegalEntity $entity, string $expected, ?AgtConnection $connection, ?Establishment $office): void
    {
        if (! hash_equals($this->version($entity, $connection, $office), $expected)) {
            throw ValidationException::withMessages(['expected_version' => 'Os dados da ligação mudaram. Actualize antes de continuar.']);
        }
    }

    /**
     * @phpstan-assert AgtConnection $connection
     * @phpstan-assert Establishment $office
     */
    public function requireReady(LegalEntity $entity, User $user, ?AgtConnection $connection, ?Establishment $office, bool $verified = true): void
    {
        if ($connection === null || $office === null || ($verified && $connection->status !== AgtConnectionStatus::Verified)
            || ! $this->readiness->evaluate($connection, $entity, $office, $user)['complete']) {
            throw ValidationException::withMessages(['connection' => 'Confirme os dados da empresa e a ligação de testes antes de continuar.']);
        }
    }
}
