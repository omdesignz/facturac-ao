<?php

namespace App\Http\Controllers;

use App\Analytics\AnalyticsOverview;
use App\Analytics\AnalyticsPeriod;
use App\Models\LegalEntity;
use App\Models\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Business and operational analytics, every figure shown against the equivalent
 * previous period.
 */
class AnalyticsController extends Controller
{
    public function __invoke(Request $request, AnalyticsOverview $overview): Response|RedirectResponse
    {
        /** @var Workspace $workspace */
        $workspace = $request->attributes->get('currentWorkspace');
        $legalEntity = $workspace->legalEntities()->oldest('id')->first();

        if (! $legalEntity instanceof LegalEntity) {
            return redirect()
                ->route('onboarding')
                ->with('error', 'Conclua primeiro a identidade fiscal da empresa.');
        }

        $period = AnalyticsPeriod::fromKey((string) $request->string('period', 'this_month'));

        return Inertia::render('Analytics/Index', $overview->for($legalEntity, $period));
    }
}
