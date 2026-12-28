<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Actions\MobileCompanySettings;
use App\Actions\SaveCompanyProfile;
use App\Fiscal\Agt\TaxpayerLookup;
use App\Http\Requests\UpdateMobileCompanyBankRequest;
use App\Http\Requests\UpdateMobileCompanyProfileRequest;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class MobileCompanySettingsController
{
    public function __construct(private MobileCompanySettings $settings) {}

    public function show(Request $request): JsonResponse
    {
        /** @var Workspace $workspace */
        $workspace = $request->attributes->get('currentWorkspace');
        /** @var User $user */
        $user = $request->user();
        Gate::authorize('view', $workspace);

        return response()->json(['data' => $this->settings->snapshot(
            $workspace, $user, $workspace->legalEntities()->oldest('id')->first(),
        )]);
    }

    public function profile(UpdateMobileCompanyProfileRequest $request, SaveCompanyProfile $save, TaxpayerLookup $lookup): JsonResponse
    {
        $profile = $request->companyProfile();
        $lookup->checkIssuer($request->attributes->get('currentWorkspace')->id, $profile['tax_identification_number'], $profile['tax_regime']);

        return DB::transaction(function () use ($request, $save): JsonResponse {
            /** @var Workspace $current */
            $current = $request->attributes->get('currentWorkspace');
            $workspace = Workspace::query()->lockForUpdate()->findOrFail($current->id);
            $entity = $workspace->legalEntities()->oldest('id')->lockForUpdate()->first();
            Gate::authorize('update', $entity ?? $workspace);
            $office = $entity?->establishments()->where('is_head_office', true)->lockForUpdate()->first();
            if (! hash_equals($this->settings->profileVersion($workspace, $entity, $office), $request->validated('expected_version'))) {
                return $this->changed();
            }
            $data = $request->companyProfile();
            if ($entity?->establishments()->where('code', $data['establishment_code'])->where('is_head_office', false)->exists()) {
                throw ValidationException::withMessages(['establishment_code' => ['Este código já pertence a outro estabelecimento.']]);
            }
            $save->execute($workspace, $data);

            return $this->show($request);
        });
    }

    public function bank(UpdateMobileCompanyBankRequest $request): JsonResponse
    {
        return DB::transaction(function () use ($request): JsonResponse {
            /** @var Workspace $workspace */
            $workspace = $request->attributes->get('currentWorkspace');
            $entity = $workspace->legalEntities()->oldest('id')->lockForUpdate()->firstOrFail();
            Gate::authorize('updateBankDetails', $entity);
            if (! hash_equals($this->settings->bankVersion($entity), $request->validated('expected_version'))) {
                return $this->changed();
            }
            $entity->update($request->safe()->only(MobileCompanySettings::BANK_FIELDS));

            return $this->show($request);
        });
    }

    private function changed(): JsonResponse
    {
        return response()->json(['error' => [
            'code' => 'COMPANY_SETTINGS_CHANGED',
            'message' => 'Os dados mudaram noutro dispositivo. Actualize para ver a versão guardada antes de continuar.',
        ]], 409);
    }
}
