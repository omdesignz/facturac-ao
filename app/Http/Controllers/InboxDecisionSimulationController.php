<?php

namespace App\Http\Controllers;

use App\Fiscal\Agt\InboxDecisionSimulation;
use App\Http\Requests\InboxDecisionSimulationRequest;
use Illuminate\Http\JsonResponse;

class InboxDecisionSimulationController extends Controller
{
    public function review(InboxDecisionSimulationRequest $request, InboxDecisionSimulation $simulation): JsonResponse
    {
        return response()->json($simulation->review($request->company(), $request->user(), $request->validated()))
            ->header('Cache-Control', 'private, no-store');
    }

    public function finish(InboxDecisionSimulationRequest $request, InboxDecisionSimulation $simulation): JsonResponse
    {
        return response()->json($simulation->finish($request->company(), $request->user(), $request->validated('token')))
            ->header('Cache-Control', 'private, no-store');
    }
}
