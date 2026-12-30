<?php

namespace App\Jobs;

use App\CompanyNifStatus;
use App\Fiscal\Agt\TaxpayerLookup;
use App\LegalEntityStatus;
use App\Models\LegalEntity;
use App\Notifications\VatRegimeChanged;
use App\TaxRegime;
use App\WorkspaceRole;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

final class CheckCompanyVatRegime implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 3600;

    public function __construct(public readonly int $companyId) {}

    public function uniqueId(): string
    {
        return (string) $this->companyId;
    }

    /** @return Builder<LegalEntity> */
    public static function eligible(): Builder
    {
        return LegalEntity::query()->where('country_code', 'AO')
            ->whereNotNull('onboarding_completed_at')
            ->whereNotNull('tax_regime')->whereNotNull('tax_identification_number')
            ->whereIn('status', [LegalEntityStatus::Configured, LegalEntityStatus::Homologation, LegalEntityStatus::Active]);
    }

    public function handle(TaxpayerLookup $lookup): void
    {
        $company = self::eligible()->find($this->companyId);
        $nif = $company?->tax_identification_number;
        if (! config('agt.nif_lookup_enabled') || ! $company || ! $nif || ! TaxpayerLookup::eligible($nif)) {
            return;
        }
        $binding = $company->vatObservationBinding();
        $today = now('Africa/Luanda')->toDateString();
        $history = DB::table('agt_vat_observations')->where('legal_entity_id', $company->id);
        if ((clone $history)->where('binding', $binding)->where('checked_on', '>=', $today)->exists()) {
            return;
        }

        $record = $lookup->find($nif);
        if ($record === null && $this->attempts() < $this->tries) {
            $this->release(300 * $this->attempts());

            return;
        }
        if ($record === null) {
            return;
        }

        DB::transaction(function () use ($binding, $history, $today, $record): void {
            $company = self::eligible()->lockForUpdate()->find($this->companyId);
            if (! $company || $company->vatObservationBinding() !== $binding) {
                return;
            }
            if ($company->nif_lookup_status !== null) {
                $status = CompanyNifStatus::fromLookup($record, $company->tax_regime?->value);
                if ($status !== $company->nif_lookup_status) {
                    DB::table('legal_entities')->where('id', $company->id)->update(['nif_lookup_status' => $status->value]);
                }
            }
            if ($record['status'] !== 'A' || $record['regime'] === null) {
                return;
            }
            $last = $history->first();
            $same = $last?->binding === $binding;
            if ($same && $last->checked_on >= $today) {
                return;
            }
            $previous = $same ? TaxRegime::from($last->regime) : $company->tax_regime;
            $current = TaxRegime::from($record['regime']);
            $revision = ($last->revision ?? 0) + 1;
            DB::table('agt_vat_observations')->updateOrInsert(['legal_entity_id' => $company->id],
                ['binding' => $binding, 'checked_on' => $today, 'regime' => $current->value, 'revision' => $revision]);
            if ($previous === $current) {
                return;
            }

            $managers = $company->workspace->users()->wherePivot('is_active', true)
                ->wherePivotIn('role', [WorkspaceRole::Owner->value, WorkspaceRole::Administrator->value])->get();
            Notification::send($managers, new VatRegimeChanged($company->workspace_id, $company->id, $company->workspace->public_id, $binding, $revision, $previous, $current, $same, $today));
        });
    }
}
