<?php

namespace App\Http\Controllers;

use App\Actions\CompanyProfileReminders;
use App\Actions\SaveCompanyProfile;
use App\Fiscal\Agt\ProductionSetup;
use App\Fiscal\Agt\TaxpayerKeyVerification;
use App\Fiscal\Agt\TaxpayerLookup;
use App\FiscalDocumentType;
use App\Http\Requests\UpdateCompanyContactRequest;
use App\Http\Requests\UpdateOnboardingRequest;
use App\Models\User;
use App\Models\Workspace;
use App\Province;
use App\TaxRegime;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class OnboardingController extends Controller
{
    public function show(Request $request, ProductionSetup $progress): Response
    {
        /** @var Workspace $workspace */
        $workspace = $request->attributes->get('currentWorkspace');
        Gate::authorize('view', $workspace);

        $legalEntity = $workspace->legalEntities()
            ->with(['establishments' => fn ($query) => $query->orderByDesc('is_head_office')->oldest('id')])
            ->oldest('id')
            ->first();
        $establishment = $legalEntity?->establishments->firstWhere('is_head_office', true)
            ?? $legalEntity?->establishments->first();

        $company = [
            'legal_name' => '',
            'trade_name' => '',
            'tax_identification_number' => '',
            'tax_regime' => '',
            'main_cae_code' => '',
            'status' => 'draft',
            'status_label' => 'Rascunho',
            'establishment_code' => 'SEDE',
            'establishment_name' => 'Sede',
            'address_line' => '',
            'municipality' => '',
            'province_code' => Province::Luanda->value,
            'province_label' => Province::Luanda->label(),
            'has_logo' => false,
            'logo_updated_at' => null,
        ];

        if ($legalEntity !== null) {
            $company = [
                ...$company,
                'legal_name' => $legalEntity->legal_name,
                'trade_name' => $legalEntity->trade_name ?? '',
                'tax_identification_number' => $legalEntity->tax_identification_number ?? '',
                'tax_regime' => $legalEntity->tax_regime->value,
                'main_cae_code' => $legalEntity->main_cae_code ?? '',
                'status' => $legalEntity->status->value,
                'status_label' => $legalEntity->status->label(),
            ];
        }

        if ($establishment !== null) {
            $company = [
                ...$company,
                'establishment_code' => $establishment->code,
                'establishment_name' => $establishment->name,
                'address_line' => $establishment->address_line,
                'municipality' => $establishment->municipality ?? '',
                'province_code' => $establishment->province_code,
                'province_label' => Province::tryFrom($establishment->province_code)?->label()
                    ?? $establishment->province_code,
                'has_logo' => $legalEntity->logo_path !== null,
                // Part of the URL so the browser fetches the new mark rather
                // than the one it cached a moment ago.
                'logo_updated_at' => $legalEntity->updated_at?->timestamp,
            ];
        }
        $agtConnection = ProductionSetup::connection($legalEntity);

        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $canUpdateLogo = $legalEntity !== null && Gate::allows('updateLogo', $legalEntity);
        $canUpdateContact = $legalEntity ? Gate::allows('updateContact', $legalEntity)
            : Gate::allows('update', $workspace) && ! $request->session()->has((string) config('impersonation.session.impersonator'));

        return Inertia::render('Onboarding', [
            'profileReminderPending' => ! $request->session()->has((string) config('impersonation.session.impersonator'))
                && $legalEntity?->onboarding_completed_at === null
                && CompanyProfileReminders::canCancel($user, $workspace),
            'taxpayerKeyState' => TaxpayerKeyVerification::onboardingState($legalEntity, $user),
            'setupProgress' => $progress->evaluate($legalEntity, $establishment, $user, $agtConnection),
            'company' => $company,
            'nifLookupStatus' => $legalEntity?->nif_lookup_status?->value,
            'invalidCompanyNif' => $legalEntity !== null && ! TaxpayerLookup::eligible($legalEntity->tax_identification_number),
            'companyContact' => $canUpdateContact ? [
                'company' => $legalEntity?->public_id,
                'phone' => $legalEntity->contact_phone ?? '',
            ] : null,
            'bankDetails' => [
                'bank_name' => $legalEntity->bank_name ?? '',
                'bank_account_holder' => $legalEntity->bank_account_holder ?? '',
                'bank_account_number' => $legalEntity->bank_account_number ?? '',
                'bank_iban' => $legalEntity->bank_iban ?? '',
            ],
            'canUpdateBankDetails' => $legalEntity !== null && Gate::allows('updateBankDetails', $legalEntity),
            'canUpdateLogo' => $canUpdateLogo,
            'documentSamples' => $canUpdateLogo ? FiscalDocumentType::seriesOptions() : [],
            'taxRegimes' => array_map(
                fn (TaxRegime $taxRegime): array => [
                    'value' => $taxRegime->value,
                    'label' => $taxRegime->label(),
                ],
                TaxRegime::cases(),
            ),
            'provinces' => Province::options(),
            'canUpdate' => $legalEntity === null
                ? Gate::allows('update', $workspace)
                : Gate::allows('update', $legalEntity),
            'agtConnection' => [
                'configured' => $agtConnection !== null,
                'verified' => ProductionSetup::verified($agtConnection),
                'status_label' => $agtConnection?->status->label() ?? 'Não configurada',
            ],
        ]);
    }

    public function cancelReminder(Request $request): RedirectResponse
    {
        /** @var Workspace $workspace */
        $workspace = $request->attributes->get('currentWorkspace');
        Gate::authorize('view', $workspace);
        abort_if($request->session()->has((string) config('impersonation.session.impersonator')), 403);
        CompanyProfileReminders::cancel($request->user(), $workspace);

        return redirect()->route('onboarding')->with('success', 'Lembrete cancelado.');
    }

    public function updateContact(UpdateCompanyContactRequest $request): RedirectResponse
    {
        $company = $request->company();
        $company->contact_phone = $request->validated('contact_phone');
        $company->save();

        return redirect()->route('onboarding')->with('success', 'Contacto da empresa actualizado.');
    }

    public function update(
        UpdateOnboardingRequest $request,
        SaveCompanyProfile $saveCompanyProfile,
        TaxpayerLookup $lookup,
    ): RedirectResponse {
        /** @var Workspace $workspace */
        $workspace = $request->attributes->get('currentWorkspace');
        $profile = $request->companyProfile();
        $nifStatus = $lookup->checkIssuer($workspace->id, $profile['tax_identification_number'], $profile['tax_regime']);
        $saveCompanyProfile->execute($workspace, $profile, $nifStatus);

        return redirect()
            ->route('onboarding')
            ->with('success', 'Dados da empresa guardados com segurança.');
    }
}
