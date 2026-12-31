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
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class CompanySetupHandoffController extends Controller
{
    public function show(Request $request, Workspace $workspace, ProductionSetup $progress): Response|RedirectResponse
    {
        Gate::authorize('view', $workspace);
        /** @var User $user */
        $user = $request->user();
        $destination = $this->destination($workspace, $request->query('section'), $request->query('estabelecimento'));

        if ($user->current_workspace_id === $workspace->id) {
            if ($request->query('section') === 'profile') {
                return redirect()->to(route('onboarding').'#company-profile');
            }
            if ($request->query('section') === 'series') {
                return redirect()->route('agt.connection.show');
            }
            if (isset($destination['estabelecimento'])) {
                return to_route('representatives.index', ['estabelecimento' => $destination['estabelecimento']]);
            }

            $setup = $progress->forWorkspace($workspace, $user);

            return redirect()->to($progress->destination($setup['next_step'], $setup['ready_type'], $setup['ready_establishment']));
        }

        return Inertia::render('CompanySetupHandoff', [
            'section' => $destination['section'] ?? null,
            'establishment' => $destination['estabelecimento'] ?? null,
            'company' => ['public_id' => $workspace->public_id, 'name' => $workspace->name],
        ]);
    }

    public function update(SwitchWorkspaceRequest $request, Workspace $workspace, SwitchCurrentWorkspace $switch): RedirectResponse
    {
        $destination = $this->destination($workspace, $request->input('section'), $request->input('estabelecimento'));
        $switch->execute($request->user(), $workspace);

        return to_route('company-setup.show', ['workspace' => $workspace, ...$destination]);
    }

    /** @return array{section?:string,estabelecimento?:string} */
    private function destination(Workspace $workspace, mixed $section, mixed $site): array
    {
        if ($section !== 'representatives') {
            return in_array($section, ['series', 'profile'], true) ? ['section' => $section] : [];
        }

        Gate::authorize('update', $workspace);
        abort_unless(is_string($site) && Str::isUlid($site)
            && $workspace->establishments()->where('public_id', $site)
                ->where('legal_entity_id', $workspace->legalEntities()->oldest('id')->value('id'))->exists(), 404);

        return ['section' => $section, 'estabelecimento' => $site];
    }
}
