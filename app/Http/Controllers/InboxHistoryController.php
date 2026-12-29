<?php

namespace App\Http\Controllers;

use App\Fiscal\Agt\InboxHistory;
use App\Http\Requests\InboxHistoryRequest;
use Illuminate\Http\JsonResponse;

class InboxHistoryController extends Controller
{
    public function search(InboxHistoryRequest $request, InboxHistory $history): JsonResponse
    {
        return response()->json($history->search($request->company(), $request->validated()))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(InboxHistoryRequest $request, InboxHistory $history): JsonResponse
    {
        return response()->json($history->save($request->company(), $request->user(), $request->validated('token')))
            ->header('Cache-Control', 'private, no-store');
    }
}
