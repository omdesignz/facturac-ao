<?php

namespace App\Actions;

use App\Billing\EstablishmentBilling;
use App\LegalEntityStatus;
use App\Models\Customer;
use App\Models\Establishment;
use App\Models\LegalEntity;
use App\Models\User;
use App\Models\Workspace;
use App\Province;
use App\Support\MobileRevision;
use App\TaxRegime;

final readonly class MobileCompanySettings
{
    public const array BANK_FIELDS = ['bank_name', 'bank_account_holder', 'bank_account_number', 'bank_iban'];

    public function __construct(private MobileRevision $revision, private MobileHomeContext $home, private EstablishmentBilling $billing) {}

    /** @return array<string, string|null> */
    private function profile(?LegalEntity $entity, ?Establishment $office): array
    {
        return [
            'legal_name' => $entity->legal_name ?? '',
            'trade_name' => $entity?->trade_name,
            'tax_identification_number' => $entity->tax_identification_number ?? '',
            'tax_regime' => $entity->tax_regime->value ?? '',
            'main_cae_code' => $entity->main_cae_code ?? '',
            'establishment_code' => $office->code ?? 'SEDE',
            'establishment_name' => $office->name ?? 'Sede',
            'address_line' => $office->address_line ?? '',
            'municipality' => $office->municipality ?? '',
            'province_code' => $office->province_code ?? '',
        ];
    }

    /** @return array<string, mixed> */
    public function snapshot(Workspace $workspace, User $user, ?LegalEntity $entity): array
    {
        $office = $entity?->establishments()->where('is_head_office', true)->first();
        $profile = $this->profile($entity, $office);
        if ($entity ? $user->can('updateContact', $entity) : $user->can('update', $workspace)) {
            $profile['contact_phone'] = $entity?->contact_phone;
        }
        $locked = $entity !== null && (! in_array($entity->status, [LegalEntityStatus::Draft, LegalEntityStatus::Configured], true)
            || $entity->agtConnections()->exists());
        $canBank = $entity !== null && $user->can('updateBankDetails', $entity);
        $bank = $canBank ? $entity->only(self::BANK_FIELDS) : array_fill_keys(self::BANK_FIELDS, null);
        $scope = [$workspace->public_id, $entity?->public_id];
        $provinces = Province::options();
        $existing = Province::tryFrom($profile['province_code'] ?? '');
        if ($existing !== null && ! $existing->isCurrent()) {
            $provinces[] = ['value' => $existing->value, 'label' => $existing->label()];
        }

        return [
            'workspace_public_id' => $workspace->public_id,
            'workspace_name' => $workspace->name,
            'company_public_id' => $entity?->public_id,
            'site_billing' => $this->billing->overview($workspace->id),
            'profile' => $profile,
            'nif_lookup_status' => $entity?->nif_lookup_status?->value,
            'bank' => $bank,
            'profile_version' => $this->profileVersion($workspace, $entity, $office),
            'bank_version' => $canBank ? $this->bankVersion($entity) : null,
            'recovery_scope' => $this->revision->for('company-recovery', [$user->id, $scope]),
            'status_label' => $entity?->status->label() ?? 'Rascunho',
            'fiscal_identity_locked' => $locked,
            'has_logo' => filled($entity?->logo_path),
            'mfa_enabled' => $user->hasEnabledTwoFactorAuthentication(),
            'permissions' => [
                'profile' => $user->can('update', $entity ?? $workspace),
                'bank' => $canBank,
                'establishments' => $entity !== null && $user->can('create', Customer::class),
                'agt' => $entity !== null && $user->can('manageAgtConnection', $entity),
            ],
            'tax_regimes' => array_map(fn (TaxRegime $regime): array => [
                'value' => $regime->value, 'label' => $regime->label(),
            ], TaxRegime::cases()),
            'provinces' => $provinces,
            'setup' => $this->home->company($workspace, $user),
        ];
    }

    public function profileVersion(Workspace $workspace, ?LegalEntity $entity, ?Establishment $office): string
    {
        return $this->revision->for('company-profile', [
            $workspace->public_id, $entity?->public_id, $office?->public_id, $this->profile($entity, $office),
            ...($entity?->contact_phone !== null ? [$entity->contact_phone] : []),
        ]);
    }

    public function bankVersion(LegalEntity $entity): string
    {
        return $this->revision->for('company-bank', [$entity->public_id, $entity->only(self::BANK_FIELDS)]);
    }
}
