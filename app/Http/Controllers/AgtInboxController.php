<?php

namespace App\Http\Controllers;

use App\ExpenseCategory;
use App\Fiscal\Agt\DeviceProducer;
use App\Fiscal\Agt\ProductionSetup;
use App\Fiscal\Agt\Signing\DeviceChallenge;
use App\Models\Workspace;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AgtInboxController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $workspace = $request->attributes->get('currentWorkspace');
        abort_unless($workspace instanceof Workspace, 403);
        $company = $workspace->legalEntities()->oldest('id')->firstOrFail();
        DeviceChallenge::authorizeAccount($request->user(), $company);
        Inertia::encryptHistory();
        $today = now('Africa/Luanda');

        return Inertia::render('Agt/Inbox', [
            'categories' => ExpenseCategory::options(), 'receivedOnly' => $request->boolean('recebidas'),
            'company' => $company->public_id, 'companyName' => $company->legal_name, 'nif' => $company->tax_identification_number,
            'today' => $today->toDateString(), 'start' => $today->startOfMonth()->toDateString(),
            'connected' => ProductionSetup::verified(ProductionSetup::connection($company)) && DeviceProducer::enabled(),
        ]);
    }
}
