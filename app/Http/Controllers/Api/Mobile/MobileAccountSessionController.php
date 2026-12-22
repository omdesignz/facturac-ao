<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Actions\MobileAccount;
use App\Actions\MobileAccountSessions;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final readonly class MobileAccountSessionController
{
    public function __construct(private MobileAccount $account, private MobileAccountSessions $sessions) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->account->locked($request->user(), $this->sessions->list(...))]);
    }

    public function destroy(Request $request, string $kind, string $id): JsonResponse
    {
        return response()->json(['data' => $this->account->locked($request->user(), function (User $user, int $current) use ($kind, $id): array {
            $this->sessions->end($user, $current, $kind, $id);

            return ['revoked' => true];
        })]);
    }

    public function others(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->account->locked($request->user(), function (User $user, int $current): array {
            $this->sessions->endAll($user, $current);

            return ['revoked' => true];
        })]);
    }
}
