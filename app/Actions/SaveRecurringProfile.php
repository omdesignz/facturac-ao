<?php

namespace App\Actions;

use App\AgtEnvironment;
use App\Fiscal\SupportedTaxTreatment;
use App\Http\Requests\StoreRecurringInvoiceRequest;
use App\Models\Customer;
use App\Models\Establishment;
use App\Models\LegalEntity;
use App\Models\RecurringInvoice;
use Carbon\CarbonImmutable;

/** Called inside a transaction with any existing profile locked. */
final class SaveRecurringProfile
{
    public function execute(RecurringInvoice $profile, LegalEntity $legalEntity, StoreRecurringInvoiceRequest $request): void
    {
        abort_if($profile->exists && ($profile->legal_entity_id !== $legalEntity->id || $profile->workspace_id !== $legalEntity->workspace_id), 404);
        $this->fill($profile, $legalEntity, $request);
        $profile->save();
        $this->renewApproval($profile, $request);
    }

    private function renewApproval(RecurringInvoice $profile, StoreRecurringInvoiceRequest $request): void
    {
        if ($profile->auto_issue && $profile->is_active) {
            app(ApproveRecurringInvoice::class)->execute($profile, $request->user(), AgtEnvironment::Homologation, CarbonImmutable::now()->addDays(30));
        }
    }

    private function fill(
        RecurringInvoice $profile,
        LegalEntity $legalEntity,
        StoreRecurringInvoiceRequest $request,
    ): void {
        $customer = Customer::query()
            ->where('workspace_id', $legalEntity->workspace_id)
            ->where('legal_entity_id', $legalEntity->id)
            ->where('public_id', (string) $request->validated('customer_public_id'))
            ->firstOrFail();

        $establishment = Establishment::query()
            ->where('workspace_id', $legalEntity->workspace_id)
            ->where('legal_entity_id', $legalEntity->id)
            ->where('public_id', (string) $request->validated('establishment_public_id'))
            ->firstOrFail();

        $startsOn = CarbonImmutable::parse((string) $request->validated('starts_on'));

        SupportedTaxTreatment::assertLines($legalEntity, $request->lines(), 'tax_percentage');
        $profile->fill([
            'workspace_id' => $legalEntity->workspace_id,
            'legal_entity_id' => $legalEntity->id,
            'establishment_id' => $establishment->id,
            'customer_id' => $customer->id,
            'created_by_user_id' => $profile->created_by_user_id ?? $request->user()->id,
            'name' => (string) $request->validated('name'),
            'document_type' => (string) $request->validated('document_type'),
            'frequency' => (string) $request->validated('frequency'),
            'is_active' => (bool) $request->validated('is_active'),
            'auto_issue' => (bool) $request->validated('auto_issue'),
            'starts_on' => $startsOn->toDateString(),
            'ends_on' => $request->validated('ends_on'),
            'lines' => $request->lines(),
            'notes' => $request->validated('notes'),
        ]);

        // A new profile runs first on its start date; an existing one keeps the
        // schedule it is already on so editing the price does not re-bill.
        if (! $profile->exists) {
            $profile->next_run_on = $startsOn;
        }
    }
}
