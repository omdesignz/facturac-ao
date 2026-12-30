<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Actions\SupplierDirectory;
use App\Http\Requests\MobileListRequest;
use App\Http\Requests\StoreSupplierRequest;
use App\Models\LegalEntity;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

final class MobileSupplierController
{
    public function index(MobileListRequest $request, SupplierDirectory $directory): JsonResponse
    {
        /** @var LegalEntity $company */
        $company = $request->attributes->get('currentLegalEntity');
        Gate::authorize('viewPurchases', $company);
        $page = $directory->page($company, $request->search());

        return response()->json([
            'data' => $page->items(),
            'meta' => [
                'workspace_public_id' => $request->header('X-Company'),
                'company_public_id' => $company->public_id,
                'page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(StoreSupplierRequest $request, SupplierDirectory $directory): JsonResponse
    {
        /** @var LegalEntity $company */
        $company = $request->attributes->get('currentLegalEntity');
        $supplier = $directory->register($company, $request->user(), $request->validated('company'),
            $request->validated('name'), $request->validated('nif'));

        return response()->json(['data' => [
            ...SupplierDirectory::identity($supplier),
            'workspace_public_id' => $request->header('X-Company'),
            'company_public_id' => $company->public_id,
        ]], 201)->header('Cache-Control', 'private, no-store');
    }
}
