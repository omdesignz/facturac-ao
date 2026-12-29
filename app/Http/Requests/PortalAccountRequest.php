<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PortalAccountRequest extends FormRequest
{
    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        return [
            'currency' => ['nullable', 'string', 'regex:/\A[A-Z]{3}\z/'],
            'tab' => ['nullable', 'string', 'in:documents,receipts,quotes,activity'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ];
    }
}
