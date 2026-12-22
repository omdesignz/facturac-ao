<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Actions\MobileHomeContext;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MobileCompanySetupController
{
    public function __invoke(Request $request, MobileHomeContext $context): JsonResponse
    {
        /** @var Workspace $workspace */
        $workspace = $request->attributes->get('currentWorkspace');
        /** @var User $user */
        $user = $request->user();

        if ($request->hasHeader('X-Company') && $request->header('X-Company') !== $workspace->public_id) {
            return response()->json(['error' => [
                'code' => 'COMPANY_CHANGED',
                'message' => 'Esta conta passou para outra empresa. Nada foi guardado.',
            ]], 409)->header('Cache-Control', 'private, no-store');
        }

        return response()->json(['data' => $context->company($workspace, $user)])
            ->header('Cache-Control', 'private, no-store');
    }
}
