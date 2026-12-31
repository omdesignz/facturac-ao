<?php

namespace App\Actions;

use App\Fiscal\IntegrationCredentials;
use App\Fiscal\IntegrationManagementContext;
use App\Fiscal\RequiredAudit;
use App\Models\AgentConnection;
use App\Models\Integration;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Models\WorkspaceMembership;
use App\Notifications\WorkspaceAdministratorInvitation;
use App\WorkspaceRole;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

final readonly class ManageWorkspaceAdministrators
{
    public function __construct(private SwitchCurrentWorkspace $switch, private IntegrationCredentials $credentials) {}

    public function invite(Workspace $workspace, User $actor, string $email): void
    {
        DB::transaction(function () use ($workspace, $actor, $email): void {
            $tenant = $this->lockForOwner($workspace, $actor);
            $member = $tenant->memberships()->whereHas('user', fn ($query) => $query->whereRaw('LOWER(email) = ?', [$email]))->first();
            if ($member && ($member->is_active || $member->role !== WorkspaceRole::Administrator)) {
                throw ValidationException::withMessages(['email' => 'Este endereço já pertence à equipa da empresa.']);
            }
            if (WorkspaceInvitation::query()->where('workspace_id', $tenant->id)->where('email', $email)->pending()->exists()) {
                throw ValidationException::withMessages(['email' => 'Já existe um convite válido. Cancele-o antes de enviar outro.']);
            }

            $invitation = WorkspaceInvitation::query()->create([
                'workspace_id' => $tenant->id, 'invited_by' => $actor->id, 'email' => $email, 'expires_at' => now()->addDays(3),
            ]);
            $this->audit($tenant, $actor, 'administrator-invited', ['invitation' => $invitation->public_id]);
            Notification::route('mail', $email)->notify(new WorkspaceAdministratorInvitation($invitation->public_id, $tenant->name));
        }, attempts: 3);
    }

    public function cancel(Workspace $workspace, User $actor, WorkspaceInvitation $invitation): void
    {
        DB::transaction(function () use ($workspace, $actor, $invitation): void {
            $tenant = $this->lockForOwner($workspace, $actor);
            $locked = WorkspaceInvitation::query()->where('workspace_id', $tenant->id)->lockForUpdate()->findOrFail($invitation->id);
            if ($locked->accepted_at !== null) {
                throw ValidationException::withMessages(['access' => 'O convite já foi aceite. Actualize a página para gerir este acesso.']);
            }
            if ($locked->revoked_at === null) {
                $locked->forceFill(['revoked_at' => now()])->save();
                $this->audit($tenant, $actor, 'administrator-invitation-cancelled', ['invitation' => $locked->public_id]);
            }
        }, attempts: 3);
    }

    public function accept(WorkspaceInvitation $invitation, User $actor): void
    {
        DB::transaction(function () use ($invitation, $actor): void {
            $tenant = Workspace::query()->lockForUpdate()->findOrFail($invitation->workspace_id);
            $locked = WorkspaceInvitation::query()->where('workspace_id', $tenant->id)->lockForUpdate()->findOrFail($invitation->id);
            $user = User::query()->lockForUpdate()->findOrFail($actor->id);
            abort_unless($user->hasVerifiedEmail() && $user->hasEnabledTwoFactorAuthentication()
                && ! session()->has((string) config('impersonation.session.impersonator')), 403);
            abort_unless($locked->forRecipient($user->email), 404);

            $member = $tenant->memberships()->where('user_id', $user->id)->lockForUpdate()->first();
            if ($member && ($member->is_active || $member->role !== WorkspaceRole::Administrator)) {
                throw ValidationException::withMessages(['access' => 'Já existe uma função atribuída a esta conta.']);
            }
            $member ??= new WorkspaceMembership(['workspace_id' => $tenant->id, 'user_id' => $user->id]);
            $member->fill(['role' => WorkspaceRole::Administrator, 'is_active' => true, 'joined_at' => now()])->save();
            $locked->forceFill(['accepted_at' => now()])->save();
            $this->switch->execute($user, $tenant);
            $this->audit($tenant, $user, 'administrator-joined', ['invitation' => $locked->public_id, 'membership_id' => $member->id]);
        }, attempts: 3);
        $actor->refresh();
    }

    public function revoke(Workspace $workspace, User $actor, string $reference, Request $request): void
    {
        DB::transaction(function () use ($workspace, $actor, $reference, $request): void {
            $tenant = $this->lockForOwner($workspace, $actor);
            $member = $tenant->memberships()->where('role', WorkspaceRole::Administrator)->where('is_active', true)
                ->where('user_id', '!=', $actor->id)->orderBy('id')->lockForUpdate()->get()
                ->first(fn (WorkspaceMembership $row): bool => hash_equals($row->teamReference(), $reference));
            abort_unless($member instanceof WorkspaceMembership, 404);

            $sites = $tenant->establishments()->whereHas('representatives', fn ($query) => $query->whereKey($member->id))
                ->orderBy('id')->lockForUpdate()->get();
            foreach ($sites as $site) {
                $site->representatives()->detach($member->id);
                $site->increment('representatives_version');
            }

            AgentConnection::query()->where('workspace_id', $tenant->id)->where('workspace_membership_id', $member->id)
                ->whereNull('revoked_at')->orderBy('id')->lockForUpdate()->get()
                ->each(fn (AgentConnection $connection) => $connection->revoke());
            $integrations = Integration::query()->where('workspace_id', $tenant->id)->where('sponsor_membership_id', $member->id)
                ->whereNull('revoked_at')->orderBy('id')->lockForUpdate()->get();
            foreach ($integrations as $integration) {
                $this->credentials->revoke(IntegrationManagementContext::resolve($request, $tenant->id),
                    $integration->public_id, $integration->revision, 'authority_withdrawn');
            }

            $member->forceFill(['is_active' => false, 'access_version' => $member->access_version + 1])->save();
            User::query()->whereKey($member->user_id)->where('current_workspace_id', $tenant->id)
                ->update(['current_workspace_id' => null]);
            $this->audit($tenant, $actor, 'administrator-revoked', [
                'membership_id' => $member->id, 'establishments' => $sites->pluck('public_id')->all(),
            ]);
        }, attempts: 3);
    }

    private function lockForOwner(Workspace $workspace, User $actor): Workspace
    {
        $tenant = Workspace::query()->lockForUpdate()->findOrFail($workspace->id);
        Gate::forUser($actor)->authorize('manageAdministrators', $tenant);
        abort_unless($tenant->memberships()->where('user_id', $actor->id)->where('role', WorkspaceRole::Owner)
            ->eligibleRepresentative()->sharedLock()->first() !== null, 403);

        return $tenant;
    }

    /** @param array<string,mixed> $properties */
    private function audit(Workspace $workspace, User $actor, string $event, array $properties): void
    {
        RequiredAudit::record(fn () => activity('workspace')->performedOn($workspace)->causedBy($actor)->event($event)
            ->withProperties(['workspace_id' => $workspace->id, ...$properties])->log('Administração da equipa'));
    }
}
