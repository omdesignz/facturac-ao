<?php

namespace App\Http\Controllers;

use App\Actions\UpdateEstablishmentRepresentatives;
use App\Http\Requests\UpdateRepresentativesRequest;
use App\Models\Establishment;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Models\WorkspaceMembership;
use App\WorkspaceRole;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

final class EstablishmentRepresentativeController extends Controller
{
    public function index(Request $request): Response
    {
        $workspace = $request->attributes->get('currentWorkspace');
        abort_unless($workspace instanceof Workspace, 404);
        Gate::authorize('manageRepresentatives', $workspace);
        $owner = Gate::allows('manageAdministrators', $workspace);
        $company = $workspace->legalEntities()->oldest('id')->firstOrFail();
        $sites = $company->establishments()->where('workspace_id', $workspace->id)
            ->with('representatives:id')->orderByDesc('is_head_office')->orderBy('name')->get();
        $selected = $request->query('estabelecimento');
        abort_if($selected !== null && (! is_string($selected) || ! $sites->contains(fn (Establishment $site): bool => $site->public_id === $selected)), 404);

        $eligible = $workspace->memberships()->eligibleRepresentative()->pluck('id')->flip();
        $members = $workspace->memberships()->where('is_active', true)
            ->whereIn('role', [WorkspaceRole::Owner, WorkspaceRole::Administrator])
            ->with('user:id,name,email')
            ->orderBy('id')->get()->keyBy('id');
        $team = $members->map(fn (WorkspaceMembership $member): array => [
            'id' => $member->teamReference(), 'name' => $member->user->name,
            'email' => $member->user->email, 'role' => $member->role->label(),
            'is_me' => $member->user_id === $request->user()?->id,
            'eligible' => $eligible->has($member->id),
            'removable' => $owner && $member->role === WorkspaceRole::Administrator,
        ]);

        Inertia::encryptHistory();

        return Inertia::render('Establishments/Representatives', [
            'company' => $company->public_id,
            'workspace' => ['id' => $workspace->public_id, 'name' => $company->legal_name ?: $workspace->name],
            'sites' => $sites->map(fn (Establishment $site): array => [
                'id' => $site->public_id, 'name' => $site->name, 'code' => $site->code,
                'active' => $site->is_active, 'head' => $site->is_head_office,
                'version' => $site->representatives_version, 'restricted' => $site->representatives_restricted,
                'members' => $team->only($site->representatives->modelKeys())->pluck('id')->all(),
            ])->values()->all(),
            'selectedSite' => $selected,
            'members' => $team->values()->all(),
            'canInvite' => $owner,
            'invitations' => $owner ? WorkspaceInvitation::query()->where('workspace_id', $workspace->id)
                ->pending()->latest('id')->get()->map(fn (WorkspaceInvitation $invite): array => [
                    'id' => $invite->public_id, 'email' => $invite->email,
                    'expires' => $invite->expires_at->setTimezone('Africa/Luanda')->format('d/m/Y H:i'),
                ])->all() : [],
        ]);
    }

    public function update(UpdateRepresentativesRequest $request, Establishment $establishment, UpdateEstablishmentRepresentatives $update): RedirectResponse
    {
        $update->execute($request->attributes->get('currentWorkspace'), $request->user(), $establishment,
            $request->validated('mode') === 'selected', $request->validated('members'), (int) $request->validated('version'));

        return back()->with('success', 'Representantes de '.$establishment->name.' actualizados.');
    }
}
