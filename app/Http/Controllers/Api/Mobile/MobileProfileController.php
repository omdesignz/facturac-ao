<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Models\User;
use App\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MobileProfileController
{
    public function __invoke(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $workspace = $user->currentWorkspace;
        $company = $workspace?->legalEntities()->oldest('id')->first();
        $mfa = $user->hasEnabledTwoFactorAuthentication();
        // Assistant interactions are bound to a verified browser work session.
        $assistant = config('assistant.enabled') === true && $mfa && $workspace !== null && $user->can('view', $workspace)
            ? $company?->public_id : null;

        return response()->json(['data' => [
            'name' => $user->name,
            'email' => $user->email,
            'two_factor_enabled' => $mfa,
            'assistant_web_entity' => $assistant,
            'supplier_company_id' => $company && $user->can('viewPurchases', $company) ? $company->public_id : null,
            'has_passkey' => $user->passkeys()->exists(),
            'current_workspace_public_id' => $workspace?->public_id,
            'workspaces' => $user->workspaces()->wherePivot('is_active', true)->orderBy('name')->get()
                ->map(fn (Workspace $workspace): array => [
                    'public_id' => $workspace->public_id,
                    'name' => $workspace->name,
                ])
                ->all(),
        ]]);
    }
}
