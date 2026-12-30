<?php

namespace App\Http\Requests;

use App\Models\Customer;
use Illuminate\Validation\Rules\Unique;

final class StoreMobileEstablishmentRequest extends StoreEstablishmentRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Customer::class) === true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['code', 'province_code'] as $name) {
            if (is_string($this->input($name))) {
                $this->merge([$name => strtoupper(trim($this->input($name)))]);
            }
        }
    }

    public function rules(): array
    {
        $rules = parent::rules();
        $rules['agt_number'] = ['missing'];
        // Check code uniqueness under the entity lock, after resolving a retried creation.
        $rules['code'] = array_values(array_filter($rules['code'], fn ($rule): bool => ! $rule instanceof Unique));

        return [...$rules,
            'client_key' => $this->isMethod('POST') ? ['required', 'uuid'] : ['prohibited'],
            'expected_version' => $this->isMethod('PUT') ? ['required', 'string', 'regex:/^[0-9a-f]{64}$/D'] : ['prohibited'],
        ];
    }
}
