<?php

namespace App\Http\Controllers;

use App\Actions\ManageWorkspaceAdministrators;
use App\Http\Requests\InviteAdministratorRequest;
use App\Models\User;
use App\Models\WorkspaceInvitation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class WorkspaceInvitationController extends Controller
{
    public function __construct(private readonly ManageWorkspaceAdministrators $administrators) {}

    public function store(InviteAdministratorRequest $request): RedirectResponse
    {
        $this->administrators->invite($request->attributes->get('currentWorkspace'), $request->user(), $request->validated('email'));

        return back()->with('success', 'Convite enviado. O acesso começa depois da aceitação.');
    }

    public function destroy(Request $request, WorkspaceInvitation $invitation): RedirectResponse
    {
        $this->administrators->cancel($request->attributes->get('currentWorkspace'), $request->user(), $invitation);

        return back()->with('success', 'Convite cancelado.');
    }

    public function revoke(Request $request, string $member): RedirectResponse
    {
        $this->administrators->revoke($request->attributes->get('currentWorkspace'), $request->user(), $member, $request);

        return back()->with('success', 'Acesso à empresa revogado. Confira os representantes de cada estabelecimento.');
    }

    public function show(Request $request, WorkspaceInvitation $invitation): Response
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && ! $request->session()->has((string) config('impersonation.session.impersonator')), 403);
        Inertia::encryptHistory();

        return Inertia::render('Auth/Invitation', [
            'invitation' => $invitation->forRecipient($actor->email) ? [
                'id' => $invitation->public_id, 'company' => $invitation->workspace->name,
                'expires' => $invitation->expires_at->setTimezone('Africa/Luanda')->format('d/m/Y H:i'),
            ] : null,
            'twoFactor' => ['enabled' => $actor->two_factor_secret !== null, 'confirmed' => $actor->hasEnabledTwoFactorAuthentication()],
        ]);
    }

    public function accept(Request $request, WorkspaceInvitation $invitation): RedirectResponse
    {
        $this->administrators->accept($invitation, $request->user());

        return to_route('establishments.index')->with('success', 'Convite aceite. Já faz parte da equipa.');
    }
}
