<?php

namespace App\Http\Controllers;

use App\Fiscal\Agt\TaxpayerLookup;
use App\Models\Customer;
use App\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class TaxpayerLookupController extends Controller
{
    public function __invoke(Request $request, TaxpayerLookup $lookup): JsonResponse
    {
        $workspace = $request->attributes->get('currentWorkspace');
        abort_unless($workspace instanceof Workspace && $request->isJson() && $request->expectsJson()
            && $request->input('workspace') === $workspace->public_id, 403);

        $data = $request->validate([
            'purpose' => ['required', 'in:company,customer'],
            'nif' => ['required', 'string', 'regex:'.TaxpayerLookup::FORMAT, 'not_in:'.implode(',', TaxpayerLookup::PLACEHOLDERS)],
        ]);

        $company = $data['purpose'] === 'company';
        $entity = $workspace->legalEntities()->oldest('id')->first();
        if ($company) {
            Gate::authorize('update', $entity ?? $workspace);
        } else {
            Gate::authorize('create', Customer::class);
            abort_unless($entity !== null, 403);
        }

        $result = $lookup->find($data['nif'], $company ? $workspace->id : null);

        $payload = ['record' => $result === null ? null : [
            'name' => $result['name'],
            'active' => $result['status'] === 'A',
            'regime' => $company ? $result['regime'] : null,
        ]];

        return response()->json($request->routeIs('mobile.v1.agt.nif') ? ['data' => $payload] : $payload)->header('Cache-Control', 'private, no-store');
    }
}
