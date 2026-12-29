<?php

namespace App\Support;

use App\Models\LegalEntity;
use App\Models\Workspace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class FinanceAccess
{
    public static function company(Request $request): LegalEntity
    {
        $workspace = $request->attributes->get('currentWorkspace');
        abort_unless($workspace instanceof Workspace, 403);
        $company = $workspace->legalEntities()->oldest('id')->firstOrFail();
        Gate::authorize('viewPurchases', $company);
        if (! $request->isMethodSafe() || $request->has('company')) {
            abort_unless($request->input('company') === $company->public_id, 403);
        }

        return $company;
    }
}
