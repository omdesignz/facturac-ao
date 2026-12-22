<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ConfirmsIssuer;
use Illuminate\Validation\Rule;

final class SaveMobileRecurringRequest extends StoreRecurringInvoiceRequest
{
    use ConfirmsIssuer;

    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        $automatic = $this->boolean('auto_issue') && $this->boolean('is_active');
        $editing = $this->isMethod('put');

        return [
            ...parent::rules(),
            ...$this->issuerRules($automatic),
            'client_key' => [$editing ? 'prohibited' : 'required', 'uuid'],
            'change_key' => [$editing ? 'required' : 'prohibited', 'uuid'],
            'configuration_revision' => [Rule::requiredIf($editing), 'integer', 'min:1'],
            'configuration_version' => [Rule::requiredIf($editing), 'string', 'size:64'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after:starts_on'],
            'customer_public_id' => ['required', 'ulid'],
            'establishment_public_id' => ['required', 'ulid'],
        ];
    }
}
