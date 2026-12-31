<?php

namespace App\Actions;

use App\Fiscal\RequiredAudit;
use App\Models\Establishment;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class UpdateEstablishmentRepresentatives
{
    /** @param list<string> $members */
    public function execute(Workspace $workspace, User $actor, Establishment $site, bool $restricted, array $members, int $version): void
    {
        DB::transaction(function () use ($workspace, $actor, $site, $restricted, $members, $version): void {
            $tenant = Workspace::query()->lockForUpdate()->findOrFail($workspace->id);
            Gate::forUser($actor)->authorize('manageRepresentatives', $tenant);
            $company = $tenant->legalEntities()->oldest('id')->firstOrFail();
            $office = $company->establishments()->where('workspace_id', $tenant->id)->lockForUpdate()->findOrFail($site->id);
            if ($office->representatives_version !== $version) {
                throw ValidationException::withMessages(['version' => 'A equipa mudou noutra sessão. Recarregue a página e reveja a selecção.']);
            }

            $eligible = $tenant->memberships()->eligibleRepresentative()->orderBy('id')->sharedLock()->get();
            abort_unless($eligible->contains(fn (WorkspaceMembership $member): bool => $member->user_id === $actor->id), 403);
            $selected = $eligible->filter(fn (WorkspaceMembership $member): bool => in_array($member->teamReference(), $members, true))->modelKeys();
            if ($restricted !== ($selected !== []) || count($members) !== count($selected)) {
                throw ValidationException::withMessages(['members' => 'Escolha representantes activos desta empresa com email confirmado e autenticação em dois passos.']);
            }

            $previous = $office->representatives()->orderBy('workspace_memberships.id')->pluck('workspace_memberships.id')->all();
            if ($office->representatives_restricted === $restricted && $previous === $selected) {
                return;
            }

            $office->representatives()->syncWithPivotValues($selected, [
                'workspace_id' => $tenant->id, 'legal_entity_id' => $company->id,
            ]);
            $wasRestricted = $office->representatives_restricted;
            $office->forceFill(['representatives_restricted' => $restricted, 'representatives_version' => $version + 1])->save();
            RequiredAudit::record(fn () => activity('establishment')->performedOn($office)->causedBy($actor)
                ->event('representatives-updated')->withProperties([
                    'workspace_id' => $tenant->id, 'legal_entity_id' => $company->id,
                    'previous_restricted' => $wasRestricted, 'previous_memberships' => $previous,
                    'restricted' => $restricted, 'memberships' => $selected, 'version' => $office->representatives_version,
                ])->log('Representantes do estabelecimento actualizados'));
        }, attempts: 3);
    }
}
