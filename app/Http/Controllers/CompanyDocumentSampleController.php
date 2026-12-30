<?php

namespace App\Http\Controllers;

use App\Fiscal\Documents\FiscalDocumentSample;
use App\FiscalDocumentType;
use App\Models\Workspace;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class CompanyDocumentSampleController extends Controller
{
    public function __invoke(Request $request, string $workspacePublicId, FiscalDocumentType $type, FiscalDocumentSample $sample): Response
    {
        $workspace = $request->attributes->get('currentWorkspace');
        abort_unless($workspace instanceof Workspace && $workspace->public_id === $workspacePublicId, 404);
        $company = $workspace->legalEntities()->oldest('id')->firstOrFail();
        Gate::authorize('updateLogo', $company);

        return response($sample->render($company, $type), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="amostra-'.$type->value.'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }
}
