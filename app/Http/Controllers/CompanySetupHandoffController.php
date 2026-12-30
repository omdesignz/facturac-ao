<?php

namespace App\Http\Controllers;

use App\Actions\SwitchCurrentWorkspace;
use App\Fiscal\Agt\ProductionSetup;
use App\Http\Requests\SwitchWorkspaceRequest;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class CompanySetupHandoffController extends Controller
{
    public function show(Request $request, Workspace $workspace, ProductionSetup $progress): Response|RedirectResponse
    {
        Gate::authorize('view', $workspace);
        /** @var User $user */
        $user = $request->user();

        if ($user->current_workspace_id === $workspace->id) {
            if ($request->query('section') === 'profile') {
                return redirect()->to(route('onboarding').'#company-profile');
            }
            if ($request->query('section') === 'series') {
                return redirect()->route('agt.connection.show');
            }

            $setup = $progress->forWorkspace($workspace, $user);

            return redirect()->to($progress->destination($setup['next_step'], $setup['ready_type'], $setup['ready_establishment']));
        }

        return Inertia::render('CompanySetupHandoff', [
            'section' => in_array($request->query('section'), ['series', 'profile'], true) ? $request->query('section') : null,
            'company' => ['public_id' => $workspace->public_id, 'name' => $workspace->name],
        ]);
    }

    public function update(SwitchWorkspaceRequest $request, Workspace $workspace, SwitchCurrentWorkspace $switch): RedirectResponse
    {
        $switch->execute($request->user(), $workspace);

        return redirect()->route('company-setup.show', ['workspace' => $workspace, ...(in_array($request->input('section'), ['series', 'profile'], true) ? ['section' => $request->input('section')] : [])]);
    }
}
