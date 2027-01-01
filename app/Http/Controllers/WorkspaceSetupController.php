<?php

namespace App\Http\Controllers;

use App\Actions\CompanyProfileReminders;
use App\Actions\CreateWorkspaceForUser;
use App\Http\Requests\StoreWorkspaceRequest;
use App\Models\WorkspaceInvitation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class WorkspaceSetupController extends Controller
{
    public function create(Request $request): Response|RedirectResponse
    {
        if ($request->user()->workspaceMemberships()->where('is_active', true)->exists()) {
            return redirect()->route('dashboard');
        }

        $invitations = [];
        if ($request->user()->hasVerifiedEmail() && ! $request->session()->has((string) config('impersonation.session.impersonator'))) {
            $invitations = WorkspaceInvitation::query()->availableTo($request->user())->with('workspace:id,name')
                ->latest('id')->get()->map(fn (WorkspaceInvitation $invitation): array => [
                    'id' => $invitation->public_id, 'company' => $invitation->workspace->name,
                ])->all();
        }

        if ($invitations !== []) {
            Inertia::encryptHistory();
        }

        return Inertia::render('WorkspaceSetup', [
            'invitations' => $invitations,
            'canRequestReminder' => $invitations === [] && $this->canRequestReminder($request),
        ]);
    }

    public function store(
        StoreWorkspaceRequest $request,
        CreateWorkspaceForUser $createWorkspaceForUser,
    ): RedirectResponse {
        $user = $request->user();

        if ($user->workspaceMemberships()->where('is_active', true)->exists()) {
            return redirect()->route('dashboard');
        }

        $createWorkspaceForUser->execute(
            $user, $request->validated('workspace_name'),
            profileReminder: $request->boolean('profile_reminder') && $this->canRequestReminder($request)
                && ! WorkspaceInvitation::query()->availableTo($user)->exists(),
        );
        $request->session()->forget(CompanyProfileReminders::GOOGLE_REGISTRATION);

        return redirect()
            ->route('onboarding')
            ->with('success', 'Espaço de trabalho criado. Agora configure a empresa.');
    }

    private function canRequestReminder(Request $request): bool
    {
        return config()->boolean('notifications.profile_reminder')
            && ! $request->session()->has((string) config('impersonation.session.impersonator'))
            && $request->session()->get(CompanyProfileReminders::GOOGLE_REGISTRATION) === $request->user()->id;
    }
}
