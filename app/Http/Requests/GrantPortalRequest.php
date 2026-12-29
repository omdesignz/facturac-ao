<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class GrantPortalRequest extends FormRequest
{
    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        return [
            'company' => ['required', 'ulid'],
            'days' => ['required', 'integer', 'in:1,7,30'],
            'allow_quotes' => ['required', 'boolean'],
            'show_bank' => ['required', 'boolean'],
            'confirmed' => ['accepted'],
            'replace' => ['present', 'nullable', 'ulid'],
        ];
    }
}
