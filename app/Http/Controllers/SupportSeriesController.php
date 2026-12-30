<?php

namespace App\Http\Controllers;

use App\Http\Requests\RepairSeriesRequest;
use App\Models\Workspace;
use App\Support\CompanySeriesReview;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class SupportSeriesController extends Controller
{
    public function show(Request $request, Workspace $workspace, string $company, CompanySeriesReview $review): Response
    {
        abort_if($request->session()->has((string) config('impersonation.session.impersonator')), 403);
        $entity = $workspace->legalEntities()->where('public_id', $company)->firstOrFail();
        $entity->setRelation('workspace', $workspace);
        Inertia::encryptHistory();

        return Inertia::render('Support/CompanySeries', [
            'company' => ['workspace' => $workspace->public_id, 'id' => $company, 'name' => $entity->legal_name],
            ...$review->overview($entity),
        ]);
    }

    public function repair(RepairSeriesRequest $request, Workspace $workspace, string $company, string $series, CompanySeriesReview $review): RedirectResponse
    {
        $review->repair($workspace, $company, $series, $request->validated('establishment'), $request->validated('revision'), $request->user());

        return to_route('support.companies.series', [$workspace, $company])
            ->with('success', 'Associação reposta e registada na auditoria. A numeração mantém-se.');
    }
}
