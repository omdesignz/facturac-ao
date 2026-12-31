<?php

namespace App\Http\Controllers;

use App\Fiscal\Agt\EstablishmentRepresentatives;
use App\Fiscal\Agt\ProductionSeries;
use App\Fiscal\Agt\ProductionSetup;
use App\Fiscal\Agt\Signing\DeviceCheckout;
use App\Fiscal\Pos\PosSaleResult;
use App\Http\Controllers\Concerns\ResolvesPosCompany;
use App\Http\Requests\MobileInvoiceApprovalRequest;
use App\Http\Requests\StorePosSaleRequest;
use App\Models\FiscalDocument;
use App\Models\FiscalSeries;
use App\Models\PosSession;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

final class DeviceCheckoutController extends Controller
{
    use ResolvesPosCompany;

    public function series(Request $request): JsonResponse
    {
        $company = $this->legalEntityOrFail($request);
        Gate::authorize('viewAny', FiscalDocument::class);
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->current_workspace_id === $company->workspace_id, 403);
        $today = now('Africa/Luanda');
        $connection = ProductionSetup::connection($company);
        $blocked = EstablishmentRepresentatives::blocked($actor, $company);
        $manager = ProductionSetup::verified($connection) && ProductionSeries::canApprove($actor, $company)
            && $actor->can('create', FiscalDocument::class);
        $series = ProductionSeries::forCompany($company, $connection)
            ->map(fn (FiscalSeries $row): array => [
                ...ProductionSeries::summary($row, $today), 'approval_allowed' => $manager && ! isset($blocked[$row->establishment->public_id]),
            ])->values();

        return response()->json(['data' => [
            'company' => $company->public_id, 'year' => $today->year,
            'approval_allowed' => $series->contains(fn (array $row): bool => $row['approval_allowed']),
            'series' => $series->all(),
        ]])->header('Cache-Control', 'private, no-store');
    }

    public function invoice(MobileInvoiceApprovalRequest $request, DeviceCheckout $checkout): JsonResponse
    {
        $company = $this->legalEntityOrFail($request);
        $site = $company->establishments()->where('workspace_id', $company->workspace_id)
            ->where('public_id', $request->validated('establishment_public_id'))->firstOrFail();
        $order = ['client_key' => $request->validated('client_key'), 'customer_public_id' => $request->validated('customer_public_id'),
            'expected_total_minor' => (int) $request->validated('expected_total_minor'), 'lines' => $request->invoiceLines(),
            'notes' => $request->notes(), 'issue' => true, 'expected_environment' => 'production'];

        return response()->json(['data' => $checkout->start($company, $request->user(), $site, $request->validated('series_public_id'), $order, true)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function sale(StorePosSaleRequest $request, PosSession $posSession, DeviceCheckout $checkout): JsonResponse
    {
        $company = $this->legalEntityOrFail($request);
        abort_unless($posSession->workspace_id === $company->workspace_id && $posSession->legal_entity_id === $company->id, 404);
        Gate::authorize('sell', $posSession);
        $result = $checkout->start($company, $request->user(), $posSession->establishment, $request->validated('series_public_id'),
            $request->sale(), $request->routeIs('mobile.v1.*'), $posSession);

        return response()->json(['data' => $result])->header('Cache-Control', 'private, no-store');
    }

    public function recover(Request $request, PosSession $posSession, string $clientKey, PosSaleResult $results): JsonResponse
    {
        $company = $this->legalEntityOrFail($request);
        abort_unless($posSession->workspace_id === $company->workspace_id && $posSession->legal_entity_id === $company->id, 404);
        Gate::authorize('sell', $posSession);
        $sale = $posSession->sales()->with('fiscalDocument')->where('workspace_id', $company->workspace_id)
            ->where('legal_entity_id', $company->id)->where('created_by_user_id', $request->user()->id)
            ->where('client_key', $clientKey)->first();
        $data = null;
        if ($sale) {
            Gate::authorize('view', $sale->fiscalDocument);
            $sale->replayed = true;
            $data = $request->routeIs('mobile.v1.*')
                ? $results->mobile($company, $posSession, $sale) : $results->web($posSession, $sale);
        }

        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, string $id, DeviceCheckout $checkout): Response
    {
        $company = $this->legalEntityOrFail($request);
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $page = $checkout->page($company, $actor, $id);
        Inertia::encryptHistory();

        return Inertia::render('Invoices/Checkout', ['order' => $page]);
    }

    public function cancel(Request $request, string $id, DeviceCheckout $checkout): JsonResponse
    {
        $company = $this->legalEntityOrFail($request);
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->current_workspace_id === $company->workspace_id, 403);
        $checkout->cancel($company, $actor, $id, $request->route('clientKey'));

        return response()->json(['data' => ['checkout' => $id, 'closed' => true]])->header('Cache-Control', 'private, no-store');
    }
}
