<?php

namespace App\Http\Controllers;

use App\Fiscal\Agt\DeviceProducer;
use App\Fiscal\Agt\EstablishmentRepresentatives;
use App\Fiscal\Agt\SeriesOffices;
use App\Fiscal\Agt\Signing\DevicePasskey;
use App\Fiscal\Agt\TaxpayerKeyVerification;
use App\Fiscal\Agt\TaxpayerSeriesProbe;
use App\Fiscal\Documents\FiscalSeriesYearWindow;
use App\FiscalDocumentType;
use App\Http\Requests\VerifyTaxpayerKeyRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Inertia\Inertia;
use Inertia\Response;

class TaxpayerKeyController extends Controller
{
    public function show(VerifyTaxpayerKeyRequest $request, TaxpayerSeriesProbe $probe): Response
    {
        $company = $request->company();
        Inertia::encryptHistory();
        $offices = SeriesOffices::options($company, blocked: EstablishmentRepresentatives::blocked($request->user(), $company));
        $selected = $request->query('estabelecimento');
        abort_if($selected !== null && ! in_array($selected, array_column($offices, 'id'), true), 404);

        return Inertia::render('Agt/TaxpayerKeys', [
            'company' => [
                'public_id' => $company->public_id,
                'legal_name' => $company->legal_name,
                'nif' => $company->tax_identification_number,
            ],
            'registration' => TaxpayerKeyVerification::status($company),
            'deviceStorage' => $probe->available() ? DevicePasskey::settings($request->user(), $company) : null,
            'seriesTypes' => FiscalDocumentType::seriesOptions(),
            'seriesOffices' => $offices,
            'initialOffice' => $selected,
            'seriesYears' => DeviceProducer::enabled() ? app(FiscalSeriesYearWindow::class)->allowedYears(now()) : [],
            'canCheckAgt' => $probe->available(),
        ]);
    }

    public function challenge(VerifyTaxpayerKeyRequest $request, TaxpayerKeyVerification $verification): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return response()->json($verification->challenge(
            $request->company(), $user, $request->session()->getId(),
            $request->validated('previous'), $request->validated('check_agt'),
        ))->header('Cache-Control', 'private, no-store');
    }

    public function store(VerifyTaxpayerKeyRequest $request, TaxpayerKeyVerification $verification): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $company = $verification->verify($request->company(), $user, $request->session()->getId(), $request->proofData());

        return response()->json(TaxpayerKeyVerification::status($company))->header('Cache-Control', 'private, no-store');
    }
}
