<?php

namespace App\Fiscal\Agt;

use App\Fiscal\Agt\Signing\DeviceChallenge;
use App\Models\Establishment;
use App\Models\LegalEntity;
use App\Models\User;
use App\Models\WorkspaceMembership;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/** A site list narrows the existing company checks. It never grants authority. */
final class EstablishmentRepresentatives
{
    /** A later invitation must not revive approvals prepared under a previous membership. */
    public static function authority(User $actor, LegalEntity $company): string
    {
        $membership = WorkspaceMembership::query()->where('workspace_id', $company->workspace_id)
            ->where('user_id', $actor->id)->eligibleRepresentative()->first();
        abort_unless($membership !== null, 403);

        return $membership->teamReference();
    }

    /** @param array{authority:string,version:int} $access */
    public static function assertCurrent(User $actor, LegalEntity $company, Establishment $site, array $access): void
    {
        if ($site->representatives_version !== $access['version'] || ! hash_equals($access['authority'], self::authority($actor, $company))) {
            throw ValidationException::withMessages([
                'approval' => 'A equipa mudou durante a verificação. Reveja os representantes e aprove novamente o pedido.',
            ]);
        }
    }

    /** @return array<string,int> Blocked establishment IDs by public ID, for presentation only. */
    public static function blocked(User $actor, LegalEntity $company): array
    {
        $memberships = WorkspaceMembership::query()->where('workspace_id', $company->workspace_id)
            ->where('user_id', $actor->id)->eligibleRepresentative()->select('id');

        return $company->establishments()->where('workspace_id', $company->workspace_id)
            ->where('representatives_restricted', true)
            ->whereDoesntHave('representatives', fn (Builder $query) => $query->whereIn('workspace_memberships.id', $memberships))
            ->pluck('id', 'public_id')->all();
    }

    /** Always use the actual establishment of the series or draft. */
    public static function authorize(User $actor, LegalEntity $company, Establishment $site): void
    {
        abort_unless($site->workspace_id === $company->workspace_id && $site->legal_entity_id === $company->id, 403);
        if (! $site->representatives_restricted) {
            return;
        }

        DeviceChallenge::authorizeAccount($actor, $company);
        abort_unless($site->representatives()->where('workspace_memberships.workspace_id', $company->workspace_id)
            ->where('user_id', $actor->id)->eligibleRepresentative()->exists(), 403,
            'Só um representante seleccionado para este estabelecimento pode aprovar esta operação.');
    }

    /** @param array<int,array<string,array{id:string,code:string}>> $available
     * @return array<int,array<string,array{id:string,code:string}>>
     */
    public static function forTill(User $actor, LegalEntity $company, array $available): array
    {
        return $available !== [] && ProductionSeries::canApprove($actor, $company)
            ? array_diff_key($available, array_flip(self::blocked($actor, $company))) : [];
    }
}
