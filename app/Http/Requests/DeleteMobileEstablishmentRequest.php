<?php

namespace App\Http\Requests;

use App\Models\Customer;
use Illuminate\Foundation\Http\FormRequest;

final class DeleteMobileEstablishmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Customer::class) === true;
    }

    /** @return array<string,array<string>> */
    public function rules(): array
    {
        return ['expected_version' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/D']];
    }
}
