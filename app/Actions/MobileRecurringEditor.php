<?php

namespace App\Actions;

use App\Fiscal\Agt\Support\CanonicalNumber;
use App\Fiscal\SupportedTaxTreatment;
use App\FiscalDocumentType;
use App\Http\Requests\SaveMobileRecurringRequest;
use App\Models\Customer;
use App\Models\Establishment;
use App\Models\LegalEntity;
use App\Models\RecurringInvoice;
use App\Models\User;
use App\RecurrenceFrequency;
use App\Support\MobileRevision;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\ValidationException;

final readonly class MobileRecurringEditor
{
    public function __construct(private MobileRevision $revision, private MobileRequests $requests, private SaveRecurringProfile $profiles) {}

    /** @return array<string,mixed> */
    public function setup(LegalEntity $entity, User $user, ?RecurringInvoice $profile, bool $canManage): array
    {
        $profile?->loadMissing(['customer', 'establishment']);
        $available = $canManage && ($profile === null || $this->supported($profile));
        $candidates = $available ? $entity->customers()->where('workspace_id', $entity->workspace_id)
            ->where('is_active', true)->orderBy('name')->orderBy('id')->limit(26)->get(['public_id', 'name'])->all() : [];
        $customers = array_slice($candidates, 0, 25);
        $selected = $profile?->customer;
        if (count($candidates) > 25 && $selected?->is_active && $selected->legal_entity_id === $entity->id
            && $selected->workspace_id === $entity->workspace_id && ! in_array($selected->public_id, array_column($customers, 'public_id'), true)) {
            $customers[] = $selected;
        }

        return [
            'can_manage' => $available,
            'recovery_scope' => $this->revision->for('recurring-recovery', [$entity->workspace_id, $entity->id, $user->id]),
            'today' => now('Africa/Luanda')->toDateString(),
            'currency_code' => $entity->currency_code,
            'establishments' => $available ? $entity->establishments()->where('workspace_id', $entity->workspace_id)
                ->where('is_active', true)->orderByDesc('is_head_office')->orderBy('name')
                ->get(['public_id', 'name'])->map(fn (Establishment $site): array => ['value' => $site->public_id, 'label' => $site->name])->all() : [],
            'customers' => array_map(fn (Customer $customer): array => ['value' => $customer->public_id, 'label' => $customer->name], $customers),
            'customer_search' => count($candidates) > 25,
            'frequencies' => RecurrenceFrequency::options(),
            'document_types' => array_map(fn (FiscalDocumentType $type): array => ['value' => $type->value, 'label' => $type->label()], [FiscalDocumentType::Invoice, FiscalDocumentType::InvoiceReceipt]),
            'tax_treatments' => SupportedTaxTreatment::options($entity),
            'configuration' => $available && $profile !== null ? $this->configuration($profile) : null,
        ];
    }

    public function supported(RecurringInvoice $profile): bool
    {
        foreach ($profile->lines as $line) {
            if (($line['discount_rate_basis_points'] ?? 0) !== 0 || ! in_array($line['operation_type'] ?? 'SG', ['SG', SupportedTaxTreatment::fromLine($line)?->operation()], true)) {
                return false;
            }
        }

        return true;
    }

    private function version(RecurringInvoice $profile): string
    {
        return $this->revision->for('recurring-profile', [$profile->public_id, $profile->name, $profile->configuration_revision, $profile->next_run_on->toDateString()]);
    }

    /** @return array<string,mixed> */
    private function configuration(RecurringInvoice $profile): array
    {
        return [
            'configuration_revision' => $profile->configuration_revision,
            'configuration_version' => $this->version($profile),
            'name' => $profile->name,
            'customer_public_id' => $profile->customer->public_id,
            'establishment_public_id' => $profile->establishment->public_id,
            'document_type' => $profile->document_type->value,
            'frequency' => $profile->frequency->value,
            'starts_on' => $profile->starts_on->toDateString(),
            'ends_on' => $profile->ends_on?->toDateString(),
            'is_active' => $profile->is_active, 'auto_issue' => $profile->auto_issue, 'notes' => $profile->notes,
            'lines' => array_map(function (array $line): array {
                $tax = SupportedTaxTreatment::fromLegacyComponents($line['tax_type'] ?? 'IVA', $line['tax_code'] ?? null, $line['tax_percentage'] ?? '14', $line['tax_exemption_code'] ?? null)?->profile();

                return [
                    'product_code' => $line['product_code'] ?? null,
                    'product_description' => $line['product_description'] ?? '',
                    'unit_of_measure' => $line['unit_of_measure'] ?? 'UN',
                    'quantity' => (string) CanonicalNumber::fromScaledInteger((int) ($line['quantity_units'] ?? 0), (int) ($line['quantity_scale'] ?? 3)),
                    'unit_price' => (string) CanonicalNumber::fromMinorUnits((int) ($line['unit_price_minor'] ?? 0)),
                    'tax_type' => $tax['type'] ?? $line['tax_type'] ?? null,
                    'tax_code' => $tax['code'] ?? $line['tax_code'] ?? null,
                    'tax_percentage' => $tax['percentage'] ?? $line['tax_percentage'] ?? null,
                    'tax_exemption_code' => $tax['exemption_code'] ?? $line['tax_exemption_code'] ?? null,
                ];
            }, $profile->lines),
        ];
    }

    public function save(LegalEntity $entity, User $user, SaveMobileRecurringRequest $request, ?string $id): string
    {
        // A retry with fresh credentials confirms the same edit, never a new 30-day approval.
        $key = $request->validated($id === null ? 'client_key' : 'change_key');
        $input = [$id, $request->safe()->except(['password', 'passkey', 'lines']), $request->lines()];

        return $this->requests->create($entity, $user, 'recurring', $key, $input, function () use ($id, $request, $entity): string {
            $profile = $id === null ? new RecurringInvoice : RecurringInvoice::query()
                ->where('legal_entity_id', $entity->id)->where('workspace_id', $entity->workspace_id)->where('public_id', $id)->lockForUpdate()->firstOrFail();
            if ($profile->exists && (! $this->supported($profile) || $profile->configuration_revision !== (int) $request->validated('configuration_revision') || ! hash_equals($this->version($profile), $request->validated('configuration_version')))) {
                throw new HttpResponseException(response()->json(['error' => ['code' => 'RECURRING_CONFIGURATION_CHANGED', 'message' => 'A avença mudou. Reveja a versão actual antes de guardar.']], 409));
            }
            if (! $entity->customers()->where('public_id', $request->validated('customer_public_id'))->where('workspace_id', $entity->workspace_id)->where('is_active', true)->lockForUpdate()->first()) {
                throw ValidationException::withMessages(['customer_public_id' => 'Escolha um cliente activo desta empresa.']);
            }
            if (! $entity->establishments()->where('public_id', $request->validated('establishment_public_id'))->where('workspace_id', $entity->workspace_id)->where('is_active', true)->lockForUpdate()->first()) {
                throw ValidationException::withMessages(['establishment_public_id' => 'Escolha um estabelecimento activo desta empresa.']);
            }
            $this->profiles->execute($profile, $entity, $request);

            return $profile->public_id;
        });
    }
}
