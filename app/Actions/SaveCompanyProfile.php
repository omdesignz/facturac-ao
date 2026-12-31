<?php

namespace App\Actions;

use App\Billing\EstablishmentBilling;
use App\CompanyNifStatus;
use App\Fiscal\Agt\TaxpayerLookup;
use App\LegalEntityStatus;
use App\Models\Establishment;
use App\Models\LegalEntity;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

class SaveCompanyProfile
{
    public function __construct(private readonly EstablishmentBilling $billing) {}

    /**
     * @param  array{
     *     legal_name: string,
     *     trade_name: string|null,
     *     contact_phone?: string|null,
     *     tax_identification_number: string,
     *     tax_regime: string,
     *     main_cae_code: string|null,
     *     establishment_code: string,
     *     establishment_name: string,
     *     address_line: string,
     *     municipality: string,
     *     province_code: string
     * }  $data
     */
    public function execute(Workspace $workspace, array $data, CompanyNifStatus $nifStatus = CompanyNifStatus::Pending): LegalEntity
    {
        return DB::transaction(function () use ($workspace, $data, $nifStatus): LegalEntity {
            Workspace::query()->lockForUpdate()->findOrFail($workspace->id);
            $legalEntity = LegalEntity::query()
                ->where('workspace_id', $workspace->id)
                ->oldest('id')
                ->lockForUpdate()
                ->first();

            if ($legalEntity !== null && ($legalEntity->agtConnections()->exists() || ! in_array($legalEntity->status, [
                LegalEntityStatus::Draft,
                LegalEntityStatus::Configured,
            ], true))) {
                throw new LogicException('The legal entity profile is locked after AGT access is associated.');
            }

            if (! TaxpayerLookup::eligible($data['tax_identification_number'])) {
                throw ValidationException::withMessages(['tax_identification_number' => 'Indique o NIF próprio da empresa ou o BI do titular.']);
            }

            $legalEntity ??= new LegalEntity([
                'workspace_id' => $workspace->id,
                'country_code' => 'AO',
                'currency_code' => 'AOA',
                'timezone' => 'Africa/Luanda',
            ]);

            $onboardingCompletedAt = $legalEntity->onboarding_completed_at ?? now();

            $legalEntity->nif_lookup_status = $nifStatus;
            if (array_key_exists('contact_phone', $data)) {
                $legalEntity->contact_phone = $data['contact_phone'];
            }

            $legalEntity->fill([
                'legal_name' => trim($data['legal_name']),
                'trade_name' => filled($data['trade_name']) ? trim($data['trade_name']) : null,
                'tax_identification_number' => Str::upper($data['tax_identification_number']),
                'tax_regime' => $data['tax_regime'],
                'main_cae_code' => filled($data['main_cae_code']) ? Str::upper($data['main_cae_code']) : null,
                'status' => LegalEntityStatus::Configured,
                'onboarding_completed_at' => $onboardingCompletedAt,
            ])->save();

            $establishment = Establishment::query()
                ->where('workspace_id', $workspace->id)
                ->where('legal_entity_id', $legalEntity->id)
                ->where('is_head_office', true)
                ->lockForUpdate()
                ->first();

            $establishment ??= new Establishment([
                'workspace_id' => $workspace->id,
                'legal_entity_id' => $legalEntity->id,
                'timezone' => 'Africa/Luanda',
                'is_head_office' => true,
                'is_active' => true,
            ]);

            if (! $establishment->exists) {
                $this->billing->guard($establishment);
            }
            $establishment->fill([
                'code' => Str::upper($data['establishment_code']),
                'name' => trim($data['establishment_name']),
                'address_line' => trim($data['address_line']),
                'municipality' => trim($data['municipality']),
                'province_code' => Str::upper($data['province_code']),
            ])->save();

            return $legalEntity->load('establishments');
        });
    }
}
